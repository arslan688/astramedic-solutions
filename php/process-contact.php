<?php

declare(strict_types=1);

require_once __DIR__ . '/backend-helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    astramedicFail(['Method not allowed.'], 405);
}

astramedicStartSession();
header('Cache-Control: no-store');

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 30000) {
    astramedicFail(['Submission is too large.'], 413);
}

if (!empty($_POST['website_url_hp'])) {
    // Keep bot responses uninformative; do not save the data.
    astramedicSuccess('contact');
}

$formKey = $_POST['form_key'] ?? null;
$formSignature = $_POST['form_sig'] ?? null;
$csrfToken = $_POST['csrf_token'] ?? null;

if (!is_string($formKey) || !is_string($formSignature) || !is_string($csrfToken)) {
    astramedicFail(['Invalid form submission.'], 400);
}

$config = require __DIR__ . '/contact-form-config.php';
if (!isset($config['forms'][$formKey]) ||
    !isset($_SESSION['contact_csrf'], $_SESSION['contact_context_secret']) ||
    !is_string($_SESSION['contact_csrf']) ||
    !is_string($_SESSION['contact_context_secret'])) {
    astramedicFail(['Please reload the form and try again.'], 403);
}

$expectedSignature = hash_hmac('sha256', $formKey, $_SESSION['contact_context_secret']);
if (!hash_equals($_SESSION['contact_csrf'], $csrfToken) ||
    !hash_equals($expectedSignature, $formSignature)) {
    astramedicFail(['Your form session is invalid. Please reload the page.'], 403);
}

astramedicCheckCooldown('astramedic_contact_last_submit', 20);
$form = $config['forms'][$formKey];

if (($form['service_mode'] ?? '') === 'fixed') {
    $service = $form['service'] ?? null; // Ignore the submitted hidden service field.
} elseif (($form['service_mode'] ?? '') === 'select') {
    $service = $_POST['service'] ?? null;
} else {
    astramedicFail(['Invalid form configuration.'], 400);
}

if (!is_string($service) || !array_key_exists($service, $config['services'])) {
    astramedicFail(['Please choose a valid service.']);
}

$fields = array_replace_recursive($config['base_fields'], $form['fields'] ?? []);
$extraDefs = $form['extra_fields'] ?? [];
$allFields = array_merge($fields, $extraDefs);
$values = [];
$errors = [];

foreach ($allFields as $name => $definition) {
    if (($definition['show'] ?? true) === false) {
        continue;
    }

    $label = $definition['label'] ?? $name;
    $value = $_POST[$name] ?? '';
    if (!is_string($value)) {
        $errors[] = "$label has an invalid value.";
        continue;
    }

    $value = trim($value);
    $type = $definition['type'] ?? 'text';
    $max = match ($name) {
        'full_name' => 150,
        'email' => 254,
        'phone' => 30,
        'message' => 5000,
        default => ($type === 'textarea' ? 5000 : 500),
    };

    if (!empty($definition['required']) && $value === '') {
        $errors[] = "$label is required.";
        continue;
    }
    if (astramedicLength($value) > $max) {
        $errors[] = "$label is too long (maximum $max characters).";
        continue;
    }
    if ($value !== '') {
        if ($type === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        } elseif ($type === 'tel' &&
            (!preg_match('/^[0-9+(). \-]{7,30}$/', $value) || preg_match_all('/\d/', $value) < 7)) {
            $errors[] = 'Please enter a valid phone number.';
        } elseif ($type === 'url' &&
            (!filter_var($value, FILTER_VALIDATE_URL) ||
                !in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true))) {
            $errors[] = "$label must be a full http:// or https:// URL.";
        } elseif ($type === 'select' && !array_key_exists($value, $definition['options'] ?? [])) {
            $errors[] = "Please select a valid option for $label.";
        } elseif ($type === 'number' && !is_numeric($value)) {
            $errors[] = "$label must be numeric.";
        }
    }
    $values[$name] = $value;
}

if ($errors !== []) {
    astramedicFail($errors);
}

$extraValues = [];
foreach (array_keys($extraDefs) as $name) {
    if (isset($values[$name]) && $values[$name] !== '') {
        $extraValues[$name] = $values[$name];
    }
}

try {
    $pdo = astramedicDatabase();
    $pdo->beginTransaction();

    $insert = $pdo->prepare(
        'INSERT INTO contact_inquiries (full_name, email, phone, service, form_key, message, extra_fields) ' .
        'VALUES (:full_name, :email, :phone, :service, :form_key, :message, :extra_fields)'
    );
    $insert->execute([
        ':full_name' => $values['full_name'],
        ':email' => $values['email'],
        ':phone' => ($values['phone'] ?? '') !== '' ? $values['phone'] : null,
        ':service' => $service,
        ':form_key' => $formKey,
        ':message' => $values['message'],
        ':extra_fields' => $extraValues === [] ? null : json_encode($extraValues, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
    ]);

    $inquiryId = (int) $pdo->lastInsertId();
    $serviceLabel = $config['services'][$service];
    astramedicQueueNotification(
        $pdo,
        'contact_inquiry',
        $inquiryId,
        'info@astramedicsolutions.com',
        "New Inquiry #$inquiryId - $serviceLabel"
    );

    $pdo->commit();
    $_SESSION['astramedic_contact_last_submit'] = time();
    astramedicSuccess('contact');
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('AstraMedic contact processing error: ' . $exception->getMessage());
    astramedicFail(['We could not save your message. Please try again later.'], 500);
}
