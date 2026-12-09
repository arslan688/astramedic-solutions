<?php
/** Authorized-admin notification queue monitor. Does NOT send mail from HTTP requests. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
$pdo = adminDb();
$csrf = adminCsrfToken();

$statuses = ['pending', 'processing', 'sent', 'failed'];
$types = ['contact_inquiry', 'career_application'];
$selectedStatus = (string) ($_GET['status'] ?? '');
$selectedType = (string) ($_GET['type'] ?? '');
if (!in_array($selectedStatus, $statuses, true)) {$selectedStatus = '';}
if (!in_array($selectedType, $types, true)) {$selectedType = '';}
$pageRaw = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = is_int($pageRaw) ? min(100000, $pageRaw) : 1;
$notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Invalid form token. Reload the page and try again.');
    }
    $id = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!is_int($id)) {
        http_response_code(400);
        exit('Invalid notification ID.');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("UPDATE email_notifications
            SET status = 'pending', attempt_count = 0,
                next_attempt_at = NULL, last_error = NULL
            WHERE id = :id AND status = 'failed'");
        $stmt->execute([':id' => $id]);
        $changed = $stmt->rowCount() === 1;
        if ($changed) {
            $stmt = $pdo->prepare("INSERT INTO admin_activity_logs
                (admin_user_id, actor_name, action, entity_type, entity_id, details, ip_address, user_agent)
                VALUES (:admin_id, :actor_name, 'notification_requeued', 'email_notification',
                        :entity_id, :details, :ip, :ua)");
            $stmt->execute([
                ':admin_id' => (int) $user['id'],
                ':actor_name' => (string) $user['full_name'],
                ':entity_id' => $id,
                ':details' => json_encode(['notification_id' => $id, 'previous_status' => 'failed'], JSON_THROW_ON_ERROR),
                ':ip' => adminRequestIp(),
                ':ua' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();}
        error_log('Email requeue failed: ' . $e->getMessage());
        http_response_code(503);
        exit('Could not requeue notification.');
    }
    header('Location: /admin/email-notifications.php?result=' . ($changed ? 'queued' : 'unchanged'), true, 303);
    exit;
}

$result = (string) ($_GET['result'] ?? '');
if ($result === 'queued') {$notice = 'The failed notification was reset to pending. The CLI worker will send it when eligible.';}
if ($result === 'unchanged') {$notice = 'No failed notification with that ID was found.';}

$where = [];
$params = [];
if ($selectedStatus !== '') {$where[] = 'status = :status'; $params[':status'] = $selectedStatus;}
if ($selectedType !== '') {$where[] = 'notification_type = :type'; $params[':type'] = $selectedType;}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
try {
    $totals = ['pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) AS amount FROM email_notifications GROUP BY status') as $r) {
        $totals[(string)$r['status']] = (int)$r['amount'];
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM email_notifications' . $whereSql);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / 25));
    $page = min($page, $pages);
    $offset = ($page - 1) * 25;
    $stmt = $pdo->prepare('SELECT id, notification_type, contact_inquiry_id, career_application_id,
           recipient_email, email_subject, status, attempt_count, next_attempt_at, last_attempt_at,
           sent_at, last_error, created_at FROM email_notifications'
           . $whereSql . ' ORDER BY id DESC LIMIT :limit OFFSET :offset');
    foreach ($params as $k => $v) {$stmt->bindValue($k, $v);}
    $stmt->bindValue(':limit', 25, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Email queue dashboard error: ' . $e->getMessage());
    http_response_code(503);
    exit('Email queue monitor temporarily unavailable.');
}
function mailListUrl(int $page, string $status, string $type): string {
    return '/admin/email-notifications.php?' . http_build_query(['page' => $page, 'status' => $status, 'type' => $type]);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title>Email notifications | AstraMedic Admin</title>
<link rel="stylesheet" href="/css/universal.css">
<link rel="stylesheet" href="/css/admin-dashboard.css">
<link rel="stylesheet" href="/css/admin-mail.css">
</head>
<body class="am-dashboard">
<div class="am-layout">
<aside class="am-sidebar" aria-label="Admin navigation">
 <a class="am-sidebar-brand" href="/admin/index.php"><span class="am-brand-icon">A</span><span>AstraMedic <small>Administration</small></span></a>
 <nav class="am-navigation" aria-label="Main navigation">
  <span class="am-nav-caption">WORKSPACE</span>
  <a class="am-nav-link" href="/admin/index.php">▦ Overview</a>
  <a class="am-nav-link" href="/admin/inquiries.php">▤ Inquiries</a>
  <a class="am-nav-link" href="/admin/applications.php">▥ Applications</a>
  <a class="am-nav-link" href="/admin/activity-logs.php">≡ Activity logs</a>
  <a class="am-nav-link" href="/admin/records.php">⌫ Data cleanup</a>
  <?php if ($user['role'] === 'super_admin'): ?><a class="am-nav-link" href="/admin/staff.php">◎ Staff accounts</a><?php endif; ?>
  <a class="am-nav-link am-active" href="/admin/email-notifications.php" aria-current="page">✉ Email queue</a>
  <a class="am-nav-link" href="/admin/change-password.php">🔒 My password</a>
 </nav>
 <div class="am-sidebar-bottom">Authorized admins queue monitor. Email delivery runs separately from the website.</div>
</aside>
<div class="am-content-area">
<header class="am-topbar">
 <div class="am-topbar-heading">Admin / <strong>Email queue</strong></div>
 <div class="am-topbar-actions">
  <span class="am-topbar-user"><?= adminEscape((string)$user['full_name']) ?> <span class="am-role-tag"><?= $user['role'] === 'super_admin' ? 'Super Admin' : 'Sub Admin' ?></span></span>
  <form action="/admin/logout.php" method="post"><input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>"><button type="submit" class="am-logout">Log out</button></form>
 </div>
</header>
<main class="am-main am-mail-main">
<div class="am-page-heading"><div><p class="am-eyebrow">ASTRAMEDIC SOLUTIONS</p><h1>Email notification queue</h1><p>Check whether messages are waiting, accepted by SMTP, or failed. Refresh the page after running the queue worker.</p></div></div>
<?php if ($notice !== ''): ?><p class="am-mail-notice" role="status"><?= adminEscape($notice) ?></p><?php endif; ?>
<div class="am-mail-stats">
<?php foreach ($totals as $label => $amount): ?>
<div class="am-mail-stat"><span><?= adminEscape(ucfirst($label)) ?></span><strong><?= number_format($amount) ?></strong></div>
<?php endforeach; ?>
</div>
<section class="am-mail-panel">
 <div class="am-mail-toolbar">
  <form method="get" class="am-mail-filters">
   <label>Status <select name="status"><option value="">All</option>
    <?php foreach ($statuses as $s): ?><option value="<?= adminEscape($s) ?>" <?= $selectedStatus===$s?'selected':'' ?>><?= adminEscape(ucfirst($s)) ?></option><?php endforeach; ?></select></label>
   <label>Type <select name="type"><option value="">All</option>
    <?php foreach ($types as $t): ?><option value="<?= adminEscape($t) ?>" <?= $selectedType===$t?'selected':'' ?>><?= adminEscape(str_replace('_',' ',ucwords($t,'_'))) ?></option><?php endforeach; ?></select></label>
   <button type="submit">Filter</button>
   <a href="/admin/email-notifications.php">Clear</a>
  </form>
  <div class="am-mail-toolbar-actions"><span><?= number_format($total) ?> matching</span><a class="am-mail-refresh" href="<?= adminEscape(mailListUrl($page, $selectedStatus, $selectedType)) ?>">Refresh status</a></div>
 </div>
 <div class="am-mail-table-scroll"><table class="am-mail-table">
 <thead><tr><th>ID / Created</th><th>Form / Submission</th><th>Recipient / Subject</th><th>Delivery status</th><th>Last attempt</th><th>SMTP accepted / Next retry</th><th>Error / Action</th></tr></thead>
 <tbody>
 <?php if (!$items): ?><tr><td colspan="7">No notifications match these filters.</td></tr><?php endif; ?>
 <?php foreach ($items as $item):
 $isContact = $item['notification_type'] === 'contact_inquiry';
 $target = $isContact ? '/admin/inquiry.php?id=' . (int)$item['contact_inquiry_id'] : '/admin/application.php?id=' . (int)$item['career_application_id'];
 ?>
 <tr>
 <td><strong>#<?= (int)$item['id'] ?></strong><small><?= adminEscape((string)$item['created_at']) ?></small></td>
 <td><?= $isContact ? 'Contact inquiry' : 'Career application' ?><small><a href="<?= adminEscape($target) ?>">View related submission</a></small></td>
 <td><strong><?= adminEscape((string)$item['recipient_email']) ?></strong><small><?= adminEscape((string)$item['email_subject']) ?></small></td>
 <td>
 <span class="am-mail-status am-mail-status-<?= adminEscape((string)$item['status']) ?>"><?= adminEscape($item['status'] === 'sent' ? 'Sent (SMTP accepted)' : ucfirst((string)$item['status'])) ?></span>
 <small><?= (int)$item['attempt_count'] ?> attempt(s)</small>
 </td>
 <td><?= adminEscape((string)($item['last_attempt_at'] ?? 'Not attempted')) ?></td>
 <td>
 <?php if ($item['status'] === 'sent'): ?>
 <strong><?= adminEscape((string)($item['sent_at'] ?? 'Time not recorded')) ?></strong>
 <?php elseif ($item['next_attempt_at'] !== null): ?>
 <strong>Next retry</strong><small><?= adminEscape((string)$item['next_attempt_at']) ?></small>
 <?php elseif ($item['status'] === 'pending'): ?>
 <small>Waiting for queue worker</small>
 <?php elseif ($item['status'] === 'processing'): ?>
 <small>Attempt in progress</small>
 <?php else: ?>
 <small>No retry scheduled</small>
 <?php endif; ?>
 </td>
 <td>
 <?php if (!empty($item['last_error'])): ?><small class="am-mail-error"><?= adminEscape((string)$item['last_error']) ?></small><?php endif; ?>
 <?php if ($item['status'] === 'failed'): ?>
 <form method="post"><input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>"><input type="hidden" name="notification_id" value="<?= (int)$item['id'] ?>"><button type="submit">Requeue</button></form>
 <?php elseif (empty($item['last_error'])): ?><span class="am-mail-dash">—</span><?php endif; ?>
 </td></tr>
 <?php endforeach; ?>
 </tbody></table></div>
 <div class="am-mail-pagination">
 <span>Page <?= $page ?> of <?= $pages ?></span>
 <div><?php if ($page>1): ?><a href="<?= adminEscape(mailListUrl($page-1,$selectedStatus,$selectedType)) ?>">Previous</a><?php endif; ?>
 <?php if ($page<$pages): ?><a href="<?= adminEscape(mailListUrl($page+1,$selectedStatus,$selectedType)) ?>">Next</a><?php endif; ?></div>
 </div>
</section>
<p class="am-mail-hint">A "sent" status means the configured SMTP server accepted the message (Mailpit captures it locally during testing). It does not guarantee final delivery to a real recipient's inbox. Use the private command-line worker to send messages; this page never sends mail itself.</p>
</main></div></div></body></html>
