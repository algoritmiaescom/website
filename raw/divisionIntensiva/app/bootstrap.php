<?php
declare(strict_types=1);

function config(): array
{
    $file = getenv('DIVISION_CONFIG') ?: dirname(__DIR__, 3) . '/.divisionintensiva/config.php';
    if (!is_readable($file)) {
        throw new RuntimeException('Falta la configuración privada de División Intensiva.');
    }
    return require $file;
}

function db(): PDO
{
    $config = config();
    return new PDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function query(PDO $db, string $sql, array $params = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function h(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function localDate(int $timestamp): string
{
    return (new DateTimeImmutable('@' . $timestamp))
        ->setTimezone(new DateTimeZone('America/Mexico_City'))->format('d/m/Y H:i');
}

function rounds(PDO $db, int $season): array
{
    return query($db, 'SELECT r.*, a.title AS first_title, a.starts_at AS first_start,
        a.duration AS first_duration, b.title AS second_title, b.starts_at AS second_start,
        b.duration AS second_duration,
        COALESCE(LEAST(a.starts_at,b.starts_at),a.starts_at,b.starts_at) AS round_start
        FROM rounds r JOIN contests a ON a.id=r.first_id
        LEFT JOIN contests b ON b.id=r.second_id WHERE r.season_id=? AND r.archived_at IS NULL
        ORDER BY round_start IS NULL, round_start, r.id', [$season])->fetchAll();
}

function members(PDO $db, int $season): array
{
    return query($db, 'SELECT m.id,m.handle,m.joined_at,p.rating,p.max_rating,p.covered_from,
        p.checked_at,p.evidence,s.breached_at,s.deadline,s.credits,s.round_id,
        (SELECT JSON_OBJECTAGG(d.round_id,d.division) FROM round_divisions d WHERE d.member_id=m.id) AS divisions
        FROM members m LEFT JOIN profiles p ON p.handle=m.handle
        LEFT JOIN sanctions s ON s.member_id=m.id
        WHERE m.season_id=? AND m.archived_at IS NULL ORDER BY m.id', [$season])->fetchAll();
}
