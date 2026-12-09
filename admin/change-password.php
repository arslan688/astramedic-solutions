<?php
/** Self-service password change for every authenticated staff role. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-data.php';
require_once __DIR__ . '/includes/staff-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth();
$csrf = adminCsrfToken();
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!adminValidCsrf($_POST['csrf_token'] ?? null)) { http_response_code(403); exit('Invalid or expired form token.'); }
    $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    $errors = staffValidatePassword($new,$confirm);
    if ($current === '') $errors[] = 'Enter your current password.';
    if ($errors === []) {
        $db = adminDb();
        try {
            $db->beginTransaction();
            $locked = staffAccount($db,(int)$user['id'],true);
            if (!$locked || (int)$locked['is_active']!==1 || !password_verify($current,(string)$locked['password_hash'])) {
                throw new DomainException('Your current password is incorrect.');
            }
            if (password_verify($new,(string)$locked['password_hash'])) {
                throw new DomainException('Choose a different password from your current one.');
            }
            $stmt = $db->prepare('UPDATE admin_users SET password_hash=:hash WHERE id=:id');
            $stmt->execute([':hash'=>password_hash($new,PASSWORD_DEFAULT), ':id'=>(int)$user['id']]);
            staffAudit($db,$user,'password_changed',(int)$user['id'],['sessions'=>'invalidated']);
            $db->commit();
            adminDestroySession();
            header('Location: /admin/login.php',true,303);
            exit;
        } catch (DomainException $e) {
            if ($db->inTransaction()) $db->rollBack();
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Change password failed: '.$e->getMessage());
            $errors[] = 'Unable to change your password right now.';
        }
    }
}
staffPageOpen($user,'Change my password',$csrf,'password');
?>
<div class="am-page-heading"><div><p class="am-eyebrow">ACCOUNT SECURITY</p><h1>Change my password</h1><p>Choose a new unique password for your own staff account.</p></div></div>
<?php if ($errors): ?><div class="am-staff-notice am-staff-error" role="alert"><strong>Not changed:</strong><ul><?php foreach ($errors as $error): ?><li><?= adminEscape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="am-staff-card am-staff-form-card am-staff-password-card">
    <form method="post" action="/admin/change-password.php" class="am-staff-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
        <label class="am-staff-confirm">Current password <span>*</span><input type="password" name="current_password" required autocomplete="current-password"></label>
        <div class="am-staff-fields">
            <label>New password <span>*</span><input type="password" name="new_password" minlength="12" maxlength="72" required autocomplete="new-password"></label>
            <label>Confirm new password <span>*</span><input type="password" name="confirm_password" minlength="12" maxlength="72" required autocomplete="new-password"></label>
        </div>
        <p class="am-staff-hint">After the password changes, you'll be signed out, and other sessions for your account will stop working.</p>
        <div class="am-staff-actions"><button class="am-staff-primary" type="submit">Change password</button></div>
    </form>
</section>
<?php staffPageClose(); ?>
