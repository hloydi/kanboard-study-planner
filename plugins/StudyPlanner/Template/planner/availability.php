<?php $dayNames = [1 => 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье']; ?>
<section class="study-planner-section" aria-labelledby="planner-availability-title">
    <h3 id="planner-availability-title">Доступность участников</h3>
    <?php if (!$context['members']): ?>
        <p>В проекте пока нет участников.</p>
    <?php endif ?>
    <?php foreach ($context['members'] as $userId => $member): ?>
        <?php
        $editing = $availabilityEdit !== null && $availabilityEdit['userId'] === $userId;
        $canEdit = $member['assignable'] && ($canManage || ($canSetOwnAvailability && $currentUserId === $userId));
        $fields = $editing ? $availabilityEdit['fields'] : ($context['fields'][$userId] ?? []);
        ?>
        <details class="study-planner-member" <?= $editing ? 'open' : '' ?>>
            <summary>
                <strong><?= $escape($member['name']) ?></strong>
                <?php if (!$member['assignable']): ?>
                    <span>Недоступен для назначения</span>
                <?php elseif (isset($context['availabilityErrors'][$userId])): ?>
                    <span>Проверьте интервалы</span>
                <?php elseif (empty($context['availability'][$userId])): ?>
                    <span>Доступность не указана</span>
                <?php else: ?>
                    <span>Дней с рабочими интервалами: <?= count($context['fields'][$userId]) ?></span>
                <?php endif ?>
            </summary>
            <?php if (isset($context['availabilityErrors'][$userId])): ?>
                <p class="alert alert-error"><?= $escape($context['availabilityErrors'][$userId]) ?></p>
            <?php endif ?>
            <?php if ($canEdit): ?>
                <form method="post" action="<?= $actionUrl('saveAvailability', ['user_id' => $userId], 'planner-availability-title') ?>">
                    <?= $this->form->csrf() ?>
                    <p id="ranges-help-<?= (int) $userId ?>">Введите интервалы через запятую, например <strong>09:00–12:30, 14:00–17:00</strong>. Оставьте день пустым, если участник недоступен.</p>
                    <div class="study-planner-days">
                        <?php foreach ($dayNames as $day => $name): ?>
                            <?php $id = 'planner-user-'.(int) $userId.'-day-'.$day ?>
                            <div>
                                <label for="<?= $id ?>"><?= $name ?> <small><?= $escape(substr($week->day($day), 8, 2).'.'.substr($week->day($day), 5, 2)) ?></small></label>
                                <input type="text" id="<?= $id ?>" name="days[<?= $day ?>]" value="<?= $escape(is_string($fields[$day] ?? null) ? $fields[$day] : '') ?>" placeholder="09:00–12:30" autocomplete="off" aria-describedby="ranges-help-<?= (int) $userId ?>">
                            </div>
                        <?php endforeach ?>
                    </div>
                    <button type="submit" class="btn">Сохранить доступность</button>
                </form>
            <?php else: ?>
                <ul>
                    <?php foreach ($dayNames as $day => $name): ?>
                        <?php if (!empty($fields[$day])): ?>
                            <li><?= $name ?> · <?= $escape($fields[$day]) ?></li>
                        <?php endif ?>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
        </details>
    <?php endforeach ?>
</section>
