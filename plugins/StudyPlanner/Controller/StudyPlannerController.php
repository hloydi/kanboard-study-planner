<?php

declare(strict_types=1);

namespace Kanboard\Plugin\StudyPlanner\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Plugin\StudyPlanner\Service\Planner;
use Kanboard\Plugin\StudyPlanner\Service\Week;
use RuntimeException;

class StudyPlannerController extends BaseController
{
    private const DRAFT_KEY = 'study_planner_draft';

    public function show(): void
    {
        $project = $this->getProject();
        try {
            $this->render($project, $this->selectedWeek());
        } catch (InvalidArgumentException $exception) {
            $week = Week::current($this->studyPlannerModel->timezone());
            $this->render($project, $week, ['errors' => [$exception->getMessage()]]);
        }
    }

    public function saveAvailability(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $week = $this->selectedWeek();
        $userId = $this->request->getIntegerParam('user_id');
        if ($userId !== (int) $this->userSession->getId() && !$this->canManage((int) $project['id'])) {
            throw new AccessForbiddenException();
        }
        $days = $this->request->getRawValue('days');

        try {
            if (!is_array($days) || array_diff(range(1, 7), array_keys($days))) {
                throw new InvalidArgumentException('Отправьте форму с семью днями недели.');
            }
            $ranges = $week->parseAvailability($days);
            $this->studyPlannerModel->saveAvailability((int) $project['id'], $userId, $week, $ranges);
        } catch (InvalidArgumentException $exception) {
            $this->render($project, $week, [
                'errors' => [$exception->getMessage()],
                'availabilityEdit' => ['userId' => $userId, 'fields' => is_array($days) ? $days : []],
            ]);
            return;
        } catch (RuntimeException $exception) {
            $this->logger->error('Study Planner: '.$exception->getMessage());
            $this->render($project, $week, [
                'errors' => ['Сохранить интервалы не удалось. Повторите попытку.'],
                'availabilityEdit' => ['userId' => $userId, 'fields' => $days],
            ]);
            return;
        }
        $this->flash->success('Доступность сохранена.');
        $this->redirectToWeek($project, $week);
    }

    public function build(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $week = $this->selectedWeek();
        $context = $this->studyPlannerModel->read((int) $project['id'], $week);
        if (!$context['linksReady']) {
            $this->render($project, $week, ['context' => $context]);
            return;
        }

        $planner = new Planner($context['tasks'], $context['availability']);
        $draft = [
            'id' => bin2hex(random_bytes(16)),
            'projectId' => (int) $project['id'],
            'week' => $week->date,
            'revision' => $context['revision'],
            'placements' => $planner->build(),
        ];
        session_set(self::DRAFT_KEY, $draft);
        $this->render($project, $week, ['context' => $context, 'draft' => $draft]);
    }

    public function review(): void
    {
        $this->checkWriteRequest();
        $project = $this->getProject();
        $week = $this->selectedWeek();
        $projectId = (int) $project['id'];
        $draft = session_get(self::DRAFT_KEY);
        $intent = $this->request->getRawValue('intent');
        if (!$draft || $draft['id'] !== $this->request->getRawValue('draft_id') || $draft['projectId'] !== $projectId || $draft['week'] !== $week->date
            || !in_array($intent, ['validate', 'confirm'], true)) {
            $this->render($project, $week, ['errors' => ['Предложение недоступно. Постройте его заново.']]);
            return;
        }

        $inputs = $this->request->getRawValue('slots') ?? [];
        try {
            $check = fn () => $this->checkDraft($projectId, $week, $draft, $inputs, $intent === 'confirm');
            $result = $intent === 'confirm' ? $this->studyPlannerModel->transaction($check) : $check();
        } catch (RuntimeException $exception) {
            $this->logger->error('Study Planner: '.$exception->getMessage());
            $this->render($project, $week, [
                'draft' => $draft,
                'inputs' => is_array($inputs) ? $inputs : [],
                'errors' => ['Сохранить план не удалось. Транзакция прервана. Проверьте данные и повторите попытку.'],
            ]);
            return;
        }

        if ($result['errors'] !== []) {
            $this->render($project, $week, $result);
            return;
        }
        if ($intent === 'confirm') {
            session_remove(self::DRAFT_KEY);
            $this->flash->success('План недели подтверждён.');
            $this->redirectToWeek($project, $week);
            return;
        }

        session_set(self::DRAFT_KEY, $result['draft']);
        $this->render($project, $week, $result + ['checked' => true]);
    }

