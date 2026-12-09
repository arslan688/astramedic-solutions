<?php
/** Review/update a career application. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/email-status-panel.php';
require_once __DIR__ . '/includes/dashboard-data.php';
require_once __DIR__ . '/includes/career-data.php';
require_once __DIR__ . '/includes/career-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}
$idValue = $_GET['id'] ?? null;
$id = (is_string($idValue) || is_int($idValue))
    ? filter_var($idValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($id === false || $id === null) {
    http_response_code(404);
    exit('Application not found.');
}
$id = (int) $id;
$csrf = adminCsrfToken();
$errorMessage = '';
try {
    $db = adminDb();
    if ($method === 'POST') {
        if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            $errorMessage = 'Your session expired. Reload the page and submit again.';
        } else {
            try {
                $message = careerSaveChanges($db, $user, $id, $_POST);
                $_SESSION['am_career_flash'] = ['id' => $id, 'message' => $message];
                header('Location: /admin/application.php?id=' . $id, true, 303);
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
    $application = careerFind($db, $id);
    if ($application === null) {
        http_response_code(404);
        exit('Application not found.');
    }
    $extra = careerExtraFields($application);
    $history = careerHistory($db, $id);
} catch (Throwable $error) {
    error_log('AstraMedic career application error: ' . $error->getMessage());
    http_response_code(503);
    exit('This application is temporarily unavailable. Please try again later.');
}

$successMessage = '';
$flash = $_SESSION['am_career_flash'] ?? null;
if (is_array($flash) && (int) ($flash['id'] ?? 0) === $id) {
    $successMessage = (string) ($flash['message'] ?? '');
    unset($_SESSION['am_career_flash']);
}
[$statusLabel, $statusClass] = dashboardStatus((string) $application['status']);
$snapshot = careerSnapshot((string) $application['status'], $application['admin_notes'] === null ? null : (string) $application['admin_notes']);
$hasCv = is_string($application['cv_stored_name']) && $application['cv_stored_name'] !== '';
careerPageOpen($user, 'Application #' . $id, $csrf);
?>
<a class="am-back-link" href="/admin/applications.php">← Back to applications</a>
<div class="am-page-heading am-detail-heading">
    <div>
        <p class="am-eyebrow">CAREER APPLICATION #<?= $id ?></p>
        <h1><?= adminEscape((string) $application['full_name']) ?></h1>
        <p>Applied <?= adminEscape(dashboardDate($application['created_at'])) ?> · <?= adminEscape((string) ($application['position_applied'] ?: 'General application')) ?></p>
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
        <?php amRenderEmailStatusPanel($db, $user, 'career_application', $id); ?>
        <section class="am-panel am-detail-section" aria-labelledby="applicant-info">
            <div class="am-panel-heading"><div><h2 id="applicant-info">Applicant information</h2><p>Submitted with the application.</p></div></div>
            <dl class="am-detail-list">
                <div><dt>Full name</dt><dd><?= adminEscape((string) $application['full_name']) ?></dd></div>
                <div><dt>Email</dt><dd><?= adminEscape((string) $application['email']) ?></dd></div>
                <div><dt>Phone</dt><dd><?= adminEscape((string) ($application['phone'] ?: 'Not provided')) ?></dd></div>
                <div><dt>Applied position</dt><dd><?= adminEscape((string) ($application['position_applied'] ?: 'General application')) ?></dd></div>
                <div><dt>Last updated</dt><dd><?= adminEscape(dashboardDate($application['updated_at'])) ?></dd></div>
            </dl>
        </section>

        <?php if ($extra): ?>
            <section class="am-panel am-detail-section" aria-labelledby="professional-info">
                <div class="am-panel-heading"><div><h2 id="professional-info">Personal &amp; professional details</h2></div></div>
                <dl class="am-detail-list">
                    <?php foreach ($extra as $field): ?>
                        <div>
                            <dt><?= adminEscape($field['label']) ?></dt>
                            <dd>
                                <?php if ($field['url']): ?>
                                    <a href="<?= adminEscape($field['value']) ?>" target="_blank" rel="noopener noreferrer" class="am-career-url"><?= adminEscape($field['value']) ?></a>
                                <?php else: ?>
                                    <?= adminEscape($field['value']) ?>
                                <?php endif; ?>
                            </dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            </section>
        <?php endif; ?>

        <section class="am-panel am-detail-section" aria-labelledby="cover-letter">
            <div class="am-panel-heading"><div><h2 id="cover-letter">Message / Cover letter</h2></div></div>
            <p class="am-message-content"><?= adminEscape((string) ($application['cover_letter'] ?: 'No cover letter provided.')) ?></p>
        </section>

        <section class="am-panel am-detail-section" aria-labelledby="career-history">
            <div class="am-panel-heading"><div><h2 id="career-history">Activity history</h2><p>Recent staff updates and CV downloads.</p></div></div>
            <?php if (!$history): ?>
                <p class="am-empty">No staff activity recorded for this application yet.</p>
            <?php else: ?>
                <ul class="am-activity-list">
                    <?php foreach ($history as $event): ?>
                        <li>
                            <span class="am-activity-dot" aria-hidden="true"></span>
                            <div>
                                <strong><?= adminEscape(careerHistoryLabel($event)) ?></strong>
                                <small><?= adminEscape((string) ($event['actor_name'] ?? 'Former staff member')) ?> · <?= adminEscape(dashboardDate($event['created_at'])) ?></small>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <div class="am-detail-side">
        <section class="am-panel am-detail-section" aria-labelledby="resume-title">
            <div class="am-panel-heading"><div><h2 id="resume-title">Applicant CV / Resume</h2><p>Stored outside the public website directory.</p></div></div>
            <div class="am-career-cv">
                <?php if ($hasCv): ?>
                    <p class="am-career-filename"><?= adminEscape((string) ($application['cv_original_name'] ?: 'Resume')) ?></p>
                    <p class="am-career-filemeta"><?= $application['cv_file_size'] !== null ? number_format(((int) $application['cv_file_size']) / 1024, 1) . ' KB' : 'Size unknown' ?></p>
                    <form action="/admin/download-cv.php" method="post">
                        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <button class="am-primary-btn am-save-btn" type="submit">Download CV securely</button>
                    </form>
                    <small>Every authorized download is logged. File is delivered as an attachment, not publicly linked.</small>
                <?php else: ?>
                    <p class="am-empty">No CV is attached to this application.</p>
                <?php endif; ?>
            </div>
        </section>

        <section class="am-panel am-detail-section" aria-labelledby="manage-application">
            <div class="am-panel-heading"><div><h2 id="manage-application">Manage application</h2><p>Status and notes changes are logged.</p></div></div>
            <form method="post" action="/admin/application.php?id=<?= $id ?>" class="am-edit-form">
                <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
                <input type="hidden" name="snapshot" value="<?= adminEscape($snapshot) ?>">
                <div class="am-field">
                    <label for="career-status">Application status</label>
                    <select id="career-status" name="status" required>
                        <?php foreach (careerStatuses() as $value => $label): ?>
                            <option value="<?= adminEscape($value) ?>" <?= $application['status'] === $value ? 'selected' : '' ?>><?= adminEscape($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="am-field">
                    <label for="career-notes">Internal HR notes</label>
                    <textarea id="career-notes" name="admin_notes" rows="9" maxlength="10000" placeholder="Record interview notes, follow-up dates, and next actions..."><?= adminEscape((string) ($application['admin_notes'] ?? '')) ?></textarea>
                    <small>Visible to Super Admin and Sub Admin. Do not store passwords or unnecessary sensitive information. Maximum 12,000 bytes.</small>
                </div>
                <button class="am-primary-btn am-save-btn" type="submit">Save changes</button>
            </form>
        </section>

        <?php if (in_array($user['role'], ['super_admin', 'sub_admin'], true)): ?>
        <section class="am-panel am-detail-section am-cleanup-delete-card" aria-labelledby="delete-career">
            <div class="am-panel-heading"><div><h2 id="delete-career">Delete application</h2>
                <p>This permanently removes this entry and its linked email notifications.</p></div></div>
            <div class="am-cleanup-card-body">
                <a class="am-danger-btn" href="/admin/delete-records.php?kind=career&amp;id=<?= $id ?>">Review permanent deletion</a>
            </div>
        </section>
        <?php endif; ?>
    </div>
</div>
<p class="am-footer-note">Both Super Admin and Sub Admin roles may view or edit applications. Changes and CV downloads are recorded in the activity log.</p>
<?php careerPageClose(); ?>
