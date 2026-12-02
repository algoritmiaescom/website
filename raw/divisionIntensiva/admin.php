<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/scoring.php';
require __DIR__ . '/app/admin-actions.php';
require __DIR__ . '/app/admin-access.php';
require __DIR__ . '/app/ranking-view.php';
require __DIR__ . '/app/codeforces.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403);
    exit('Usa HTTPS para acceder.');
}
session_name('divisionintensiva_admin');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function goToAdmin(string $query = ''): never
{
    header('Location: admin.php' . $query, true, 303);
    exit;
}

$message = $_SESSION['notice'] ?? '';
unset($_SESSION['notice']);
$actor = null;
$accessPage = false;
$registerPage = isset($_GET['registro']);
$action = '';
$requestedSeason = null;
$settingsDraft = null;
$seasonPreview = null;
$roundDraft = null;
$roundPreview = null;
try {
    $db = db();
    $actor = accountForSession($db, $_SESSION['account'] ?? []);
    if ($actor === null) {
        unset($_SESSION['account']);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], input('csrf'))) {
            throw new DomainException('La sesión caducó. Recarga la página.');
        }
        $action = input('action');
        if ($action === 'open_invite' && $actor === null) {
            $token = input('token');
            unset($_SESSION['invite_hash']);
            if (preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $_SESSION['invite_hash'] = hash('sha256', $token);
            }
            goToAdmin('?registro=1');
        }
        if ($action === 'login') {
            $password = $_POST['password'] ?? '';
            $account = authenticateAdmin($db, input('username'), is_string($password) ? $password : '', $_SERVER['REMOTE_ADDR'] ?? '');
            session_regenerate_id(true);
            $_SESSION = [
                'csrf' => bin2hex(random_bytes(32)),
                'account' => ['id' => $account['id'], 'version' => $account['session_version'], 'issued' => time()],
            ];
            goToAdmin();
        }
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            goToAdmin();
        }
        if ($action === 'register' && $actor === null) {
            $registerPage = true;
            $password = $_POST['password'] ?? '';
            if (!is_string($password) || $password !== ($_POST['confirmation'] ?? '')) {
                throw new DomainException('Las contraseñas no coinciden.');
            }
            $db->beginTransaction();
            registerAdmin($db, $_SESSION['invite_hash'] ?? '', input('username'), $password);
            $db->commit();
            unset($_SESSION['invite_hash']);
            $_SESSION['notice'] = 'Solicitud enviada. El administrador principal debe aprobar tu cuenta.';
            goToAdmin();
        }
        if ($actor === null) {
            throw new DomainException('Inicia sesión.');
        }
        if (in_array($action, ['preview_season', 'preview_round'], true)) {
            $requestedSeason = inputInt('season_id', 1, PHP_INT_MAX);
            if (!query($db, 'SELECT id FROM seasons WHERE id=?', [$requestedSeason])->fetchColumn()) {
                throw new DomainException('Temporada inválida.');
            }
            if ($action === 'preview_season') {
                $settingsDraft = seasonSettings();
                $seasonPreview = simulateSeasonRule($db, $requestedSeason, $settingsDraft);
                $_SESSION['season_review'] = ['season' => $requestedSeason, 'fields' => $settingsDraft, 'at' => time()];
            } else {
                $roundDraft = roundFields();
                $roundPreview = previewRound($db, $requestedSeason, $roundDraft);
                $_SESSION['round_review'] = [
                    'season' => $requestedSeason, 'fields' => $roundDraft, 'contests' => $roundPreview, 'at' => time(),
                ];
            }
        } else {
            $db->beginTransaction();
            $actor = accountForSession($db, $_SESSION['account'], true);
            if ($actor === null) {
                throw new DomainException('Tu sesión terminó o se deshabilitó tu acceso.');
            }
            if (in_array($action, ['create_invite', 'revoke_invite', 'approve_admin', 'reject_admin', 'suspend_admin', 'restore_admin'], true)) {
                if ($action === 'create_invite') {
                    $token = createAdminInvite($db, $actor);
                } else {
                    changeAdminAccess($db, $actor, inputInt('target_id', 1, PHP_INT_MAX), $action);
                }
                $db->commit();
                if ($action === 'create_invite') {
                    $_SESSION['new_invite'] = $token;
                }
                $_SESSION['notice'] = 'Cambios guardados.';
                goToAdmin('?panel=accesos');
            }
            $auditAction = $action;
            if ($action === 'create_season') {
                $seasonId = $target = createSeason($db);
            } else {
                $seasonId = $requestedSeason = inputInt('season_id', 1, PHP_INT_MAX);
                $previousSeason = query($db, 'SELECT rule_from,ends_at FROM seasons WHERE id=? FOR UPDATE', [$seasonId])->fetch();
                if (!$previousSeason) {
                    throw new DomainException('Temporada inválida.');
                }
                if ($action === 'season_settings') {
                    $settingsDraft = seasonSettings();
                    $ruleChanged = $previousSeason['rule_from'] !== $settingsDraft['rule_from'];
                    $closeChanged = $previousSeason['ends_at'] !== $settingsDraft['ends_at'];
                    if ($settingsDraft['rule_from'] !== null && ($ruleChanged || $closeChanged)) {
                        requireReview('season_review', $seasonId, $settingsDraft,
                            'Simula las sanciones con esta configuración antes de guardar.');
                    }
                    query($db, 'UPDATE seasons SET name=?,starts_at=?,ends_at=?,rule_from=? WHERE id=?',
                        [...array_values($settingsDraft), $seasonId]);
                    $target = $seasonId;
                    if ($ruleChanged) {
                        $auditAction = $settingsDraft['rule_from'] === null ? 'disable_30_day_rule' : 'set_30_day_rule';
                    }
                } elseif ($action === 'add_round') {
                    $roundDraft = roundFields();
                    $review = requireReview('round_review', $seasonId, $roundDraft,
                        'Revisa estos IDs y prórrogas en la vista previa antes de agregar la ronda.');
                    $target = addReviewedRound($db, $seasonId, $roundDraft, $review['contests']);
                } else {
                    $target = editSeason($db, $seasonId, $action);
                }
            }
            query($db, 'INSERT INTO audit (actor,action,season_id,target_id) VALUES (?,?,?,?)',
                [$actor['username'], $auditAction, $seasonId, $target]);
            $db->commit();
            if ($action === 'season_settings') {
                unset($_SESSION['season_review']);
            } elseif ($action === 'add_round') {
                unset($_SESSION['round_review']);
            }
            $_SESSION['notice'] = 'Cambios guardados.';
            goToAdmin('?temporada=' . $seasonId);
        }
    }
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    $message = $error instanceof DomainException ? $error->getMessage() : 'No fue posible completar la operación.';
    if (!$error instanceof DomainException) {
        error_log('DivisionIntensiva admin: ' . $error->getMessage());
    }
}

