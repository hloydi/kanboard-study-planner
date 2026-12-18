<?php

declare(strict_types=1);

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\StudyPlanner\Service\Week;

require getenv('STUDY_KANBOARD_ROOT').'/app/common.php';

if ($argv[1] === 'init') {
    $saved = $container['configModel']->save(['application_language' => 'ru_RU', 'application_timezone' => 'Asia/Irkutsk']);
    exit($saved ? 0 : 1);
}

$planner = $container['studyPlannerModel'];
$date = $argv[3] ?? '';
$week = $date === '' ? Week::current($planner->timezone()) : new Week($date, $planner->timezone());
$port = (int) $argv[2];
$identifier = 'STUDY-PLANNER-DEMO';
$project = $container['projectModel']->getByIdentifier($identifier);
$metadataKey = 'study_planner_demo_week';
$defense = getenv('STUDY_DEFENSE') === '1';
$login = static fn(string $key): string => $defense ? ucfirst($key) : 'study-demo-'.$key;

if (!$project) {
    $projectId = $container['projectModel']->create(['name' => 'Учебный проект · демонстрация', 'identifier' => $identifier]);
    if (!$projectId) {
        throw new RuntimeException('Unable to create the demo project.');
    }

    $team = [
        'kirill' => ['Кирилл', '09:00–12:00', Role::PROJECT_MANAGER],
        'zhargal' => ['Жаргал', '09:00–12:00', Role::PROJECT_MEMBER],
        'anton' => ['Антон', '09:30–10:30', Role::PROJECT_MEMBER],
    ];
    $users = [];
    foreach ($team as $key => [$name, $hours, $role]) {
        $username = $login($key);
        $existing = $container['userModel']->getByUsername($username);
        $userId = (int) ($existing['id'] ?? $container['userModel']->create([
            'username' => $username, 'name' => $defense ? $username : $name, 'role' => Role::APP_USER,
            'password' => $defense ? 'Study2026' : bin2hex(random_bytes(16)),
        ]));
        if (!$userId || !$container['projectUserRoleModel']->addUser($projectId, $userId, $role)) {
            throw new RuntimeException('Unable to add demo member '.$name);
        }
        $planner->saveAvailability($projectId, $userId, $week, $week->parseAvailability([1 => $hours]));
        $users[$key] = $userId;
    }

    $taskData = [
        'data' => ['Собрать исходные данные', 2, $users['zhargal']],
        'draft' => ['Собрать черновик отчёта', 1, $users['kirill']],
        'questions' => ['Подготовить вопросы для защиты', 1, 0],
        'template' => ['Проверить шаблон отчёта', 1, $users['anton']],
        'long' => ['Подготовить иллюстрации', 4, 0],
        'estimate' => ['Согласовать список источников', 0, 0],
        'cycle_a' => ['Утвердить структуру презентации', 0.5, 0],
        'cycle_b' => ['Утвердить содержание слайдов', 0.5, 0],
    ];
    $tasks = [];
    foreach ($taskData as $key => [$title, $hours, $ownerId]) {
        $taskId = $container['taskCreationModel']->create([
            'title' => $title, 'project_id' => $projectId, 'owner_id' => $ownerId, 'time_estimated' => $hours,
        ]);
        if (!$taskId) {
            throw new RuntimeException('Unable to create demo task '.$title);
        }
        $tasks[$key] = $taskId;
    }

    $blocks = $container['linkModel']->getByLabel('blocks')['id'];
    foreach ([['data', 'draft'], ['cycle_a', 'cycle_b'], ['cycle_b', 'cycle_a']] as [$before, $after]) {
        if (!$container['taskLinkModel']->create($tasks[$before], $tasks[$after], $blocks)) {
            throw new RuntimeException('Unable to create a demo dependency.');
        }
    }
    if (!$container['projectMetadataModel']->save($projectId, [$metadataKey => $week->date])) {
        throw new RuntimeException('Unable to save the demo week.');
    }
    $demoWeek = $week->date;
} else {
    $projectId = (int) $project['id'];
    $demoWeek = $container['projectMetadataModel']->get($projectId, $metadataKey);
    if (!$demoWeek) {
        throw new RuntimeException('The demo identifier is already in use without demo metadata.');
    }
}

echo "Test: http://127.0.0.1:$port/?controller=StudyPlannerController&action=show&plugin=StudyPlanner&project_id=$projectId&week=$demoWeek\n";
require __DIR__.'/weekly.php';
if ($defense) {
    echo "Demo users: Kirill, Anton, Zhargal   Password: Study2026\n";
}

// Kanboard task autocomplete only searches projects the signed-in user belongs to.
$admin = $container['userModel']->getByUsername('admin');
if ($admin) {
    foreach ([$projectId, $id] as $demoId) {
        if (!$container['projectPermissionModel']->isMember($demoId, $admin['id'])
            && !$container['projectUserRoleModel']->addUser($demoId, $admin['id'], Role::PROJECT_MANAGER)) {
            throw new RuntimeException('Cannot add admin to demo project '.$demoId);
        }
    }
}
