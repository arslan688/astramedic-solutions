<?php
/** Secure CV download: POST + CSRF + staff authorization + private file allowlist. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/career-data.php';
require_once dirname(__DIR__) . '/php/backend-helpers.php'; // Uses astramedicPrivateRoot() from your working career processor.
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}
if (!adminValidCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Invalid request. Reload the application page and try again.');
}
$idRaw = $_POST['id'] ?? null;
$id = (is_string($idRaw) || is_int($idRaw))
    ? filter_var($idRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($id === false || $id === null) {
    http_response_code(404);
    exit('CV not found.');
}
$id = (int) $id;

try {
    $db = adminDb();
    $app = careerFind($db, $id);
    if ($app === null) {
        http_response_code(404);
        exit('CV not found.');
    }

    $storedName = $app['cv_stored_name'];
    $storedPath = $app['cv_storage_path'];
    // Existing career processor creates 40-hex-character names and saves `cvs/<name>`.
    if (!is_string($storedName) ||
        !preg_match('/\A[a-f0-9]{40}\.(pdf|doc|docx)\z/', $storedName) ||
        !is_string($storedPath) || $storedPath !== 'cvs/' . $storedName) {
        http_response_code(404);
        exit('No valid CV attachment was found for this application.');
    }

    $baseDir = realpath(astramedicPrivateRoot() . '/storage/cvs');
    if ($baseDir === false || !is_dir($baseDir)) {
        throw new RuntimeException('Private CV directory is unavailable.');
    }
    $fullPath = realpath($baseDir . DIRECTORY_SEPARATOR . $storedName);
    // Do not follow a link outside the private CV directory.
    if ($fullPath === false || dirname($fullPath) !== $baseDir || !is_file($fullPath) || !is_readable($fullPath)) {
        http_response_code(404);
        exit('The CV file cannot be found.');
    }
    $handle = fopen($fullPath, 'rb');
    if ($handle === false) {
        throw new RuntimeException('Unable to open stored CV file.');
    }
    $stat = fstat($handle);
    $size = $stat['size'] ?? null;
    $expectedSize = $app['cv_file_size'];
    if (!is_int($size) || $size < 1 || $size > 5 * 1024 * 1024 ||
        ($expectedSize !== null && (int) $expectedSize !== $size)) {
        fclose($handle);
        throw new RuntimeException('Stored CV size does not match its database record.');
    }

    // Record the request before streaming; a disconnected client may receive only part of the file.
    careerAudit($db, $user, $id, 'cv_download_started', []);

    $extension = strtolower((string) pathinfo($storedName, PATHINFO_EXTENSION));
    $downloadName = 'AstraMedic-Application-' . $id . '-CV.' . $extension;
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . $size);
    header('Content-Transfer-Encoding: binary');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Content-Security-Policy: sandbox');
    session_write_close();

    while (!feof($handle) && !connection_aborted()) {
        $chunk = fread($handle, 65536);
        if ($chunk === false) {
            error_log('AstraMedic CV read failed for application #' . $id);
            break;
        }
        echo $chunk;
    }
    fclose($handle);
    exit;
} catch (Throwable $error) {
    if (isset($handle) && is_resource($handle)) {
        fclose($handle);
    }
    error_log('AstraMedic CV streaming error: ' . $error->getMessage());
    http_response_code(503);
    exit('CV download is temporarily unavailable. Please try again later.');
}
