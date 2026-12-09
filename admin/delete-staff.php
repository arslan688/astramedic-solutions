<?php
/** Super Admin only: permanently delete another admin user. */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-data.php';

adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$actor = adminRequireAuth(['super_admin']);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}
if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid or expired form token.');
}

$id = filter_var($_POST['target_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$version = $_POST['version'] ?? null;
$password = $_POST['admin_password'] ?? null;
$confirmation = $_POST['confirmation'] ?? null;

if (!is_int($id) || !is_string($version) || !is_string($password)
    || !is_string($confirmation) || $confirmation !== 'DELETE ADMIN') {
    http_response_code(400);
    exit('Invalid deletion request or confirmation.');
}
if ($id === (int)$actor['id']) {
    http_response_code(403);
    exit('You cannot delete your own account.');
}

$db = adminDb();
try {
    $db->beginTransaction();
    staffReauthenticate($db, $actor, $password);
    $target = staffAccount($db, $id, true);
    if (!$target) {
        throw new DomainException('Account no longer exists.');
    }
    if (!hash_equals(staffAccountVersion($target), $version)) {
        throw new DomainException('The account changed. Reload its management page before deleting.');
    }
    // Protect the last active Super Admin from removal even during concurrent actions.
    if ($target['role'] === 'super_admin' && (int)$target['is_active'] === 1) {
        staffRequireAnotherActiveAdmin($db, $id);
    }
    // Keep a record of what was removed, without storing passwords or password hashes.
    staffAudit($db, $actor, 'staff_deleted', $id, [
        'role' => (string)$target['role'],
        'was_active' => (int)$target['is_active'],
    ]);
    $stmt = $db->prepare('DELETE FROM admin_users WHERE id = :id');
    $stmt->execute([':id' => $id]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('Account could not be deleted.');
    }
    $db->commit();
    header('Location: /admin/staff.php?deleted=1', true, 303);
    exit;
} catch (DomainException $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code(409);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($e->getMessage());
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('Staff deletion failed: ' . $e->getMessage());
    http_response_code(503);
    exit('Unable to delete account. Check the server error log.');
}
