<?php
/** Authorized admins two-stage activity log purge. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/cleanup-data.php';
require_once __DIR__ . '/includes/cleanup-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); http_response_code(405); exit('Method not allowed.');
}
$csrf = adminCsrfToken();
$errorText = '';
$mode = '';
$ids = [];
$count = 0;
$cutoff = 0;
try {
    if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403); throw new DomainException('Session token expired. Reload the logs page.');
    }
    $db = adminDb();
    $mode = is_string($_POST['mode'] ?? null) ? $_POST['mode'] : '';
    if (!in_array($mode, ['selected', 'all'], true)) {
        throw new InvalidArgumentException('Unknown log cleanup mode.');
    }
    if ($mode === 'selected') {
        $ids = cleanupIds($_POST['ids'] ?? null, 50);
    }
    if (($_POST['stage'] ?? '') === 'execute') {
        $phrase = $mode === 'all' ? 'DELETE ALL LOGS' : 'DELETE SELECTED LOGS';
        if (!is_string($_POST['confirm_text'] ?? null) || trim($_POST['confirm_text']) !== $phrase) {
            throw new DomainException('Confirmation phrase does not match. No logs were removed.');
        }
        if ($mode === 'all') {
            cleanupAdminPassword($db, $user, $_POST['admin_password'] ?? null);
            $cutoff = filter_var($_POST['cutoff'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($cutoff === false || $cutoff === null) {
                throw new DomainException('Invalid log cutoff. Start again.');
            }
        }
        $deleted = cleanupDeleteLogs($db, $user, $mode, $ids, (int) $cutoff);
        $_SESSION['am_audit_notice'] = number_format($deleted) . ' activity logs removed. A new purge event was recorded.';
        header('Location: /admin/activity-logs.php', true, 303); exit;
    }
    $preview = cleanupLogsPreview($db, $mode, $ids);
    $count = $preview['count'];
    $cutoff = $preview['cutoff'];
    if ($count === 0) {
        throw new DomainException('There are no eligible log entries to remove.');
    }
} catch (InvalidArgumentException | DomainException $e) {
    http_response_code(http_response_code() === 403 ? 403 : 422);
    $errorText = $e->getMessage();
} catch (Throwable $e) {
    error_log('AstraMedic log deletion error: ' . $e->getMessage());
    http_response_code(503); $errorText = 'The operation could not be completed. Check the server log.';
}
cleanupPageOpen($user, 'Confirm log deletion', $csrf, 'activity');
?>
<a class="am-back-link" href="/admin/activity-logs.php">← Back to activity logs</a>
<div class="am-page-heading"><div><p class="am-eyebrow">AUTHORIZED ADMINS</p><h1>Confirm log deletion</h1></div></div>
<?php if ($errorText !== ''): ?>
<div class="am-notice am-notice-error" role="alert"><?= adminEscape($errorText) ?></div>
<p><a class="am-secondary-btn" href="/admin/activity-logs.php">Return to logs</a></p>
<?php else: ?>
<div class="am-cleanup-alert"><strong>Audit history will be erased:</strong> <?= number_format($count) ?> eligible log records.
    Recent failed-login entries within 15 minutes are protected and excluded. This purge will generate one new audit entry.</div>
<section class="am-panel am-cleanup-card"><div class="am-cleanup-card-body">
    <form method="post" action="/admin/delete-logs.php" class="am-cleanup-confirm-form">
        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
        <input type="hidden" name="stage" value="execute"><input type="hidden" name="mode" value="<?= adminEscape($mode) ?>">
        <?php if ($mode === 'all'): ?><input type="hidden" name="cutoff" value="<?= $cutoff ?>"><?php endif; ?>
        <?php foreach ($ids as $id): ?><input type="hidden" name="ids[]" value="<?= $id ?>"><?php endforeach; ?>
        <?php $phrase = $mode === 'all' ? 'DELETE ALL LOGS' : 'DELETE SELECTED LOGS'; ?>
        <div class="am-field"><label for="log-confirm">Type <strong><?= adminEscape($phrase) ?></strong></label>
            <input type="text" name="confirm_text" id="log-confirm" autocomplete="off" required spellcheck="false"></div>
        <?php if ($mode === 'all'): ?><div class="am-field"><label for="log-password">Your administrator password</label>
            <input type="password" name="admin_password" id="log-password" required autocomplete="current-password"></div><?php endif; ?>
        <button class="am-danger-btn" type="submit">Permanently delete eligible logs</button>
        <a class="am-secondary-btn" href="/admin/activity-logs.php">Cancel</a>
    </form>
</div></section>
<?php endif; ?>
<?php cleanupPageClose(); ?>
