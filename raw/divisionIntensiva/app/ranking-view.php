<?php
declare(strict_types=1);

function contestDeadlineLabel(array $status): string
{
    if ($status['deadline'] === null) {
        return 'Fecha no disponible';
    }
    $date = (new DateTimeImmutable('@' . $status['deadline']))
        ->setTimezone(new DateTimeZone('America/Mexico_City'));
    $months = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    $prefix = ['blue' => 'Caducó', 'pink' => 'Caduca', 'green' => 'Empieza'][$status['color']];
    $month = $months[(int) $date->format('n') - 1];
    return $prefix . ' el ' . $date->format('j') . ' ' . $month . ' ' . $date->format('Y') . ' a las ' . $date->format('H:i');
}

function contestLink(int $id, ?string $title): void
{
    $name = $title ?? "Contest $id";
    ?>
    <a class="contest-name" href="https://codeforces.com/contest/<?= $id ?>" target="_blank" rel="noopener noreferrer" title="<?= h($name) ?>"><?= h($name) ?></a>
    <?php
}

function ratingAppearance(?int $rating): array
{
    if ($rating === null) {
        return ['unrated', 'newbie'];
    }
    foreach ([
        3000 => ['legendary grandmaster', 'lgm'],
        2600 => ['international grandmaster', 'igm'],
        2400 => ['grandmaster', 'gm'],
        2300 => ['international master', 'im'],
        2100 => ['master', 'master'],
        1900 => ['candidate master', 'cm'],
        1600 => ['expert', 'expert'],
        1400 => ['specialist', 'specialist'],
        1200 => ['pupil', 'pupil'],
    ] as $threshold => $appearance) {
        if ($rating >= $threshold) {
            return $appearance;
        }
    }
    return ['newbie', 'newbie'];
}
