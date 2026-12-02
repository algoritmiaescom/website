<?php
declare(strict_types=1);

const DAY = 86400;
const RANKED_PERIOD = 30 * DAY;

function contestExpiry(array $round, string $side): int
{
    return $round[$side . '_start'] + $round[$side . '_duration'] + 7 * DAY
        + 3600 * $round[$side . '_extra'];
}

function contestStatus(array $round, string $side, int $at): array
{
    $start = $round[$side . '_start'];
    $duration = $round[$side . '_duration'];
    if ($start === null || $duration === null) {
        return ['color' => 'green', 'deadline' => null];
    }
    $expires = contestExpiry($round, $side);
    return match (true) {
        $at < $start => ['color' => 'green', 'deadline' => $start],
        $at > $expires => ['color' => 'blue', 'deadline' => $expires],
        default => ['color' => 'pink', 'deadline' => $expires],
    };
}

function rankMember(array $member, array $rounds, int $at): array
{
    $evidence = json_decode($member['evidence'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    $divisions = json_decode($member['divisions'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    $cells = [];
    $liveTimes = [];
    $uncertainFrom = PHP_INT_MAX;
    $joined = $member['joined_at'];
    foreach ($rounds as $round) {
        $division = $divisions[$round['id']] ?? null;
        if ($round['second_id'] !== null && $division === null) {
            $start = $round['first_start'];
            $secondStart = $round['second_start'];
            $future = $start !== null && $secondStart !== null && $at < min($start, $secondStart);
            $cells[] = ['score' => $future ? 0 : null, 'ranked' => 0, 'expired' => false];
            if ($joined !== null && !$future) {
                $possibleStarts = [$start ?? $joined, $secondStart ?? $joined];
                foreach ($possibleStarts as $possibleStart) {
                    if ($possibleStart >= $joined) {
                        $uncertainFrom = min($uncertainFrom, $possibleStart);
                    }
                }
            }
            continue;
        }
        $side = $round['second_id'] !== null && $division === 1 ? 'second' : 'first';
        $id = $round[$side . '_id'];
        $start = $round[$side . '_start'];
        $duration = $round[$side . '_duration'];
        if ($start === null || $duration === null) {
            $cells[] = ['score' => null, 'ranked' => 0, 'expired' => false];
            if ($joined !== null && ($start === null || $start >= $joined)) {
                $uncertainFrom = min($uncertainFrom, $start ?? $joined);
            }
            continue;
        }

        $end = $start + $duration;
        $expires = contestExpiry($round, $side);
        $coverage = $member['checked_at'] !== null && array_key_exists($id, $evidence) && $member['covered_from'] <= $start;
        $done = $ranked = false;
        $firstLive = null;
        foreach ($evidence[$id] ?? [] as $submission) {
            [$time, $type] = $submission;
            if ($time >= $start && $time <= min($expires, $at)) {
                $done = true;
                $ranked = $ranked || $type !== 'VIRTUAL';
                if ($type !== 'VIRTUAL' && $time <= $end) {
                    $firstLive = min($firstLive ?? $time, $time);
                }
            }
        }

        $cell = ['score' => 0, 'ranked' => 0];
        if ($joined !== null && $joined > $expires) {
            $cell['before_join'] = true;
        } elseif ($done) {
            $cell = ['score' => 1, 'ranked' => (int) $ranked];
        } elseif ($at > $expires && ($joined === null || $joined <= $start)) {
            $cell['score'] = $coverage && $member['checked_at'] >= $expires ? -4 : null;
        }
        $cells[] = $cell + ['expired' => $at > $expires];

        if ($joined !== null && $start >= $joined && $start <= $at) {
            if ($firstLive !== null) {
                $liveTimes[] = $firstLive;
            }
            if (!$coverage) {
                $uncertainFrom = min($uncertainFrom, $start);
            } elseif ($firstLive === null && $member['checked_at'] < min($end, $at)) {
                $uncertainFrom = min($uncertainFrom, max($start, $member['checked_at'] + 1));
            }
        }
    }
    sort($liveTimes, SORT_NUMERIC);
    return [
        'cells' => $cells, 'live_times' => $liveTimes, 'uncertain_from' => $uncertainFrom,
        'ordinary' => array_sum(array_column($cells, 'score')),
        'ranked' => array_sum(array_column($cells, 'ranked')),
    ];
}

function rankedDeadline(array $member, array $ranking, array $season, int $at): ?array
{
    $joined = $member['joined_at'];
    $effectiveFrom = $season['rule_from'];
    if ($joined === null || $effectiveFrom === null) {
        return null;
    }

    $through = min($at, $season['ends_at'] ?? $at);
    $credits = 0;
    $deadline = max($effectiveFrom, $joined + RANKED_PERIOD);
    foreach ($ranking['live_times'] as $time) {
        if ($time > min($deadline, $through)) {
            break;
        }
        $credits++;
        $deadline = max($effectiveFrom, $joined + ($credits + 1) * RANKED_PERIOD);
    }

    if ($season['ends_at'] !== null && $deadline > $season['ends_at']) {
        return null;
    }

    $pending = $ranking['uncertain_from'] <= min($deadline, $through);
    return [
        'deadline' => $deadline,
        'credits' => $credits,
        'pending' => $pending,
        'breached' => !$pending && $through >= $deadline,
    ];
}

function recordSeasonSanctions(PDO $db, array $season, int $at): void
{
    $rounds = rounds($db, $season['id']);
    foreach (members($db, $season['id']) as $member) {
        if ($member['breached_at'] !== null) {
            continue;
        }
        $limit = rankedDeadline($member, rankMember($member, $rounds, $at), $season, $at);
        if ($limit !== null && $limit['breached']) {
            query($db, 'INSERT IGNORE INTO sanctions (member_id,breached_at,deadline,credits) VALUES (?,?,?,?)',
                [$member['id'], $limit['deadline'], $limit['deadline'], $limit['credits']]);
        }
    }
}
