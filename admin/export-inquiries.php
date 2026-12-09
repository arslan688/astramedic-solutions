<?php
/** POST-only, audited CSV export for Administrator and Sales users. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/inquiry-data.php';
require_once __DIR__ . '/includes/export-data.php';

adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}
if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid security token. Reload the Inquiries page and try again.');
}
try {
    $scope = $_POST['scope'] ?? null;
    if (!is_string($scope)) {
        throw new InvalidArgumentException('Invalid export scope.');
    }
    $db = adminDb();
    $filters = amExportFilters($db, 'inquiry', $scope, $_POST);
    amExportDownload($db, $user, 'inquiry', $scope, $filters);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    exit(htmlspecialchars($error->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
} catch (Throwable $error) {
    error_log('AstraMedic inquiry CSV export error: ' . $error->getMessage());
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Unable to export inquiries. Please try again.');
    }
}
