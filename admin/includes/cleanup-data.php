<?php
/** Data cleanup and audit-log helpers; only include in authenticated admin routes. */
declare(strict_types=1);

function cleanupTypes(): array
{
    return [
        'inquiry' => ['table' => 'contact_inquiries', 'label' => 'contact inquiries', 'entity' => 'contact_inquiry'],
        'career' => ['table' => 'career_applications', 'label' => 'career applications', 'entity' => 'career_application'],
    ];
}

function cleanupType(string $type): array
{
    $types = cleanupTypes();
    if (!isset($types[$type])) {
        throw new InvalidArgumentException('Invalid record type.');
    }
    return $types[$type];
}

/** @return list<int> */
function cleanupIds(mixed $raw, int $max = 100): array
{
    if (!is_array($raw) || count($raw) < 1 || count($raw) > $max) {
        throw new InvalidArgumentException('Select 1 to ' . $max . ' records from the current page.');
    }
    $ids = [];
    foreach ($raw as $item) {
        if (!is_string($item) && !is_int($item)) {
            throw new InvalidArgumentException('Invalid record selection.');
        }
        $id = filter_var($item, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Invalid record selection.');
        }
        $ids[(int) $id] = (int) $id;
    }
    return array_values($ids);
}

function cleanupReadPreview(PDO $db, string $kind, array $ids): array
{
    $table = cleanupType($kind)['table'];
    $slots = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT id, full_name FROM $table WHERE id IN ($slots) ORDER BY id DESC");
    foreach ($ids as $i => $id) {
        $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== count($ids)) {
        throw new DomainException('Some records were deleted or changed. Reload the list.');
    }
    return $rows;
}

function cleanupAudit(PDO $db, array $actor, string $entity, ?int $entityId, string $action, array $details): void
{
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $agent = is_string($agent) ? preg_replace('/[^\x20-\x7E]/', '', substr($agent, 0, 500)) : '';
    $stmt = $db->prepare(
        'INSERT INTO admin_activity_logs (admin_user_id, actor_name, action, entity_type, entity_id, details, ip_address, user_agent)
         VALUES (:user_id, :name, :action, :entity, :record_id, :details, :ip, :agent)'
    );
    $stmt->execute([
        ':user_id' => (int) $actor['id'],
        ':name' => (string) $actor['full_name'],
        ':action' => $action,
        ':entity' => $entity,
        ':record_id' => $entityId,
        ':details' => json_encode($details, JSON_THROW_ON_ERROR),
        ':ip' => adminRequestIp(),
        ':agent' => $agent,
    ]);
}

function cleanupAdminPassword(PDO $db, array $actor, mixed $password): void
{
    // Protect re-authentication against repeated guesses within the same admin session.
    adminStartSession();
    $attempts = $_SESSION['am_cleanup_password_attempts'] ?? ['since' => time(), 'count' => 0];
    if (!is_array($attempts) || !isset($attempts['since'], $attempts['count']) || time() - (int) $attempts['since'] > 900) {
        $attempts = ['since' => time(), 'count' => 0];
    }
    if ((int) $attempts['count'] >= 5) {
        throw new DomainException('Too many password attempts. Try again after 15 minutes.');
    }
    if (!is_string($password) || $password === '' || strlen($password) > 1024) {
        throw new DomainException('Enter your current administrator password.');
    }
    $stmt = $db->prepare('SELECT password_hash FROM admin_users WHERE id = :id AND is_active = 1 AND role = :role');
    $stmt->execute([':id' => (int) $actor['id'], ':role' => 'administrator']);
    $hash = $stmt->fetchColumn();
    if (!is_string($hash) || !password_verify($password, $hash)) {
        $attempts['count'] = (int) $attempts['count'] + 1;
        $_SESSION['am_cleanup_password_attempts'] = $attempts;
        throw new DomainException('Administrator password was not accepted.');
    }
    unset($_SESSION['am_cleanup_password_attempts']);
}

/** Restrict deletion to a bounded number per request to avoid long-running web requests. */
function cleanupAllPreview(PDO $db, string $kind): array
{
    $table = cleanupType($kind)['table'];
    $row = $db->query("SELECT COUNT(*) AS n, COALESCE(MAX(id),0) AS max_id FROM $table")->fetch(PDO::FETCH_ASSOC);
    return ['count' => (int) $row['n'], 'cutoff' => (int) $row['max_id']];
}

