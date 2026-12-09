<?php
/** AstraMedic inquiry listing with server-side role authorization and pagination. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/dashboard-data.php';
require_once __DIR__ . '/includes/inquiry-data.php';
require_once __DIR__ . '/includes/inquiry-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');

$user = adminRequireAuth(['super_admin', 'sub_admin']);
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}
$csrf = adminCsrfToken();
$filters = inquiryFilterInput($_GET);
try {
    $db = adminDb();
    $services = inquiryServices($db);
    if ($filters['service'] !== '' && !in_array($filters['service'], $services, true)) {
        $filters['service'] = '';
    }
    $listing = inquiryListing($db, $filters);
} catch (Throwable $error) {
    error_log('AstraMedic inquiry listing error: ' . $error->getMessage());
    http_response_code(503);
    exit('Inquiries are temporarily unavailable. Please try again later.');
}

inquiryPageOpen($user, 'Inquiries', $csrf);
?>
<div class="am-page-heading">
    <div>
        <p class="am-eyebrow">CUSTOMER INQUIRIES</p>
        <h1>Manage inquiries</h1>
        <p>Search submissions, review details, and follow up on service requests.</p>
    </div>
    <span class="am-count-pill"><?= number_format($listing['total']) ?> matching</span>
</div>

<section class="am-panel am-inquiries-panel" aria-labelledby="search-title">
    <div class="am-panel-heading">
        <div><h2 id="search-title">Search and filter</h2><p>Results are fetched directly from MariaDB.</p></div>
    </div>
    <form action="/admin/inquiries.php" method="get" class="am-filter-form">
        <div class="am-field am-search-field">
            <label for="search-q">Search inquiries</label>
            <input id="search-q" name="q" type="search" maxlength="120"
                   placeholder="Name, email, phone, message or ID"
                   value="<?= adminEscape($filters['q']) ?>">
        </div>
        <div class="am-field">
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">All statuses</option>
                <?php foreach (inquiryStatuses() as $value => $label): ?>
                    <option value="<?= adminEscape($value) ?>" <?= $filters['status'] === $value ? 'selected' : '' ?>><?= adminEscape($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="am-field">
            <label for="service">Service</label>
            <select id="service" name="service">
                <option value="">All services</option>
                <?php foreach ($services as $service): ?>
                    <option value="<?= adminEscape((string) $service) ?>" <?= $filters['service'] === $service ? 'selected' : '' ?>><?= adminEscape((string) $service) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="am-filter-actions">
            <button type="submit" class="am-primary-btn">Apply filters</button>
            <a href="/admin/inquiries.php" class="am-secondary-btn">Clear</a>
        </div>
    </form>
</section>

<!-- Scoped CSV downloads: protected POST endpoints with CSRF, not public links. -->
<section class="am-panel am-inquiries-panel" aria-label="Export inquiries as CSV">
    <div class="am-panel-heading">
        <div>
            <h2>Export inquiries</h2>
            <p>Download a CSV file for internal use. Files contain personal information; store them securely.</p>
        </div>
    </div>
    <div class="am-cleanup-toolbar">
        <span>Exports include all matching records across every page, not just the visible 20 rows.</span>
        <form method="post" action="/admin/export-inquiries.php">
            <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
            <input type="hidden" name="scope" value="filtered">
            <input type="hidden" name="q" value="<?= adminEscape($filters['q']) ?>">
            <input type="hidden" name="status" value="<?= adminEscape($filters['status']) ?>">
            <input type="hidden" name="service" value="<?= adminEscape($filters['service']) ?>">
            <button type="submit" class="am-secondary-btn">Export filtered CSV (<?= number_format($listing['total']) ?>)</button>
        </form>
        <form method="post" action="/admin/export-inquiries.php">
            <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
            <input type="hidden" name="scope" value="all">
            <button type="submit" class="am-primary-btn">Export all CSV</button>
        </form>
    </div>
</section>

<section class="am-panel am-inquiries-panel" aria-label="Matching inquiries">
    <div class="am-panel-heading">
        <div>
            <h2>Inquiries</h2>
            <p>Showing <?= number_format($listing['from']) ?>–<?= number_format($listing['to']) ?> of <?= number_format($listing['total']) ?></p>
        </div>
        <span class="am-readonly">20 per page</span>
    </div>
    <?php if (!$listing['rows']): ?>
        <p class="am-empty">No inquiries match these filters. Try another search or clear the filters.</p>
    <?php else: ?>
        <?php if (in_array($user['role'], ['super_admin', 'sub_admin'], true)): ?>
        <form method="post" action="/admin/delete-records.php" class="am-cleanup-selection">
            <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
            <input type="hidden" name="stage" value="preview">
            <input type="hidden" name="mode" value="selected">
            <input type="hidden" name="kind" value="inquiry">
        <?php endif; ?>
        <div class="am-table-scroll">
            <table class="am-table am-inquiries-table">
                <thead>
                    <tr>
                        <?php if (in_array($user['role'], ['super_admin', 'sub_admin'], true)): ?>
                            <th scope="col"><input type="checkbox" class="am-select-page" aria-label="Select all visible records"></th>
                        <?php endif; ?>
                        <th scope="col">Contact</th>
                        <th scope="col">Service</th>
                        <th scope="col">Source</th>
                        <th scope="col">Status</th>
                        <th scope="col">Received</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($listing['rows'] as $record): ?>
                        <?php [$statusLabel, $statusClass] = dashboardStatus((string) $record['status']); ?>
                        <tr>
                            <?php if (in_array($user['role'], ['super_admin', 'sub_admin'], true)): ?>
                                <td><input type="checkbox" class="am-row-select" name="ids[]" value="<?= (int)$record['id'] ?>" aria-label="Select record #<?= (int)$record['id'] ?>"></td>
                            <?php endif; ?>
                            <td>
                                <strong><?= adminEscape((string) $record['full_name']) ?></strong>
                                <small><?= adminEscape((string) $record['email']) ?> · #<?= (int) $record['id'] ?></small>
                            </td>
                            <td><?= adminEscape((string) $record['service']) ?></td>
                            <td><?= adminEscape(ucwords(str_replace('-', ' ', (string) $record['form_key']))) ?></td>
                            <td><span class="am-status am-status-<?= adminEscape($statusClass) ?>"><?= adminEscape($statusLabel) ?></span></td>
                            <td class="am-date"><?= adminEscape(dashboardDate($record['created_at'])) ?></td>
                            <td><a class="am-table-link" href="/admin/inquiry.php?id=<?= (int) $record['id'] ?>">View details</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (in_array($user['role'], ['super_admin', 'sub_admin'], true)): ?>
            <div class="am-cleanup-toolbar"><span>Select individual records from this page.</span>
                <button type="submit" class="am-danger-btn">Review deleting selected</button>
                <a class="am-secondary-btn" href="/admin/records.php">Delete all / Data cleanup</a>
            </div>
        </form>
        <?php endif; ?>
        <?php if ($listing['pages'] > 1): ?>
            <nav class="am-pagination" aria-label="Inquiry results pages">
                <span>Page <?= $listing['page'] ?> of <?= $listing['pages'] ?></span>
                <div>
                    <?php if ($listing['page'] > 1): ?>
                        <a class="am-secondary-btn" href="<?= adminEscape(inquiryListUrl($filters, $listing['page'] - 1)) ?>">Previous</a>
                    <?php endif; ?>
                    <?php if ($listing['page'] < $listing['pages']): ?>
                        <a class="am-secondary-btn" href="<?= adminEscape(inquiryListUrl($filters, $listing['page'] + 1)) ?>">Next</a>
                    <?php endif; ?>
                </div>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<p class="am-footer-note">Both Super Admin and Sub Admin accounts may view customer inquiries. Times are displayed in the MariaDB server time zone.</p>
<?php inquiryPageClose(); ?>
