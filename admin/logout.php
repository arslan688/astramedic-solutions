<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
adminStartSession();
adminSecurityHeaders();

// GET cannot log out a user: logout must be a CSRF-protected POST.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Method not allowed.');
}
if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid logout request.');
}

$user = adminCurrentUser();
if ($user !== null) {
    try {
        adminAudit(adminDb(), 'logout', $user, (int) $user['id']);
    } catch (Throwable $error) {
        error_log('AstraMedic admin logout audit error: ' . $error->getMessage());
    }
}

adminDestroySession();
header('Location: /admin/login.php', true, 303);
exit;
