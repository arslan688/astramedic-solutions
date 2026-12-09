<?php
/** Read, filter, and select admin activity logs. Administrator only. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/dashboard-data.php';
require_once __DIR__ . '/includes/cleanup-data.php';
require_once __DIR__ . '/includes/cleanup-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET'); http_response_code(405); exit('Method not allowed.');
}
$csrf = adminCsrfToken();
$filters = cleanupLogFilters($_GET);
try {
    $db = adminDb();
    $listing = cleanupLogListing($db, $filters);
    $actions = $db->query('SELECT DISTINCT action FROM admin_activity_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    error_log('AstraMedic audit listing error: ' . $e->getMessage());
    http_response_code(503); exit('Activity logs are temporarily unavailable.');
}
$exportQuery = parse_url(cleanupLogUrl($filters, 1), PHP_URL_QUERY);
$exportUrl = '/admin/export-logs.php' . (is_string($exportQuery) && $exportQuery !== '' ? '?' . $exportQuery : '');
$notice = $_SESSION['am_audit_notice'] ?? null;
unset($_SESSION['am_audit_notice']);
cleanupPageOpen($user, 'Activity logs', $csrf, 'activity');
?>
<div class="am-page-heading"><div><p class="am-eyebrow">AUTHORIZED ADMINS</p><h1>Activity logs</h1>
    <p>Review who changed records, downloaded CVs, signed in, or performed maintenance.</p></div>
    <span class="am-count-pill"><?= number_format($listing['total']) ?> matching</span>
</div>
<?php if (is_string($notice)): ?><div class="am-notice am-notice-success" role="status"><?= adminEscape($notice) ?></div><?php endif; ?>
<p><a class="am-secondary-btn" href="<?= adminEscape($exportUrl) ?>">Export filtered activity as CSV</a></p>
<div class="am-cleanup-alert">Activity logs are security records. Export them before purging. The login system relies on recent failed-login entries for rate limiting, so those entries cannot be removed during their 15-minute protection window.</div>
<section class="am-panel am-inquiries-panel">
    <div class="am-panel-heading"><div><h2>Filter activity</h2><p>Read-only search; log deletion is a separate confirmed action.</p></div></div>
    <form method="get" action="/admin/activity-logs.php" class="am-filter-form">
        <div class="am-field"><label for="log-action">Action</label>
            <select name="action" id="log-action"><option value="">All actions</option>
            <?php foreach ($actions as $action): ?><option value="<?= adminEscape((string)$action) ?>" <?= $filters['action'] === $action ? 'selected' : '' ?>><?= adminEscape(ucwords(str_replace('_', ' ', (string)$action))) ?></option><?php endforeach; ?>
            </select></div>
        <div class="am-field"><label for="log-type">Record type</label>
            <select name="entity_type" id="log-type"><option value="">All types</option>
            <?php foreach (['admin_user' => 'Admin user', 'contact_inquiry' => 'Inquiry', 'career_application' => 'Career application', 'email_notification' => 'Email notification', 'system' => 'System'] as $val => $label): ?>
                <option value="<?= $val ?>" <?= $filters['entity_type'] === $val ? 'selected' : '' ?>><?= adminEscape($label) ?></option>
            <?php endforeach; ?></select></div>
        <div class="am-filter-actions"><button class="am-primary-btn" type="submit">Apply filters</button>
            <a class="am-secondary-btn" href="/admin/activity-logs.php">Clear</a></div>
    </form>
</section>
<section class="am-panel am-inquiries-panel">
    <div class="am-panel-heading"><div><h2>Recorded actions</h2><p>25 entries per page, newest first</p></div></div>
    <?php if (!$listing['rows']): ?><p class="am-empty">No activity matches these filters.</p>
    <?php else: ?>
    <form method="post" action="/admin/delete-logs.php" class="am-cleanup-selection">
        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
        <input type="hidden" name="stage" value="preview">
        <input type="hidden" name="mode" value="selected">
        <div class="am-table-scroll">
        <table class="am-table am-cleanup-table">
            <thead><tr>
                <th scope="col"><input type="checkbox" class="am-select-page" aria-label="Select all visible log records"></th>
                <th scope="col">When</th><th scope="col">Staff</th><th scope="col">Action</th><th scope="col">Type / ID</th><th scope="col">IP</th><th scope="col">Details</th>
            </tr></thead>
            <tbody>
            <?php foreach ($listing['rows'] as $log): ?>
            <tr>
                <td><input type="checkbox" name="ids[]" value="<?= (int)$log['id'] ?>" class="am-row-select" aria-label="Select log #<?= (int)$log['id'] ?>"></td>
                <td class="am-date"><?= adminEscape(dashboardDate($log['created_at'])) ?> <small>#<?= (int)$log['id'] ?></small></td>
                <td><?= adminEscape((string)($log['actor_name'] ?? 'System / unknown')) ?></td>
                <td><?= adminEscape(ucwords(str_replace('_', ' ', (string)$log['action']))) ?></td>
                <td><?= adminEscape(ucwords(str_replace('_', ' ', (string)$log['entity_type']))) ?><?= $log['entity_id'] ? ' #' . (int)$log['entity_id'] : '' ?></td>
                <td><?= adminEscape((string)($log['ip_address'] ?? '')) ?></td>
                <td><code class="am-log-details"><?= adminEscape((string)($log['details'] ?: '—')) ?></code></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <div class="am-cleanup-toolbar"><span>Only checked rows on this page will be removed.</span>
            <button type="submit" class="am-danger-btn">Review selected log deletion</button></div>
    </form>
    <?php if ($listing['pages'] > 1): ?>
    <nav class="am-pagination" aria-label="Log pages"><span>Page <?= $listing['page'] ?> of <?= $listing['pages'] ?></span><div>
    <?php if ($listing['page'] > 1): ?><a class="am-secondary-btn" href="<?= adminEscape(cleanupLogUrl($filters, $listing['page'] - 1)) ?>">Previous</a><?php endif; ?>
    <?php if ($listing['page'] < $listing['pages']): ?><a class="am-secondary-btn" href="<?= adminEscape(cleanupLogUrl($filters, $listing['page'] + 1)) ?>">Next</a><?php endif; ?>
    </div></nav><?php endif; ?>
    <?php endif; ?>
</section>
<section class="am-panel am-cleanup-card">
    <div class="am-panel-heading"><div><h2>Clear all eligible activity logs</h2><p>Requires your administrator password and an exact confirmation phrase.</p></div></div>
    <div class="am-cleanup-card-body">
        <form method="post" action="/admin/delete-logs.php">
            <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
            <input type="hidden" name="stage" value="preview"><input type="hidden" name="mode" value="all">
            <button type="submit" class="am-danger-btn">Review deleting all eligible logs</button>
        </form>
    </div>
</section>
<p class="am-footer-note">Purging logs weakens the audit trail. For production, keep an independent, access-restricted backup or append-only audit store. The current purge operation itself is recorded after earlier entries are deleted.</p>
<?php cleanupPageClose(); ?>
