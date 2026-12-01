<?php
/** AstraMedic inquiry management helpers. Load only from role-protected admin pages. */
declare(strict_types=1);

function inquiryStatuses(): array
{
    return [
        'new' => 'New',
        'contacted' => 'Contacted',
        'in_progress' => 'In progress',
        'closed' => 'Closed',
        'spam' => 'Spam',
    ];
}

function inquiryFilterInput(array $input): array
{
    $q = $input['q'] ?? '';
    $status = $input['status'] ?? '';
    $service = $input['service'] ?? '';

    $q = is_string($q) ? trim($q) : '';
    $q = strlen($q) <= 120 ? $q : ''; // Limit expense of unbounded LIKE searches.
    $status = is_string($status) && isset(inquiryStatuses()[$status]) ? $status : '';
    $service = is_string($service) && strlen($service) <= 100 ? trim($service) : '';

    $page = $input['page'] ?? 1;
    if (is_string($page) || is_int($page)) {
        $page = filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    } else {
        $page = false;
    }

    return [
        'q' => $q,
        'status' => $status,
        'service' => $service,
        'page' => $page === false ? 1 : (int) $page,
    ];
}

function inquiryServices(PDO $db): array
{
    // Historical services remain filterable even if a form config later changes.
    return $db->query('SELECT DISTINCT service FROM contact_inquiries ORDER BY service ASC')
        ->fetchAll(PDO::FETCH_COLUMN);
}

function inquirySearchWhere(array $filters): array
{
    $parts = [];
    $params = [];

    if ($filters['status'] !== '') {
        $parts[] = 'status = :filter_status';
        $params[':filter_status'] = $filters['status'];
    }
    if ($filters['service'] !== '') {
        $parts[] = 'service = :filter_service';
        $params[':filter_service'] = $filters['service'];
    }
    if ($filters['q'] !== '') {
        // Escape SQL LIKE wildcards to search for literal user input.
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']);
        $pattern = '%' . $escaped . '%';
        $searchParts = [
            "full_name LIKE :q_name ESCAPE '!'",
            "email LIKE :q_email ESCAPE '!'",
            "phone LIKE :q_phone ESCAPE '!'",
            "message LIKE :q_message ESCAPE '!'",
        ];
        foreach ([':q_name', ':q_email', ':q_phone', ':q_message'] as $key) {
            $params[$key] = $pattern;
        }
        if (ctype_digit($filters['q']) && strlen($filters['q']) <= 18) {
            $searchParts[] = 'id = :q_id';
            $params[':q_id'] = (int) $filters['q'];
        }
        $parts[] = '(' . implode(' OR ', $searchParts) . ')';
    }
    return [$parts ? ' WHERE ' . implode(' AND ', $parts) : '', $params];
}

