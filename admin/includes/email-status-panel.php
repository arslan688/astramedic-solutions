<?php
/** Reusable email-delivery status panel for an already authorized submission detail page. */
declare(strict_types=1);

// This is an include-only file, not a public endpoint.
if (!function_exists('adminEscape') || !function_exists('adminRequireAuth')) {
    http_response_code(403);
    exit;
}

/** Render statuses for ONE record after the parent page has verified access. */
function amRenderEmailStatusPanel(PDO $pdo, array $user, string $kind, int $recordId): void
{
    if ($recordId <= 0 || !in_array($kind, ['contact_inquiry', 'career_application'], true)) {
        throw new InvalidArgumentException('Invalid notification target.');
    }

    // Parent pages already call adminRequireAuth before rendering.
    // Check the authorized role again before accessing records.
    $allowed = ['super_admin', 'sub_admin'];
    if (!in_array((string)($user['role'] ?? ''), $allowed, true)) {
        throw new RuntimeException('Access denied for notification status.');
    }

    // Column identifier is exclusively from our fixed allowlist.
    $column = $kind === 'contact_inquiry' ? 'contact_inquiry_id' : 'career_application_id';
    $stmt = $pdo->prepare(
        'SELECT id, recipient_email, status, attempt_count, last_attempt_at, sent_at, '
        . 'next_attempt_at, last_error, created_at '
        . 'FROM email_notifications WHERE ' . $column . ' = :record_id '
        . 'ORDER BY id DESC LIMIT 10'
    );
    $stmt->bindValue(':record_id', $recordId, PDO::PARAM_INT);
    $stmt->execute();
    $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $recordUrl = ($kind === 'contact_inquiry' ? '/admin/inquiry.php?id=' : '/admin/application.php?id=') . $recordId;
    ?>
    <section class="am-panel am-detail-section am-email-status-panel" aria-labelledby="email-status-title">
      <div class="am-panel-heading am-email-panel-heading">
        <div>
          <h2 id="email-status-title">Email notification status</h2>
          <p>Based on records in the email notification queue.</p>
        </div>
        <a href="<?= adminEscape($recordUrl) ?>">Refresh</a>
      </div>
      <?php if (!$notifications): ?>
        <p class="am-email-empty">No notification is linked to this submission.</p>
      <?php else: ?>
        <ul class="am-email-events">
          <?php foreach ($notifications as $row): ?>
            <?php $status = (string)$row['status']; ?>
            <li>
              <div class="am-email-events-main">
                <strong>Notification #<?= (int)$row['id'] ?> · <?= adminEscape((string)$row['recipient_email']) ?></strong>
                <span class="am-mail-status am-mail-status-<?= adminEscape($status) ?>">
                  <?= adminEscape($status === 'sent' ? 'Sent (SMTP accepted)' : ucfirst($status)) ?>
                </span>
                <?php if (!empty($row['last_error'])): ?>
                  <div class="am-email-events-error">Last error: <?= adminEscape((string)$row['last_error']) ?></div>
                <?php endif; ?>
              </div>
              <div class="am-email-events-meta">
                <span>Created: <?= adminEscape((string)$row['created_at']) ?></span>
                <span>Attempts: <?= (int)$row['attempt_count'] ?></span>
                <span>Last attempt: <?= adminEscape((string)($row['last_attempt_at'] ?? 'Not attempted')) ?></span>
                <?php if ($status === 'sent'): ?>
                  <span>SMTP accepted at: <?= adminEscape((string)($row['sent_at'] ?? 'Not recorded')) ?></span>
                <?php elseif ($row['next_attempt_at'] !== null): ?>
                  <span>Next retry: <?= adminEscape((string)$row['next_attempt_at']) ?></span>
                <?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <p class="am-email-disclaimer">“Sent” means the SMTP server accepted the message. In Mailpit mode it is captured locally, not delivered to a business inbox.</p>
    </section>
    <?php
}
