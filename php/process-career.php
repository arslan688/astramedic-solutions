<?php

declare(strict_types=1);

require_once __DIR__ . '/backend-helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    astramedicFail(['Method not allowed.'], 405, true);
}

astramedicStartSession();
header('Cache-Control: no-store');

// multipart request containing a maximum 5MB CV plus other fields.
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 7 * 1024 * 1024) {
    astramedicFail(['The application is too large. Maximum CV size is 5 MB.'], 413, true);
}

if (!empty($_POST['website_url_hp'])) {
    astramedicSuccess('career'); // Silent honeypot response; no database insert.
}

$csrfToken = $_POST['csrf_token'] ?? null;
if (!is_string($csrfToken) ||
    !isset($_SESSION['career_csrf']) ||
    !is_string($_SESSION['career_csrf']) ||
    !hash_equals($_SESSION['career_csrf'], $csrfToken)) {
    astramedicFail(['Please reload the Careers page and try again.'], 403, true);
}

astramedicCheckCooldown('astramedic_career_last_submit', 30, true);

$required = [
    'first_name' => 75,
    'last_name' => 75,
    'email' => 254,
    'phone' => 30,
    'address' => 500,
    'position' => 150,
    'education' => 500,
    'experience' => 3000,
];
$optional = [
    'portfolio' => 500,
    'profession' => 255,
    'message' => 5000,
];
$input = [];
$errors = [];
foreach ($required + $optional as $key => $limit) {
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        $errors[] = str_replace('_', ' ', ucfirst($key)) . ' has an invalid value.';
        continue;
    }
    $value = trim($value);
    if (array_key_exists($key, $required) && $value === '') {
        $errors[] = str_replace('_', ' ', ucfirst($key)) . ' is required.';
    } elseif (astramedicLength($value) > $limit) {
        $errors[] = str_replace('_', ' ', ucfirst($key)) . ' is too long.';
    }
    $input[$key] = $value;
}

if ($errors !== []) {
    astramedicFail($errors, 422, true);
}

$fullName = trim($input['first_name'] . ' ' . $input['last_name']);
if (astramedicLength($fullName) > 150) {
    $errors[] = 'Applicant full name is too long.';
}
if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Please enter a valid email address.';
}
if (!preg_match('/^[0-9+(). \-]{7,30}$/', $input['phone']) ||
    preg_match_all('/\d/', $input['phone']) < 7) {
    $errors[] = 'Please enter a valid phone number.';
}
if ($input['portfolio'] !== '' &&
    (!filter_var($input['portfolio'], FILTER_VALIDATE_URL) ||
     !in_array(strtolower((string) parse_url($input['portfolio'], PHP_URL_SCHEME)), ['http', 'https'], true))) {
    $errors[] = 'Portfolio link must be a full http:// or https:// URL.';
}

$allowedPositions = [
    'Business Development Executive (Digital Solutions)',
    'Healthcare Business Development Executive (Consultants Project)',
    'E-commerce Manager (AstraMedic Shop)',
    'General Application',
];
if (!in_array($input['position'], $allowedPositions, true)) {
    $errors[] = 'Please select a valid position.';
}

