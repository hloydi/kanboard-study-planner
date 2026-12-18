<?php
$days = [];
$add = static function ($uid, $slot, $kind, $label) use (&$days, $week) {
    $day = $week->format($slot['start'], 'Y-m-d');
    $days[$day][$uid][] = [$slot['start'], $slot['end'], $kind, $label];
};
foreach ($report as $uid => $load) {
    foreach ($load['gaps'] as $gap) {
        $id = $gap['taskId'];
        $add($uid, $gap, $id ? 'wait' : 'free', $id ? 'Ожидание #'.$id : 'Свободно');
    }
}
foreach ($placements as $id => $slot) {
    $add($slot['userId'], $slot, 'work', '#'.$id.' '.($context['titles'][$id] ?? ''));
}
ksort($days);
?>
<section class="study-planner-section sp-chart" aria-label="Диаграмма Ганта">
    <h3>Диаграмма Ганта</h3>
    <p class="sp-key"><span class="sp-work">Работа</span> <span class="sp-wait">Ожидание</span> <span class="sp-free">Свободно</span> Без заливки — вне рабочего времени</p>
    <?php foreach ($days as $rows): ?>
        <?php
        $all = array_merge(...array_values($rows));
        $from = min(array_column($all, 0));
        $to = max(array_column($all, 1));
        $span = max(1, $to - $from);
        $percent = static fn ($value) => round(100 * $value / $span, 5).'%';
        $clock = static fn ($t) => $week->format($t, 'H:i');
        $step = max(1, (int) ceil($span / 21600)) * 3600;
        ?>
        <div class="study-planner-table">
            <div class="sp-grid">
                <strong><?= $week->format($from, 'd.m.Y') ?></strong>
                <svg width="100%" height="26" aria-hidden="true">
                    <text x="0" y="18"><?= $clock($from) ?></text>
                    <?php for ($t = $from + $step; $t <= $to - $step / 2; $t += $step): ?>
                        <text x="<?= $percent($t - $from) ?>" y="18" text-anchor="middle"><?= $clock($t) ?></text>
                    <?php endfor ?>
                    <text x="100%" y="18" text-anchor="end"><?= $clock($to) ?></text>
                </svg>
                <?php foreach ($context['members'] as $uid => $member): ?>
                    <?php if (empty($rows[$uid])) continue; ?>
                    <b><?= $userLabel($uid) ?></b>
                    <svg width="100%" height="46" role="img" aria-label="<?= $userLabel($uid) ?>">
                        <?php sort($rows[$uid]); foreach ($rows[$uid] as [$start, $end, $kind, $label]): ?>
                            <?php $range = $clock($start).'–'.$clock($end); ?>
                            <svg x="<?= $percent($start - $from) ?>" width="<?= $percent($end - $start) ?>" height="46" overflow="hidden">
                                <title><?= $escape($range.' '.$label) ?></title>
                                <rect class="sp-<?= $kind ?>" width="100%" height="46" rx="4"/>
                                <text x="9" y="18" class="sp-label-<?= $kind ?>"><?= $escape($label) ?></text>
                                <text x="9" y="36" class="sp-label-<?= $kind ?>"><?= $range ?></text>
                            </svg>
                        <?php endforeach ?>
                    </svg>
                <?php endforeach ?>
            </div>
        </div>
    <?php endforeach ?>
    <?php if ($comparison): ?>
        <h4>Как команда использует время ожидания</h4>
        <?php foreach ($comparison as $uid => $row): ?>
            <p><strong><?= $userLabel($uid) ?></strong> · ожидание без независимых задач составляет <?= $duration($row['before']) ?>.
                Из этого времени работой занято <strong><?= $duration($row['filled']) ?> (<?= round(100 * $row['filled'] / $row['before']) ?>%)</strong>.
                Осталось <?= $duration($row['before'] - $row['filled']) ?>.
                <?= implode(', ', array_map($taskLink, $row['tasks'])) ?>
            </p>
        <?php endforeach ?>
        <small>Для сравнения сохраняем время связанных задач и временно исключаем независимые. Считаем только минуты работы внутри полученных периодов ожидания.</small>
    <?php endif ?>
</section>
