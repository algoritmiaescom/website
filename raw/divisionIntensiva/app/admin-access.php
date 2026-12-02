<?php
declare(strict_types=1);

function adminUsername(string $username): string
{
    $username = strtolower(trim($username));
    if (!preg_match('/^[a-z0-9][a-z0-9_.-]{2,63}$/D', $username)) {
        throw new DomainException('Usa de 3 a 64 letras, números, puntos, guiones o guiones bajos. Empieza con una letra o un número.');
    }
    return $username;
}

function adminPasswordHash(string $password): string
{
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new DomainException('Usa una contraseña de entre 12 y 72 bytes.');
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

function logAccess(PDO $db, int $actor, string $action, int $subject): void
{
    query($db, 'INSERT INTO admin_access_audit (actor_id,action,subject_id) VALUES (?,?,?)',
        [$actor, $action, $subject]);
}

function accountForSession(PDO $db, array $session, bool $lock = false): ?array
{
    if (empty($session['id']) || time() - ($session['issued'] ?? 0) >= 3600) {
        return null;
    }
    $account = query($db, "SELECT id,username,principal,session_version FROM admin_accounts
        WHERE id=? AND status='active'" . ($lock ? ' FOR UPDATE' : ''), [$session['id']])->fetch();
    return $account && $account['session_version'] === ($session['version'] ?? null) ? $account : null;
}

function countLoginAttempt(PDO $db, string $address): string
{
    $key = hash('sha256', $address);
    $now = time();
    query($db, 'DELETE FROM admin_login_limits WHERE expires_at<=?', [$now]);
    query($db, 'INSERT INTO admin_login_limits (source_hash,expires_at,attempts) VALUES (?,?,1)
        ON DUPLICATE KEY UPDATE attempts=LEAST(attempts+1,9)', [$key, $now + 900]);
    if ((int) query($db, 'SELECT attempts FROM admin_login_limits WHERE source_hash=?', [$key])->fetchColumn() > 8) {
        throw new DomainException('Demasiados intentos de acceso. Inténtalo de nuevo en unos minutos.');
    }
    return $key;
}

function authenticateAdmin(PDO $db, string $username, string $password, string $address): array
{
    $source = countLoginAttempt($db, $address);
    $account = query($db, 'SELECT * FROM admin_accounts WHERE username=?', [strtolower(trim($username))])->fetch();
    $dummy = '$2y$10$qsymYKpHT4TrJ7pko7XQZe.3uRBicZXffQb1stNrIihdj7xXjt.9K';
    $valid = strlen($password) <= 72 && !str_contains($password, "\0") &&
        password_verify($password, $account['password_hash'] ?? $dummy);
    if (!$account || !$valid) {
        throw new DomainException('Credenciales inválidas.');
    }
    if ($account['status'] !== 'active') {
        throw new DomainException($account['status'] === 'pending'
            ? 'Tu cuenta está pendiente de aprobación.'
            : 'El acceso de esta cuenta está deshabilitado.');
    }
    query($db, 'DELETE FROM admin_login_limits WHERE source_hash=?', [$source]);
    logAccess($db, $account['id'], 'login', $account['id']);
    return $account;
}

function requirePrincipal(array $actor): void
{
    if ($actor['principal'] !== 1) {
        throw new DomainException('Esta operación corresponde al administrador principal.');
    }
}

function createAdminInvite(PDO $db, array $actor): string
{
    requirePrincipal($actor);
    $token = bin2hex(random_bytes(32));
    query($db, 'INSERT INTO admin_invites (token_hash,issuer_id,expires_at) VALUES (?,?,?)',
        [hash('sha256', $token), $actor['id'], time() + 48 * 3600]);
    logAccess($db, $actor['id'], 'invite_created', (int) $db->lastInsertId());
    return $token;
}

function availableInvite(PDO $db, string $tokenHash, bool $lock = false): ?array
{
    return query($db, 'SELECT id FROM admin_invites
        WHERE token_hash=? AND expires_at>? AND used_by IS NULL AND revoked_at IS NULL' . ($lock ? ' FOR UPDATE' : ''),
        [$tokenHash, time()])->fetch() ?: null;
}

function registerAdmin(PDO $db, string $tokenHash, string $username, string $password): int
{
    $username = adminUsername($username);
    $hash = adminPasswordHash($password);
    $invite = availableInvite($db, $tokenHash, true);
    if (!$invite) {
        throw new DomainException('La invitación venció, fue revocada o ya se usó.');
    }
    if (query($db, 'SELECT id FROM admin_accounts WHERE username=?', [$username])->fetchColumn()) {
        throw new DomainException('Ese nombre de usuario ya está en uso.');
    }
    query($db, "INSERT INTO admin_accounts (username,password_hash,status,created_at) VALUES (?,?,'pending',?)",
        [$username, $hash, time()]);
    $id = (int) $db->lastInsertId();
    query($db, 'UPDATE admin_invites SET used_by=? WHERE id=?', [$id, $invite['id']]);
    logAccess($db, $id, 'registration_requested', $id);
    return $id;
}

function changeAdminAccess(PDO $db, array $actor, int $id, string $action): void
{
    requirePrincipal($actor);
    if ($action === 'revoke_invite') {
        $changed = query($db, 'UPDATE admin_invites SET revoked_at=? WHERE id=?
            AND used_by IS NULL AND revoked_at IS NULL AND expires_at>?', [time(), $id, time()])->rowCount();
    } else {
        [$from, $to] = match ($action) {
            'approve_admin' => ['pending', 'active'],
            'reject_admin' => ['pending', 'rejected'],
            'suspend_admin' => ['active', 'suspended'],
            'restore_admin' => ['suspended', 'active'],
            default => throw new DomainException('Operación inválida.'),
        };
        $changed = query($db, 'UPDATE admin_accounts SET status=?,session_version=session_version+1
            WHERE id=? AND principal IS NULL AND status=?', [$to, $id, $from])->rowCount();
    }
    if ($changed !== 1) {
        throw new DomainException('El estado cambió o la operación ya no está disponible.');
    }
    logAccess($db, $actor['id'], $action, $id);
}

function setupPrincipal(PDO $db, string $command, string $username, string $hash): void
{
    if ($command === 'create') {
        if (query($db, 'SELECT id FROM admin_accounts WHERE principal=1')->fetchColumn()) {
            throw new DomainException('Ya existe un administrador principal. Usa reset para recuperar su acceso.');
        }
        query($db, "INSERT INTO admin_accounts (username,password_hash,principal,status,created_at)
            VALUES (?,?,1,'active',?)", [$username, $hash, time()]);
        $id = (int) $db->lastInsertId();
    } else {
        $id = (int) query($db, 'SELECT id FROM admin_accounts WHERE principal=1 AND username=? FOR UPDATE', [$username])->fetchColumn();
        if (!$id) {
            throw new DomainException('No coincide el usuario del administrador principal.');
        }
        query($db, 'UPDATE admin_accounts SET password_hash=?,session_version=session_version+1 WHERE id=?', [$hash, $id]);
    }
    logAccess($db, $id, $command === 'create' ? 'principal_created' : 'principal_recovered', $id);
}
