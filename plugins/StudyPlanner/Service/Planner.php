<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StudyPlanner\Service;

final class Planner
{
    private array $problems = [];

    public function __construct(private readonly array $tasks, private readonly array $availability)
    {
        foreach ($tasks as $taskId => $task) {
            $problems = $task['notes'];
            if ($task['minutes'] === 0) {
                $problems[] = 'Отсутствует положительная оценка длительности в Kanboard.';
            }
            if ($this->isInCycle($taskId)) {
                $problems[] = 'Циклическая зависимость между открытыми задачами.';
            }
            if ($this->eligibleUsers($task) === []) {
                $problems[] = $task['ownerId'] > 0
                    ? 'У назначенного исполнителя нет доступности или он недоступен для назначения в проекте.'
                    : 'Ни у одного доступного для назначения участника нет рабочих интервалов на эту неделю.';
            }
            if ($problems !== []) {
                $this->problems[$taskId] = $problems;
            }
        }
    }

    public function build(): array
    {
        $successorCounts = array_fill_keys(array_keys($this->tasks), 0);
        foreach ($this->tasks as $task) {
            foreach ($task['predecessors'] as $predecessorId) {
                $successorCounts[$predecessorId]++;
            }
        }

        $placements = [];
        while (true) {
            $free = $this->freeByUser($placements);
            $bestKey = null;
            $bestPlacement = [];

            foreach ($this->tasks as $taskId => $task) {
                if (isset($placements[$taskId]) || isset($this->problems[$taskId])) {
                    continue;
                }
                $readyAt = $this->readyAt($task, $placements);
                if ($readyAt === null) {
                    continue;
                }

                foreach ($this->eligibleUsers($task) as $userId) {
                    $start = $this->firstStart($free[$userId], $task['minutes'], $readyAt);
                    if ($start === null) {
                        continue;
                    }
                    $key = [$start, -$successorCounts[$taskId], $taskId, $userId];
                    if ($bestKey === null || $key < $bestKey) {
                        $bestKey = $key;
                        $bestPlacement = $this->placement($userId, $start, $task);
                    }
                }
            }

            if ($bestKey === null) {
                return $placements;
            }
            $placements[$bestKey[2]] = $bestPlacement;
        }
    }

    public function validate(array $requested): array
    {
        $placements = [];
        $errors = [];
        foreach ($requested as $taskId => $request) {
            if (!isset($this->tasks[$taskId])) {
                $errors[] = "Задача #$taskId больше не открыта в этом проекте.";
                continue;
            }
            $task = $this->tasks[$taskId];
            foreach ($this->problems[$taskId] ?? [] as $problem) {
                $errors[] = "Задача #$taskId. $problem";
            }

            $userId = $request['userId'];
            if ($task['ownerId'] !== 0 && $userId !== $task['ownerId']) {
                $errors[] = "Задача #$taskId уже назначена другому исполнителю в Kanboard.";
            }
            if (!$this->fits($userId, $request['start'], $task['minutes'])) {
                $errors[] = "Задача #$taskId должна целиком входить в один рабочий интервал выбранного участника на этой неделе.";
                continue;
            }
            $placements[$taskId] = $this->placement($userId, $request['start'], $task);
        }

        $byUser = $this->placementsByUser($placements);
        foreach ($byUser as $bookings) {
            $previousEnd = null;
            $previousTaskId = null;
            foreach ($bookings as $taskId => $placement) {
                if ($previousEnd !== null && $placement['start'] < $previousEnd) {
                    $errors[] = "Задачи #$previousTaskId и #$taskId пересекаются у одного исполнителя.";
                }
                if ($previousEnd === null || $placement['end'] > $previousEnd) {
                    $previousEnd = $placement['end'];
                    $previousTaskId = $taskId;
                }
            }
        }

        foreach ($placements as $taskId => $placement) {
            $task = $this->tasks[$taskId];
            if ($placement['start'] < $task['completedAfter']) {
                $errors[] = "Начало задачи #$taskId раньше фактического завершения предшественника или начала недели.";
            }
            foreach ($task['predecessors'] as $predecessorId) {
                $before = $placements[$predecessorId] ?? null;
                if ($before === null) {
                    $errors[] = "Для задачи #$taskId в плане нужен предшественник #$predecessorId.";
                } elseif ($placement['start'] < $before['end']) {
                    $errors[] = "Задача #$taskId может начаться только после окончания задачи #$predecessorId.";
                }
            }
        }
        return ['placements' => $placements, 'errors' => $errors];
    }

