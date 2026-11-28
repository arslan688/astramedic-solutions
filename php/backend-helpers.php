<?php

declare(strict_types=1);

/**
 * Shared helpers for AstraMedic's two form processors.
 * No database passwords or SMTP secrets belong in this public folder.
 */
function astramedicPrivateRoot(): string
{
    // LOCAL XAMPP: change this single path when deploying on cPanel.
    return 'C:/xampp/astramedic-private';
}

function astramedicDatabase(): PDO
{
    require_once astramedicPrivateRoot() . '/config/database.php';
    return getDatabaseConnection();
}

function astramedicStartSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function astramedicFail(array $messages, int $httpCode = 422, bool $career = false): never
{
    http_response_code($httpCode);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    $title = 'Please check your submission';
    $returnUrl = $career ? '/careers.php' : '/contact.php';
    $safeErrors = '';
    foreach ($messages as $message) {
        $safeErrors .= '<li>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</li>';
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $title . ' | AstraMedic Solutions</title>'
        . '<style>body{margin:0;background:#f5f8fc;font:16px/1.65 system-ui,sans-serif;color:#20314b;padding:6vw 20px}'
        . 'main{max-width:680px;margin:auto;padding:32px;background:white;border-radius:14px;box-shadow:0 12px 32px #00285c12}'
        . 'h1{color:#00285c;font-size:27px}li{margin:8px 0}button,a{font:inherit;background:#00285c;color:white;border:0;border-radius:6px;padding:12px 18px;cursor:pointer;text-decoration:none;display:inline-block;margin:10px 10px 0 0}</style>'
        . '</head><body><main><h1>' . $title . '</h1><ul>' . $safeErrors . '</ul>'
        . '<p>Use Back to correct the form fields.</p>'
        . '<button type="button" onclick="history.back()">Go back</button>'
        . '<a href="' . $returnUrl . '">Return to website</a></main></body></html>';
    exit;
}

function astramedicLength(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function astramedicCheckCooldown(string $key, int $seconds, bool $career = false): void
{
    if (isset($_SESSION[$key]) && time() - (int) $_SESSION[$key] < $seconds) {
        astramedicFail(['Please wait a little before sending another submission.'], 429, $career);
    }
}

function astramedicQueueNotification(PDO $pdo, string $type, int $recordId, string $recipient, string $subject): void
{
    if ($type === 'contact_inquiry') {
        $column = 'contact_inquiry_id';
    } elseif ($type === 'career_application') {
        $column = 'career_application_id';
    } else {
        throw new InvalidArgumentException('Unexpected notification category.');
    }

    // Column name is selected from a fixed server-side whitelist above.
    $statement = $pdo->prepare(
        "INSERT INTO email_notifications ($column, notification_type, recipient_email, email_subject, status) " .
        "VALUES (:record_id, :notification_type, :recipient_email, :email_subject, 'pending')"
    );
    $statement->execute([
        ':record_id' => $recordId,
        ':notification_type' => $type,
        ':recipient_email' => $recipient,
        ':email_subject' => $subject,
    ]);
}

function astramedicSuccess(string $kind): never
{
    $_SESSION['astramedic_form_success'] = $kind;
    header('Location: /submission-success.php', true, 303);
    exit;
}
