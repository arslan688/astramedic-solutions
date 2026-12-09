<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
adminStartSession();
adminSecurityHeaders();

if (adminCurrentUser() !== null) {
    header('Location: /admin/index.php', true, 302);
    exit;
}

$errorMessage = '';
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawEmail = $_POST['email'] ?? '';
    $rawPassword = $_POST['password'] ?? '';
    $email = is_string($rawEmail) ? strtolower(trim($rawEmail)) : '';
    $password = is_string($rawPassword) ? $rawPassword : '';

    if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Your session expired. Refresh the page and try again.';
    } else {
        try {
            $db = adminDb();
            $account = null;
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 254) {
                $stmt = $db->prepare(
                    'SELECT id, full_name, email, password_hash, role, is_active
                     FROM admin_users WHERE email = :email LIMIT 1'
                );
                $stmt->execute([':email' => $email]);
                $account = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            $accountId = $account === null ? null : (int) $account['id'];
            $throttled = adminIsThrottled($db, $accountId);

            // Fixed dummy hash equalizes the password-verification path when
            // an account does not exist. This is not a login credential.
            $dummyHash = '$2y$12$LxHbV7snFOIWgN18ivaUheOpSgv7y5Pl9t0g8At.3MrKJlaE/4hF.';
            $hash = $account['password_hash'] ?? $dummyHash;
            $passwordMatches = false;
            if (!$throttled && strlen($password) > 0 && strlen($password) <= 1024) {
                $passwordMatches = password_verify($password, $hash);
            }
            $accepted = !$throttled && $account !== null
                && (int) $account['is_active'] === 1
                && in_array((string) $account['role'], ['super_admin', 'sub_admin'], true)
                && $passwordMatches;

            if (!$accepted) {
                if (!$throttled) {
                    adminAudit($db, 'login_failed', null, $accountId);
                }
                // Do not disclose whether the email exists or the user is disabled.
                $errorMessage = 'Unable to sign in. Check your details or try again later.';
            } else {
                $db->beginTransaction();
                $effectiveHash = $hash;
                try {
                    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                        $freshHash = password_hash($password, PASSWORD_DEFAULT);
                        $effectiveHash = $freshHash;
                        $update = $db->prepare(
                            'UPDATE admin_users SET password_hash = :hash, last_login_at = NOW() WHERE id = :id'
                        );
                        $update->execute([':hash' => $freshHash, ':id' => $accountId]);
                    } else {
                        $update = $db->prepare('UPDATE admin_users SET last_login_at = NOW() WHERE id = :id');
                        $update->execute([':id' => $accountId]);
                    }
                    adminAudit($db, 'login_success', $account, $accountId);
                    $db->commit();
                } catch (Throwable $error) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $error;
                }

                session_regenerate_id(true);
                $_SESSION['admin_auth'] = [
                    'id' => $accountId,
                    'login_at' => time(),
                    'last_seen' => time(),
                    'credential_tag' => hash('sha256', $effectiveHash),
                ];
                $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
                header('Location: /admin/index.php', true, 303);
                exit;
            }
        } catch (Throwable $error) {
            error_log('AstraMedic admin login error: ' . $error->getMessage());
            $errorMessage = 'Login is temporarily unavailable. Please try again later.';
        }
    }
}
$csrf = adminCsrfToken();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Admin Login | AstraMedic Solutions</title>
    <link rel="stylesheet" href="/css/universal.css">
    <link rel="stylesheet" href="/css/admin-auth.css">
</head>
<body class="am-admin-auth">
    <main class="am-login-page">
        <section class="am-login-card" aria-labelledby="admin-title">
            <div class="am-brand-mark" aria-hidden="true">A</div>
            <p class="am-kicker">ASTRAMEDIC SOLUTIONS</p>
            <h1 id="admin-title">Admin sign in</h1>
            <p class="am-lead">Sign in to manage inquiries and career applications.</p>

            <?php if ($errorMessage !== ''): ?>
                <div class="am-alert" role="alert"><?= adminEscape($errorMessage) ?></div>
            <?php endif; ?>

            <form method="post" action="/admin/login.php" class="am-login-form">
                <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">

                <label for="admin-email">Email address</label>
                <input id="admin-email" name="email" type="email" inputmode="email"
                       autocomplete="username" maxlength="254" required autofocus
                       value="<?= adminEscape($email) ?>" placeholder="admin@example.com">

                <label for="admin-password">Password</label>
                <input id="admin-password" name="password" type="password"
                       autocomplete="current-password" required placeholder="Your password">

                <button class="btn-primary am-login-button" type="submit">Sign in</button>
            </form>
            <p class="am-login-foot">Authorized AstraMedic staff only.</p>
        </section>
    </main>
</body>
</html>