function inquiryListing(PDO $db, array $filters, int $perPage = 20): array
{
    [$where, $params] = inquirySearchWhere($filters);
    $count = $db->prepare('SELECT COUNT(*) FROM contact_inquiries' . $where);
    foreach ($params as $key => $value) {
        $count->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $count->execute();
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($filters['page'], $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $db->prepare(
        'SELECT id, full_name, email, phone, service, form_key, status, created_at, updated_at
         FROM contact_inquiries' . $where .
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
        'pages' => $pages,
        'page' => $page,
        'perPage' => $perPage,
        'from' => $total === 0 ? 0 : $offset + 1,
        'to' => min($total, $offset + $perPage),
    ];
}

function inquiryListUrl(array $filters, int $page = 1): string
{
    $params = [];
    foreach (['q', 'status', 'service'] as $key) {
        if ($filters[$key] !== '') {
            $params[$key] = $filters[$key];
        }
    }
    if ($page > 1) {
        $params['page'] = $page;
    }
    return '/admin/inquiries.php' . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}

function inquiryFind(PDO $db, int $id): ?array
{
    $stmt = $db->prepare(
        'SELECT id, full_name, email, phone, service, form_key, message,
                extra_fields, status, admin_notes, created_at, updated_at
         FROM contact_inquiries WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function inquirySnapshot(string $status, ?string $notes): string
{
    // Compare the exact previously rendered values; timestamps alone have only
    // second-level precision in this database schema.
    return hash('sha256', $status . "\0" . ($notes ?? ''));
}

function inquiryExtraFields(array $inquiry): array
{
    $raw = $inquiry['extra_fields'] ?? null;
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    try {
        $fields = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        error_log('Invalid inquiry JSON for record #' . (int) $inquiry['id']);
        return [['label' => 'Additional fields', 'value' => 'Unable to display stored data.']];
    }
    if (!is_array($fields)) {
        return [];
    }

    $configPath = dirname(__DIR__, 2) . '/php/contact-form-config.php';
    $config = is_file($configPath) ? require $configPath : [];
    $formKey = (string) ($inquiry['form_key'] ?? '');
    $definitions = $config['forms'][$formKey]['extra_fields'] ?? [];
    $rows = [];
    foreach ($fields as $key => $value) {
        $key = (string) $key;
        $definition = $definitions[$key] ?? [];
        $label = (string) ($definition['label'] ?? ucwords(str_replace('_', ' ', $key)));
        $options = $definition['options'] ?? [];
        if (is_string($value) || is_int($value) || is_float($value)) {
            $display = (string) ($options[(string) $value] ?? $value);
        } elseif (is_bool($value)) {
            $display = $value ? 'Yes' : 'No';
        } elseif ($value === null) {
            $display = '—';
        } else {
            $display = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        $rows[] = ['label' => $label, 'value' => (string) $display];
    }
    return $rows;
}

function inquiryAudit(PDO $db, array $actor, int $id, string $action, array $details): void
{
    // Do not copy full messages, email addresses or admin notes into audit JSON.
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $agent = is_string($agent) ? preg_replace('/[^\x20-\x7E]/', '', substr($agent, 0, 500)) : '';
    $stmt = $db->prepare(
        'INSERT INTO admin_activity_logs
         (admin_user_id, actor_name, action, entity_type, entity_id, details, ip_address, user_agent)
         VALUES (:admin_id, :actor_name, :action, :type, :entity_id, :details, :ip, :agent)'
    );
    $stmt->execute([
        ':admin_id' => (int) $actor['id'],
        ':actor_name' => (string) $actor['full_name'],
        ':action' => $action,
        ':type' => 'contact_inquiry',
        ':entity_id' => $id,
        ':details' => json_encode($details, JSON_THROW_ON_ERROR),
        ':ip' => adminRequestIp(),
        ':agent' => $agent,
    ]);
}

/** @return string A safe, non-sensitive success message. */
function inquirySaveChanges(PDO $db, array $actor, int $id, array $post): string
{
    $status = $post['status'] ?? null;
    $notes = $post['admin_notes'] ?? null;
    $snapshot = $post['snapshot'] ?? null;
    if (!is_string($status) || !isset(inquiryStatuses()[$status])) {
        throw new InvalidArgumentException('Choose a valid inquiry status.');
    }
    if (!is_string($notes) || strlen($notes) > 12000) {
        throw new InvalidArgumentException('Notes must be shorter than 12,000 bytes.');
    }
    if (!is_string($snapshot) || !preg_match('/^[a-f0-9]{64}$/', $snapshot)) {
        throw new InvalidArgumentException('The edit form has expired. Reload the inquiry.');
    }
    $notes = trim(str_replace(["\r\n", "\r"], "\n", $notes));
    $notes = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $notes);
    $newNotes = $notes === '' ? null : $notes;

    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT status, admin_notes FROM contact_inquiries WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $id]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            throw new RuntimeException('Inquiry no longer exists.');
        }
        $oldStatus = (string) $current['status'];
        $oldNotes = $current['admin_notes'] === null ? null : (string) $current['admin_notes'];
        if (!hash_equals(inquirySnapshot($oldStatus, $oldNotes), $snapshot)) {
            throw new DomainException('This inquiry was edited by someone else. Reload it before saving.');
        }
        $statusChanged = $oldStatus !== $status;
        $notesChanged = ($oldNotes ?? '') !== ($newNotes ?? '');
        if (!$statusChanged && !$notesChanged) {
            $db->commit();
            return 'No changes were needed.';
        }
        $stmt = $db->prepare(
            'UPDATE contact_inquiries SET status = :status, admin_notes = :notes WHERE id = :id'
        );
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':notes', $newNotes, $newNotes === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        if ($statusChanged) {
            inquiryAudit($db, $actor, $id, 'status_updated', ['from' => $oldStatus, 'to' => $status]);
        }
        if ($notesChanged) {
            inquiryAudit($db, $actor, $id, 'notes_updated', [
                'previously_empty' => $oldNotes === null || $oldNotes === '',
                'now_empty' => $newNotes === null,
            ]);
        }
        $db->commit();
        return 'Inquiry updated successfully.';
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function inquiryHistory(PDO $db, int $id): array
{
    $stmt = $db->prepare(
        "SELECT actor_name, action, details, created_at
         FROM admin_activity_logs
         WHERE entity_type = 'contact_inquiry' AND entity_id = :id
         ORDER BY created_at DESC, id DESC LIMIT 15"
    );
    $stmt->execute([':id' => $id]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function inquiryHistoryLabel(array $entry): string
{
    $action = (string) ($entry['action'] ?? '');
    if ($action === 'status_updated') {
        $details = json_decode((string) ($entry['details'] ?? '{}'), true);
        if (is_array($details)) {
            $statuses = inquiryStatuses();
            $from = (string) ($details['from'] ?? '');
            $to = (string) ($details['to'] ?? '');
            return 'Status: ' . ($statuses[$from] ?? $from) . ' → ' . ($statuses[$to] ?? $to);
        }
    }
    if ($action === 'notes_updated') {
        return 'Updated internal notes';
    }
    return ucwords(str_replace('_', ' ', $action));
}
