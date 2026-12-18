<?php if (!$placements): ?>
    <p>На этой неделе ни одна задача не разместилась.</p>
<?php else: ?>
    <div class="study-planner-table">
        <table>
            <thead>
                <tr><th scope="col">Задача</th><th scope="col">Исполнитель</th><th scope="col">Начало</th><th scope="col">Окончание</th><th scope="col">Длительность</th></tr>
            </thead>
            <tbody>
                <?php foreach ($placements as $taskId => $slot): ?>
                    <?php
                    $submitted = is_array($inputs[$taskId] ?? null) ? $inputs[$taskId] : [];
                    $start = is_string($submitted['start'] ?? null) ? $submitted['start'] : $week->format($slot['start'], 'Y-m-d\TH:i');
                    $userId = is_scalar($submitted['userId'] ?? null) ? (int) $submitted['userId'] : $slot['userId'];
                    $owner = $context['tasks'][$taskId]['ownerId'] ?? 0;
                    ?>
                    <tr data-task-id="<?= (int) $taskId ?>">
                        <td><?= $taskLink($taskId) ?></td>
                        <td>
                            <?php if ($draft !== null && $owner === 0): ?>
                                <select name="slots[<?= (int) $taskId ?>][userId]" aria-label="Исполнитель задачи #<?= (int) $taskId ?>">
                                    <?php foreach ($context['availability'] as $candidateId => $intervals): ?>
                                        <option value="<?= (int) $candidateId ?>" <?= $candidateId === $userId ? 'selected' : '' ?>><?= $userLabel($candidateId) ?></option>
                                    <?php endforeach ?>
                                </select>
                            <?php else: ?>
                                <?= $userLabel($slot['userId']) ?>
                                <?php if ($draft !== null): ?>
                                    <input type="hidden" name="slots[<?= (int) $taskId ?>][userId]" value="<?= (int) $owner ?>">
                                <?php endif ?>
                            <?php endif ?>
                        </td>
                        <td>
                            <?php if ($draft !== null): ?>
                                <input type="datetime-local" name="slots[<?= (int) $taskId ?>][start]" required value="<?= $escape($start) ?>" aria-label="Начало задачи #<?= (int) $taskId ?>">
                            <?php else: ?>
                                <time datetime="<?= $escape($week->format($slot['start'], DATE_ATOM)) ?>"><?= $escape($week->format($slot['start'], 'd.m H:i')) ?></time>
                            <?php endif ?>
                        </td>
                        <td><time datetime="<?= $escape($week->format($slot['end'], DATE_ATOM)) ?>"><?= $escape($week->format($slot['end'], 'd.m H:i')) ?></time></td>
                        <td><?= $duration($slot['end'] - $slot['start']) ?></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    </div>
<?php endif ?>
