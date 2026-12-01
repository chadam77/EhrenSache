<?php
/**
 * Gruppenabstimmungen
 * Lizenz: AGPL-3.0, siehe LICENSE.
 */
declare(strict_types=1);

require_once __DIR__ . '/../helpers/group_history.php';
require_once __DIR__ . '/../helpers/member_activity.php';
require_once __DIR__ . '/../helpers/groups.php';
require_once __DIR__ . '/../helpers/utils.php';

const GROUP_POLL_TIMEZONE = 'Europe/Berlin';
const GROUP_POLL_MAX_OPTIONS = 50;
const GROUP_POLL_MATCH_ERROR = 'Deine Angaben konnten keinem Mitglied eindeutig zugeordnet werden. Bitte wende dich an den Admin.';

function groupPollResponse(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function groupPollError(int $status, string $message): void
{
    groupPollResponse($status, ['success' => false, 'message' => $message]);
}

function groupPollBody(): ?array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($type !== 'application/json') {
        return null;
    }

    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if ($raw === false || strlen($raw) > 16384) {
        return null;
    }

    $data = json_decode($raw, true, 16);
    return is_array($data) ? $data : null;
}

function groupPollValidDate($date): bool
{
    return is_string($date) && preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
        && (int) $parts[1] <= 9998 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
}

function groupPollTime($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_string($value) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $value)) {
        throw new InvalidArgumentException('Bitte gib Start- und Endzeiten im Format Stunde:Minute an.');
    }
    return $value;
}

function groupPollOptions($input): array
{
    if (!is_array($input) || $input === [] || count($input) > GROUP_POLL_MAX_OPTIONS) {
        throw new InvalidArgumentException('Bitte gib einen bis 50 Terminvorschläge an.');
    }

    $options = [];
    foreach ($input as $option) {
        $date = is_array($option) ? ($option['date'] ?? null) : null;
        if (!groupPollValidDate($date)) {
            throw new InvalidArgumentException('Bitte gib für jeden Vorschlag ein gültiges Datum an.');
        }
        $time = groupPollTime($option['time'] ?? null);
        $endTime = groupPollTime($option['end_time'] ?? null);
        if ($time !== null && $endTime !== null && $endTime < $time) {
            throw new InvalidArgumentException('Die Endzeit darf nicht vor der Startzeit liegen.');
        }

        $normalized = ['date' => $date, 'time' => $time];
        if ($endTime !== null) {
            $normalized['end_time'] = $endTime;
        }
        $key = $date . ' ' . ($time ?? '') . ' ' . ($endTime ?? '');
        if (isset($options[$key])) {
            throw new InvalidArgumentException('Ein Terminvorschlag wurde doppelt eingegeben.');
        }
        $options[$key] = $normalized;
    }

    ksort($options, SORT_STRING);
    return array_values($options);
}

function groupPollLastDate(array $options): string
{
    // Bereits gespeicherte Datumsbereiche behalten ihren ursprünglichen Ablauf.
    return max(array_map(static fn(array $option): string => $option['end_date'] ?? $option['date'], $options));
}

function groupPollExpiry(array $options): DateTimeImmutable
{
    $lastDate = groupPollLastDate($options);
    $midnight = new DateTimeImmutable($lastDate . ' 00:00:00', new DateTimeZone(GROUP_POLL_TIMEZONE));
    return $midnight->modify('+1 day')->setTimezone(new DateTimeZone('UTC'));
}

function groupPollName($name): ?string
{
    if (!is_string($name) || strlen($name) > 400) {
        return null;
    }
    $clean = preg_replace('/[\p{Z}\s]+/u', ' ', $name);
    if ($clean === null || trim($clean) === '') {
        return null;
    }
    return mb_strtolower(trim($clean), 'UTF-8');
}

function groupPollChoices($input, int $optionCount): ?array
{
    if (!is_array($input) || array_values($input) !== $input || count($input) > $optionCount) {
        return null;
    }

    $choices = [];
    foreach ($input as $choice) {
        if (!is_int($choice) || $choice < 0 || $choice >= $optionCount || isset($choices[$choice])) {
            return null;
        }
        $choices[$choice] = $choice;
    }
    return array_values($choices);
}

