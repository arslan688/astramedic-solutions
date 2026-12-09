<?php
/** Two-stage protected deletion of inquiries or career applications. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/cleanup-data.php';
require_once __DIR__ . '/includes/cleanup-shell.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST'); http_response_code(405); exit('Method not allowed.');
}
$csrf = adminCsrfToken();
$mode = 'selected';
$kind = '';
$ids = [];
$cutoff = 0;
$errorText = '';
$stage = 'preview';
$count = 0;
$rows = [];
try {
    $db = adminDb();
    if ($method === 'POST' && !adminValidCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403); throw new DomainException('Invalid session token. Reload the previous page.');
    }
    $source = $method === 'POST' ? $_POST : $_GET;
    $kind = is_string($source['kind'] ?? null) ? $source['kind'] : '';
    $type = cleanupType($kind);
    $mode = is_string($source['mode'] ?? null) ? $source['mode'] : 'selected';
    if (!in_array($mode, ['selected', 'all'], true)) {
        throw new InvalidArgumentException('Unknown cleanup mode.');
    }
    if ($method === 'GET') {
        $id = filter_var($source['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || $id === null || $mode !== 'selected') {
            throw new InvalidArgumentException('Select a valid record.');
        }
        $ids = [(int) $id];
    } elseif ($mode === 'selected') {
        $ids = cleanupIds($source['ids'] ?? null);
    }
    if ($method === 'POST' && ($source['stage'] ?? '') === 'execute') {
        $stage = 'execute';
        $expected = $mode === 'all' ? 'DELETE ALL ' . strtoupper($kind === 'inquiry' ? 'INQUIRIES' : 'APPLICATIONS') : 'DELETE SELECTED';
        if (!is_string($source['confirm_text'] ?? null) || trim($source['confirm_text']) !== $expected) {
            throw new DomainException('Type the confirmation phrase exactly as shown. Nothing was deleted.');
        }
        if ($mode === 'all') {
            cleanupAdminPassword($db, $user, $source['admin_password'] ?? null);
            $cutoff = filter_var($source['cutoff'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($cutoff === false || $cutoff === null) {
                throw new DomainException('Invalid cutoff. Start the deletion review again.');
            }
        }
        $result = cleanupDelete($db, $user, $kind, $mode, $ids, (int) $cutoff);
        $_SESSION['am_cleanup_notice'] = number_format($result['count']) . ' ' . $type['label'] . ' permanently deleted.'
            . ($result['cv_warnings'] > 0 ? ' Attention: ' . $result['cv_warnings'] . ' private CV files could not be removed; check the server error log.' : '');
        header('Location: /admin/records.php', true, 303);
        exit;
    }
    if ($mode === 'all') {
        $info = cleanupAllPreview($db, $kind);
        $count = $info['count'];
        $cutoff = $info['cutoff'];
        if ($count > 2000) {
            throw new DomainException('More than 2,000 records. Delete selected batches first or use an offline retention process.');
        }
        if ($count === 0) {
            throw new DomainException('There are no records to delete.');
        }
    } else {
        $rows = cleanupReadPreview($db, $kind, $ids);
        $count = count($rows);
    }
} catch (InvalidArgumentException | DomainException $e) {
    http_response_code(http_response_code() === 403 ? 403 : 422);
    $errorText = $e->getMessage();
} catch (Throwable $e) {
    error_log('AstraMedic record deletion error: ' . $e->getMessage());
    http_response_code(503);
    $errorText = 'Deletion was not completed. Check the server error log, then refresh your record listing.';
}
cleanupPageOpen($user, 'Confirm deletion', $csrf, 'records');
?>
<a class="am-back-link" href="/admin/records.php">← Back to data cleanup</a>
<div class="am-page-heading"><div><p class="am-eyebrow">PERMANENT DELETION</p><h1>Review deletion request</h1></div></div>
<?php if ($errorText !== ''): ?>
    <div class="am-notice am-notice-error" role="alert"><?= adminEscape($errorText) ?></div>
    <p><a class="am-secondary-btn" href="/admin/records.php">Return safely</a></p>
<?php else: ?>
    <div class="am-cleanup-alert"><strong>Warning:</strong> You are about to permanently delete <?= number_format($count) ?> <?= adminEscape($type['label']) ?>.
        <?php if ($kind === 'career'): ?>Uploaded CVs in private storage will be removed.<?php endif; ?>
        Linked email notifications will be deleted by MariaDB foreign-key cascading. No automatic undo is available.
    </div>
    <?php if ($mode === 'selected'): ?>
    <section class="am-panel am-cleanup-card"><div class="am-cleanup-card-body">
        <h2>Selected records</h2><ul class="am-selected-rows">
        <?php foreach ($rows as $row): ?><li>#<?= (int) $row['id'] ?> — <?= adminEscape((string) $row['full_name']) ?></li><?php endforeach; ?>
        </ul>
    </div></section>
    <?php endif; ?>
    <section class="am-panel am-cleanup-card"><div class="am-cleanup-card-body">
        <form method="post" action="/admin/delete-records.php" class="am-cleanup-confirm-form">
            <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
            <input type="hidden" name="stage" value="execute">
            <input type="hidden" name="kind" value="<?= adminEscape($kind) ?>">
            <input type="hidden" name="mode" value="<?= adminEscape($mode) ?>">
            <?php if ($mode === 'all'): ?><input type="hidden" name="cutoff" value="<?= $cutoff ?>"><?php endif; ?>
            <?php foreach ($ids as $id): ?><input type="hidden" name="ids[]" value="<?= $id ?>"><?php endforeach; ?>
            <?php $phrase = $mode === 'all' ? 'DELETE ALL ' . ($kind === 'inquiry' ? 'INQUIRIES' : 'APPLICATIONS') : 'DELETE SELECTED'; ?>
            <div class="am-field"><label for="confirm-text">Type <strong><?= adminEscape($phrase) ?></strong> to confirm</label>
                <input id="confirm-text" name="confirm_text" type="text" autocomplete="off" required spellcheck="false"></div>
            <?php if ($mode === 'all'): ?>
                <div class="am-field"><label for="admin-password">Re-enter your administrator password</label>
                    <input id="admin-password" name="admin_password" type="password" autocomplete="current-password" required></div>
                <p class="am-help">Only records with IDs up to #<?= $cutoff ?> will be deleted. A maximum of 2,000 records is allowed per operation.</p>
            <?php endif; ?>
            <button class="am-danger-btn" type="submit">Permanently delete <?= number_format($count) ?> records</button>
            <a class="am-secondary-btn" href="/admin/records.php">Cancel</a>
        </form>
    </div></section>
<?php endif; ?>
<?php cleanupPageClose(); ?>
