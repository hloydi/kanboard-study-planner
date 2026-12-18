<?php

declare(strict_types=1);

use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\StudyPlanner\Service\Planner;
use Kanboard\Plugin\StudyPlanner\Service\Week;

// Use the real Kanboard models and plugin loader on a new database for every run.
putenv('DB_FILENAME=:memory:');
require getenv('STUDY_KANBOARD_ROOT').'/app/common.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

check(APP_VERSION === '1.2.58', 'Unexpected Kanboard version: '.APP_VERSION);
check(isset($container['pluginLoader']->getPlugins()['StudyPlanner']), 'Kanboard did not load the plugin');
$pdo = $container['db']->getConnection();
check((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1, 'SQLite foreign keys are disabled');
$model = $container['studyPlannerModel'];
$projectId = $container['projectModel']->create(['name' => 'Planner integration project']);
$externalId = $container['projectModel']->create(['name' => 'Another project']);
check($projectId > 0 && $externalId > 0, 'Unable to create Kanboard projects');

$users = [];
foreach (['alex', 'bo', 'viewer'] as $name) {
    $userId = (int) $container['userModel']->create(['username' => $name, 'password' => 'local-test-pass', 'role' => Role::APP_USER]);
    check($userId > 0, 'Unable to create test user');
    $role = $name === 'viewer' ? Role::PROJECT_VIEWER : Role::PROJECT_MEMBER;
    check((bool) $container['projectUserRoleModel']->addUser($projectId, $userId, $role), 'Unable to add project member');
    $users[$name] = $userId;
}

$week = new Week('2026-11-30', new DateTimeZone('Asia/Irkutsk'));
$nextWeek = new Week('2026-12-07', $week->timezone);
$dateAt = fn (string $time): int => $week->parseStart($week->date.'T'.$time);
$hours = $week->parseAvailability([1 => '09:00–13:00']);
$model->saveAvailability($projectId, $users['alex'], $week, $hours);
$model->saveAvailability($projectId, $users['bo'], $week, $hours);
$model->saveAvailability($projectId, $users['alex'], $nextWeek, $hours);

$createTask = function (string $title, float $estimate, int $ownerId = 0, ?int $inProject = null) use ($container, $projectId): int {
    $taskId = $container['taskCreationModel']->create([
        'title' => $title, 'project_id' => $inProject ?? $projectId, 'owner_id' => $ownerId, 'time_estimated' => $estimate,
    ]);
    check($taskId > 0, 'Unable to create task '.$title);
    return $taskId;
};
$blocks = $container['linkModel']->getByLabel('blocks')['id'];
$linkTask = function (int $before, int $after) use ($container, $blocks): void {
    check((bool) $container['taskLinkModel']->create($before, $after, $blocks), 'Unable to link Kanboard tasks');
};
$before = $createTask('Before', 1.51, $users['alex']);
$after = $createTask('After', 1.0, $users['bo']);
$independent = $createTask('Independent', 1.0);
$outside = $createTask('External title', 1.0, 0, $externalId);
$waitingExternal = $createTask('Waiting on external task', 1.0);
$closed = $createTask('Actually complete', 1.0);
$waitingClosed = $createTask('Waiting on closed task', 0.5);
$closedWithoutDate = $createTask('Corrupt closed task', 1.0);
$waitingUnknown = $createTask('Waiting on unknown finish', 1.0);
$otherWeekTask = $createTask('Planned for another week', 1.0, $users['alex']);
$waitingOtherWeek = $createTask('Waiting on another week', 1.0, $users['bo']);

foreach ([[$before, $after], [$outside, $waitingExternal], [$closed, $waitingClosed],
    [$closedWithoutDate, $waitingUnknown], [$otherWeekTask, $waitingOtherWeek]] as [$parent, $child]) {
    $linkTask($parent, $child);
}
$relates = $container['linkModel']->getByLabel('relates to')['id'];
check((bool) $container['taskLinkModel']->create($independent, $outside, $relates), 'Unable to create a non-blocking link');
$closeTask = function (int $taskId, int $time) use ($container): void {
    check((bool) $container['db']->table(TaskModel::TABLE)->eq('id', $taskId)->update([
        'is_active' => TaskModel::STATUS_CLOSED, 'date_completed' => $time,
    ]), 'Unable to create closed-task fixture');
};
$closeTask($closed, $dateAt('11:00') + 25);
$closeTask($closedWithoutDate, 0);

$next = $model->read($projectId, $nextWeek);
$model->transaction(fn () => $model->replacePlan($projectId, $nextWeek, [$otherWeekTask => [
    'userId' => $users['alex'], 'start' => $nextWeek->parseStart('2026-12-07T09:00'), 'end' => $nextWeek->parseStart('2026-12-07T10:00'),
]], $next['tasks']));

$snapshot = $model->read($projectId, $week);
check($snapshot['linksReady'], 'Default link pair was not recognized');
check($snapshot['tasks'][$before]['minutes'] === 91, 'Fractional estimate did not round up to minutes');
check($snapshot['tasks'][$after]['predecessors'] === [$before] && $snapshot['tasks'][$before]['predecessors'] === [], 'Link direction is wrong');
check($snapshot['tasks'][$independent]['notes'] === [], 'A non-blocking link made the task unavailable');
check($snapshot['tasks'][$waitingClosed]['completedAfter'] === $dateAt('11:01'), 'Actual close time was ignored or rounded down');
check(!isset($snapshot['availability'][$users['viewer']]) && !$snapshot['members'][$users['viewer']]['assignable'], 'Viewer is eligible');

$planner = new Planner($snapshot['tasks'], $snapshot['availability']);
$plan = $planner->build();
$issues = $planner->unplaced($plan);
check(isset($plan[$before], $plan[$after], $plan[$independent], $plan[$waitingClosed]), 'An eligible task was not placed');
check(str_contains($issues[$waitingExternal][0], 'вне проекта') && !isset($snapshot['titles'][$outside]), 'External task was used or disclosed');
check(str_contains($issues[$waitingUnknown][0], 'нет подтверждённой даты'), 'Missing completion date was accepted');
check(str_contains($issues[$waitingOtherWeek][0], 'другую неделю'), 'Another week reservation was treated as completed');
check($snapshot['saved'] === [] && (int) $container['taskFinderModel']->getById($independent)['owner_id'] === 0, 'Building the plan wrote to Kanboard');
echo "OK  Real Kanboard data, link direction, unknown prerequisites and read-only proposal\n";

$placements = $planner->validate($plan);
check($placements['errors'] === [], 'The generated plan is invalid');
$model->transaction(fn () => $model->replacePlan($projectId, $week, $placements['placements'], $snapshot['tasks']));
$saved = $model->read($projectId, $week);
check(count($saved['saved']) === count($plan), 'Missing stored slots');
check((int) $container['taskFinderModel']->getById($independent)['owner_id'] === $plan[$independent]['userId'], 'Assignee was not stored in Kanboard');
check((int) $container['taskFinderModel']->getById($before)['owner_id'] === $users['alex'], 'Existing Kanboard assignee changed');
check($model->read($projectId, $nextWeek)['saved'][$otherWeekTask]['userId'] === $users['alex'], 'Another week was overwritten');
echo "OK  Committing unassigned tasks and intervals in the real database\n";

$newTask = $createTask('New unassigned task in rollback test', 0.5);
$beforeFailedSave = $model->read($projectId, $week);
check($beforeFailedSave['revision'] !== $saved['revision'], 'Draft revision did not change with source task data');
$testPlanner = new Planner($beforeFailedSave['tasks'], $beforeFailedSave['availability']);
$newPlan = $testPlanner->build();
check(isset($newPlan[$newTask], $newPlan[$after]), 'Rollback test needs both tasks in the plan');
$pdo->exec("CREATE TRIGGER test_fail_slot BEFORE INSERT ON study_planner_slots WHEN NEW.task_id = $after BEGIN SELECT RAISE(ABORT, 'test failure'); END");
try {
    // Run the insert for the new assignment first so a subsequent failure must roll it back.
    $ordered = [$newTask => $newPlan[$newTask]] + $newPlan;
    $model->transaction(fn () => $model->replacePlan($projectId, $week, $ordered, $beforeFailedSave['tasks']));
    throw new RuntimeException('An injected SQLite failure was ignored');
} catch (PDOException $exception) {
    check(str_contains($exception->getMessage(), 'test failure'), 'Unexpected error instead of the injected failure');
}
check((int) $container['taskFinderModel']->getById($newTask)['owner_id'] === 0, 'A partial Kanboard assignee change survived rollback');
check($model->read($projectId, $week)['saved'] === $saved['saved'], 'Previously saved plan did not survive rollback');
echo "OK  Atomic rollback after a write failure\n";
