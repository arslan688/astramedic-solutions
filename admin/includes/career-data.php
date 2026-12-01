<?php
/** Database and validation helpers for AstraMedic Careers Management. */
declare(strict_types=1);

function careerStatuses(): array
{
    return [
        'new' => 'New',
        'reviewing' => 'Reviewing',
        'shortlisted' => 'Shortlisted',
        'rejected' => 'Rejected',
        'hired' => 'Hired',
    ];
}

function careerFilterInput(array $input): array
{
    $q = $input['q'] ?? '';
    $status = $input['status'] ?? '';
    $position = $input['position'] ?? '';
    $page = $input['page'] ?? 1;

    $q = is_string($q) ? trim($q) : '';
    $q = strlen($q) <= 120 ? $q : '';
    $status = is_string($status) && isset(careerStatuses()[$status]) ? $status : '';
    $position = is_string($position) && strlen($position) <= 150 ? trim($position) : '';
    if (!is_string($page) && !is_int($page)) {
        $page = false;
    } else {
        $page = filter_var($page, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1000000],
        ]);
    }
    return [
        'q' => $q,
        'status' => $status,
        'position' => $position,
        'page' => $page === false ? 1 : (int) $page,
    ];
}

function careerPositions(PDO $db): array
{
    return $db->query(
        "SELECT DISTINCT position_applied FROM career_applications
         WHERE position_applied IS NOT NULL AND position_applied <> ''
         ORDER BY position_applied ASC"
    )->fetchAll(PDO::FETCH_COLUMN);
}

function careerSearchWhere(array $filters): array
{
    $conditions = [];
    $params = [];
    if ($filters['status'] !== '') {
        $conditions[] = 'status = :filter_status';
        $params[':filter_status'] = $filters['status'];
    }
    if ($filters['position'] !== '') {
        $conditions[] = 'position_applied = :filter_position';
        $params[':filter_position'] = $filters['position'];
    }
    if ($filters['q'] !== '') {
        // ESCAPE ! makes %, _, and ! literal in visitor-supplied search text.
        $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']) . '%';
        $search = [
            "full_name LIKE :q_name ESCAPE '!'",
            "email LIKE :q_email ESCAPE '!'",
            "phone LIKE :q_phone ESCAPE '!'",
            "position_applied LIKE :q_position ESCAPE '!'",
        ];
        foreach ([':q_name', ':q_email', ':q_phone', ':q_position'] as $key) {
            $params[$key] = $term;
        }
        if (ctype_digit($filters['q']) && strlen($filters['q']) <= 18) {
            $search[] = 'id = :q_id';
            $params[':q_id'] = (int) $filters['q'];
        }
        $conditions[] = '(' . implode(' OR ', $search) . ')';
    }
    return [$conditions ? ' WHERE ' . implode(' AND ', $conditions) : '', $params];
}

