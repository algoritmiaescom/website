<?php
declare(strict_types=1);

function input(string $field): string
{
    $value = $_POST[$field] ?? '';
    if (!is_string($value)) {
        throw new DomainException('Campo inválido.');
    }
    return trim($value);
}

function inputInt(string $field, int $min, int $max): int
{
    $value = filter_var(input($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($value === false) {
        throw new DomainException('Número fuera de rango.');
    }
    return $value;
}

function inputDate(string $field): ?int
{
    $value = input($field);
    if ($value === '') {
        return null;
    }
    $format = strlen($value) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
    $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('America/Mexico_City'));
    if (!$date || $date->format($format) !== $value || $date->getTimestamp() < 0) {
        throw new DomainException('Fecha inválida.');
    }
    return $date->getTimestamp();
}

function seasonFields(): array
{
    $name = input('name');
    $start = inputDate('starts_at');
    $end = inputDate('ends_at');
    if ($name === '' || strlen($name) > 120) {
        throw new DomainException('Escribe un nombre de temporada de hasta 120 caracteres.');
    }
    if ($start === null) {
        throw new DomainException('Indica cuándo empieza la temporada.');
    }
    if ($end !== null && $end < $start) {
        throw new DomainException('El cierre debe ser igual o posterior al inicio de la temporada.');
    }
    return [$name, $start, $end];
}

function createSeason(PDO $db): int
{
    $slug = input('slug');
    if (!preg_match('/^[a-z0-9_-]{2,64}$/D', $slug)) {
        throw new DomainException('Identificador inválido.');
    }
    query($db, 'INSERT INTO seasons (slug,name,starts_at,ends_at) VALUES (?,?,?,?)', [$slug, ...seasonFields()]);
    return (int) $db->lastInsertId();
}

function seasonSettings(): array
{
    [$name, $start, $end] = seasonFields();
    return ['name' => $name, 'starts_at' => $start, 'ends_at' => $end, 'rule_from' => inputDate('rule_from')];
}

function simulateSeasonRule(PDO $db, int $season, array $settings): array
{
    $preview = ['breaches' => [], 'pending' => 0];
    if ($settings['rule_from'] === null) {
        return $preview;
    }

    $rounds = rounds($db, $season);
    $at = time();
    foreach (members($db, $season) as $member) {
        if ($member['joined_at'] === null || $member['breached_at'] !== null) {
            continue;
        }
        $deadline = rankedDeadline($member, rankMember($member, $rounds, $at), $settings, $at);
        if ($deadline !== null && $deadline['pending']) {
            $preview['pending']++;
        }
        if ($deadline !== null && $deadline['breached']) {
            $preview['breaches'][$member['handle']] = $deadline;
        }
    }
    return $preview;
}

function roundFields(): array
{
    $first = inputInt('first_id', 1, 4294967295);
    $second = input('second_id') === '' ? null : inputInt('second_id', 1, 4294967295);
    if ($first === $second) {
        throw new DomainException('Los IDs de la ronda deben ser distintos.');
    }
    return [
        'first_id' => $first,
        'second_id' => $second,
        'first_extra' => inputInt('first_extra', 0, 720),
        'second_extra' => $second === null ? 0 : inputInt('second_extra', 0, 720),
    ];
}

function checkRoundIds(PDO $db, int $season, array $fields): void
{
    $ids = [$fields['first_id'], $fields['second_id'] ?? $fields['first_id']];
    $collision = query($db, 'SELECT id FROM rounds WHERE season_id=? AND archived_at IS NULL
        AND (first_id IN (?,?) OR second_id IN (?,?))', [$season, ...$ids, ...$ids])->fetchColumn();
    if ($collision) {
        throw new DomainException('Uno de los IDs ya está en una ronda activa de esta temporada.');
    }
}

function previewRound(PDO $db, int $season, array $fields): array
{
    checkRoundIds($db, $season, $fields);
    $ids = array_values(array_filter([$fields['first_id'], $fields['second_id']]));
    $known = query($db, 'SELECT id,title,starts_at,duration FROM contests
        WHERE id IN (?,?) AND title IS NOT NULL AND starts_at IS NOT NULL AND duration IS NOT NULL',
        [$ids[0], $ids[1] ?? $ids[0]])->fetchAll();
    $contests = array_column($known, null, 'id');
    $missing = array_diff($ids, array_keys($contests));
    if ($missing) {
        try {
            $catalog = codeforces('contest.list', ['gym' => 'false']);
        } catch (RuntimeException $error) {
            throw new DomainException('Codeforces no respondió. Vuelve a intentar la vista previa.', 0, $error);
        }
        foreach ($catalog as $contest) {
            if (in_array($contest['id'], $missing, true) && isset($contest['startTimeSeconds'], $contest['durationSeconds'])) {
                $contests[$contest['id']] = [
                    'id' => $contest['id'], 'title' => $contest['name'],
                    'starts_at' => $contest['startTimeSeconds'], 'duration' => $contest['durationSeconds'],
                ];
            }
        }
    }
    $missing = array_diff($ids, array_keys($contests));
    if ($missing) {
        throw new DomainException('Sin datos de Codeforces para estos IDs: ' . implode(', ', $missing) . '.');
    }
    return array_map(fn ($id) => $contests[$id], $ids);
}

function addReviewedRound(PDO $db, int $season, array $fields, array $contests): int
{
    checkRoundIds($db, $season, $fields);
    foreach ($contests as $contest) {
        query($db, 'INSERT INTO contests (id,title,starts_at,duration) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE title=COALESCE(title,VALUES(title)),
              starts_at=COALESCE(starts_at,VALUES(starts_at)), duration=COALESCE(duration,VALUES(duration))',
            [$contest['id'], $contest['title'], $contest['starts_at'], $contest['duration']]);
    }
    query($db, 'INSERT INTO rounds (season_id,first_id,second_id,first_extra,second_extra) VALUES (?,?,?,?,?)',
        [$season, ...array_values($fields)]);
    return (int) $db->lastInsertId();
}

function editSeason(PDO $db, int $season, string $action): int
{
    switch ($action) {
        case 'save_member':
            $handle = input('handle');
            $whatsapp = input('whatsapp');
            $discord = input('discord');
            if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/D', $handle) ||
                ($whatsapp !== '' && !preg_match('/^\+[1-9][0-9]{6,14}$/D', $whatsapp)) ||
                strlen($discord) > 100) {
                throw new DomainException('Revisa el handle, WhatsApp internacional y usuario de Discord.');
            }
            $values = [$handle, inputDate('joined_at'), $whatsapp ?: null, $discord ?: null];
            if (input('member_id') !== '') {
                $id = inputInt('member_id', 1, PHP_INT_MAX);
                query($db, 'UPDATE members SET handle=?,joined_at=?,whatsapp=?,discord=? WHERE id=? AND season_id=? AND archived_at IS NULL',
                    [...$values, $id, $season]);
                return $id;
            }
            query($db, 'INSERT INTO members (handle,joined_at,whatsapp,discord,season_id) VALUES (?,?,?,?,?)
                ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),
                    joined_at=IF(archived_at IS NOT NULL, VALUES(joined_at), joined_at),
                    whatsapp=IF(archived_at IS NOT NULL, VALUES(whatsapp), whatsapp),
                    discord=IF(archived_at IS NOT NULL, VALUES(discord), discord), archived_at=NULL', [...$values,$season]);
            return (int) $db->lastInsertId();

        case 'archive_member':
            $id = inputInt('member_id', 1, PHP_INT_MAX);
            query($db, 'UPDATE members SET archived_at=? WHERE id=? AND season_id=? AND archived_at IS NULL', [time(), $id, $season]);
            return $id;

        case 'archive_round':
            $id = inputInt('round_id', 1, PHP_INT_MAX);
            query($db, 'UPDATE rounds SET archived_at=? WHERE id=? AND season_id=? AND archived_at IS NULL', [time(), $id, $season]);
            return $id;

    }
    throw new DomainException('Operación inválida.');
}
