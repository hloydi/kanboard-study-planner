<?php if (!empty($project) && $this->user->hasProjectAccess('StudyPlannerController', 'show', $project['id'])): ?>
    <li <?= $this->app->checkMenuSelection('StudyPlannerController', '', 'StudyPlanner') ?>>
        <?= $this->url->icon('calendar', 'План недели', 'StudyPlannerController', 'show', [
            'plugin' => 'StudyPlanner', 'project_id' => $project['id'],
        ]) ?>
    </li>
<?php endif ?>