$file = $_FILES['resume'] ?? null;
if (!is_array($file) || is_array($file['error'] ?? null) ||
    (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $errors[] = 'Please upload a CV (PDF, DOC, or DOCX; maximum 5 MB).';
}

if ($errors !== []) {
    astramedicFail($errors, 422, true);
}

$maxSize = 5 * 1024 * 1024;
$originalFilename = $file['name'] ?? null;
$tmpPath = $file['tmp_name'] ?? null;
$fileSize = $file['size'] ?? null;
if (!is_string($originalFilename) || !is_string($tmpPath) ||
    !is_int($fileSize) || $fileSize < 1 || $fileSize > $maxSize ||
    !is_uploaded_file($tmpPath)) {
    astramedicFail(['Invalid CV upload. Maximum size is 5 MB.'], 422, true);
}

$originalFilename = basename(str_replace('\\', '/', $originalFilename));
if ($originalFilename === '' || astramedicLength($originalFilename) > 200 ||
    preg_match('/[\x00-\x1F\x7F:]/', $originalFilename)) {
    astramedicFail(['Invalid CV filename.'], 422, true);
}
$extension = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
if (!in_array($extension, ['pdf', 'doc', 'docx'], true)) {
    astramedicFail(['Only PDF, DOC, and DOCX resumes are accepted.'], 422, true);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$detectedMime = $finfo->file($tmpPath);
$signature = file_get_contents($tmpPath, false, null, 0, 8);
$validContent = false;

if ($extension === 'pdf') {
    $validContent = str_starts_with((string) $signature, '%PDF-') && $detectedMime === 'application/pdf';
} elseif ($extension === 'doc') {
    // Legacy DOC files are OLE Compound File documents.
    $validContent = $signature === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" &&
        in_array($detectedMime, [
            'application/msword',
            'application/vnd.ms-office',
            'application/x-ole-storage',
            'application/x-cfb',
            'application/octet-stream',
        ], true);
} elseif ($extension === 'docx') {
    // A DOCX is a ZIP package containing specific Word XML entries.
    if (!class_exists(ZipArchive::class)) {
        error_log('AstraMedic CV validation: PHP ZipArchive extension is not enabled.');
        astramedicFail(['DOCX uploads are temporarily unavailable. Please use PDF.'], 500, true);
    }
    $zip = new ZipArchive();
    if (str_starts_with((string) $signature, 'PK') && $zip->open($tmpPath) === true) {
        $validContent = $zip->locateName('[Content_Types].xml') !== false &&
            $zip->locateName('word/document.xml') !== false &&
            $zip->locateName('word/vbaProject.bin') === false;
        $zip->close();
    }
}

if (!$validContent) {
    astramedicFail(['The CV file contents do not match the selected format.'], 422, true);
}

$cvDir = astramedicPrivateRoot() . '/storage/cvs';
if (!is_dir($cvDir) && !mkdir($cvDir, 0700, true) && !is_dir($cvDir)) {
    error_log('AstraMedic CV directory could not be created.');
    astramedicFail(['CV storage is unavailable. Please try again later.'], 500, true);
}
if (!is_writable($cvDir)) {
    astramedicFail(['CV storage is unavailable. Please try again later.'], 500, true);
}

$storedFilename = bin2hex(random_bytes(20)) . '.' . $extension;
$target = $cvDir . '/' . $storedFilename;
if (!move_uploaded_file($tmpPath, $target)) {
    astramedicFail(['Unable to save your CV. Please try again.'], 500, true);
}
@chmod($target, 0600);

$extraFields = array_filter([
    'first_name' => $input['first_name'],
    'last_name' => $input['last_name'],
    'address' => $input['address'],
    'portfolio' => $input['portfolio'],
    'profession' => $input['profession'],
    'education' => $input['education'],
    'experience' => $input['experience'],
], static fn ($value) => $value !== '');

try {
    $pdo = astramedicDatabase();
    $pdo->beginTransaction();

    $insert = $pdo->prepare(
        'INSERT INTO career_applications '
        . '(full_name, email, phone, position_applied, cover_letter, extra_fields, '
        . 'cv_original_name, cv_stored_name, cv_storage_path, cv_mime_type, cv_file_size) '
        . 'VALUES (:full_name, :email, :phone, :position_applied, :cover_letter, :extra_fields, '
        . ':cv_original_name, :cv_stored_name, :cv_storage_path, :cv_mime_type, :cv_file_size)'
    );
    $insert->execute([
        ':full_name' => $fullName,
        ':email' => $input['email'],
        ':phone' => $input['phone'],
        ':position_applied' => $input['position'],
        ':cover_letter' => $input['message'] !== '' ? $input['message'] : null,
        ':extra_fields' => json_encode($extraFields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ':cv_original_name' => $originalFilename,
        ':cv_stored_name' => $storedFilename,
        ':cv_storage_path' => 'cvs/' . $storedFilename, // Relative to the private storage directory.
        ':cv_mime_type' => $detectedMime,
        ':cv_file_size' => $fileSize,
    ]);

    $applicationId = (int) $pdo->lastInsertId();
    astramedicQueueNotification(
        $pdo,
        'career_application',
        $applicationId,
        'hr@astramedicsolutions.com',
        "New Job Application #$applicationId - " . $input['position']
    );

    $pdo->commit();
    $_SESSION['astramedic_career_last_submit'] = time();
    astramedicSuccess('career');
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // A failed database transaction must not leave orphaned CV files behind.
    if (is_file($target)) {
        unlink($target);
    }
    error_log('AstraMedic career processing error: ' . $exception->getMessage());
    astramedicFail(['We could not save your application. Please try again later.'], 500, true);
}
