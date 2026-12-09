<?php
/** Staff directory. Super Admin-only, read-only GET. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/staff-data.php';
require_once __DIR__ . '/includes/staff-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin']);
$csrf = adminCsrfToken();
$search = $_GET['q'] ?? '';
$search = is_string($search) ? substr(trim($search), 0, 100) : '';
$role = $_GET['role'] ?? '';
$role = is_string($role) && isset(staffRoles()[$role]) ? $role : '';
$status = $_GET['status'] ?? '';
$status = is_string($status) && in_array($status, ['active','disabled'], true) ? $status : '';
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) ?: 1;
try {
    $data = staffCountAndList(adminDb(), $search, $role, $status, (int)$page);
} catch (Throwable $e) {
    error_log('Staff listing error: ' . $e->getMessage());
    http_response_code(503);
    exit('Staff directory temporarily unavailable.');
}
$base = ['/admin/staff.php', '?q=' . urlencode($search) . '&role=' . urlencode($role) . '&status=' . urlencode($status) . '&page='];
staffPageOpen($user, 'Staff accounts', $csrf);
?>
<div class="am-page-heading am-staff-heading">
    <div><p class="am-eyebrow">USER MANAGEMENT</p><h1>Staff accounts</h1><p>Manage access to the AstraMedic administration system.</p></div>
    <a class="am-staff-primary" href="/admin/staff-user.php">+ Create staff account</a>
</div>
<?php if (($_GET['deleted'] ?? '') === '1'): ?>
<div class="am-staff-notice am-staff-success" role="status">Administrator account deleted. Existing sessions for this account are invalid.</div>
<?php endif; ?>
<section class="am-staff-card" aria-label="Find staff">
    <form class="am-staff-filters" method="get" action="/admin/staff.php">
        <label>Search by name, email or ID<input name="q" type="search" maxlength="100" value="<?= adminEscape($search) ?>" placeholder="Search accounts"></label>
        <label>Role<select name="role"><option value="">All roles</option><?php foreach (staffRoles() as $key=>$label): ?><option value="<?= adminEscape($key) ?>" <?= $role===$key?'selected':'' ?>><?= adminEscape($label) ?></option><?php endforeach; ?></select></label>
        <label>Status<select name="status"><option value="">All statuses</option><option value="active" <?= $status==='active'?'selected':'' ?>>Active</option><option value="disabled" <?= $status==='disabled'?'selected':'' ?>>Disabled</option></select></label>
        <button class="am-staff-primary" type="submit">Apply filters</button>
        <a class="am-staff-secondary" href="/admin/staff.php">Clear</a>
    </form>
</section>
<section class="am-staff-card" aria-label="Staff account list">
    <div class="am-staff-card-top"><h2>Accounts</h2><span><?= number_format($data['total']) ?> result<?= $data['total']===1?'':'s' ?></span></div>
    <div class="am-table-scroll">
        <table class="am-table am-staff-table">
            <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last login</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($data['rows'] as $entry): ?>
                <tr>
                    <td><strong><?= adminEscape((string)$entry['full_name']) ?></strong><small>#<?= (int)$entry['id'] ?> <?= (int)$entry['id']===(int)$user['id']?'· You':'' ?></small></td>
                    <td><?= adminEscape((string)$entry['email']) ?></td>
                    <td><?= adminEscape(staffRoleLabel((string)$entry['role'])) ?></td>
                    <td><span class="am-staff-badge <?= (int)$entry['is_active']===1?'am-staff-on':'am-staff-off' ?>"><?= (int)$entry['is_active']===1?'Active':'Disabled' ?></span></td>
                    <td><?= adminEscape(staffDate($entry['last_login_at'])) ?></td>
                    <td><a class="am-staff-link" href="/admin/staff-user.php?id=<?= (int)$entry['id'] ?>">Manage</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($data['rows'] === []): ?><tr><td colspan="6">No staff accounts match the selected filters.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($data['pages'] > 1): ?>
    <nav class="am-staff-pages" aria-label="Staff pages">
        <span>Page <?= $data['page'] ?> of <?= $data['pages'] ?></span>
        <?php if ($data['page'] > 1): ?><a href="<?= adminEscape($base[0].$base[1].($data['page']-1)) ?>">Previous</a><?php endif; ?>
        <?php if ($data['page'] < $data['pages']): ?><a href="<?= adminEscape($base[0].$base[1].($data['page']+1)) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
</section>
<p class="am-staff-footnote">Disabling a staff account revokes access on its next request. Permanent deletion is available from Manage, but consider disabling accounts to preserve an easier-to-review audit trail.</p>
<?php staffPageClose(); ?>