/** @return list<array{original:string, staged:string}> */
function cleanupStageCvs(array $rows): array
{
    // Only use stored names issued by the existing Careers processor.
    require_once dirname(__DIR__, 2) . '/php/backend-helpers.php';
    $base = astramedicPrivateRoot() . '/storage/cvs';
    $baseReal = realpath($base);
    $staged = [];
    try {
        foreach ($rows as $row) {
            $name = $row['cv_stored_name'] ?? null;
            $relative = $row['cv_storage_path'] ?? null;
            if ($name === null || $name === '') {
                continue;
            }
            if (!is_string($name) || !preg_match('/\A[a-f0-9]{40}\.(?:pdf|doc|docx)\z/D', $name)
                || $relative !== 'cvs/' . $name) {
                throw new DomainException('An application has an unexpected CV path. No records were deleted.');
            }
            if ($baseReal === false || !is_dir($baseReal)) {
                throw new RuntimeException('The private CV storage folder is unavailable.');
            }
            $original = $baseReal . DIRECTORY_SEPARATOR . $name;
            if (!file_exists($original) && !is_link($original)) {
                // Missing file: record can still be deleted, but administrators must investigate the orphaned reference.
                error_log('AstraMedic cleanup: missing CV referenced by career application #' . (int) $row['id']);
                continue;
            }
            if (is_link($original) || !is_file($original) || dirname((string) realpath($original)) !== $baseReal) {
                throw new DomainException('Unsafe CV file path detected. No records were deleted.');
            }
            $trashDir = $baseReal . DIRECTORY_SEPARATOR . '.pending-deletion';
            if (!is_dir($trashDir) && !mkdir($trashDir, 0700) && !is_dir($trashDir)) {
                throw new RuntimeException('Unable to prepare private CV removal.');
            }
            if (is_link($trashDir) || realpath($trashDir) !== $trashDir) {
                throw new RuntimeException('Unsafe private CV removal directory.');
            }
            $target = $trashDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.pending';
            if (!rename($original, $target)) {
                throw new RuntimeException('CV file could not be staged. No records were deleted.');
            }
            $staged[] = ['original' => $original, 'staged' => $target];
        }
        return $staged;
    } catch (Throwable $error) {
        cleanupRestoreCvs($staged);
        throw $error;
    }
}

function cleanupRestoreCvs(array $staged): void
{
    foreach (array_reverse($staged) as $file) {
        if (is_file($file['staged']) && !rename($file['staged'], $file['original'])) {
            error_log('AstraMedic cleanup: failed restoring staged private CV: ' . $file['staged']);
        }
    }
}

function cleanupPurgeStagedCvs(array $staged): int
{
    $failures = 0;
    foreach ($staged as $file) {
        if (is_file($file['staged']) && !unlink($file['staged'])) {
            ++$failures;
            error_log('AstraMedic cleanup: manually remove staged CV after committed deletion: ' . $file['staged']);
        }
    }
    return $failures;
}

function cleanupDelete(PDO $db, array $actor, string $kind, string $mode, array $ids, int $cutoff): array
{
    $config = cleanupType($kind);
    $table = $config['table'];
    $staged = [];
    $db->beginTransaction();
    try {
        if ($mode === 'all') {
            // Up to 2000 records per operation; fail rather than silently partially delete.
            $stmt = $db->prepare("SELECT id" . ($kind === 'career' ? ', cv_stored_name, cv_storage_path' : '') .
                " FROM $table WHERE id <= :cutoff ORDER BY id FOR UPDATE");
            $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) > 2000) {
                throw new DomainException('More than 2,000 records were found. Use smaller selected batches or an offline maintenance procedure.');
            }
            $ids = array_map(static fn($row) => (int) $row['id'], $rows);
        } else {
            $slots = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $db->prepare('SELECT id' . ($kind === 'career' ? ', cv_stored_name, cv_storage_path' : '') .
                " FROM $table WHERE id IN ($slots) FOR UPDATE");
            foreach ($ids as $i => $id) {
                $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
            }
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== count($ids)) {
                throw new DomainException('Some selected records are no longer available. Reload and try again.');
            }
        }
        if ($kind === 'career') {
            $staged = cleanupStageCvs($rows);
        }
        // Bind integer IDs; delete in chunks to avoid excessive statement placeholders.
        foreach (array_chunk($ids, 200) as $group) {
            $slots = implode(',', array_fill(0, count($group), '?'));
            $stmt = $db->prepare("DELETE FROM $table WHERE id IN ($slots)");
            foreach ($group as $i => $id) {
                $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
            }
            $stmt->execute();
        }
        if ($mode === 'all') {
            cleanupAudit($db, $actor, 'system', null, 'records_deleted_all', [
                'record_type' => $config['entity'], 'count' => count($ids), 'through_id' => $cutoff,
            ]);
        } else {
            foreach ($ids as $id) {
                cleanupAudit($db, $actor, $config['entity'], $id, 'record_deleted', ['record_type' => $config['entity']]);
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        cleanupRestoreCvs($staged);
        throw $error;
    }
    return ['count' => count($ids), 'cv_warnings' => cleanupPurgeStagedCvs($staged)];
}

