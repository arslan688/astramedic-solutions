<?php
/** Create/edit staff; password reset. Super Admin only; deletion handled by delete-staff.php. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-data.php';
require_once __DIR__ . '/includes/staff-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin']);
$csrf = adminCsrfToken();
$idInput = $_GET['id'] ?? null;
$targetId = $idInput === null ? null : filter_var($idInput, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($idInput !== null && !$targetId) { http_response_code(404); exit('Staff account not found.'); }
$editing = $targetId !== null;
$db = adminDb();
try { $existing = $editing ? staffAccount($db, $targetId) : null; }
catch (Throwable $e) { error_log('Staff account fetch: '.$e->getMessage()); http_response_code(503); exit('Staff account temporarily unavailable.'); }
if ($editing && !$existing) { http_response_code(404); exit('Staff account not found.'); }
$name = (string)($existing['full_name'] ?? '');
$email = (string)($existing['email'] ?? '');
$role = (string)($existing['role'] ?? 'sub_admin');
$isActive = (int)($existing['is_active'] ?? 1);
$version = $existing ? staffAccountVersion($existing) : '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $action = is_string($action) ? $action : '';
    if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403); exit('Invalid or expired form token. Reload the page and try again.');
    }
    $adminPassword = $_POST['admin_password'] ?? '';
    $adminPassword = is_string($adminPassword) ? $adminPassword : '';
    if ($adminPassword === '') $errors[] = 'Enter your own Super Admin password to confirm this action.';
    if ($action === 'create' && !$editing) {
        $name = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
        $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
        $role = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $errors = array_merge($errors, staffValidateIdentity($name,$email,$role), staffValidatePassword($newPassword,$confirm));
        if ($errors === []) {
            try {
                $db->beginTransaction();
                staffReauthenticate($db, $user, $adminPassword);
                $stmt = $db->prepare('INSERT INTO admin_users (full_name,email,password_hash,role,is_active) VALUES (:name,:email,:hash,:role,1)');
                $stmt->execute([':name'=>$name, ':email'=>$email, ':hash'=>password_hash($newPassword, PASSWORD_DEFAULT), ':role'=>$role]);
                $createdId = (int)$db->lastInsertId();
                staffAudit($db, $user, 'staff_created', $createdId, ['role'=>$role, 'status'=>'active']);
                $db->commit();
                header('Location: /admin/staff-user.php?id='.$createdId.'&saved=created', true, 303); exit;
            } catch (DomainException $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errors[] = $e->getMessage();
            } catch (PDOException $e) {
                if ($db->inTransaction()) $db->rollBack();
                if ($e->getCode() === '23000') $errors[] = 'An account with that email already exists.';
                else { error_log('Create staff database error: '.$e->getMessage()); $errors[] = 'Could not save the account. Check the PHP error log.'; }
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('Create staff error: '.$e->getMessage()); $errors[] = 'Could not save the account.';
            }
        }
    } elseif ($action === 'update' && $editing) {
        $name = is_string($_POST['full_name'] ?? null) ? trim($_POST['full_name']) : '';
        $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
        $role = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
        $isActive = isset($_POST['is_active']) && $_POST['is_active'] === '1' ? 1 : 0;
        $postedVersion = is_string($_POST['version'] ?? null) ? $_POST['version'] : '';
        $errors = array_merge($errors, staffValidateIdentity($name, $email, $role));
        if ($targetId === (int)$user['id'] && ($role !== 'super_admin' || $isActive !== 1)) {
            $errors[] = 'You cannot disable or demote your own account.';
        }
        if ($errors === []) {
            try {
                $db->beginTransaction();
                staffReauthenticate($db, $user, $adminPassword);
                $locked = staffAccount($db, $targetId, true);
                if (!$locked) throw new DomainException('Staff account no longer exists.');
                if (!hash_equals(staffAccountVersion($locked), $postedVersion)) {
                    throw new DomainException('This account changed since you opened it. Reload before saving.');
                }
                if ($locked['role'] === 'super_admin' && (int)$locked['is_active'] === 1
                    && ($role !== 'super_admin' || $isActive !== 1)) {
                    staffRequireAnotherActiveAdmin($db, $targetId);
                }
                $stmt = $db->prepare('UPDATE admin_users SET full_name=:name, email=:email, role=:role, is_active=:active WHERE id=:id');
                $stmt->execute([':name'=>$name,':email'=>$email,':role'=>$role,':active'=>$isActive,':id'=>$targetId]);
                $changes = [];
                foreach (['full_name'=>$name,'email'=>$email,'role'=>$role,'is_active'=>$isActive] as $field=>$newValue) {
                    $oldValue = $field === 'is_active' ? (int)$locked[$field] : (string)$locked[$field];
                    if ($oldValue !== $newValue) {
                        // Log identity and access changes; avoid storing previous/new credentials.
                        $changes[$field] = ['old'=>$oldValue, 'new'=>$newValue];
                    }
                }
                if ($changes !== []) staffAudit($db, $user, 'staff_updated', $targetId, ['changes'=>$changes]);
                $db->commit();
                header('Location: /admin/staff-user.php?id='.$targetId.'&saved=updated', true, 303); exit;
            } catch (DomainException $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errors[] = $e->getMessage();
            } catch (PDOException $e) {
                if ($db->inTransaction()) $db->rollBack();
                if ($e->getCode() === '23000') $errors[] = 'An account with that email already exists.';
                else { error_log('Update staff database error: '.$e->getMessage()); $errors[] = 'Could not update this account.'; }
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('Update staff error: '.$e->getMessage()); $errors[] = 'Could not update this account.';
            }
        }
    } elseif ($action === 'reset_password' && $editing) {
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
        $postedVersion = is_string($_POST['version'] ?? null) ? $_POST['version'] : '';
        $errors = array_merge($errors, staffValidatePassword($newPassword, $confirm));
        if ($errors === []) {
            try {
                $db->beginTransaction();
                staffReauthenticate($db, $user, $adminPassword);
                $locked = staffAccount($db, $targetId, true);
                if (!$locked) throw new DomainException('Staff account no longer exists.');
                if (!hash_equals(staffAccountVersion($locked), $postedVersion)) {
                    throw new DomainException('This account changed since you opened it. Reload before resetting the password.');
                }
                $stmt = $db->prepare('UPDATE admin_users SET password_hash=:hash WHERE id=:id');
                $stmt->execute([':hash'=>password_hash($newPassword,PASSWORD_DEFAULT),':id'=>$targetId]);
                staffAudit($db,$user,'staff_password_reset',$targetId,['sessions'=>'invalidated']);
                $db->commit();
                if ($targetId === (int)$user['id']) {
                    adminDestroySession();
                    header('Location: /admin/login.php', true, 303); exit;
                }
                header('Location: /admin/staff-user.php?id='.$targetId.'&saved=password', true, 303); exit;
            } catch (DomainException $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errors[] = $e->getMessage();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('Staff password reset error: '.$e->getMessage());
                $errors[] = 'Could not reset the password.';
            }
        }
    } else {
        http_response_code(400);
        $errors[] = 'Invalid operation.';
    }
}
$saved = $_GET['saved'] ?? '';
$saved = is_string($saved) ? $saved : '';
$successMessages = ['created'=>'Staff account created.','updated'=>'Staff account updated.','password'=>'Password reset. Existing sessions for this account are now invalid.'];
$success = $_SERVER['REQUEST_METHOD'] === 'GET' ? ($successMessages[$saved] ?? '') : '';
$heading = $editing ? 'Manage staff account' : 'Create staff account';
staffPageOpen($user, $heading, $csrf);
?>
<div class="am-page-heading am-staff-heading"><div><p class="am-eyebrow">USER MANAGEMENT</p><h1><?= adminEscape($heading) ?></h1><p><?= $editing?'Change access, details, or reset credentials.':'Create a named account for a trusted team member.' ?></p></div><a class="am-staff-secondary" href="/admin/staff.php">← Staff list</a></div>
<?php if ($success): ?><div class="am-staff-notice am-staff-success" role="status"><?= adminEscape($success) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="am-staff-notice am-staff-error" role="alert"><strong>Not saved:</strong><ul><?php foreach ($errors as $error): ?><li><?= adminEscape($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="am-staff-card am-staff-form-card">
    <div class="am-staff-card-top"><h2><?= $editing?'Account details':'New account details' ?></h2><?php if ($editing): ?><span>ID #<?= (int)$targetId ?></span><?php endif; ?></div>
    <form method="post" action="/admin/staff-user.php<?= $editing?'?id='.(int)$targetId:'' ?>" class="am-staff-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
        <input type="hidden" name="action" value="<?= $editing?'update':'create' ?>">
        <?php if ($editing): ?><input type="hidden" name="version" value="<?= adminEscape($version) ?>"><?php endif; ?>
        <div class="am-staff-fields">
            <label>Full name <span>*</span><input name="full_name" type="text" required maxlength="150" value="<?= adminEscape($name) ?>" autocomplete="name"></label>
            <label>Email address <span>*</span><input name="email" type="email" required maxlength="254" value="<?= adminEscape($email) ?>" autocomplete="off"></label>
            <label>Account role <span>*</span><select name="role" required><?php foreach (staffRoles() as $key=>$label): ?><option value="<?= adminEscape($key) ?>" <?= $role===$key?'selected':'' ?>><?= adminEscape($label) ?></option><?php endforeach; ?></select></label>
            <?php if ($editing): ?>
            <label class="am-staff-check"><input type="checkbox" name="is_active" value="1" <?= $isActive===1?'checked':'' ?> <?= $targetId===(int)$user['id']?'disabled':'' ?>> Active account</label>
            <?php if ($targetId===(int)$user['id']): ?><input type="hidden" name="is_active" value="1"><p class="am-staff-hint">You cannot disable or demote yourself.</p><?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if (!$editing): ?>
        <div class="am-staff-separator"></div><h3>Initial password</h3>
        <div class="am-staff-fields">
            <label>New password <span>*</span><input name="new_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label>
            <label>Confirm password <span>*</span><input name="confirm_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label>
        </div>
        <p class="am-staff-hint">Use a unique password (12–72 bytes). Share it through a private, secure channel. Do not email a plaintext password.</p>
        <?php endif; ?>
        <div class="am-staff-separator"></div>
        <label class="am-staff-confirm">Your Super Admin password <span>*</span><input type="password" name="admin_password" required autocomplete="current-password"></label>
        <div class="am-staff-actions"><button class="am-staff-primary" type="submit"><?= $editing?'Save account changes':'Create account' ?></button></div>
    </form>
</section>
<?php if ($editing): ?>
<section class="am-staff-card am-staff-form-card am-staff-reset">
    <div class="am-staff-card-top"><h2>Reset password</h2><span>Access security</span></div>
    <form method="post" action="/admin/staff-user.php?id=<?= (int)$targetId ?>" class="am-staff-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
        <input type="hidden" name="action" value="reset_password">
        <input type="hidden" name="version" value="<?= adminEscape($version) ?>">
        <div class="am-staff-fields">
            <label>Replacement password <span>*</span><input name="new_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label>
            <label>Confirm replacement <span>*</span><input name="confirm_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></label>
        </div>
        <label class="am-staff-confirm">Your Super Admin password <span>*</span><input name="admin_password" type="password" required autocomplete="current-password"></label>
        <p class="am-staff-hint">Resetting a password invalidates all existing login sessions for the target user. Resetting your own password signs you out.</p>
        <div class="am-staff-actions"><button class="am-staff-secondary" type="submit">Reset this password</button></div>
    </form>
</section>
<?php if ($targetId !== (int)$user['id']): ?>
<section class="am-staff-card am-staff-form-card" aria-label="Delete staff account">
    <div class="am-staff-card-top"><h2>Delete administrator account</h2><span>Permanent action</span></div>
    <p class="am-staff-hint">This removes the login account permanently, but keeps existing audit records. You cannot delete yourself or the last active Super Admin. Consider disabling access instead if you want to preserve the account.</p>
    <form method="post" action="/admin/delete-staff.php" class="am-staff-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
        <input type="hidden" name="target_id" value="<?= (int)$targetId ?>">
        <input type="hidden" name="version" value="<?= adminEscape($version) ?>">
        <label class="am-staff-confirm">Type DELETE ADMIN <input name="confirmation" type="text" required autocomplete="off" placeholder="DELETE ADMIN"></label>
        <label class="am-staff-confirm">Your Super Admin password <input name="admin_password" type="password" required autocomplete="current-password"></label>
        <div class="am-staff-actions"><button class="am-staff-danger" type="submit">Permanently delete this account</button></div>
    </form>
</section>
<?php endif; ?>
<?php endif; ?>
<?php staffPageClose(); ?>
