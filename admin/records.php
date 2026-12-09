<?php
/** Explicit entry point for deleting all inquiries or all career applications. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/cleanup-data.php';
require_once __DIR__ . '/includes/cleanup-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET'); http_response_code(405); exit('Method not allowed.');
}
$csrf = adminCsrfToken();
try {
    $db = adminDb();
    $inquiries = cleanupAllPreview($db, 'inquiry');
    $careers = cleanupAllPreview($db, 'career');
} catch (Throwable $e) {
    error_log('AstraMedic cleanup counters error: ' . $e->getMessage());
    http_response_code(503); exit('The cleanup page is temporarily unavailable.');
}
$notice = $_SESSION['am_cleanup_notice'] ?? null;
unset($_SESSION['am_cleanup_notice']);
cleanupPageOpen($user, 'Data cleanup', $csrf, 'records');
?>
<div class="am-page-heading">
    <div><p class="am-eyebrow">AUTHORIZED ADMINS</p><h1>Data cleanup</h1>
    <p>Remove selected submissions from their lists, or review an entire collection before clearing it.</p></div>
</div>
<?php if (is_string($notice)): ?><div class="am-notice am-notice-success" role="status"><?= adminEscape($notice) ?></div><?php endif; ?>
<div class="am-cleanup-alert" role="note">
    <strong>Permanent deletion.</strong> Deleted submissions cannot be recovered without a backup.
    Related email notification records will also be deleted. Removing career applications also removes their stored CVs.
    Audit history remains unless separately purged.
</div>
<div class="am-cleanup-cards">
    <?php foreach ([['inquiry', $inquiries, 'Contact inquiries', '/admin/inquiries.php'], ['career', $careers, 'Career applications', '/admin/applications.php']] as [$kind, $info, $label, $listUrl]): ?>
    <section class="am-panel am-cleanup-card">
        <div class="am-panel-heading"><div><h2><?= adminEscape($label) ?></h2><p><?= number_format($info['count']) ?> current records</p></div></div>
        <div class="am-cleanup-card-body">
            <p>For individual deletion, open a record or select checkboxes from the <a href="<?= $listUrl ?>">listing</a>.</p>
            <form method="post" action="/admin/delete-records.php">
                <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
                <input type="hidden" name="stage" value="preview">
                <input type="hidden" name="kind" value="<?= $kind ?>">
                <input type="hidden" name="mode" value="all">
                <button type="submit" class="am-danger-btn" <?= $info['count'] === 0 ? 'disabled' : '' ?>>Review deleting all <?= adminEscape($label) ?></button>
            </form>
        </div>
    </section>
    <?php endforeach; ?>
</div>
<p class="am-footer-note">“Delete all” requires typing an exact confirmation phrase and entering your current administrator password. It deletes records existing at the time of confirmation, not subsequent submissions.</p>
<?php cleanupPageClose(); ?>