function cleanupLogFilters(array $get): array
{
    $action = $get['action'] ?? '';
    $entity = $get['entity_type'] ?? '';
    $page = $get['page'] ?? 1;
    $action = is_string($action) ? substr(trim($action), 0, 80) : '';
    $entity = is_string($entity) ? $entity : '';
    $allowed = ['admin_user', 'contact_inquiry', 'career_application', 'email_notification', 'system'];
    if (!in_array($entity, $allowed, true)) {
        $entity = '';
    }
    $page = (is_string($page) || is_int($page)) ? filter_var($page, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 1000000],
    ]) : false;
    return ['action' => $action, 'entity_type' => $entity, 'page' => $page === false ? 1 : (int) $page];
}

function cleanupLogListing(PDO $db, array $filters): array
{
    $params = [];
    $where = [];
    if ($filters['action'] !== '') {
        $where[] = 'action = :action';
        $params[':action'] = $filters['action'];
    }
    if ($filters['entity_type'] !== '') {
        $where[] = 'entity_type = :type';
        $params[':type'] = $filters['entity_type'];
    }
    $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $st = $db->prepare('SELECT COUNT(*) FROM admin_activity_logs' . $clause);
    $st->execute($params);
    $total = (int) $st->fetchColumn();
    $pages = max(1, (int) ceil($total / 25));
    $page = min($filters['page'], $pages);
    $st = $db->prepare('SELECT id, actor_name, action, entity_type, entity_id, details, ip_address, created_at
                        FROM admin_activity_logs' . $clause . ' ORDER BY id DESC LIMIT :limit OFFSET :offset');
    foreach ($params as $key => $value) {
        $st->bindValue($key, $value, PDO::PARAM_STR);
    }
    $st->bindValue(':limit', 25, PDO::PARAM_INT);
    $st->bindValue(':offset', ($page - 1) * 25, PDO::PARAM_INT);
    $st->execute();
    return [
        'rows' => $st->fetchAll(PDO::FETCH_ASSOC),
        'total' => $total, 'page' => $page, 'pages' => $pages,
    ];
}

function cleanupLogUrl(array $filters, int $page): string
{
    $q = array_filter(['action' => $filters['action'], 'entity_type' => $filters['entity_type']], static fn($v) => $v !== '');
    if ($page > 1) {
        $q['page'] = $page;
    }
    return '/admin/activity-logs.php' . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
}

function cleanupProtectedLoginFailurePredicate(): string
{
    // The admin authentication system relies on these recent events for throttling.
    return "NOT (action = 'login_failed' AND entity_type = 'admin_user' AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE))";
}

function cleanupLogsPreview(PDO $db, string $mode, array $ids): array
{
    $predicate = cleanupProtectedLoginFailurePredicate();
    if ($mode === 'all') {
        $row = $db->query("SELECT COUNT(*) AS n, COALESCE(MAX(id),0) AS max_id FROM admin_activity_logs WHERE $predicate")
            ->fetch(PDO::FETCH_ASSOC);
        return ['count' => (int) $row['n'], 'cutoff' => (int) $row['max_id']];
    }
    $slots = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id FROM admin_activity_logs WHERE id IN ($slots) AND $predicate");
    foreach ($ids as $i => $id) {
        $st->bindValue($i + 1, $id, PDO::PARAM_INT);
    }
    $st->execute();
    $rows = $st->fetchAll(PDO::FETCH_COLUMN);
    if (count($rows) !== count($ids)) {
        throw new DomainException('Some log entries are protected or no longer available. Reload the list.');
    }
    return ['count' => count($rows), 'cutoff' => 0];
}

function cleanupDeleteLogs(PDO $db, array $actor, string $mode, array $ids, int $cutoff): int
{
    $predicate = cleanupProtectedLoginFailurePredicate();
    $db->beginTransaction();
    try {
        if ($mode === 'all') {
            $stmt = $db->prepare("DELETE FROM admin_activity_logs WHERE id <= :cutoff AND $predicate");
            $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_INT);
            $stmt->execute();
            $count = $stmt->rowCount();
        } else {
            $slots = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $db->prepare("DELETE FROM admin_activity_logs WHERE id IN ($slots) AND $predicate");
            foreach ($ids as $i => $id) {
                $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
            }
            $stmt->execute();
            $count = $stmt->rowCount();
            if ($count !== count($ids)) {
                throw new DomainException('Some logs were protected or already deleted. Reload and try again.');
            }
        }
        // This entry is inserted AFTER the purge, so the current purge remains visible.
        cleanupAudit($db, $actor, 'system', null, 'activity_logs_purged', [
            'scope' => $mode, 'count' => $count,
        ]);
        $db->commit();
        return $count;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
