<?php
declare(strict_types=1);

function accessButton(string $action, int $id, string $label): void
{
    ?>
    <form method="post" class="access-action">
    <?php adminFields($action) ?>
    <input type="hidden" name="target_id" value="<?= h($id) ?>">
    <button><?= h($label) ?></button>
    </form>
    <?php
}

$accountLabels = [
    'pending' => ['Pendiente', 'pink'],
    'active' => ['Activa', 'green'],
    'rejected' => ['Rechazada', 'red'],
    'suspended' => ['Suspendida', 'red'],
];
$auditLabels = [
    'login' => 'Inicio de sesión', 'invite_created' => 'Invitación creada',
    'registration_requested' => 'Solicitud de acceso', 'revoke_invite' => 'Invitación revocada',
    'approve_admin' => 'Cuenta aprobada', 'reject_admin' => 'Cuenta rechazada',
    'suspend_admin' => 'Cuenta suspendida', 'restore_admin' => 'Acceso restablecido',
    'principal_created' => 'Administrador principal creado', 'principal_recovered' => 'Contraseña restablecida',
    'create_season' => 'Temporada creada', 'season_settings' => 'Configuración de temporada actualizada',
    'disable_30_day_rule' => 'Sanciones de 30 días suspendidas', 'set_30_day_rule' => 'Vigencia de la regla de 30 días guardada',
    'save_member' => 'Participante guardado', 'archive_member' => 'Participante dado de baja',
    'add_round' => 'Ronda agregada', 'archive_round' => 'Ronda retirada',
];
?>
<h2>Accesos</h2>
<form method="post">
<?php adminFields('create_invite') ?>
<button>Crear invitación</button>
<span>De un solo uso. Vence en 48 horas.</span>
</form>
<?php if ($newInvite !== null): ?>
<p><a id="invitation-link" href="admin.php?registro=1#<?= h($newInvite) ?>">Enlace de invitación</a>
<button id="copy-invitation" type="button" hidden>Copiar enlace</button><span id="copy-status" role="status"></span></p>
<?php endif ?>
<?php if ($invites): ?>
<h3>Invitaciones disponibles</h3>
<ul>
<?php foreach ($invites as $invite): ?>
<li>Invitación <?= h($invite['id']) ?> · vence <?= h(localDate($invite['expires_at'])) ?> (CDMX)
<?php accessButton('revoke_invite', $invite['id'], 'Revocar'); ?>
</li>
<?php endforeach ?>
</ul>
<?php endif ?>
<h3>Solicitudes y cuentas</h3>
<?php if (!$accounts): ?><p>Aún no hay solicitudes de acceso.</p><?php else: ?>
<div class="table-wrapper">
<table><thead><tr><th>Usuario</th><th>Solicitud (CDMX)</th><th>Estado</th><th>Acciones</th></tr></thead><tbody>
<?php foreach ($accounts as $account): ?>
<?php [$state, $color] = $accountLabels[$account['status']]; ?>
<tr><td><?= h($account['username']) ?></td><td><?= h(localDate($account['created_at'])) ?></td>
<td class="admin-state <?= h($color) ?>"><?= h($state) ?></td><td>
<?php
$id = $account['id'];
switch ($account['status']) {
    case 'pending':
        accessButton('approve_admin', $id, 'Aprobar');
        accessButton('reject_admin', $id, 'Rechazar');
        break;
    case 'active':
        accessButton('suspend_admin', $id, 'Suspender');
        break;
    case 'suspended':
        accessButton('restore_admin', $id, 'Restablecer acceso');
        break;
}
?>
</td></tr>
<?php endforeach ?>
</tbody></table>
</div>
<?php endif ?>
<details><summary>Actividad reciente de accesos</summary>
<ul><?php foreach ($accessHistory as $event): ?>
<li><?= h($event['occurred_at']) ?> · <?= h($event['username']) ?> · <?= h($auditLabels[$event['action']] ?? $event['action']) ?> · #<?= h($event['subject_id']) ?></li>
<?php endforeach ?></ul>
</details>
<details><summary>Cambios recientes del ranking</summary>
<ul><?php foreach ($rankingHistory as $event): ?>
<li><?= h($event['occurred_at']) ?> · <?= h($event['actor']) ?> · <?= h($event['name']) ?> · <?= h($auditLabels[$event['action']] ?? $event['action']) ?> · #<?= h($event['target_id']) ?></li>
<?php endforeach ?></ul>
</details>
