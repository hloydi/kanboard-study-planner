<?php
$escape = fn ($value) => $this->text->e($value);
$projectId = (int) $project['id'];
$actionUrl = fn ($action, $extra = [], $anchor = '') => $this->url->href('StudyPlannerController', $action, [
    'plugin' => 'StudyPlanner', 'project_id' => $projectId, 'week' => $week->date,
] + $extra, false, $anchor);
$taskLink = fn ($id) => $this->url->link(
    $escape('#'.$id.' '.$context['titles'][$id]), 'TaskViewController', 'show', ['task_id' => $id, 'project_id' => $projectId]
);
$userLabel = fn ($id) => $escape($context['members'][$id]['name'] ?? 'Пользователь #'.$id);
$duration = static function (int $seconds): string {
    $minutes = intdiv($seconds, 60);
    $hours = intdiv($minutes, 60);
    $rest = $minutes % 60;
    return $hours ? ($rest ? "$hours ч $rest мин" : "$hours ч") : "$minutes мин";
};
?>
<section id="main" class="study-planner">
    <?= $this->projectHeader->render($project, 'StudyPlannerController', 'show', false, 'StudyPlanner') ?>
    <div class="page-header">
        <h2>План недели</h2>
    </div>
    <?php if (getenv('STUDY_DEFENSE') === '1' && in_array($projectId, [1, 2], true) && $this->user->isAdmin()): ?>
        <nav class="study-planner-actions" aria-label="Примеры планирования">
            <?php foreach ([2 => 'Рабочая неделя', 1 => 'Проверка ошибок'] as $example => $label): ?>
                <?php if ($example === $projectId): ?>
                    <strong><?= $label ?></strong>
                <?php else: ?>
                    <?= $this->url->link($label, 'StudyPlannerController', 'show', [
                        'plugin' => 'StudyPlanner', 'project_id' => $example, 'week' => '2026-12-14',
                    ], false, 'btn') ?>
                <?php endif ?>
            <?php endforeach ?>
        </nav>
    <?php endif ?>
    <?php if (!$supported): ?>
        <p class="alert alert-error">Для этой версии плагина требуется Kanboard с SQLite.</p>
    <?php else: ?>
        <section class="study-planner-toolbar" aria-label="Выбор недели">
            <form method="get" action="<?= $escape($this->url->dir()) ?>">
                <input type="hidden" name="controller" value="StudyPlannerController">
                <input type="hidden" name="action" value="show">
                <input type="hidden" name="plugin" value="StudyPlanner">
                <input type="hidden" name="project_id" value="<?= $projectId ?>">
                <label for="planner-week">Начало недели (понедельник)</label>
                <input type="date" id="planner-week" name="week" required value="<?= $escape($week->date) ?>">
                <button type="submit" class="btn">Открыть неделю</button>
            </form>
            <p><?= $escape($week->format($week->start, 'd.m.Y')) ?> — <?= $escape($week->format($week->end - 1, 'd.m.Y')) ?> · <?= $escape($week->timezone->getName()) ?></p>
        </section>

        <?php if ($errors): ?>
            <div class="alert alert-error" role="alert" id="planner-errors">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= $escape($error) ?></li>
                    <?php endforeach ?>
                </ul>
            </div>
        <?php endif ?>
        <?php if (!$context['linksReady']): ?>
            <p class="alert alert-error">Построение плана требует исходной пары связей Kanboard «блокирует» / «заблокирована» (blocks / is blocked by).</p>
        <?php endif ?>

        <?= $this->render('StudyPlanner:planner/availability', compact(
            'context', 'week', 'escape', 'canManage', 'canSetOwnAvailability', 'currentUserId', 'actionUrl', 'availabilityEdit'
        )) ?>

        <section class="study-planner-section" id="planner-schedule" aria-labelledby="planner-schedule-title">
            <h3 id="planner-schedule-title"><?= $draft !== null ? 'Предложение' : 'Подтверждённый план' ?></h3>
            <?php if ($canManage && $context['linksReady']): ?>
                <form method="post" action="<?= $actionUrl('build', [], 'planner-schedule') ?>" class="study-planner-actions">
                    <?= $this->form->csrf() ?>
                    <button type="submit" class="btn <?= $draft === null ? 'btn-blue' : '' ?>"><?= $draft === null ? 'Построить предложение' : 'Построить заново' ?></button>
                </form>
            <?php endif ?>
            <?php if ($draft !== null): ?>
                <?php if ($checked): ?>
                    <p class="alert alert-success" role="status">Проверка пройдена. Можно подтвердить план.</p>
                <?php elseif ($errors): ?>
                    <p class="study-planner-muted">Сводка рассчитана по последним корректным интервалам.</p>
                <?php endif ?>
                <?php if ($context['saved']): ?>
                    <p>Подтверждение заменит ранее сохранённые интервалы этой недели.</p>
                <?php endif ?>
                <?php if ($placements): ?>
                    <p>Укажите начало работы. Окончание будет рассчитано по оценке Kanboard при проверке.</p>
                <?php endif ?>
                <form method="post" action="<?= $actionUrl('review', [], 'planner-errors') ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="draft_id" value="<?= $escape($draft['id']) ?>">
                    <?= $this->render('StudyPlanner:planner/placements', compact(
                        'context', 'week', 'placements', 'draft', 'inputs', 'escape', 'taskLink', 'userLabel', 'duration'
                    )) ?>
                    <?php if ($placements || $context['saved']): ?>
                        <div class="study-planner-actions">
                            <?php if ($placements): ?>
                                <button type="submit" name="intent" value="validate" class="btn">Проверить изменения</button>
                            <?php endif ?>
                            <button type="submit" name="intent" value="confirm" class="btn btn-blue"><?= $placements ? 'Подтвердить план' : 'Подтвердить пустой план' ?></button>
                        </div>
                    <?php endif ?>
                </form>
            <?php elseif ($showPlan): ?>
                <?php if ($savedOutdated): ?>
                    <p class="alert alert-error">Исходные данные изменились, и часть сохранённых интервалов требует пересмотра.</p>
                <?php endif ?>
                <?= $this->render('StudyPlanner:planner/placements', compact(
                    'context', 'week', 'placements', 'draft', 'inputs', 'escape', 'taskLink', 'userLabel', 'duration'
                )) ?>
            <?php else: ?>
                <p class="study-planner-muted">На эту неделю плана пока нет.</p>
            <?php endif ?>
        </section>

        <?php if ($showPlan && $context['linksReady']): ?>
            <?php if (!$savedOutdated && $report): ?>
                <?= $this->render('StudyPlanner:planner/timeline', compact(
                    'report', 'placements', 'context', 'week', 'userLabel', 'duration', 'escape', 'comparison', 'taskLink'
                )) ?>
            <?php endif ?>
            <?= $this->render('StudyPlanner:planner/report', compact(
                'report', 'context', 'week', 'userLabel', 'duration', 'escape', 'issues', 'taskLink'
            )) ?>
        <?php endif ?>
    <?php endif ?>
</section>
