<section class="study-planner-section" aria-labelledby="planner-report-title">
    <h3 id="planner-report-title">Загрузка и свободное время</h3>
    <?php if ($context['members']): ?>
        <div class="study-planner-table">
            <table>
                <thead>
                    <tr><th scope="col">Участник</th><th scope="col">Занято / доступно</th><th scope="col">Свободно</th><th scope="col">Ожидание из-за зависимостей</th><th scope="col">Свободные промежутки</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($context['members'] as $userId => $member): ?>
                        <?php $load = $report[$userId] ?? null ?>
                        <tr>
                            <th scope="row"><?= $userLabel($userId) ?></th>
                            <?php if ($load === null): ?>
                                <td colspan="4" class="study-planner-muted"><?= $member['assignable'] ? 'Нет рабочих интервалов для расчёта' : 'Недоступен для назначения' ?></td>
                            <?php else: ?>
                                <td class="study-planner-load">
                                    <progress max="<?= (int) $load['availableSeconds'] ?>" value="<?= (int) $load['workSeconds'] ?>" aria-label="Загрузка участника <?= $userLabel($userId) ?>"></progress>
                                    <?= $duration($load['workSeconds']) ?> / <?= $duration($load['availableSeconds']) ?> (<?= round(100 * $load['workSeconds'] / max(1, $load['availableSeconds'])) ?>%)
                                </td>
                                <td><?= $duration($load['freeSeconds']) ?></td>
                                <td><?= $duration($load['waitingSeconds']) ?></td>
                                <td>
                                    <?php if (!$load['gaps']): ?>
                                        —
                                    <?php else: ?>
                                        <ul class="study-planner-gaps">
                                            <?php foreach ($load['gaps'] as $gap): ?>
                                                <li>
                                                    <?= $escape($week->format($gap['start'], 'd.m H:i')) ?> – <?= $escape($week->format($gap['end'], 'd.m H:i')) ?>
                                                    <?php if ($gap['taskId'] !== null): ?>
                                                        <strong>Ожидание для задачи #<?= (int) $gap['taskId'] ?></strong>
                                                    <?php endif ?>
                                                </li>
                                            <?php endforeach ?>
                                        </ul>
                                    <?php endif ?>
                                </td>
                            <?php endif ?>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
        <p class="study-planner-muted">Время ожидания входит в свободное время. Оба показателя рассчитаны внутри рабочих интервалов.</p>
    <?php endif ?>
</section>

<section class="study-planner-section" aria-labelledby="planner-unplaced-title">
    <h3 id="planner-unplaced-title">Неразмещённые задачи</h3>
    <?php if (!$issues): ?>
        <p>Все открытые задачи размещены.</p>
    <?php else: ?>
        <div class="study-planner-table">
            <table>
                <thead><tr><th scope="col">Задача</th><th scope="col">Оценка</th><th scope="col">Причина</th></tr></thead>
                <tbody>
                    <?php foreach ($issues as $taskId => $reasons): ?>
                        <tr>
                            <td><?= $taskLink($taskId) ?></td>
                            <td><?= $context['tasks'][$taskId]['minutes'] > 0 ? $duration($context['tasks'][$taskId]['minutes'] * 60) : '—' ?></td>
                            <td>
                                <?php foreach ($reasons as $reason): ?>
                                    <div><?= $escape($reason) ?></div>
                                <?php endforeach ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    <?php endif ?>
</section>
