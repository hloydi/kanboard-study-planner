<?php

namespace Kanboard\Plugin\StudyPlanner\Schema;

use PDO;

const VERSION = 1;

function version_1(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE study_planner_availability (
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        week_start TEXT NOT NULL,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        weekday INTEGER NOT NULL CHECK (weekday BETWEEN 1 AND 7),
        start_time TEXT NOT NULL,
        end_time TEXT NOT NULL CHECK (end_time > start_time),
        PRIMARY KEY (project_id, week_start, user_id, weekday, start_time)
    )');

    $pdo->exec('CREATE TABLE study_planner_slots (
        project_id INTEGER NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
        week_start TEXT NOT NULL,
        task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        starts_at INTEGER NOT NULL,
        ends_at INTEGER NOT NULL CHECK (ends_at > starts_at),
        PRIMARY KEY (project_id, task_id)
    )');
    $pdo->exec('CREATE INDEX study_planner_slots_week ON study_planner_slots (project_id, week_start)');
}
