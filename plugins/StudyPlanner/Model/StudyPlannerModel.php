<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StudyPlanner\Model;

use DateTimeZone;
use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\StudyPlanner\Service\Week;
use PDO;
use RuntimeException;
use Throwable;

class StudyPlannerModel extends Base
{
    public function timezone(): DateTimeZone
    {
        return new DateTimeZone($this->configModel->get('application_timezone', 'UTC') ?: 'UTC');
    }

    public function read(int $projectId, Week $week): array
    {
        $members = [];
        foreach ($this->projectPermissionModel->getMembers($projectId) as $member) {
            $userId = (int) $member['id'];
            $members[$userId] = [
                'name' => $member['name'] ?: $member['username'],
                'assignable' => $this->projectPermissionModel->isAssignable($projectId, $userId),
            ];
        }
        ksort($members);

        [$fields, $availability, $availabilityErrors] = $this->loadAvailability($projectId, $week, $members);
        [$saved, $otherWeeks, $titles] = $this->loadPlan($projectId, $week);
        $blocks = $this->linkModel->getByLabel('blocks');
        $blockedBy = $this->linkModel->getByLabel('is blocked by');
        $linksReady = !empty($blocks) && !empty($blockedBy)
            && (int) $blocks['opposite_id'] === (int) $blockedBy['id']
            && (int) $blockedBy['opposite_id'] === (int) $blocks['id'];

        $tasks = [];
        foreach ($this->taskFinderModel->getAll($projectId) as $task) {
            $taskId = (int) $task['id'];
            $titles[$taskId] = $task['title'];
            $otherWeek = $otherWeeks[$taskId] ?? null;
            $notes = [];
            if ($otherWeek !== null) {
                $notes[] = "У задачи уже есть подтверждённый интервал на другую неделю ($otherWeek).";
            }
            $tasks[$taskId] = [
                'ownerId' => (int) $task['owner_id'],
                'minutes' => $this->estimateMinutes((float) $task['time_estimated']),
                'predecessors' => [],
                'completedAfter' => $week->start,
                'otherWeek' => $otherWeek,
                'notes' => $notes,
            ];
        }

        if ($linksReady) {
            $this->loadDependencies($projectId, $week, $tasks);
        }
        $revision = hash('sha256', serialize([
            $week->timezone->getName(), $members, $availability, $saved, $tasks, $titles, $linksReady,
        ]));

        return compact('members', 'fields', 'availability', 'availabilityErrors', 'tasks', 'saved', 'titles', 'linksReady', 'revision');
    }

