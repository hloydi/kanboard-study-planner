<?php if (strtolower($this->app->getRouterController()) === 'studyplannercontroller'): ?>
    <link rel="stylesheet" href="<?= $this->text->e($this->url->dir()) ?>plugins/StudyPlanner/Asset/planner.css?v=<?= (int) filemtime(dirname(__DIR__, 2).'/Asset/planner.css') ?>">
<?php endif ?>
