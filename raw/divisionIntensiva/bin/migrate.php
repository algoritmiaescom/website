<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

$db = db();
foreach (explode(';', file_get_contents(dirname(__DIR__) . '/app/schema.sql')) as $sql) {
    if (trim($sql) !== '') {
        $db->exec($sql);
    }
}
$db->exec('ALTER TABLE seasons ADD COLUMN IF NOT EXISTS starts_at BIGINT UNSIGNED NULL AFTER name');
$legacyRoundRequired = $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='sanctions' AND COLUMN_NAME='round_id'")->fetchColumn();
if ($legacyRoundRequired === 'NO') {
    $db->exec('ALTER TABLE sanctions MODIFY COLUMN round_id INT UNSIGNED NULL');
}
$db->beginTransaction();
$import = query($db, "INSERT IGNORE INTO migrations (name) VALUES ('legacy_seasons')")->rowCount();
if ($import) {
    $legacy = json_decode(file_get_contents(dirname(__DIR__) . '/app/legacy.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($legacy as $season) {
        query($db, 'INSERT INTO seasons (slug,name) VALUES (?,?)', [$season['slug'], $season['name']]);
        $id = (int) $db->lastInsertId();
        foreach ($season['members'] as $handle => $joined) {
            query($db, 'INSERT INTO members (season_id,handle,joined_at) VALUES (?,?,?)', [$id,$handle,$joined]);
        }
        foreach ($season['rounds'] as $round) {
            foreach ($round['ids'] as $contest) {
                query($db, 'INSERT IGNORE INTO contests (id) VALUES (?)', [$contest]);
            }
            query($db, 'INSERT INTO rounds (season_id,first_id,second_id,first_extra) VALUES (?,?,?,?)',
                [$id,$round['ids'][0],$round['ids'][1] ?? null,$round['extra']]);
        }
    }
}
$seedDates = query($db, "INSERT IGNORE INTO migrations (name) VALUES ('legacy_season_dates')")->rowCount();
if ($seedDates) {
    $zone = new DateTimeZone('America/Mexico_City');
    $firstStart = (new DateTimeImmutable('2026-08-01 00:00:00', $zone))->getTimestamp();
    $secondStart = $db->query(
        "SELECT MIN(m.joined_at) FROM members m JOIN seasons s ON s.id=m.season_id
         WHERE s.slug='temporada_02'"
    )->fetchColumn();
    if ($secondStart === null) {
        throw new RuntimeException('Falta la fecha de ingreso más temprana de la temporada 02.');
    }
    $firstEnd = (new DateTimeImmutable('@' . $secondStart))->setTimezone($zone)->modify('-2 days')->getTimestamp();
    query($db, "UPDATE seasons SET starts_at=?, ends_at=? WHERE slug='temporada_01'", [$firstStart, $firstEnd]);
    query($db, "UPDATE seasons SET starts_at=? WHERE slug='temporada_02'", [$secondStart]);
}
$db->commit();
echo "Migración completa.\n";
