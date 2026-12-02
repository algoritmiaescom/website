<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/scoring.php';
require __DIR__ . '/app/ranking-view.php';

$legacy = ['temporada_01' => 'Temporada 01', 'temporada_02' => 'Temporada 02'];
try {
    $db = db();
    $seasons = $db->query('SELECT * FROM seasons ORDER BY (ends_at IS NULL) DESC, id DESC')->fetchAll();
    $slug = $_GET['temporada'] ?? $seasons[0]['slug'] ?? '';
    $season = array_column($seasons, null, 'slug')[is_string($slug) ? $slug : ''] ?? null;
    if (!$season) {
        http_response_code(404);
    }
    $rounds = $season ? rounds($db, $season['id']) : [];
    $rows = [];
    $now = time();
    $hasPending = false;
    foreach ($season ? members($db, $season['id']) : [] as $member) {
        $ranking = rankMember($member, $rounds, $now);
        $hasPending = $hasPending || in_array(null, array_column($ranking['cells'], 'score'), true);
        $rows[] = $member + $ranking + [
            'score' => $member['breached_at'] !== null ? -4 : $ranking['ordinary'],
            'ranked_deadline' => $member['breached_at'] === null ? rankedDeadline($member, $ranking, $season, $now) : null,
        ];
    }
    usort($rows, fn ($a, $b) => [$b['score'], $b['ranked']] <=> [$a['score'], $a['ranked']]);
} catch (Throwable $error) {
    error_log('DivisionIntensiva: ' . $error->getMessage());
    http_response_code(503);
    $unavailable = true;
    $season = null;
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ranking Intensivo</title>
<link rel="stylesheet" href="temporada_02/style.css">
<link rel="stylesheet" href="ranking-public.css?v=2">
<script src="ranking-layout.js" defer></script>
</head>
<body><main>
<h1 class="page-title">Ranking Intensivo</h1>
<div class="legend">
  <div class="legend-group">
    <span class="legend-item"><span class="dot dot-blue"></span> Contest caducado (&gt;7 días)</span>
    <span class="legend-item"><span class="dot dot-pink"></span> Aún a tiempo de virtual</span>
    <span class="legend-item"><span class="dot dot-green"></span> Contest no realizado aún</span>
  </div>
  <div class="legend-group">
    <span class="legend-item"><span class="chip chip-plus">+1</span> Hecho en tiempo</span>
    <span class="legend-item"><span class="chip chip-zero">0</span> Pendiente, con tiempo</span>
    <span class="legend-item"><span class="chip chip-minus">-4</span> No hecho, caducado</span>
  </div>
</div>
<?php if (!empty($unavailable)): ?>
<p>El ranking unificado no está disponible en este momento.</p>
<?php foreach ($legacy as $url => $label): ?>
<p><a href="<?= h($url) ?>/index.html"><?= h($label) ?></a></p>
<?php endforeach ?>
<?php else: ?>
<form class="season-selector" method="get">
<label for="temporada">Temporada</label>
<select id="temporada" name="temporada">
<?php foreach ($seasons as $choice): ?>
<option value="<?= h($choice['slug']) ?>" <?= $season && $choice['id'] === $season['id'] ? 'selected' : '' ?>><?= h($choice['name']) ?></option>
<?php endforeach ?>
</select>
<button>Ver ranking</button>
</form>
<?php if (!$season): ?>
<p>Temporada no encontrada.</p>
<?php else: ?>
<?php if ($season['starts_at'] !== null): ?>
<p class="status">
<?= h($season['name']) ?> · Inicio <?= h(localDate($season['starts_at'])) ?>
<?php if ($season['ends_at'] !== null): ?> · Cierre <?= h(localDate($season['ends_at'])) ?><?php else: ?> · Sin fecha de cierre<?php endif ?>
</p>
<?php endif ?>
<p class="status" id="status">Listo. <?= count($rows) ?> usuarios · <?= count($rounds) ?> contests.
<?php if ($hasPending): ?> Hay datos pendientes de Codeforces.<?php endif ?></p>
<details><summary>Reglas del ranking</summary>
<ol>
<li>Un envío válido en la división asignada suma 1 punto si se realiza en official, virtual o out of competition (pero no en practice) hasta siete días después del cierre. Las participaciones en official y out of competition también suman 1 en Ranked.</li>
<li>El plazo general de cada contest caduca exactamente siete días después de su cierre oficial en Codeforces, a la misma hora.</li>
<li>Una ausencia al caducar resta 4 si el participante ya estaba inscrito a la división intensiva cuando comenzó la ronda.</li>
<li>En rondas dobles, la división se fija al inicio de la ronda según el máximo histórico de rating hasta ese momento. Con 1900 o más corresponde Div. 1. Las celdas pendientes se actualizan al sincronizar Codeforces.</li>
<li>Las posiciones se ordenan de mayor a menor Score. Si hay empate en Score, queda arriba quien tenga mayor Ranked. Si coinciden ambos, los participantes comparten posición. La numeración empieza en 0.</li>
<li>La tabla se actualiza cada hora con datos de Codeforces. La sincronización comienza en el minuto 45 de cada hora.</li>
<li>Desde el inicio de la temporada 2 se aplica la regla de los 30 días. El plazo Ranked parte de la fecha y hora de ingreso y suma 30 días iniciales más 30 días por cada ronda válida hecha en vivo. Cada ronda acreditada hasta la hora límite inclusive amplía el plazo en 30 días.</li>
<li>Al llegar al plazo sin suficientes participaciones, la siguiente sincronización confirma el incumplimiento, incluso si ese día no hubo ronda, y fija el Score en −4 para esa temporada.</li>
</ol>
</details>
<?php if (array_filter(array_column($rows, 'ranked_deadline'))): ?>
<input type="checkbox" id="show-ranked-deadlines" autocomplete="off">
<label for="show-ranked-deadlines">Mostar plazos para hacer una ronda ranked</label>
<?php endif ?>
<div class="table-wrapper" tabindex="0" aria-label="Tabla del ranking">
<table id="ranking-table">
<thead id="table-head"><tr>
<th scope="col" class="col-pos">#</th>
<th scope="col" class="col-handle">Usuario</th>
<th scope="col" class="col-score">Score</th>
<th scope="col" class="col-score col-ranked-score">Ranked</th>
<?php foreach ($rounds as $round): ?>
<?php
    $first = contestStatus($round, 'first', $now);
    $second = $round['second_id'] === null ? null : contestStatus($round, 'second', $now);
    $colors = [$first['color'], $second['color'] ?? 'green'];
    $color = in_array('blue', $colors, true) ? 'blue' : (in_array('pink', $colors, true) ? 'pink' : 'green');
    $firstLabel = contestDeadlineLabel($first);
    $secondLabel = $second === null ? $firstLabel : contestDeadlineLabel($second);
    $label = $firstLabel === $secondLabel ? $firstLabel : "Div. 2: $firstLabel / Div. 1: $secondLabel";
?>
<th scope="col" class="th-contest">
<span class="status-dot dot-<?= h($color) ?>" aria-hidden="true"></span>
<?php if ($second): ?><div class="contest-name-double"><?php endif ?>
<?php contestLink($round['first_id'], $round['first_title']); ?>
<?php if ($second): ?> / <?php contestLink($round['second_id'], $round['second_title']); ?></div><?php endif ?>
<span class="contest-id"><?= h($label) ?></span>
</th>
<?php endforeach ?>
</tr></thead>
<tbody id="table-body">
<?php $previous = null; $position = 0; foreach ($rows as $index => $row): ?>
<?php
    $pair = [$row['score'], $row['ranked']];
    if ($pair !== $previous) {
        $position = $index;
        $previous = $pair;
    }
    [$medal, $emoji] = match ($position) {
        0 => ['gold', '👑'],
        1 => ['silver', '🥈'],
        2 => ['bronze', '🥉'],
        default => ['neutral', null],
    };
    [$ratingLabel, $ratingColor] = ratingAppearance($row['rating']);
    $profileTitle = $ratingLabel . ($row['rating'] === null ? '' : ' (' . $row['rating'] . ')');
?>
<tr>
<td class="col-pos"><?php if ($emoji !== null): ?><span aria-hidden="true"><?= h($emoji) ?></span>&nbsp;<?php endif ?><span class="pos-cell pos-<?= h($medal) ?>"><?= $position ?></span></td>
<td class="col-handle<?= $row['breached_at'] !== null ? ' has-breach' : '' ?>">
<a class="handle-cell" style="color: var(--rt-<?= h($ratingColor) ?>)" title="<?= h($profileTitle) ?>" href="https://codeforces.com/profile/<?= rawurlencode($row['handle']) ?>" target="_blank" rel="noopener noreferrer"><?= h($row['handle']) ?></a>
<?php if ($row['breached_at'] !== null): ?>
<button type="button" class="breach-label" aria-describedby="breach-<?= h($row['id']) ?>">Sanción de 30 días</button>
<span class="breach" id="breach-<?= h($row['id']) ?>">Incumplimiento el <?= h(localDate($row['breached_at'])) ?>. Plazo <?= h(localDate($row['deadline'])) ?>. Participaciones en vivo previas <?= h($row['credits']) ?>.</span>
<?php elseif ($row['ranked_deadline'] !== null): ?>
<?php
    $limit = $row['ranked_deadline'];
    $deadlineMessage = match (true) {
        $limit['pending'] => 'Plazo estimado:',
        $limit['breached'] => 'Plazo vencido, pendiente de verificación:',
        default => 'Haz un ranked antes del',
    };
?>
<div class="ranked-deadline"><small><?= h($deadlineMessage) ?> <time datetime="<?= h(gmdate(DATE_ATOM, $limit['deadline'])) ?>"><?= h(localDate($limit['deadline'])) ?></time>.</small></div>
<?php endif ?>
</td>
<td class="col-score"><span class="score-cell <?= $row['score'] < 0 ? 'score-negative' : 'score-normal' ?>"><?= h($row['score']) ?></span></td>
<td class="col-score col-ranked-score"><span class="score-cell score-normal"><?= h($row['ranked']) ?></span></td>
<?php foreach ($row['cells'] as $cell): ?>
<?php
    $beforeJoin = !empty($cell['before_join']);
    $cellClass = $beforeJoin ? 'cell-before-join' : match ($cell['score']) {
        1 => 'cell-plus', -4 => 'cell-minus', default => 'cell-zero',
    };
    if ($cell['score'] === 0 && $cell['expired'] && !$beforeJoin) {
        $cellClass .= ' cell-zero-expired';
    }
?>
<td class="<?= h($cellClass) ?>"<?= $beforeJoin ? ' title="' . h('Contest anterior al ingreso (' . localDate($row['joined_at']) . ')') . '"' : '' ?>>
<?= match ($cell['score']) { 1 => '+1', null => 'Pendiente', default => h($cell['score']) } ?>
<?php if ($cell['score'] !== null): ?><small class="ranked-in-round">(+<?= h($cell['ranked']) ?>)</small><?php endif ?>
</td>
<?php endforeach ?>
</tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
<?php endif ?>
</main></body></html>