function groupPollGroupList(PDO $db, string $prefix): array
{
    $groups = $db->query("SELECT group_id AS id, group_name AS name
                          FROM {$prefix}member_groups ORDER BY sort_order, group_name, group_id")
                 ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($groups as &$group) {
        $group['id'] = (int) $group['id'];
    }
    return $groups;
}

function groupPollText(array $data): array
{
    $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
    if ($title === '' || mb_strlen($title, 'UTF-8') > 120) {
        throw new InvalidArgumentException('Bitte gib einen Titel mit höchstens 120 Zeichen an.');
    }
    $description = $data['description'] ?? '';
    if (!is_string($description) || mb_strlen($description, 'UTF-8') > 2000) {
        throw new InvalidArgumentException('Die Beschreibung darf höchstens 2.000 Zeichen lang sein.');
    }
    $description = trim($description);
    return [$title, $description === '' ? null : $description];
}

function groupPollSelectedGroups(PDO $db, string $prefix, $groupIds): array
{
    if (!is_array($groupIds) || $groupIds === [] || array_values($groupIds) !== $groupIds) {
        throw new InvalidArgumentException('Bitte wähle mindestens eine Gruppe aus.');
    }
    $groups = array_values(array_filter(groupPollGroupList($db, $prefix), static function (array $group) use ($groupIds): bool {
        return in_array($group['id'], $groupIds, true);
    }));
    if (count($groups) !== count($groupIds)) {
        throw new InvalidArgumentException('Bitte prüfe die ausgewählten Gruppen.');
    }
    return $groups;
}

function groupPollCreate(PDO $db, string $prefix, array $data): void
{
    [$title, $description] = groupPollText($data);
    $options = groupPollOptions($data['options'] ?? null);
    $expires = groupPollExpiry($options);
    if ($expires <= new DateTimeImmutable('now')) {
        throw new InvalidArgumentException('Der letzte vorgeschlagene Tag ist bereits abgelaufen.');
    }
    $groups = groupPollSelectedGroups($db, $prefix, $data['group_ids'] ?? null);

    $details = [
        'options' => $options,
        'description' => $description,
        'edit_locked' => false,
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'created_by' => getCurrentUserId(),
    ];
    $stmt = $db->prepare("INSERT INTO {$prefix}register_polls (token, title, options_json, groups_json, expires_at)
                          VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([
        bin2hex(random_bytes(32)), $title,
        json_encode($details, JSON_THROW_ON_ERROR), json_encode($groups, JSON_THROW_ON_ERROR),
        $expires->format('Y-m-d H:i:s')
    ]);
    groupPollResponse(201, ['success' => true, 'id' => (int) $db->lastInsertId()]);
}

/** Ältere Abstimmungen speichern die Vorschläge direkt als Liste. */
function groupPollDetails(string $json): array
{
    $details = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    return isset($details['options'])
        ? $details
        : ['options' => $details, 'description' => null, 'edit_locked' => false];
}

function groupPollRevision(array $poll, array $details): string
{
    return hash('sha256', json_encode([
        $poll['title'], $details['description'], $details['options'], $poll['groups_json']
    ], JSON_THROW_ON_ERROR));
}

function groupPollUpdate(PDO $db, string $prefix, int $pollId, array $data): void
{
    [$title, $description] = groupPollText($data);
    $options = groupPollOptions($data['options'] ?? null);
    $groupIds = $data['group_ids'] ?? null;
    if (!is_array($groupIds) || array_values($groupIds) !== $groupIds) {
        throw new InvalidArgumentException('Bitte wähle mindestens eine Gruppe aus.');
    }

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT title, options_json, groups_json
                              FROM {$prefix}register_polls WHERE poll_id = ? FOR UPDATE");
        $stmt->execute([$pollId]);
        $poll = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$poll) {
            groupPollError(404, 'Diese Abstimmung wurde nicht gefunden.');
            return;
        }
        $details = groupPollDetails($poll['options_json']);
        $votes = $db->prepare("SELECT 1 FROM {$prefix}register_poll_votes WHERE poll_id = ? LIMIT 1");
        $votes->execute([$pollId]);
        if ($details['edit_locked'] || $votes->fetchColumn() !== false) {
            groupPollError(409, 'Sobald eine Rückmeldung vorliegt, ist diese Abstimmung für Änderungen gesperrt.');
            return;
        }
        if (($data['revision'] ?? null) !== groupPollRevision($poll, $details)) {
            groupPollError(409, 'Die Abstimmung wurde inzwischen geändert. Bitte öffne die Bearbeitung erneut.');
            return;
        }

        $oldGroups = json_decode($poll['groups_json'], true, 16, JSON_THROW_ON_ERROR);
        $oldIds = array_column($oldGroups, 'id');
        sort($oldIds);
        sort($groupIds);
        $groups = $oldIds === $groupIds ? $oldGroups : groupPollSelectedGroups($db, $prefix, $groupIds);
        $expires = groupPollExpiry($options);

        $details['options'] = $options;
        $details['description'] = $description;
        $stmt = $db->prepare("UPDATE {$prefix}register_polls
                              SET title = ?, options_json = ?, groups_json = ?, expires_at = ?
                              WHERE poll_id = ?");
        $stmt->execute([
            $title, json_encode($details, JSON_THROW_ON_ERROR),
            json_encode($groups, JSON_THROW_ON_ERROR), $expires->format('Y-m-d H:i:s'), $pollId
        ]);
        $db->commit();
        groupPollResponse(200, ['success' => true, 'id' => $pollId]);
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

function groupPollResults(PDO $db, string $prefix, int $pollId): void
{
    $stmt = $db->prepare("SELECT p.title, p.token, p.options_json, p.groups_json,
                                 p.expires_at <= UTC_TIMESTAMP() AS expired, v.group_id, v.choices_json,
                                 m.name, m.surname
                          FROM {$prefix}register_polls p
                          LEFT JOIN {$prefix}register_poll_votes v ON v.poll_id = p.poll_id
                          LEFT JOIN {$prefix}members m ON m.member_id = v.member_id
                          WHERE p.poll_id = ?
                          ORDER BY m.surname, m.name, m.member_id");
    $stmt->execute([$pollId]);
    $poll = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$poll) {
        groupPollError(404, 'Diese Abstimmung wurde nicht gefunden.');
        return;
    }
    $details = groupPollDetails($poll['options_json']);
    $options = $details['options'];
    $groups = array_column(json_decode($poll['groups_json'], true, 16, JSON_THROW_ON_ERROR), null, 'id');
    foreach ($groups as &$group) {
        $group['answered'] = 0;
        $group['counts'] = array_fill(0, count($options), 0);
        $group['responses'] = [];
    }
    unset($group);

    $vote = $poll;
    while ($vote && $vote['group_id'] !== null) {
        $groupId = (int) $vote['group_id'];
        if (isset($groups[$groupId])) {
            $groups[$groupId]['answered']++;
            $choices = json_decode($vote['choices_json'], true, 16, JSON_THROW_ON_ERROR);
            $name = trim(($vote['name'] ?? '') . ' ' . ($vote['surname'] ?? ''));
            if ($name !== '') {
                $groups[$groupId]['responses'][] = ['name' => $name, 'choices' => $choices];
            }
            foreach ($choices as $choice) {
                $groups[$groupId]['counts'][$choice]++;
            }
        }
        $vote = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    groupPollResponse(200, ['success' => true, 'data' => [
        'id' => $pollId, 'title' => $poll['title'], 'token' => $poll['token'],
        'description' => $details['description'], 'revision' => groupPollRevision($poll, $details),
        'expired' => (bool) $poll['expired'], 'last_date' => groupPollLastDate($options),
        'edit_locked' => $details['edit_locked'] || $poll['group_id'] !== null,
        'options' => $options, 'groups' => array_values($groups)
    ]]);
}

function handleGroupPolls(PDO $db, $database, string $method, bool $isTokenAuth): void
{
    if ($isTokenAuth) {
        groupPollError(403, 'Bitte melde dich im Dashboard an.');
        return;
    }
    requireAdminOrManager();
    $prefix = $database->table('');

    try {
        if ($method === 'DELETE') {
            $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) {
                groupPollError(400, 'Ungültige Abstimmung.');
                return;
            }
            $stmt = $db->prepare("DELETE FROM {$prefix}register_polls WHERE poll_id = ?");
            $stmt->execute([$id]);
            if ($stmt->rowCount() !== 1) {
                groupPollError(404, 'Diese Abstimmung wurde nicht gefunden.');
                return;
            }
            groupPollResponse(200, ['success' => true]);
            return;
        }
        if (in_array($method, ['POST', 'PUT'], true)) {
            $data = groupPollBody();
            if ($data === null) {
                groupPollError(400, 'Ungültige Eingabe.');
                return;
            }
            if ($method === 'POST') {
                groupPollCreate($db, $prefix, $data);
                return;
            }
            $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) {
                groupPollError(400, 'Ungültige Abstimmung.');
                return;
            }
            groupPollUpdate($db, $prefix, $id, $data);
            return;
        }
        if ($method !== 'GET') {
            header('Allow: GET, POST, PUT, DELETE');
            groupPollError(405, 'Diese Methode ist nicht verfügbar.');
            return;
        }
        if (isset($_GET['id'])) {
            $id = filter_var($_GET['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) {
                groupPollError(400, 'Ungültige Abstimmung.');
                return;
            }
            groupPollResults($db, $prefix, $id);
            return;
        }
        $polls = $db->query("SELECT p.poll_id AS id, p.title, p.expires_at <= UTC_TIMESTAMP() AS expired,
                                    JSON_UNQUOTE(JSON_EXTRACT(p.options_json, '$.created_at')) AS created_at,
                                    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', m.name, m.surname)), ''),
                                             NULLIF(TRIM(u.name), ''), u.email) AS creator_name,
                                    COALESCE(v.response_count, 0) AS response_count,
                                    (COALESCE(JSON_UNQUOTE(JSON_EXTRACT(p.options_json, '$.edit_locked')), 'false') = 'true'
                                     OR COALESCE(v.response_count, 0) > 0) AS edit_locked
                             FROM {$prefix}register_polls p
                             LEFT JOIN {$prefix}users u
                                 ON u.user_id = CAST(JSON_UNQUOTE(JSON_EXTRACT(p.options_json, '$.created_by')) AS UNSIGNED)
                             LEFT JOIN {$prefix}members m ON m.member_id = u.member_id
                             LEFT JOIN (
                                 SELECT poll_id, COUNT(*) AS response_count
                                 FROM {$prefix}register_poll_votes
                                 GROUP BY poll_id
                             ) v ON v.poll_id = p.poll_id
                             ORDER BY created_at DESC, p.poll_id DESC")->fetchAll(PDO::FETCH_ASSOC);
        groupPollResponse(200, ['success' => true, 'data' => [
            'groups' => groupPollGroupList($db, $prefix), 'polls' => $polls
        ]]);
    } catch (InvalidArgumentException $exception) {
        groupPollError(400, $exception->getMessage());
    } catch (Throwable $exception) {
        error_log('Gruppenabstimmungen: ' . $exception->getMessage());
        groupPollError(500, 'Die Abstimmung konnte nicht verarbeitet werden.');
    }
}

function groupPollFindMember(PDO $db, $database, int $groupId, string $firstName, string $lastName): ?int
{
    $prefix = $database->table('');
    $today = new DateTimeImmutable('now', new DateTimeZone(GROUP_POLL_TIMEZONE));
    $dateSql = $db->quote($today->format('Y-m-d'));
    $assignments = groupAssignmentsSql($database);
    $groupActive = groupAssignmentActiveOn('ga', $dateSql);
    $memberActive = getMemberActivityWhere('m', $dateSql, false, $database);
    $stmt = $db->prepare("SELECT DISTINCT m.member_id, m.name, m.surname
                          FROM {$prefix}members m
                          JOIN {$assignments} ga ON ga.member_id = m.member_id
                          WHERE ga.group_id = ? AND {$groupActive} AND {$memberActive}");
    $stmt->execute([$groupId]);

    $memberId = null;
    while ($member = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (groupPollName($member['name']) === $firstName && groupPollName($member['surname']) === $lastName) {
            if ($memberId !== null) {
                return null;
            }
            $memberId = (int) $member['member_id'];
        }
    }
    return $memberId;
}

function groupPollSubmitVote(PDO $db, $database, array $poll, array $details, array $groups, array $data): void
{
    $choices = groupPollChoices($data['choices'] ?? null, count($details['options']));
    if ($choices === null) {
        groupPollError(400, 'Bitte prüfe deine Terminauswahl.');
        return;
    }
    $groupId = $data['group_id'] ?? null;
    $firstName = groupPollName($data['first_name'] ?? null);
    $lastName = groupPollName($data['last_name'] ?? null);
    if (!is_int($groupId) || !in_array($groupId, array_column($groups, 'id'), true)
        || $firstName === null || $lastName === null) {
        groupPollError(422, GROUP_POLL_MATCH_ERROR);
        return;
    }
    $memberId = groupPollFindMember($db, $database, $groupId, $firstName, $lastName);
    if ($memberId === null) {
        groupPollError(422, GROUP_POLL_MATCH_ERROR);
        return;
    }

    $prefix = $database->table('');
    $stmt = $db->prepare("INSERT INTO {$prefix}register_poll_votes (poll_id, member_id, group_id, choices_json)
                          SELECT poll_id, ?, ?, ? FROM {$prefix}register_polls
                          WHERE poll_id = ? AND expires_at > UTC_TIMESTAMP()");
    try {
        $stmt->execute([$memberId, $groupId, json_encode($choices, JSON_THROW_ON_ERROR), $poll['poll_id']]);
    } catch (PDOException $exception) {
        if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
            groupPollError(409, 'Für dieses Mitglied liegt bereits eine Stimme vor. Bei Fragen wende dich bitte an den Admin.');
            return;
        }
        throw $exception;
    }
    if ($stmt->rowCount() !== 1) {
        groupPollError(410, 'Diese Abstimmung ist beendet.');
        return;
    }
    if (!$details['edit_locked']) {
        $details['edit_locked'] = true;
        $stmt = $db->prepare("UPDATE {$prefix}register_polls SET options_json = ? WHERE poll_id = ?");
        $stmt->execute([json_encode($details, JSON_THROW_ON_ERROR), $poll['poll_id']]);
    }
    $db->commit();
    groupPollResponse(201, ['success' => true]);
}

function handlePublicGroupPoll(PDO $db, $database, string $method): void
{
    header('Cache-Control: no-store');
    if ($method !== 'POST') {
        header('Allow: POST');
        groupPollError(405, 'Diese Methode ist nicht verfügbar.');
        return;
    }
    $data = groupPollBody();
    $token = $data['token'] ?? null;
    $action = $data['action'] ?? null;
    if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/D', $token)) {
        groupPollError(404, 'Dieser Abstimmungslink ist ungültig.');
        return;
    }
    if (!in_array($action, ['read', 'vote'], true)) {
        groupPollError(400, 'Ungültige Anfrage.');
        return;
    }

    $prefix = $database->table('');
    try {
        if ($action === 'vote') {
            $limit = new RateLimiter($db, $database);
            if (!$limit->check(currentClientIp(), 'group_poll_vote', 100, 60)) {
                header('Retry-After: 60');
                groupPollError(429, 'Zu viele Anfragen. Bitte versuche es in einer Minute erneut.');
                return;
            }
        }
        // Bearbeitung und Teilnahme dürfen dieselben Optionspositionen nie gleichzeitig ändern.
        $lock = '';
        if ($action === 'vote') {
            $db->beginTransaction();
            $lock = ' FOR UPDATE';
        }
        $stmt = $db->prepare("SELECT poll_id, title, options_json, groups_json,
                                     expires_at <= UTC_TIMESTAMP() AS expired
                              FROM {$prefix}register_polls WHERE token = ?{$lock}");
        $stmt->execute([$token]);
        $poll = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$poll) {
            groupPollError(404, 'Dieser Abstimmungslink ist ungültig.');
            return;
        }
        if ($poll['expired']) {
            groupPollError(410, 'Diese Abstimmung ist beendet.');
            return;
        }
        $details = groupPollDetails($poll['options_json']);
        $groups = json_decode($poll['groups_json'], true, 16, JSON_THROW_ON_ERROR);
        if ($action === 'vote') {
            if (($data['revision'] ?? null) !== groupPollRevision($poll, $details)) {
                groupPollResponse(409, [
                    'success' => false, 'reload' => true,
                    'message' => 'Die Abstimmung wurde geändert. Bitte lade die Seite neu und wähle erneut.'
                ]);
                return;
            }
            groupPollSubmitVote($db, $database, $poll, $details, $groups, $data);
            return;
        }
        groupPollResponse(200, ['success' => true, 'data' => [
            'title' => $poll['title'], 'description' => $details['description'],
            'revision' => groupPollRevision($poll, $details), 'options' => $details['options'], 'groups' => $groups,
            'group_label' => groupSubgroupLabel(systemSetting($db, $database, 'subgroup_label', ''))
        ]]);
    } catch (Throwable $exception) {
        error_log('Teilnahme an Gruppenabstimmung: ' . $exception->getMessage());
        groupPollError(500, 'Die Abstimmung konnte nicht verarbeitet werden.');
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}
