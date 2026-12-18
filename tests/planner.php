<?php

declare(strict_types=1);

use Kanboard\Plugin\StudyPlanner\Service\Planner;
use Kanboard\Plugin\StudyPlanner\Service\Week;

require __DIR__.'/../plugins/StudyPlanner/Service/Week.php';
require __DIR__.'/../plugins/StudyPlanner/Service/Planner.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $work): bool
{
    try {
        $work();
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
}

$week = new Week('2026-11-30', new DateTimeZone('Asia/Irkutsk'));
$onMonday = fn (string $time): int => $week->parseStart($week->date.'T'.$time);
$task = fn (int $ownerId, int $minutes, array $predecessors = [], array $notes = [], ?string $otherWeek = null): array => [
    'ownerId' => $ownerId, 'minutes' => $minutes, 'predecessors' => $predecessors,
    'completedAfter' => $week->start, 'notes' => $notes, 'otherWeek' => $otherWeek,
];

$cases = [
    'Comparison counts only work overlapping a dependency wait' => function () use ($onMonday, $task): void {
        $window = [[$onMonday('09:00'), $onMonday('12:00')]];
        $planner = new Planner([1 => $task(2, 120), 2 => $task(1, 60, [1]), 3 => $task(1, 60), 4 => $task(2, 60)], [1 => $window, 2 => $window]);
        $plan = $planner->build();
        check($planner->waitingComparison($plan) === [1 => ['before' => 7200, 'filled' => 3600, 'tasks' => [3]]], 'Wrong baseline or extra free time counted');
        unset($plan[3]);
        check($planner->waitingComparison($plan)[1]['filled'] === 0, 'Phantom saving');
        check($planner->waitingComparison([]) === [], 'Empty plan showed a comparison');
    },
    'Availability rejects invalid ranges and accepts touching ranges' => function () use ($week, $onMonday): void {
        check(rejects(fn () => new Week('2026-12-01', $week->timezone)), 'Tuesday accepted as week start');
        check(rejects(fn () => $week->parseAvailability([1 => '11:00-09:00'])), 'Inverted range accepted');
        check(rejects(fn () => $week->parseAvailability([1 => '09:00-09:00'])), 'Empty range accepted');
        check(rejects(fn () => $week->parseAvailability([1 => '09:00-10:30, 10:00-12:00'])), 'Overlapping ranges accepted');
        check(rejects(fn () => $week->parseAvailability([1 => '10:60-12:00'])), 'Invalid minute accepted');
        $ranges = $week->parseAvailability([1 => '10:00–12:00, 09:00-10:00', 7 => '23:00-24:00']);
        check(count($ranges) === 3, 'Touching ranges rejected');
        check($week->interval($ranges[0]) === [$onMonday('09:00'), $onMonday('10:00')], 'Ranges sorted incorrectly');
        check($week->interval($ranges[2])[1] === $week->end, 'Sunday end of day incorrect');
    },

    'Greedy plan uses a waiting window and respects assignments and dependencies' => function () use ($onMonday, $task): void {
        $availability = [
            1 => [[$onMonday('09:00'), $onMonday('12:00')]],
            2 => [[$onMonday('09:00'), $onMonday('11:00')]],
            3 => [[$onMonday('09:30'), $onMonday('10:30')]],
        ];
        $planner = new Planner([1 => $task(2, 120), 2 => $task(1, 60, [1]), 3 => $task(0, 60), 4 => $task(3, 60)], $availability);
        $plan = $planner->build();
        check(count($plan) === 4, 'Expected four placements');
        check($plan[1]['userId'] === 2 && $plan[4]['userId'] === 3, 'Preassigned task reassigned');
        check($plan[2]['start'] === $plan[1]['end'], 'Predecessor and successor start/finish incorrect');
        check($plan[3] === ['userId' => 1, 'start' => $onMonday('09:00'), 'end' => $onMonday('10:00')], 'Unassigned task did not fill the early gap');
        check($planner->validate($plan)['errors'] === [], 'Generated plan did not pass the validator');
        $firstUserLoad = $planner->summarize($plan)[1];
        check($firstUserLoad['workSeconds'] === 7200 && $firstUserLoad['freeSeconds'] === 3600, 'Wrong work/free totals');
        check($firstUserLoad['waitingSeconds'] === 3600 && $firstUserLoad['gaps'] === [
            ['start' => $onMonday('10:00'), 'end' => $onMonday('11:00'), 'taskId' => 2],
        ], 'Incorrect dependency waiting interval');
    },

    'Cycles, unknown readiness, missing data and a task too long for one window' => function () use ($onMonday, $task): void {
        $planner = new Planner([
            1 => $task(1, 30, [2]), 2 => $task(1, 30, [1]), 3 => $task(1, 30, [2]),
            4 => $task(2, 60), 5 => $task(1, 0), 6 => $task(0, 90),
            7 => $task(1, 30, [], ['Есть предшественник вне проекта.']), 8 => $task(1, 30, [9]),
            9 => $task(1, 30, [], ['На другой неделе.'], '2026-12-07'),
        ], [1 => [[$onMonday('09:00'), $onMonday('10:00')], [$onMonday('11:00'), $onMonday('12:00')]]]);
        $placements = $planner->build();
        check($placements === [], 'A blocked/non-fitting task was placed');
        $issues = $planner->unplaced($placements);
        check(str_contains($issues[1][0], 'Циклическая') && str_contains($issues[2][0], 'Циклическая'), 'Cycle not marked');
        check(count($issues[3]) === 1 && str_contains($issues[3][0], 'Предшественник #2'), 'Downstream task wrongly marked cyclic');
        check(str_contains($issues[4][0], 'нет доступности'), 'Missing availability reason absent');
        check(str_contains($issues[5][0], 'оценка длительности'), 'Missing duration reason absent');
        check(str_contains($issues[6][0], 'отдельного рабочего интервала'), 'Short windows were incorrectly joined');
        check(str_contains($issues[7][0], 'вне проекта') && str_contains($issues[8][0], 'другую неделю'), 'External/other week dependency not reported');
        check($planner->summarize([])[1]['freeSeconds'] === 7200, 'Non-working time was counted as idle');
    },

    'Edits are rechecked for crossings, available time, precedences and the original owner' => function () use ($onMonday, $task): void {
        $windows = [[$onMonday('09:00'), $onMonday('12:00')]];
        $planner = new Planner([1 => $task(2, 120), 2 => $task(1, 60, [1]), 3 => $task(0, 60)], [1 => $windows, 2 => $windows]);
        $plan = $planner->build();
        $edit = $plan;
        $edit[3] = ['userId' => 2, 'start' => $onMonday('11:00')];
        check($planner->validate($edit)['errors'] === [], 'Valid reassignment of an unassigned task rejected');
        $edit[3]['start'] = $onMonday('10:00');
        check(str_contains(implode(' ', $planner->validate($edit)['errors']), 'пересекаются'), 'Overlap in edit accepted');
        $edit = $plan;
        $edit[2]['start'] = $onMonday('10:00');
        check(str_contains(implode(' ', $planner->validate($edit)['errors']), 'после окончания задачи #1'), 'Invalid precedence accepted');
        $edit[2]['start'] = $onMonday('11:30');
        check(str_contains(implode(' ', $planner->validate($edit)['errors']), 'рабочий интервал'), 'Task outside availability accepted');
        $edit = $plan;
        $edit[1]['userId'] = 1;
        check(str_contains(implode(' ', $planner->validate($edit)['errors']), 'уже назначена'), 'Different owner accepted for a preassigned task');
        unset($edit[1]);
        check(str_contains(implode(' ', $planner->validate($edit)['errors']), 'нужен предшественник #1'), 'Missing predecessor accepted');
    },

    'The first start is bounded by every predecessor and real completion' => function () use ($onMonday, $task): void {
        $windows = [[$onMonday('09:00'), $onMonday('13:00')]];
        $tasks = [1 => $task(1, 60), 2 => $task(2, 120), 3 => $task(3, 45, [1, 2])];
        $tasks[3]['completedAfter'] = $onMonday('11:15');
        $planner = new Planner($tasks, [1 => $windows, 2 => $windows, 3 => $windows]);
        $plan = $planner->build();
        check($plan[3]['start'] === $onMonday('11:15'), 'Latest real completion not applied');
        $plan[3] = ['userId' => 3, 'start' => $onMonday('11:00')];
        check($planner->validate($plan)['errors'] !== [], 'Actual completion constraint was not checked');
    },

    'An available interval can become too short once other work is booked' => function () use ($onMonday, $task): void {
        $planner = new Planner([1 => $task(1, 60), 2 => $task(1, 90)], [1 => [[$onMonday('09:00'), $onMonday('11:00')]]]);
        $plan = $planner->build();
        check(array_keys($plan) === [1], 'A task was placed in an already occupied interval');
        check(str_contains($planner->unplaced($plan)[2][0], 'занятых интервалов'), 'Reason misses existing bookings');
    },
];

foreach ($cases as $name => $run) {
    $run();
    echo "OK  $name\n";
}
