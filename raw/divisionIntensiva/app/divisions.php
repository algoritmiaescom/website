<?php
declare(strict_types=1);

function maxRatingAt(array $history, int $cutoff): int
{
    $maximum = 0;
    foreach ($history as $change) {
        if (!is_int($change['ratingUpdateTimeSeconds'] ?? null) ||
            !is_int($change['oldRating'] ?? null) || !is_int($change['newRating'] ?? null)) {
            throw new RuntimeException('Codeforces devolvió un cambio de rating incompleto.');
        }
        if ($change['ratingUpdateTimeSeconds'] <= $cutoff) {
            $maximum = max($maximum, $change['oldRating'], $change['newRating']);
        }
    }
    return $maximum;
}

function syncDivisions(PDO $db, int $at): bool
{
    $pending = query($db, 'SELECT m.id AS member_id, m.handle, r.id AS round_id,
            LEAST(a.starts_at,b.starts_at) AS cutoff_at
        FROM rounds r
        JOIN contests a ON a.id=r.first_id
        JOIN contests b ON b.id=r.second_id
        JOIN members m ON m.season_id=r.season_id AND m.archived_at IS NULL
        LEFT JOIN round_divisions d ON d.round_id=r.id AND d.member_id=m.id
        WHERE r.archived_at IS NULL AND d.member_id IS NULL AND LEAST(a.starts_at,b.starts_at)<=?
        ORDER BY m.handle,r.id', [$at])->fetchAll();

    $histories = [];
    $complete = true;
    foreach ($pending as $row) {
        $handle = strtolower($row['handle']);
        if (!array_key_exists($handle, $histories)) {
            try {
                $histories[$handle] = codeforces('user.rating', ['handle' => $row['handle']]);
            } catch (RuntimeException $error) {
                $histories[$handle] = null;
                $complete = false;
                fwrite(STDERR, $row['handle'] . ': ' . $error->getMessage() . PHP_EOL);
            }
        }
        if ($histories[$handle] === null) {
            continue;
        }
        $rating = maxRatingAt($histories[$handle], $row['cutoff_at']);
        query($db, 'INSERT INTO round_divisions (member_id,round_id,division,historical_max_rating,cutoff_at)
            SELECT m.id,r.id,?,?,? FROM members m JOIN rounds r ON r.season_id=m.season_id
            WHERE m.id=? AND r.id=? AND m.handle=? AND m.archived_at IS NULL AND r.archived_at IS NULL
            ON DUPLICATE KEY UPDATE member_id=round_divisions.member_id',
            [$rating >= 1900 ? 1 : 2, $rating, $row['cutoff_at'], $row['member_id'], $row['round_id'], $row['handle']]);
    }
    return $complete;
}
