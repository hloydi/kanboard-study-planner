<?php

namespace Kanboard\Plugin\StudyPlanner;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;

class Plugin extends Base
{
    public function initialize()
    {
        $this->projectAccessMap->add('StudyPlannerController', 'show', Role::PROJECT_VIEWER);
        $this->projectAccessMap->add('StudyPlannerController', 'saveAvailability', Role::PROJECT_MEMBER);
        $this->projectAccessMap->add('StudyPlannerController', ['build', 'review'], Role::PROJECT_MANAGER);
        $this->template->hook->attach('template:project-header:view-switcher', 'StudyPlanner:planner/link');
        $this->template->hook->attach('template:layout:head', 'StudyPlanner:planner/styles');
    }

    public function getClasses()
    {
        return ['Plugin\\StudyPlanner\\Model' => ['StudyPlannerModel']];
    }

    public function getPluginName()
    {
        return 'Study Planner';
    }

    public function getPluginVersion()
    {
        return '0.1.0';
    }

    public function getPluginDescription()
    {
        return 'Планирование учебных проектов с учётом зависимостей и доступности участников (SQLite).';
    }

    public function getCompatibleVersion()
    {
        return '1.2.58';
    }
}