function careerListing(PDO $db, array $filters, int $perPage = 20): array
{
    [$where, $params] = careerSearchWhere($filters);
    $count = $db->prepare('SELECT COUNT(*) FROM career_applications' . $where);
    foreach ($params as $key => $value) {
        $count->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $count->execute();
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($filters['page'], $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $db->prepare(
        'SELECT id, full_name, email, phone, position_applied, status,
                cv_stored_name, created_at, updated_at
         FROM career_applications' . $where .
        ' ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    return [
        'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'from' => $total ? $offset + 1 : 0,
        'to' => min($offset + $perPage, $total),
    ];
}

function careerListUrl(array $filters, int $page = 1): string
{
    $args = [];
    foreach (['q', 'status', 'position'] as $key) {
        if ($filters[$key] !== '') {
            $args[$key] = $filters[$key];
        }
    }
    if ($page > 1) {
        $args['page'] = $page;
    }
    return '/admin/applications.php' . ($args
        ? '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986) : '');
}

function careerFind(PDO $db, int $id): ?array
{
    $stmt = $db->prepare(
        'SELECT id, full_name, email, phone, position_applied, cover_letter,
                extra_fields, cv_original_name, cv_stored_name, cv_storage_path,
                cv_mime_type, cv_file_size, status, admin_notes,
                created_at, updated_at
         FROM career_applications WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function careerSnapshot(string $status, ?string $notes): string
{
    // Hash the actual field values; DATETIME updated_at has only second precision.
    return hash('sha256', $status . "\0" . ($notes ?? ''));
}

function careerExtraFields(array $application): array
{
    $raw = $application['extra_fields'] ?? null;
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    try {
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        error_log('Invalid JSON for career application #' . (int) $application['id']);
        return [['key' => 'unknown', 'label' => 'Additional information', 'value' => 'Unable to display stored data.', 'url' => false]];
    }
    if (!is_array($data)) {
        return [];
    }
    $labels = [
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'address' => 'Residential address',
        'portfolio' => 'Portfolio / LinkedIn',
        'profession' => 'Current profession',
        'education' => 'Education',
        'experience' => 'Experience',
    ];
    $result = [];
    foreach ($data as $key => $value) {
        $key = (string) $key;
        $label = $labels[$key] ?? ucwords(str_replace('_', ' ', $key));
        if (is_scalar($value) || $value === null) {
            $display = $value === null ? '—' : (is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value);
        } else {
            $display = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $isUrl = $key === 'portfolio'
            && filter_var($display, FILTER_VALIDATE_URL)
            && in_array(strtolower((string) parse_url($display, PHP_URL_SCHEME)), ['http', 'https'], true);
        $result[] = ['key' => $key, 'label' => $label, 'value' => $display, 'url' => (bool) $isUrl];
    }
    return $result;
}

function careerAudit(PDO $db, array $actor, int $id, string $action, array $details): void
{
    // Audit metadata only: never include CV bytes, applicant contact data, or full notes.
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $agent = is_string($agent) ? preg_replace('/[^\x20-\x7E]/', '', substr($agent, 0, 500)) : '';
    $stmt = $db->prepare(
        'INSERT INTO admin_activity_logs
            (admin_user_id, actor_name, action, entity_type, entity_id,
             details, ip_address, user_agent)
         VALUES (:actor_id, :actor_name, :action, :entity_type, :entity_id,
                 :details, :ip, :agent)'
    );
    $stmt->execute([
        ':actor_id' => (int) $actor['id'],
        ':actor_name' => (string) $actor['full_name'],
        ':action' => $action,
        ':entity_type' => 'career_application',
        ':entity_id' => $id,
        ':details' => json_encode($details, JSON_THROW_ON_ERROR),
        ':ip' => adminRequestIp(),
        ':agent' => $agent,
    ]);
}

function careerSaveChanges(PDO $db, array $actor, int $id, array $post): string
{
    $status = $post['status'] ?? null;
    $notes = $post['admin_notes'] ?? null;
    $snapshot = $post['snapshot'] ?? null;
    if (!is_string($status) || !isset(careerStatuses()[$status])) {
        throw new InvalidArgumentException('Choose a valid application status.');
    }
    if (!is_string($notes) || strlen($notes) > 12000) {
        throw new InvalidArgumentException('Notes must be no longer than 12,000 bytes.');
    }
    if (!is_string($snapshot) || !preg_match('/^[a-f0-9]{64}$/D', $snapshot)) {
        throw new InvalidArgumentException('The edit form is invalid. Reload the application.');
    }
    $notes = trim(str_replace(["\r\n", "\r"], "\n", $notes));
    $notes = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $notes);
    $newNotes = $notes === '' ? null : $notes;

    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'SELECT status, admin_notes FROM career_applications WHERE id = :id FOR UPDATE'
        );
        $stmt->execute([':id' => $id]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            throw new DomainException('This application no longer exists.');
        }
        $oldStatus = (string) $current['status'];
        $oldNotes = $current['admin_notes'] === null ? null : (string) $current['admin_notes'];
        if (!hash_equals(careerSnapshot($oldStatus, $oldNotes), $snapshot)) {
            throw new DomainException('Someone else changed this application. Reload the page before saving.');
        }
        $statusChanged = $oldStatus !== $status;
        $notesChanged = ($oldNotes ?? '') !== ($newNotes ?? '');
        if (!$statusChanged && !$notesChanged) {
            $db->commit();
            return 'No changes were needed.';
        }
        $stmt = $db->prepare(
            'UPDATE career_applications SET status = :status, admin_notes = :notes WHERE id = :id'
        );
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':notes', $newNotes, $newNotes === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        if ($statusChanged) {
            careerAudit($db, $actor, $id, 'status_updated', ['from' => $oldStatus, 'to' => $status]);
        }
        if ($notesChanged) {
            careerAudit($db, $actor, $id, 'notes_updated', [
                'previously_empty' => $oldNotes === null || $oldNotes === '',
                'now_empty' => $newNotes === null,
            ]);
        }
        $db->commit();
        return 'Application updated successfully.';
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function careerHistory(PDO $db, int $id): array
{
    $stmt = $db->prepare(
        "SELECT actor_name, action, details, created_at
         FROM admin_activity_logs
         WHERE entity_type = 'career_application' AND entity_id = :id
         ORDER BY created_at DESC, id DESC LIMIT 20"
    );
    $stmt->execute([':id' => $id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function careerHistoryLabel(array $entry): string
{
    $action = (string) ($entry['action'] ?? '');
    if ($action === 'status_updated') {
        $details = json_decode((string) ($entry['details'] ?? '{}'), true);
        if (is_array($details)) {
            $statuses = careerStatuses();
            $from = (string) ($details['from'] ?? '');
            $to = (string) ($details['to'] ?? '');
            return 'Status: ' . ($statuses[$from] ?? $from) . ' → ' . ($statuses[$to] ?? $to);
        }
    }
    return match ($action) {
        'notes_updated' => 'Updated internal notes',
        'cv_download_started' => 'Requested CV download',
        default => ucwords(str_replace('_', ' ', $action)),
    };
}