    public function saveAvailability(int $projectId, int $userId, Week $week, array $ranges): void
    {
        $this->transaction(function () use ($projectId, $userId, $week, $ranges): void {
            if (!$this->projectPermissionModel->isAssignable($projectId, $userId)) {
                throw new InvalidArgumentException('Пользователь недоступен для назначения задач в этом проекте.');
            }
            $pdo = $this->db->getConnection();
            $delete = $pdo->prepare('DELETE FROM study_planner_availability WHERE project_id = ? AND week_start = ? AND user_id = ?');
            $delete->execute([$projectId, $week->date, $userId]);
            $insert = $pdo->prepare('INSERT INTO study_planner_availability
                (project_id, week_start, user_id, weekday, start_time, end_time) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($ranges as $range) {
                $insert->execute([$projectId, $week->date, $userId, $range['day'], $range['start'], $range['end']]);
            }
        });
    }

    public function transaction(callable $work): mixed
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $result = $work();
            $pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function replacePlan(int $projectId, Week $week, array $placements, array $tasks): void
    {
        $pdo = $this->db->getConnection();
        $delete = $pdo->prepare('DELETE FROM study_planner_slots WHERE project_id = ? AND week_start = ?');
        $delete->execute([$projectId, $week->date]);
        $insert = $pdo->prepare('INSERT INTO study_planner_slots
            (project_id, week_start, task_id, user_id, starts_at, ends_at) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($placements as $taskId => $slot) {
            if ($tasks[$taskId]['ownerId'] === 0) {
                $success = $this->taskModificationModel->update(['id' => $taskId, 'owner_id' => $slot['userId']], false);
                if (!$success) {
                    throw new RuntimeException("Unable to assign Kanboard task #$taskId");
                }
            }
            $insert->execute([$projectId, $week->date, $taskId, $slot['userId'], $slot['start'], $slot['end']]);
        }
    }

    private function loadAvailability(int $projectId, Week $week, array $members): array
    {
        $query = $this->db->getConnection()->prepare('SELECT user_id, weekday, start_time, end_time
            FROM study_planner_availability WHERE project_id = ? AND week_start = ? ORDER BY user_id, weekday, start_time');
        $query->execute([$projectId, $week->date]);
        $rangesByDay = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($members[$row['user_id']])) {
                $rangesByDay[$row['user_id']][$row['weekday']][] = $row['start_time'].'–'.$row['end_time'];
            }
        }

        $fields = [];
        $availability = [];
        $errors = [];
        foreach ($rangesByDay as $userId => $days) {
            $fields[$userId] = array_map(static fn ($ranges) => implode(', ', $ranges), $days);
            if ($members[$userId]['assignable']) {
                try {
                    $ranges = $week->parseAvailability($fields[$userId]);
                    $availability[$userId] = array_map([$week, 'interval'], $ranges);
                } catch (InvalidArgumentException $exception) {
                    $errors[$userId] = $exception->getMessage();
                }
            }
        }
        return [$fields, $availability, $errors];
    }

    private function loadPlan(int $projectId, Week $week): array
    {
        $query = $this->db->getConnection()->prepare('SELECT plan.*, tasks.title
            FROM study_planner_slots AS plan
            INNER JOIN tasks ON tasks.id = plan.task_id AND tasks.project_id = plan.project_id
            WHERE plan.project_id = ? ORDER BY plan.week_start, plan.starts_at, plan.task_id');
        $query->execute([$projectId]);
        $saved = [];
        $otherWeeks = [];
        $titles = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $taskId = (int) $row['task_id'];
            if ($row['week_start'] !== $week->date) {
                $otherWeeks[$taskId] = $row['week_start'];
                continue;
            }
            $titles[$taskId] = $row['title'];
            $saved[$taskId] = [
                'userId' => (int) $row['user_id'],
                'start' => (int) $row['starts_at'],
                'end' => (int) $row['ends_at'],
            ];
        }
        return [$saved, $otherWeeks, $titles];
    }

    private function loadDependencies(int $projectId, Week $week, array &$tasks): void
    {
        foreach ($tasks as $taskId => &$task) {
            foreach ($this->taskLinkModel->getAll($taskId) as $link) {
                if ($link['label'] !== 'is blocked by') {
                    continue;
                }
                $beforeId = (int) $link['task_id'];
                if ((int) $link['project_id'] !== $projectId) {
                    $task['notes'][] = 'Есть предшественник вне проекта. Его готовность для этой недели не проверяется.';
                } elseif (isset($tasks[$beforeId])) {
                    $task['predecessors'][] = $beforeId;
                } elseif ((int) $link['is_active'] === TaskModel::STATUS_CLOSED && (int) $link['date_completed'] > 0) {
                    $completed = (int) $link['date_completed'];
                    if ($completed >= $week->end) {
                        $task['notes'][] = "Предшественник #$beforeId закрыт после выбранной недели.";
                    } else {
                        $task['completedAfter'] = max($task['completedAfter'], (int) ceil($completed / 60) * 60);
                    }
                } else {
                    $task['notes'][] = "Для предшественника #$beforeId нет подтверждённой даты завершения.";
                }
            }
            sort($task['predecessors']);
            $task['notes'] = array_values(array_unique($task['notes']));
        }
        unset($task);
    }

    private function estimateMinutes(float $hours): int
    {
        if ($hours <= 0 || is_nan($hours)) {
            return 0;
        }
        $largestSafeMinutes = intdiv(PHP_INT_MAX, 120);
        return (int) min($largestSafeMinutes, max(1, ceil(round($hours * 60, 8))));
    }
}
