<?php
/** Administrator user management data access and validation. PHP 8.2 / MariaDB 10.4. */
declare(strict_types=1);

function staffRoles(): array
{
    return ['super_admin' => 'Super Admin', 'sub_admin' => 'Sub Admin'];
}

function staffRoleLabel(string $role): string
{
    return staffRoles()[$role] ?? 'Unknown';
}

function staffAccountVersion(array $account): string
{
    // Opaque comparison token; never expose password_hash directly to browser.
    return hash('sha256', json_encode([
        (int)$account['id'], (string)$account['full_name'], (string)$account['email'],
        (string)$account['role'], (int)$account['is_active'],
        (string)$account['password_hash'], (string)$account['updated_at'],
    ], JSON_THROW_ON_ERROR));
}

function staffAccount(PDO $db, int $id, bool $lock = false): ?array
{
    $sql = 'SELECT id, full_name, email, password_hash, role, is_active, last_login_at, created_at, updated_at
            FROM admin_users WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
    $stmt = $db->prepare($sql);
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function staffCountAndList(PDO $db, string $search, string $role, string $status, int $page): array
{
    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(full_name LIKE :search_name OR email LIKE :search_email' . (ctype_digit($search) ? ' OR id = :search_id' : '') . ')';
        $params[':search_name'] = '%' . $search . '%';
        $params[':search_email'] = '%' . $search . '%';
        if (ctype_digit($search)) {
            $params[':search_id'] = (int)$search;
        }
    }
    if (isset(staffRoles()[$role])) {
        $where[] = 'role = :role';
        $params[':role'] = $role;
    }
    if ($status === 'active' || $status === 'disabled') {
        $where[] = 'is_active = :active';
        $params[':active'] = $status === 'active' ? 1 : 0;
    }
    $clause = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $countStmt = $db->prepare('SELECT COUNT(*) FROM admin_users' . $clause);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int)$countStmt->fetchColumn();
    $perPage = 20;
    $maxPage = max(1, (int)ceil($total / $perPage));
    $page = min($maxPage, max(1, $page));
    $offset = ($page - 1) * $perPage;
    $stmt = $db->prepare(
        'SELECT id, full_name, email, role, is_active, last_login_at, created_at
         FROM admin_users' . $clause . ' ORDER BY id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => $maxPage];
}

function staffValidateIdentity(string $name, string $email, string $role): array
{
    $errors = [];
    if (strlen($name) < 2 || strlen($name) > 150 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
        $errors[] = 'Full name must be 2–150 bytes and contain no control characters.';
    }
    if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }
    if (!array_key_exists($role, staffRoles())) {
        $errors[] = 'Select a valid staff role.';
    }
    return $errors;
}

function staffValidatePassword(string $password, string $confirmation): array
{
    $errors = [];
    if (strlen($password) < 12 || strlen($password) > 72) {
        $errors[] = 'Password must be between 12 and 72 bytes.';
    }
    if (!hash_equals($password, $confirmation)) {
        $errors[] = 'The new password and confirmation do not match.';
    }
    return $errors;
}

/** Password confirmation for every high-impact staff mutation. Caller must be in a transaction. */
function staffReauthenticate(PDO $db, array $actor, string $currentPassword): void
{
    adminStartSession();
    $state = $_SESSION['staff_reauth_attempts'] ?? ['since' => time(), 'count' => 0];
    if (!is_array($state) || !isset($state['since'], $state['count'])
        || time() - (int)$state['since'] > 900) {
        $state = ['since' => time(), 'count' => 0];
    }
    if ((int)$state['count'] >= 5) {
        $_SESSION['staff_reauth_attempts'] = $state;
        throw new DomainException('Too many password attempts. Try again after 15 minutes.');
    }
    $row = staffAccount($db, (int)$actor['id'], true);
    $valid = $row && (int)$row['is_active'] === 1 && $row['role'] === 'super_admin'
        && $currentPassword !== '' && strlen($currentPassword) <= 1024
        && password_verify($currentPassword, (string)$row['password_hash']);
    if (!$valid) {
        $state['count'] = (int)$state['count'] + 1;
        $_SESSION['staff_reauth_attempts'] = $state;
        throw new DomainException('Super Admin password was not accepted, or your account is no longer authorized.');
    }
    unset($_SESSION['staff_reauth_attempts']);
}

function staffAudit(PDO $db, array $actor, string $action, int $targetId, array $details): void
{
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $agent = is_string($agent) ? preg_replace('/[^\x20-\x7E]/', '', substr($agent, 0, 500)) : '';
    $statement = $db->prepare(
        'INSERT INTO admin_activity_logs
          (admin_user_id, actor_name, action, entity_type, entity_id, details, ip_address, user_agent)
         VALUES (:actor, :name, :action, :type, :target, :details, :ip, :agent)'
    );
    $statement->execute([
        ':actor' => (int)$actor['id'],
        ':name' => (string)$actor['full_name'],
        ':action' => $action,
        ':type' => 'admin_user',
        ':target' => $targetId,
        ':details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ':ip' => adminRequestIp(),
        ':agent' => $agent,
    ]);
}

/** Prevent revoking the final active Super Admin account, including concurrent edits. */
function staffRequireAnotherActiveAdmin(PDO $db, int $targetId): void
{
    $stmt = $db->query("SELECT id FROM admin_users WHERE role = 'super_admin' AND is_active = 1 ORDER BY id FOR UPDATE");
    $activeAdminIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (in_array($targetId, $activeAdminIds, true) && count($activeAdminIds) <= 1) {
        throw new DomainException('You cannot remove the last active Super Admin account.');
    }
}

function staffDate(mixed $value): string
{
    if (!is_string($value) || $value === '') return 'Never';
    try { return (new DateTimeImmutable($value))->format('d M Y, H:i'); }
    catch (Throwable) { return 'Unknown'; }
}
