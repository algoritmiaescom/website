<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/admin-access.php';

function readPassword($terminal, string $prompt): string
{
    fwrite($terminal, $prompt);
    exec('stty -echo </dev/tty', $output, $result);
    if ($result !== 0) {
        throw new RuntimeException('No se pudo ocultar la entrada de la terminal.');
    }
    try {
        $value = fgets($terminal);
        if ($value === false) {
            throw new RuntimeException('No se recibió la contraseña.');
        }
        return rtrim($value, "\r\n");
    } finally {
        exec('stty echo </dev/tty');
        fwrite($terminal, PHP_EOL);
    }
}

try {
    if ($argc !== 3 || !in_array($argv[1], ['create', 'reset'], true)) {
        throw new DomainException('Uso: php bin/admin-account.php create|reset usuario');
    }
    $username = adminUsername($argv[2]);
    $terminal = @fopen('/dev/tty', 'r+');
    if ($terminal === false) {
        throw new RuntimeException('Ejecuta el comando en una terminal SSH interactiva.');
    }
    $password = readPassword($terminal, 'Contraseña: ');
    if ($password !== readPassword($terminal, 'Repite la contraseña: ')) {
        throw new DomainException('Las contraseñas no coinciden.');
    }
    $hash = adminPasswordHash($password);
    unset($password);
    $db = db();
    $db->beginTransaction();
    setupPrincipal($db, $argv[1], $username, $hash);
    $db->commit();
    echo "Administrador principal configurado.\n";
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
