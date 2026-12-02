<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/scoring.php';
require dirname(__DIR__) . '/app/divisions.php';
require dirname(__DIR__) . '/app/codeforces.php';

$db = db();
if (!(int) $db->query("SELECT GET_LOCK('divisionintensiva_sync', 0)")->fetchColumn()) {
    exit;
}
$at = time();
$ids = array_fill_keys($db->query('SELECT first_id FROM rounds WHERE archived_at IS NULL
    UNION SELECT second_id FROM rounds WHERE archived_at IS NULL AND second_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN), []);
$failed = false;
if ($ids) {
    try {
        foreach (codeforces('contest.list', ['gym' => 'false']) as $contest) {
            if (isset($ids[$contest['id']], $contest['startTimeSeconds'], $contest['durationSeconds'])) {
                query($db, 'UPDATE contests SET title=?,starts_at=?,duration=? WHERE id=?',
                    [$contest['name'], $contest['startTimeSeconds'], $contest['durationSeconds'], $contest['id']]);
            }
        }
    } catch (RuntimeException $error) {
        $failed = true;
        fwrite(STDERR, $error->getMessage() . PHP_EOL);
    }
    $failed = !syncDivisions($db, $at) || $failed;
}
if (in_array('--divisions-only', $argv, true)) {
    exit($failed ? 1 : 0);
}

$oldest = $ids ? query($db, 'SELECT MIN(starts_at) FROM contests WHERE id IN (' .
    implode(',', array_fill(0, count($ids), '?')) . ')', array_keys($ids))->fetchColumn() : null;
$handles = $oldest === null ? [] : $db->query('SELECT DISTINCT handle FROM members WHERE archived_at IS NULL')
    ->fetchAll(PDO::FETCH_COLUMN);
foreach ($handles as $handle) {
    try {
        $profile = codeforces('user.info', ['handles' => $handle])[0];
        $evidence = $ids;
        $count = 1000;
        for ($from = 1; ; $from += $count) {
            $page = codeforces('user.status', ['handle' => $handle, 'from' => $from, 'count' => $count]);
            foreach ($page as $submission) {
                $id = $submission['contestId'] ?? null;
                $type = $submission['author']['participantType'] ?? null;
                $time = $submission['creationTimeSeconds'];
                if (isset($ids[$id]) && $time >= $oldest && $time <= $at &&
                    in_array($type, ['CONTESTANT', 'OUT_OF_COMPETITION', 'VIRTUAL'], true)) {
                    $evidence[$id][$submission['id']] = [$time, $type];
                }
            }
            if (count($page) < $count || end($page)['creationTimeSeconds'] < $oldest) {
                break;
            }
        }
        query($db, 'INSERT INTO profiles (handle,rating,max_rating,covered_from,checked_at,evidence)
            VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE rating=VALUES(rating),max_rating=VALUES(max_rating),
            covered_from=VALUES(covered_from),checked_at=VALUES(checked_at),evidence=VALUES(evidence)',
            [$handle, $profile['rating'] ?? null, $profile['maxRating'] ?? null, $oldest, $at,
                json_encode($evidence, JSON_THROW_ON_ERROR)]);
    } catch (Throwable $error) {
        $failed = true;
        fwrite(STDERR, "$handle: " . $error->getMessage() . PHP_EOL);
    }
}

$db->beginTransaction();
foreach ($db->query('SELECT * FROM seasons WHERE rule_from IS NOT NULL FOR UPDATE')->fetchAll() as $season) {
    recordSeasonSanctions($db, $season, $at);
}
$db->commit();
exit($failed ? 1 : 0);