    public function unplaced(array $placements): array
    {
        $issues = $this->problems;
        $free = $this->freeByUser($placements);
        foreach ($this->tasks as $taskId => $task) {
            if (isset($placements[$taskId])) {
                unset($issues[$taskId]);
                continue;
            }
            $missing = [];
            foreach ($task['predecessors'] as $predecessorId) {
                if (!isset($placements[$predecessorId])) {
                    $otherWeek = $this->tasks[$predecessorId]['otherWeek'];
                    $missing[] = $otherWeek === null
                        ? "Предшественник #$predecessorId не размещён в плане этой недели."
                        : "Предшественник #$predecessorId запланирован на другую неделю ($otherWeek). Завершение не подтверждено.";
                }
            }
            if ($missing !== [] || isset($issues[$taskId])) {
                $issues[$taskId] = array_merge($issues[$taskId] ?? [], $missing);
                continue;
            }

            $readyAt = $this->readyAt($task, $placements);
            $fitsInWorkingTime = false;
            $fitsAfterDependencies = false;
            $fitsInFreeTime = false;
            foreach ($this->eligibleUsers($task) as $userId) {
                $windows = $this->availability[$userId];
                $fitsInWorkingTime = $fitsInWorkingTime || $this->firstStart($windows, $task['minutes'], $windows[0][0]) !== null;
                $fitsAfterDependencies = $fitsAfterDependencies || $this->firstStart($windows, $task['minutes'], $readyAt) !== null;
                $fitsInFreeTime = $fitsInFreeTime || $this->firstStart($free[$userId], $task['minutes'], $readyAt) !== null;
            }
            $issues[$taskId] = [match (true) {
                $fitsInFreeTime => 'В текущем плане есть подходящий интервал. Постройте новое предложение, чтобы учесть задачу.',
                $fitsAfterDependencies => 'Не хватает непрерывного свободного времени с учётом занятых интервалов.',
                $fitsInWorkingTime => 'После завершения предшественников не осталось рабочего интервала нужной длины.',
                default => 'Длительность больше любого отдельного рабочего интервала подходящих участников.',
            }];
        }
        ksort($issues);
        return $issues;
    }

    public function waitingComparison(array $placements): array
    {
        $required = [];
        foreach ($this->tasks as $task) {
            foreach ($task['predecessors'] as $id) {
                $required[$id] = true;
            }
        }
        $standalone = [];
        foreach ($placements as $id => $slot) {
            $task = $this->tasks[$id] ?? null;
            if ($task && !$task['predecessors'] && !isset($required[$id])
                && $task['completedAfter'] <= $this->availability[$slot['userId']][0][0]) {
                $standalone[$id] = $slot;
            }
        }
        $baseline = $this->summarize(array_diff_key($placements, $standalone));
        $byUser = $this->placementsByUser($standalone);
        $result = [];
        foreach ($baseline as $user => $load) {
            $filled = 0;
            $ids = [];
            foreach ($load['gaps'] as $gap) {
                if ($gap['taskId'] === null) {
                    continue;
                }
                foreach ($byUser[$user] ?? [] as $id => $slot) {
                    $overlap = min($gap['end'], $slot['end']) - max($gap['start'], $slot['start']);
                    if ($overlap > 0) {
                        $filled += $overlap;
                        $ids[$id] = $id;
                    }
                }
            }
            if ($load['waitingSeconds'] > 0) {
                $result[$user] = ['before' => $load['waitingSeconds'], 'filled' => $filled, 'tasks' => array_values($ids)];
            }
        }
        return $result;
    }

    public function summarize(array $placements): array
    {
        $report = [];
        $byUser = $this->placementsByUser($placements);
        foreach ($this->freeByUser($placements) as $userId => $free) {
            $availableSeconds = 0;
            foreach ($this->availability[$userId] as [$start, $end]) {
                $availableSeconds += $end - $start;
            }
            $gaps = [];
            $waitingSeconds = 0;
            $freeSeconds = 0;
            foreach ($free as [$start, $end]) {
                $freeSeconds += $end - $start;
                [$waitingEnd, $taskId] = $this->dependencyWait($start, $end, $byUser[$userId] ?? [], $placements);
                if ($waitingEnd > $start) {
                    $gaps[] = ['start' => $start, 'end' => $waitingEnd, 'taskId' => $taskId];
                    $waitingSeconds += $waitingEnd - $start;
                }
                if ($end > $waitingEnd) {
                    $gaps[] = ['start' => $waitingEnd, 'end' => $end, 'taskId' => null];
                }
            }
            $report[$userId] = [
                'availableSeconds' => $availableSeconds,
                'workSeconds' => $availableSeconds - $freeSeconds,
                'freeSeconds' => $freeSeconds,
                'waitingSeconds' => $waitingSeconds,
                'gaps' => $gaps,
            ];
        }
        return $report;
    }