$validInvite = isset($db, $_SESSION['invite_hash']) && $registerPage
    && availableInvite($db, $_SESSION['invite_hash']) !== null;
if ($actor !== null && ($_GET['panel'] ?? '') === 'accesos') {
    if ($actor['principal'] === 1) {
        $accessPage = true;
        $accounts = $db->query('SELECT id,username,status,created_at FROM admin_accounts
            WHERE principal IS NULL ORDER BY (status="pending") DESC, id DESC')->fetchAll();
        $invites = query($db, 'SELECT id,expires_at FROM admin_invites
            WHERE used_by IS NULL AND revoked_at IS NULL AND expires_at>? ORDER BY id DESC', [time()])->fetchAll();
        $accessHistory = $db->query('SELECT a.occurred_at,u.username,a.action,a.subject_id
            FROM admin_access_audit a JOIN admin_accounts u ON u.id=a.actor_id ORDER BY a.id DESC LIMIT 20')->fetchAll();
        $rankingHistory = $db->query('SELECT a.occurred_at,a.actor,a.action,s.name,a.target_id
            FROM audit a JOIN seasons s ON s.id=a.season_id ORDER BY a.id DESC LIMIT 20')->fetchAll();
        $newInvite = $_SESSION['new_invite'] ?? null;
        unset($_SESSION['new_invite']);
    } else {
        http_response_code(403);
        $message = 'Esta sección corresponde al administrador principal.';
    }
}

$season = null;
if (isset($db) && $actor !== null && !$accessPage) {
    $seasons = $db->query('SELECT * FROM seasons ORDER BY id DESC')->fetchAll();
    $byId = array_column($seasons, null, 'id');
    $requested = $requestedSeason ?? (int) ($_GET['temporada'] ?? $seasons[0]['id'] ?? 0);
    $season = $byId[$requested] ?? null;
    if ($season) {
        $people = query($db, 'SELECT * FROM members WHERE season_id=? AND archived_at IS NULL ORDER BY handle', [$requested])->fetchAll();
        $rounds = rounds($db, $requested);
        $settingsDraft ??= $season;
        $roundDraft ??= ['first_id' => null, 'second_id' => null, 'first_extra' => 0, 'second_extra' => 0];
    }
}

function requireReview(string $key, int $season, array $fields, string $message): array
{
    $review = $_SESSION[$key] ?? [];
    if (($review['season'] ?? null) !== $season || ($review['fields'] ?? null) !== $fields
        || time() - $review['at'] >= 900) {
        throw new DomainException($message);
    }
    return $review;
}

function adminFields(?string $action, ?int $season = null): void
{
    echo '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
    if ($action !== null) {
        echo '<input type="hidden" name="action" value="' . h($action) . '">';
    }
    if ($season !== null) {
        echo '<input type="hidden" name="season_id" value="' . h($season) . '">';
    }
}

function dateInput(?int $timestamp): string
{
    return $timestamp === null ? '' : (new DateTimeImmutable('@' . $timestamp))
        ->setTimezone(new DateTimeZone('America/Mexico_City'))->format('Y-m-d\TH:i:s');
}

function memberFields(array $member = []): void
{
    if ($member) {
        echo '<input type="hidden" name="member_id" value="' . h($member['id']) . '">';
    }
    ?>
    <label>Handle <input name="handle" required maxlength="64" value="<?= h($member['handle'] ?? '') ?>"></label>
    <label>Ingreso (CDMX) <input type="datetime-local" step="1" name="joined_at" value="<?= h(dateInput($member['joined_at'] ?? null)) ?>"></label>
    <label>WhatsApp <input type="tel" name="whatsapp" maxlength="16" value="<?= h($member['whatsapp'] ?? '') ?>" placeholder="+52…"></label>
    <label>Discord <input name="discord" maxlength="100" value="<?= h($member['discord'] ?? '') ?>"></label>
    <button>Guardar participante</button>
    <?php
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Administrar División Intensiva</title>
<link rel="stylesheet" href="temporada_02/style.css">
<link rel="stylesheet" href="ranking-public.css">
<link rel="stylesheet" href="ranking.css">
<script src="admin-panel.js" defer></script>
</head><body><main class="admin-panel">
<h1 class="page-title">Administrar División Intensiva</h1>
<nav class="admin-nav" aria-label="Panel">
<a href="./">Ranking</a>
<?php if ($actor !== null): ?>
<a href="admin.php">Temporadas</a>
<?php if ($actor['principal'] === 1): ?><a href="admin.php?panel=accesos">Accesos</a><?php endif ?>
<form method="post"><?php adminFields('logout') ?><button>Cerrar sesión</button></form>
<?php endif ?>
</nav>
<?php if ($message !== ''): ?><p role="status" class="admin-message"><?= h($message) ?></p><?php endif ?>
<?php if ($actor === null): ?>
<?php if ($registerPage): ?>
<form method="post" action="admin.php?registro=1" id="open-invitation" hidden>
<?php adminFields('open_invite') ?>
<input type="hidden" name="token">
</form>
<noscript><p>Activa JavaScript para abrir el enlace de invitación.</p></noscript>
<?php if ($validInvite): ?>
<form method="post" action="admin.php?registro=1">
<?php adminFields('register') ?>
<fieldset><legend>Solicitar acceso</legend>
<label>Usuario <input name="username" required minlength="3" maxlength="64" autocomplete="username"></label>
<label>Contraseña <input name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></label>
<label>Confirma tu contraseña <input name="confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></label>
<button>Enviar solicitud</button>
</fieldset>
</form>
<?php else: ?>
<p>La invitación es inválida, venció o ya se usó.</p>
<p><a href="admin.php">Ir al inicio de sesión</a></p>
<?php endif ?>
<?php else: ?>
<form method="post">
<?php adminFields('login') ?>
<fieldset><legend>Iniciar sesión</legend>
<label>Usuario <input name="username" required autocomplete="username"></label>
<label>Contraseña <input name="password" type="password" required autocomplete="current-password"></label>
<button>Entrar</button>
</fieldset>
</form>
<?php endif ?>
<?php elseif ($accessPage): ?>
<?php require __DIR__ . '/app/admin-access-view.php'; ?>
<?php elseif (isset($seasons)): ?>
<form method="post">
<?php adminFields('create_season') ?>
<fieldset><legend>Crear temporada</legend>
<label>Nombre <input name="name" required maxlength="120"></label>
<label>Identificador para la URL <input name="slug" required pattern="[a-z0-9_\-]{2,64}"></label>
<label>Inicio (CDMX) <input type="datetime-local" step="1" name="starts_at" required></label>
<label>Cierre opcional (CDMX) <input type="datetime-local" step="1" name="ends_at"></label>
<button>Crear</button></fieldset>
</form>
<form method="get">
<label>Temporada <select name="temporada">
<?php foreach ($seasons as $item): ?>
<option value="<?= h($item['id']) ?>" <?= $season && $item['id'] === $season['id'] ? 'selected' : '' ?>><?= h($item['name']) ?></option>
<?php endforeach ?>
</select></label><button>Abrir</button>
</form>
<?php if ($season): ?>
<h2><?= h($season['name']) ?></h2>
<nav class="admin-nav" aria-label="Temporada">
<a href="#configuracion">Configuración</a>
<a href="#participantes">Participantes</a>
<a href="#rondas">Rondas</a>
<a href="./?temporada=<?= h($season['slug']) ?>">Ver ranking</a>
</nav>
<form method="post">
<?php adminFields(null, $season['id']) ?>
<fieldset id="configuracion"><legend>Configuración</legend>
<label>Nombre <input name="name" required maxlength="120" value="<?= h($settingsDraft['name']) ?>"></label>
<label>Inicio (CDMX) <input type="datetime-local" step="1" name="starts_at" value="<?= h(dateInput($settingsDraft['starts_at'])) ?>" required></label>
<label>Cierre opcional (CDMX) <input type="datetime-local" step="1" name="ends_at" value="<?= h(dateInput($settingsDraft['ends_at'])) ?>"></label>
<label>Vigencia de la regla de los 30 días (CDMX) <input type="datetime-local" step="1" name="rule_from" value="<?= h(dateInput($settingsDraft['rule_from'])) ?>"></label>
<p>Deja la vigencia vacía para suspender nuevas sanciones. Si cambias la vigencia o el cierre con la regla activa, simula antes de guardar.</p>
<button name="action" value="preview_season">Simular sanciones</button>
<?php if ($seasonPreview !== null): ?>
<div class="admin-message" role="status">
<?php if ($settingsDraft['rule_from'] === null): ?>
<p>Sin fecha de vigencia, esta configuración no generaría nuevas sanciones.</p>
<?php else: ?>
<p>Vigencia <?= h(localDate($settingsDraft['rule_from'])) ?> (CDMX) · <?= count($seasonPreview['breaches']) ?> sanciones nuevas previstas · <?= $seasonPreview['pending'] ?> participantes con datos pendientes.</p>
<?php if ($seasonPreview['breaches']): ?>
<ul><?php foreach ($seasonPreview['breaches'] as $handle => $breach): ?>
<li><?= h($handle) ?> · vencimiento <?= h(localDate($breach['deadline'])) ?> (CDMX).</li>
<?php endforeach ?></ul>
<?php endif ?>
<?php endif ?>
</div>
<?php endif ?>
<button name="action" value="season_settings">Guardar configuración</button>
</fieldset>
</form>
<h3 id="participantes">Participantes</h3>
<form method="post"><?php adminFields('save_member', $season['id']); memberFields(); ?></form>
<label>Buscar por handle <input type="search" id="member-search"></label>
<?php foreach ($people as $person): ?>
<details data-member-handle="<?= h($person['handle']) ?>"><summary><?= h($person['handle']) ?></summary>
<form method="post"><?php adminFields('save_member', $season['id']); memberFields($person); ?></form>
<form method="post"><?php adminFields('archive_member', $season['id']) ?>
<input type="hidden" name="member_id" value="<?= h($person['id']) ?>"><button>Dar de baja</button>
</form></details>
<?php endforeach ?>
<h3 id="rondas">Rondas</h3>
<form method="post"><?php adminFields(null, $season['id']) ?>
<label>ID único o Div. 2 <input name="first_id" type="number" min="1" required value="<?= h($roundDraft['first_id']) ?>"></label>
<label>ID Div. 1 <input name="second_id" type="number" min="1" value="<?= h($roundDraft['second_id']) ?>"></label>
<label>Horas extra primer ID <input name="first_extra" type="number" min="0" max="720" value="<?= h($roundDraft['first_extra']) ?>" required></label>
<label>Horas extra segundo ID <input name="second_extra" type="number" min="0" max="720" value="<?= h($roundDraft['second_extra']) ?>" required></label>
<button name="action" value="preview_round">Ver vista previa</button>
<?php if ($roundPreview !== null): ?>
<div class="admin-message" role="status">
<ul>
<?php foreach ($roundPreview as $index => $contest): ?>
<?php
    $extra = $index === 0 ? $roundDraft['first_extra'] : $roundDraft['second_extra'];
    $expires = $contest['starts_at'] + $contest['duration'] + 7 * DAY + 3600 * $extra;
    $side = count($roundPreview) === 1 ? 'ID único' : ($index === 0 ? 'Div. 2' : 'Div. 1');
?>
<li><?= h($side) ?> · <?php contestLink($contest['id'], $contest['title']); ?> (<?= h($contest['id']) ?>).
Inicio <?= h(localDate($contest['starts_at'])) ?> · Caducidad <?= h(localDate($expires)) ?> (CDMX).</li>
<?php endforeach ?>
</ul>
</div>
<button name="action" value="add_round">Agregar ronda</button>
<?php endif ?>
</form>
<?php foreach ($rounds as $round): ?>
<form method="post"><?php adminFields('archive_round', $season['id']) ?>
<input type="hidden" name="round_id" value="<?= h($round['id']) ?>">
<?php
$first = contestStatus($round, 'first', time());
$second = $round['second_id'] === null ? null : contestStatus($round, 'second', time());
$colors = [$first['color'], $second['color'] ?? 'green'];
$color = in_array('blue', $colors, true) ? 'blue' : (in_array('pink', $colors, true) ? 'pink' : 'green');
?>
<span class="status-dot dot-<?= h($color) ?>" aria-hidden="true"></span>
<?= h($round['first_title'] ?? $round['first_id']) ?>
<?= $second === null ? '' : ' / ' . h($round['second_title'] ?? $round['second_id']) ?>
<small><?= h(contestDeadlineLabel($first)) ?><?= $second && $first !== $second ? ' / ' . h(contestDeadlineLabel($second)) : '' ?></small>
<button>Retirar ronda</button></form>
<?php endforeach ?>
<?php endif ?>
<?php endif ?>
</main></body></html>
