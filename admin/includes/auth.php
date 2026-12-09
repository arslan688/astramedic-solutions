<?php
/**
 * AstraMedic admin authentication helpers (PHP 8.2+).
 * Include this file before emitting HTML in any /admin/ page.
 * Admin sessions are separate from the public contact-form PHP session.
 */
declare(strict_types=1);

const ADMIN_IDLE_SECONDS = 1800;  // 30 minutes
const ADMIN_MAX_SECONDS  = 28800; // 8 hours

function adminSecurityHeaders(): void
{
    header('Cache-Control: no-store, private, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
}

function adminStartSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (session_name() !== 'ASTRAMED_ADMIN') {
            throw new RuntimeException('Unexpected session already started.');
        }
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('ASTRAMED_ADMIN');

    // Secure is enabled automatically when the website uses HTTPS.
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        throw new RuntimeException('Could not start admin session.');
    }
}

function adminDb(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    // XAMPP default. On hosting, set ASTRAMED_DB_CONFIG to your private path,
    // or update this fallback. Do not put credentials inside /admin/.
    $configPath = getenv('ASTRAMED_DB_CONFIG') ?: 'C:/xampp/astramedic-private/config/database.php';
    if (!is_file($configPath)) {
        throw new RuntimeException('Private database configuration not found.');
    }
    require_once $configPath;
    $connection = getDatabaseConnection();
    return $connection;
}

function adminEscape(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adminCsrfToken(): string
{
    adminStartSession();
    if (!isset($_SESSION['admin_csrf']) || !is_string($_SESSION['admin_csrf'])) {
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf'];
}

function adminValidCsrf(mixed $token): bool
{
    return is_string($token)
        && strlen($token) === 64
        && hash_equals(adminCsrfToken(), $token);
}

function adminRequestIp(): string
{
    // Do not trust X-Forwarded-For from an unconfigured proxy.
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function adminAudit(PDO $db, string $action, ?array $actor = null, ?int $entityId = null): void
{
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $agent = is_string($agent) ? preg_replace('/[^\x20-\x7E]/', '', substr($agent, 0, 500)) : '';

    $stmt = $db->prepare(
        'INSERT INTO admin_activity_logs
            (admin_user_id, actor_name, action, entity_type, entity_id, details, ip_address, user_agent)
         VALUES (:admin_id, :actor_name, :action, :entity_type, :entity_id, NULL, :ip, :user_agent)'
    );
    $stmt->execute([
        ':admin_id' => $actor === null ? null : (int) $actor['id'],
        ':actor_name' => $actor === null ? null : (string) $actor['full_name'],
        ':action' => $action,
        ':entity_type' => 'admin_user',
        ':entity_id' => $entityId,
        ':ip' => adminRequestIp(),
        ':user_agent' => $agent,
    ]);
}

function adminIsThrottled(PDO $db, ?int $accountId): bool
{
    // Persistent limits use the existing activity-log table, not client cookies.
    // All timestamps use MariaDB's local time in both storage and comparisons.
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM admin_activity_logs
         WHERE action = 'login_failed' AND entity_type = 'admin_user'
           AND ip_address = :ip
           AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $stmt->execute([':ip' => adminRequestIp()]);
    if ((int) $stmt->fetchColumn() >= 20) {
        return true;
    }

    if ($accountId !== null) {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM admin_activity_logs
             WHERE action = 'login_failed' AND entity_type = 'admin_user'
               AND entity_id = :account_id
               AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
        );
        $stmt->execute([':account_id' => $accountId]);
        if ((int) $stmt->fetchColumn() >= 8) {
            return true;
        }
    }
    return false;
}

function adminCurrentUser(): ?array
{
    adminStartSession();
    $session = $_SESSION['admin_auth'] ?? null;
    if (!is_array($session) || !isset($session['id'], $session['login_at'], $session['last_seen'])) {
        return null;
    }

    $now = time();
    if (
        !is_int($session['login_at']) || !is_int($session['last_seen'])
        || ($now - $session['last_seen']) > ADMIN_IDLE_SECONDS
        || ($now - $session['login_at']) > ADMIN_MAX_SECONDS
    ) {
        unset($_SESSION['admin_auth']);
        session_regenerate_id(true);
        return null;
    }

    // Check active status and current role on every protected request,
    // so disabling an account takes effect without waiting for logout.
    try {
        $stmt = adminDb()->prepare(
            'SELECT id, full_name, email, role, is_active, password_hash
             FROM admin_users WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => (int) $session['id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        error_log('Admin authentication database error: ' . $error->getMessage());
        http_response_code(503);
        exit('Authentication service temporarily unavailable.');
    }

    if (!$user || (int) $user['is_active'] !== 1
        || !in_array((string) $user['role'], ['super_admin', 'sub_admin'], true)
        || !isset($session['credential_tag']) || !is_string($session['credential_tag'])
        || !hash_equals($session['credential_tag'], hash('sha256', $user['password_hash']))) {
        unset($_SESSION['admin_auth']);
        session_regenerate_id(true);
        return null;
    }

    $_SESSION['admin_auth']['last_seen'] = $now;
    unset($user['password_hash']); // Never return the password hash to page templates.
    return $user;
}

/** @param list<string> $allowedRoles */
function adminRequireAuth(array $allowedRoles = []): array
{
    $user = adminCurrentUser();
    if ($user === null) {
        header('Location: /admin/login.php', true, 302);
        exit;
    }
    if ($allowedRoles !== [] && !in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        exit('Access denied: insufficient permissions.');
    }
    return $user;
}

function adminDestroySession(): void
{
    adminStartSession();
    $_SESSION = [];
    $options = session_get_cookie_params();
    if (ini_get('session.use_cookies')) {
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $options['path'],
            'secure' => $options['secure'],
            'httponly' => $options['httponly'],
            'samesite' => $options['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
}
