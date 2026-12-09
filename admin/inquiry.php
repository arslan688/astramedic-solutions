<?php
/** Read or update one AstraMedic contact inquiry. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/email-status-panel.php';
require_once __DIR__ . '/includes/dashboard-data.php';
require_once __DIR__ . '/includes/inquiry-data.php';
require_once __DIR__ . '/includes/inquiry-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');

$user = adminRequireAuth(['super_admin', 'sub_admin']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

$idRaw = $_GET['id'] ?? null;
$id = (is_string($idRaw) || is_int($idRaw))
    ? filter_var($idRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($id === false || $id === null) {
    http_response_code(404);
    exit('Inquiry not found.');
}
$id = (int) $id;
$csrf = adminCsrfToken();
$errorMessage = '';

try {
    $db = adminDb();
    if ($method === 'POST') {
        if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            $errorMessage = 'Your session expired. Reload this page and submit again.';
        } else {
            try {
                $message = inquirySaveChanges($db, $user, $id, $_POST);
                $_SESSION['am_inquiry_flash'] = ['id' => $id, 'message' => $message];
                header('Location: /admin/inquiry.php?id=' . $id, true, 303);
                exit;
            } catch (InvalidArgumentException $error) {
                http_response_code(422);
                $errorMessage = $error->getMessage();
            } catch (DomainException $error) {
                http_response_code(409);
                $errorMessage = $error->getMessage();
            }
        }
    }

    $inquiry = inquiryFind($db, $id);
    if ($inquiry === null) {
        http_response_code(404);
        exit('Inquiry not found.');
    }
    $extra = inquiryExtraFields($inquiry);
    $history = inquiryHistory($db, $id);
} catch (Throwable $error) {
    error_log('AstraMedic inquiry detail error: ' . $error->getMessage());
    http_response_code(503);
    exit('This inquiry is temporarily unavailable. Please try again later.');
}

$successMessage = '';
$flash = $_SESSION['am_inquiry_flash'] ?? null;
if (is_array($flash) && (int) ($flash['id'] ?? 0) === $id) {
    $successMessage = (string) ($flash['message'] ?? '');
    unset($_SESSION['am_inquiry_flash']);
}
[$statusLabel, $statusClass] = dashboardStatus((string) $inquiry['status']);
$snapshot = inquirySnapshot((string) $inquiry['status'], $inquiry['admin_notes'] === null ? null : (string) $inquiry['admin_notes']);
inquiryPageOpen($user, 'Inquiry #' . $id, $csrf);
?>
<a class="am-back-link" href="/admin/inquiries.php">← Back to inquiries</a>
<div class="am-page-heading am-detail-heading">
    <div>
        <p class="am-eyebrow">CUSTOMER INQUIRY #<?= $id ?></p>
        <h1><?= adminEscape((string) $inquiry['full_name']) ?></h1>
        <p>Received <?= adminEscape(dashboardDate($inquiry['created_at'])) ?> · <?= adminEscape((string) $inquiry['service']) ?></p>
    </div>
    <span class="am-status am-status-<?= adminEscape($statusClass) ?>"><?= adminEscape($statusLabel) ?></span>
</div>

<?php if ($successMessage !== ''): ?>
    <div class="am-notice am-notice-success" role="status"><?= adminEscape($successMessage) ?></div>
<?php endif; ?>
<?php if ($errorMessage !== ''): ?>
    <div class="am-notice am-notice-error" role="alert"><?= adminEscape($errorMessage) ?></div>
<?php endif; ?>

<div class="am-detail-grid">
    <div class="am-detail-main">
        <?php amRenderEmailStatusPanel($db, $user, 'contact_inquiry', $id); ?>
        <section class="am-panel am-detail-section" aria-labelledby="contact-information">
            <div class="am-panel-heading"><div><h2 id="contact-information">Contact information</h2><p>Details received with the submission.</p></div></div>
            <dl class="am-detail-list">
                <div><dt>Full name</dt><dd><?= adminEscape((string) $inquiry['full_name']) ?></dd></div>
                <div><dt>Email</dt><dd><?= adminEscape((string) $inquiry['email']) ?></dd></div>
                <div><dt>Phone</dt><dd><?= adminEscape((string) ($inquiry['phone'] ?: 'Not provided')) ?></dd></div>
                <div><dt>Service</dt><dd><?= adminEscape((string) $inquiry['service']) ?></dd></div>
                <div><dt>Form source</dt><dd><?= adminEscape(ucwords(str_replace('-', ' ', (string) $inquiry['form_key']))) ?></dd></div>
                <div><dt>Last updated</dt><dd><?= adminEscape(dashboardDate($inquiry['updated_at'])) ?></dd></div>
            </dl>
        </section>

        <?php if ($extra): ?>
            <section class="am-panel am-detail-section" aria-labelledby="extra-fields">
                <div class="am-panel-heading"><div><h2 id="extra-fields">Page-specific information</h2><p>Fields supplied by this service page.</p></div></div>
                <dl class="am-detail-list">
                    <?php foreach ($extra as $field): ?>
                        <div><dt><?= adminEscape($field['label']) ?></dt><dd><?= adminEscape($field['value']) ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </section>
        <?php endif; ?>

        <section class="am-panel am-detail-section" aria-labelledby="customer-message">
            <div class="am-panel-heading"><div><h2 id="customer-message">Customer message</h2></div></div>
            <p class="am-message-content"><?= adminEscape((string) $inquiry['message']) ?></p>
        </section>

        <section class="am-panel am-detail-section" aria-labelledby="inquiry-history">
            <div class="am-panel-heading"><div><h2 id="inquiry-history">Activity history</h2><p>Recent changes made by authorized staff.</p></div></div>
            <?php if (!$history): ?>
                <p class="am-empty">No changes have been recorded for this inquiry yet.</p>
            <?php else: ?>
                <ul class="am-activity-list">
                    <?php foreach ($history as $event): ?>
                        <li>
                            <span class="am-activity-dot" aria-hidden="true"></span>
                            <div>
                                <strong><?= adminEscape(inquiryHistoryLabel($event)) ?></strong>
                                <small><?= adminEscape((string) ($event['actor_name'] ?? 'Former staff member')) ?> · <?= adminEscape(dashboardDate($event['created_at'])) ?></small>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <div class="am-detail-side">
        <section class="am-panel am-detail-section" aria-labelledby="manage-inquiry">
            <div class="am-panel-heading"><div><h2 id="manage-inquiry">Manage inquiry</h2><p>Changes are recorded in the audit log.</p></div></div>
            <form method="post" action="/admin/inquiry.php?id=<?= $id ?>" class="am-edit-form">
                <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
                <input type="hidden" name="snapshot" value="<?= adminEscape($snapshot) ?>">
                <div class="am-field">
                    <label for="inquiry-status">Inquiry status</label>
                    <select id="inquiry-status" name="status" required>
                        <?php foreach (inquiryStatuses() as $value => $label): ?>
                            <option value="<?= adminEscape($value) ?>" <?= $inquiry['status'] === $value ? 'selected' : '' ?>><?= adminEscape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="am-field">
                    <label for="admin-notes">Internal notes</label>
                    <textarea id="admin-notes" name="admin_notes" rows="9" maxlength="10000"
                              placeholder="Record follow-ups, outcomes and next actions..."><?= adminEscape((string) ($inquiry['admin_notes'] ?? '')) ?></textarea>
                    <small>Private to authorized staff. Do not store passwords or unnecessary sensitive information. Maximum 12,000 bytes.</small>
                </div>
                <button type="submit" class="am-primary-btn am-save-btn">Save changes</button>
            </form>
        </section>

        <?php if (in_array($user['role'], ['super_admin', 'sub_admin'], true)): ?>
        <section class="am-panel am-detail-section am-cleanup-delete-card" aria-labelledby="delete-inquiry">
            <div class="am-panel-heading"><div><h2 id="delete-inquiry">Delete inquiry</h2>
                <p>This permanently removes this entry and its linked email notifications.</p></div></div>
            <div class="am-cleanup-card-body">
                <a class="am-danger-btn" href="/admin/delete-records.php?kind=inquiry&amp;id=<?= $id ?>">Review permanent deletion</a>
            </div>
        </section>
        <?php endif; ?>
    </div>
</div>
<p class="am-footer-note">This page is available to Super Admin and Sub Admin roles. Changes are validated on the server and recorded together with audit entries.</p>
<?php inquiryPageClose(); ?>
