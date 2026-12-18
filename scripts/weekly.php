<?php

declare(strict_types=1);

use Kanboard\Core\Security\Role;

$code = 'STUDY-PLANNER-WEEK';
$existingWeek = $container['projectModel']->getByIdentifier($code);
if ($existingWeek) {
    $id = (int) $existingWeek['id'];
    $date = $container['projectMetadataModel']->get($id, $metadataKey);
    if (!$date) {
        throw new RuntimeException('Weekly project identifier already used or setup incomplete.');
    }
} else {
    $date = $week->date;
    $id = (int) $container['projectModel']->create([
        'name' => 'Разработка информационной системы учёта учебных проектов',
        'identifier' => $code,
    ]);
    if (!$id) {
        throw new RuntimeException('Cannot create weekly project.');
    }
    $hours = [
        'kirill' => ['09:00-12:00', '10:00-12:00, 15:00-16:00', '09:00-12:00', '13:00-16:00', '09:00-13:00'],
        'zhargal' => ['10:00-13:00', '09:00-12:00', '10:00-13:00', '09:00-11:00, 14:00-15:00', '10:00-12:00'],
        'anton' => ['09:30-12:30', '10:00-13:00', '11:00-14:00', '14:00-17:00', '09:30-12:30'],
    ];
    $owners = ['any' => 0];
    foreach ($hours as $key => $windows) {
        $uid = (int) $container['userModel']->getByUsername($login($key))['id'];
        $role = $key === 'kirill' ? Role::PROJECT_MANAGER : Role::PROJECT_MEMBER;
        if (!$uid || !$container['projectUserRoleModel']->addUser($id, $uid, $role)) {
            throw new RuntimeException('Cannot add '.$key);
        }
        $owners[$key] = $uid;
        $planner->saveAvailability($id, $uid, $week, $week->parseAvailability(array_combine(range(1, 5), $windows)));
    }

    // Each row contains the title, hours, owner, prerequisites and expected result.
    $cards = [
        'scope' => ['Собрать требования кафедры', 1, 'kirill', [], 'Составить перечень полей проекта и ролей преподавателя и студента.'],
        'spec' => ['Согласовать техническое задание', 2, 'kirill', ['scope'], 'Согласовать сценарии создания проекта, назначения команды и сдачи работы.'],
        'schema' => ['Спроектировать схему базы данных', 2, 'zhargal', ['scope'], 'Описать таблицы проектов, студентов и состава команд со связями.'],
        'layout' => ['Нарисовать макет реестра', 2, 'anton', ['scope'], 'Показать на макете поиск, список проектов и переход к карточке.'],
        'sample' => ['Подготовить примеры проектов', 1, 'any', [], 'Подобрать три вымышленных проекта для проверки реестра.'],
        'architecture' => ['Описать архитектуру системы', 2, 'kirill', ['spec','schema'], 'Определить границы интерфейса, серверной части и хранилища.'],
        'tables' => ['Создать таблицы и ключи', 2, 'zhargal', ['schema'], 'Проверить создание пустой базы и запрет повторного членства в команде.'],
        'seed' => ['Заполнить тестовую базу', 1, 'zhargal', ['tables','sample'], 'Загрузить примеры и проверить связи между студентами и проектами.'],
        'form' => ['Сверстать форму проекта', 2, 'anton', ['layout','spec'], 'Добавить ввод названия, руководителя и даты сдачи.'],
        'api' => ['Реализовать сохранение проекта', 2, 'zhargal', ['architecture','seed'], 'Проверить запись проекта и получение его по идентификатору.'],
        'search' => ['Написать запрос поиска', 1, 'zhargal', ['seed'], 'Проверить поиск по части названия и пустой результат.'],
        'list' => ['Собрать страницу реестра', 2, 'anton', ['layout','search'], 'Подключить поиск и отобразить список из тестовой базы.'],
        'checks' => ['Составить сценарии проверки', 2, 'kirill', ['architecture'], 'Описать ожидаемые результаты для пустого названия и неверной даты.'],
        'connect' => ['Подключить форму к серверу', 2, 'kirill', ['form','api'], 'Создать карточку через форму и проверить данные после обновления.'],
        'validate' => ['Проверить ввод данных', 1, 'anton', ['connect','checks'], 'Проверить обязательные поля и текст сообщений об ошибках.'],
        'querytest' => ['Проверить поиск по реестру', 1, 'zhargal', ['list'], 'Сопоставить результаты с тестовыми записями.'],
        'fix' => ['Исправить ошибки формы', 1, 'anton', ['validate'], 'Устранить замечания и повторить неуспешные проверки.'],
        'integration' => ['Проверить систему целиком', 1, 'kirill', ['fix','querytest'], 'Пройти путь от создания проекта до его поиска в реестре.'],
        'manual' => ['Написать инструкцию студента', 1, 'any', ['list','connect'], 'Объяснить создание проекта и поиск по названию.'],
        'slides' => ['Подготовить слайды к защите', 1, 'anton', ['fix','list'], 'Показать форму, реестр и пример проверки данных.'],
        'demo' => ['Провести пробный показ', 1, 'kirill', ['integration','manual','slides'], 'Показать готовый сценарий и сверить его с техническим заданием.'],
        'glossary' => ['Составить словарь терминов', 1, 'any', [], 'Дать определения проекту, команде и руководителю для пояснительной записки.'],
        'import' => ['Перенести архив прошлых лет', 4, 'zhargal', ['tables'], 'Нужны четыре часа подряд для переноса и сверки архива.'],
        'audit' => ['Сверить составы старых команд', 1, 'kirill', ['import'], 'Сравнить перенесённые составы с ведомостями кафедры.'],
        'export' => ['Оценить выгрузку в Excel', 0, 'any', [], 'Уточнить состав колонок и внести оценку трудозатрат в карточку.'],
    ];
    $ids = [];
    $blocks = $container['linkModel']->getByLabel('blocks')['id'];
    foreach ($cards as $key => [$title, $estimate, $owner, $dependencies, $description]) {
        $ids[$key] = $container['taskCreationModel']->create([
            'title' => $title, 'description' => $description, 'project_id' => $id,
            'owner_id' => $owners[$owner], 'time_estimated' => $estimate,
        ]);
        if (!$ids[$key]) {
            throw new RuntimeException('Cannot create '.$key);
        }
        foreach ($dependencies as $before) {
            if (!$container['taskLinkModel']->create($ids[$before], $ids[$key], $blocks)) {
                throw new RuntimeException('Cannot link '.$before.' to '.$key);
            }
        }
    }
    if (!$container['projectMetadataModel']->save($id, [$metadataKey => $date])) {
        throw new RuntimeException('Cannot save project week.');
    }
}
echo "Open after starting Kanboard: http://127.0.0.1:$port/?controller=StudyPlannerController&action=show&plugin=StudyPlanner&project_id=$id&week=$date\n";