    private function checkDraft(int $projectId, Week $week, array $draft, mixed $inputs, bool $confirm): array
    {
        $context = $this->studyPlannerModel->read($projectId, $week);
        if (!$context['linksReady'] || $context['revision'] !== $draft['revision']) {
            return ['context' => $context, 'errors' => ['Исходные данные или сохранённый план изменились. Постройте новое предложение.']];
        }
        $expected = $draft['placements'];
        if (!is_array($inputs) || array_diff_key($expected, $inputs) || array_diff_key($inputs, $expected)) {
            return ['context' => $context, 'draft' => $draft, 'errors' => ['Получен неполный или изменённый список задач. Проверьте форму.']];
        }
        $requested = [];
        $errors = [];
        foreach ($expected as $taskId => $previous) {
            $value = is_array($inputs[$taskId]) ? $inputs[$taskId] : [];
            $userId = filter_var($value['userId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $text = $value['start'] ?? null;
            try {
                if ($userId === false) {
                    throw new InvalidArgumentException('Выберите исполнителя.');
                }
                $start = $text === $week->format($previous['start'], 'Y-m-d\TH:i') ? $previous['start'] : $week->parseStart($text);
                $requested[$taskId] = ['userId' => $userId, 'start' => $start];
            } catch (InvalidArgumentException $exception) {
                $errors[] = "Задача #$taskId. ".$exception->getMessage();
            }
        }

        $planner = new Planner($context['tasks'], $context['availability']);
        $validation = $planner->validate($requested);
        $errors = array_merge($errors, $validation['errors']);
        if ($errors !== []) {
            return compact('context', 'draft', 'inputs', 'errors');
        }
        if ($confirm && $expected === [] && $context['saved'] === []) {
            return ['context' => $context, 'draft' => $draft, 'errors' => ['В предложении нет интервалов для сохранения.']];
        }

        $draft['placements'] = $validation['placements'];
        if ($confirm) {
            $this->studyPlannerModel->replacePlan($projectId, $week, $draft['placements'], $context['tasks']);
        }
        return compact('context', 'draft', 'errors');
    }

    private function selectedWeek(): Week
    {
        $timezone = $this->studyPlannerModel->timezone();
        $date = $this->request->getStringParam('week');
        try {
            return $date === '' ? Week::current($timezone) : new Week($date, $timezone);
        } catch (InvalidArgumentException $exception) {
            if ($this->request->isPost()) {
                throw new PageNotFoundException($exception->getMessage());
            }
            throw $exception;
        }
    }

    private function checkWriteRequest(): void
    {
        if (!$this->request->isPost() || DB_DRIVER !== 'sqlite') {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    private function canManage(int $projectId): bool
    {
        return $this->helper->user->hasProjectAccess('StudyPlannerController', 'build', $projectId);
    }

    private function redirectToWeek(array $project, Week $week): void
    {
        $this->response->redirect($this->helper->url->to('StudyPlannerController', 'show', [
            'plugin' => 'StudyPlanner', 'project_id' => $project['id'], 'week' => $week->date,
        ]));
    }

    private function render(array $project, Week $week, array $view = []): void
    {
        $projectId = (int) $project['id'];
        $supported = DB_DRIVER === 'sqlite';
        $errors = $view['errors'] ?? [];
        $context = $supported ? ($view['context'] ?? $this->studyPlannerModel->read($projectId, $week)) : [];
        $draft = $view['draft'] ?? null;
        $showPlan = $draft !== null || !empty($context['saved']);
        $placements = $draft['placements'] ?? $context['saved'] ?? [];
        uasort($placements, static fn ($a, $b) => $a['start'] <=> $b['start']);
        $issues = $report = [];
        $savedOutdated = false;
        if ($showPlan && $context['linksReady']) {
            $planner = new Planner($context['tasks'], $context['availability']);
            $issues = $planner->unplaced($placements);
            $report = $planner->summarize($placements);
            if ($draft === null) {
                $openPlacements = array_intersect_key($placements, $context['tasks']);
                $validation = $planner->validate($openPlacements);
                $savedOutdated = $validation['errors'] !== [] || $openPlacements !== $validation['placements'];
            }
        }

        $this->response->html($this->helper->layout->app('StudyPlanner:planner/show', [
            'title' => 'План недели · '.$project['name'],
            'project' => $project,
            'week' => $week,
            'supported' => $supported,
            'context' => $context,
            'canManage' => $this->canManage($projectId),
            'canSetOwnAvailability' => $this->helper->user->hasProjectAccess('StudyPlannerController', 'saveAvailability', $projectId),
            'currentUserId' => (int) $this->userSession->getId(),
            'showPlan' => $showPlan,
            'draft' => $draft,
            'placements' => $placements,
            'issues' => $issues,
            'report' => $report,
            'comparison' => $report && !$savedOutdated ? $planner->waitingComparison($placements) : [],
            'savedOutdated' => $savedOutdated,
            'inputs' => $view['inputs'] ?? [],
            'availabilityEdit' => $view['availabilityEdit'] ?? null,
            'checked' => $view['checked'] ?? false,
            'errors' => $errors,
        ]), $errors === [] ? 200 : 422);
    }
}