    private function dependencyWait(int $start, int $end, array $bookings, array $placements): array
    {
        $waitingEnd = $start;
        $waitingTaskId = null;
        foreach ($bookings as $taskId => $placement) {
            if (!isset($this->tasks[$taskId]) || isset($this->problems[$taskId]) || $placement['start'] <= $start) {
                continue;
            }
            $task = $this->tasks[$taskId];
            $readyAt = $this->readyAt($task, $placements);
            if ($readyAt === null || $readyAt <= $start || $readyAt > $placement['start']) {
                continue;
            }

            $possibleEnd = $end === $placement['start'] ? $placement['end'] : $end;
            if ($task['minutes'] * 60 > $possibleEnd - $start || !$this->fits($placement['userId'], $start, $task['minutes'])) {
                continue;
            }
            if (min($end, $readyAt) > $waitingEnd) {
                $waitingEnd = min($end, $readyAt);
                $waitingTaskId = $taskId;
            }
        }
        return [$waitingEnd, $waitingTaskId];
    }

    private function eligibleUsers(array $task): array
    {
        if ($task['ownerId'] > 0) {
            return empty($this->availability[$task['ownerId']]) ? [] : [$task['ownerId']];
        }
        return array_keys($this->availability);
    }

    private function isInCycle(int $taskId): bool
    {
        $pending = $this->tasks[$taskId]['predecessors'];
        $visited = [];
        while ($pending !== []) {
            $predecessorId = array_pop($pending);
            if ($predecessorId === $taskId) {
                return true;
            }
            if (!isset($visited[$predecessorId])) {
                $visited[$predecessorId] = true;
                foreach ($this->tasks[$predecessorId]['predecessors'] as $nextId) {
                    $pending[] = $nextId;
                }
            }
        }
        return false;
    }

    private function readyAt(array $task, array $placements): ?int
    {
        $readyAt = $task['completedAfter'];
        foreach ($task['predecessors'] as $taskId) {
            if (!isset($placements[$taskId])) {
                return null;
            }
            $readyAt = max($readyAt, $placements[$taskId]['end']);
        }
        return $readyAt;
    }

    private function firstStart(array $intervals, int $minutes, int $readyAt): ?int
    {
        foreach ($intervals as [$start, $end]) {
            $start = max($start, $readyAt);
            if ($minutes * 60 <= $end - $start) {
                return $start;
            }
        }
        return null;
    }

    private function fits(int $userId, int $start, int $minutes): bool
    {
        $first = $this->firstStart($this->availability[$userId] ?? [], $minutes, $start);
        return $first === $start;
    }

    private function placement(int $userId, int $start, array $task): array
    {
        return ['userId' => $userId, 'start' => $start, 'end' => $start + $task['minutes'] * 60];
    }

    private function placementsByUser(array $placements): array
    {
        $byUser = [];
        foreach ($placements as $taskId => $placement) {
            $byUser[$placement['userId']][$taskId] = $placement;
        }
        foreach ($byUser as &$bookings) {
            uasort($bookings, static fn ($a, $b) => $a['start'] <=> $b['start']);
        }
        return $byUser;
    }

    private function freeByUser(array $placements): array
    {
        $byUser = $this->placementsByUser($placements);
        $free = [];
        foreach ($this->availability as $userId => $intervals) {
            $free[$userId] = [];
            foreach ($intervals as [$start, $end]) {
                $cursor = $start;
                foreach ($byUser[$userId] ?? [] as $booking) {
                    if ($booking['end'] <= $cursor || $booking['start'] >= $end) {
                        continue;
                    }
                    if ($booking['start'] > $cursor) {
                        $free[$userId][] = [$cursor, $booking['start']];
                    }
                    $cursor = max($cursor, $booking['end']);
                }
                if ($cursor < $end) {
                    $free[$userId][] = [$cursor, $end];
                }
            }
        }
        return $free;
    }
}
