<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['career_csrf'])) {
    $_SESSION['career_csrf'] = bin2hex(random_bytes(32));
}

// All public HTML currently starts a session (for forms). Do not share-cache it.
if (!headers_sent()) {
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
}

$seo = require __DIR__ . '/seo-config.php';
$environment = (string) ($seo['environment'] ?? 'local');
$baseUrl = rtrim((string) ($seo['base_url'] ?? ''), '/');
if (
    !in_array($environment, ['local', 'staging', 'production'], true) ||
    !preg_match('#^https?://[a-z0-9.-]+(?::[0-9]{1,5})?$#i', $baseUrl)
) {
    throw new RuntimeException('Invalid public SEO configuration.');
}
if ($environment !== 'local' && !str_starts_with($baseUrl, 'https://')) {
    throw new RuntimeException('Staging/production SEO base_url must use HTTPS.');
}

$escape = static fn(mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);

$siteName = (string) ($seo['site_name'] ?? 'AstraMedic Solutions');
$pageTitle = trim((string) ($page_title ?? ''));
$title = $pageTitle !== '' ? $pageTitle . ' | ' . $siteName : $siteName;
$description = trim((string) ($meta_description ?? ''));
if ($description === '') {
    // Set a distinct $meta_description in EACH public page before including header.php.
    $description = 'Healthcare licensing consultancy, digital marketing, web development and healthcare software services from AstraMedic Solutions.';
}

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$requestPath = is_string($requestPath) && $requestPath !== '' ? $requestPath : '/';
// $page_canonical_path may override route normalization on pages with a special URL.
$canonicalPath = (string) ($page_canonical_path ?? $requestPath);
if (
    !str_starts_with($canonicalPath, '/') || str_starts_with($canonicalPath, '//') ||
    preg_match('/[?#\\\\\x00-\x1f]/', $canonicalPath)
) {
    throw new RuntimeException('Invalid canonical path.');
}
$canonicalPath = preg_replace('#/+#', '/', $canonicalPath) ?? $canonicalPath;
$canonicalPath = preg_replace('/\.php$/i', '', $canonicalPath) ?? $canonicalPath;
$canonicalPath = $canonicalPath === '/index' ? '/' : $canonicalPath;
$canonicalPath = $canonicalPath === '/' ? '/' : rtrim($canonicalPath, '/');
$canonicalUrl = $baseUrl . $canonicalPath;

$imagePath = trim((string) ($og_image ?? $seo['default_og_image'] ?? ''));
// Allow an explicitly supplied absolute HTTPS image or root-relative local image.
if (preg_match('#^https://#i', $imagePath)) {
    $ogImageUrl = $imagePath;
} else {
    $ogImageUrl = $baseUrl . '/' . ltrim($imagePath, '/');
}
$ogType = (string) ($page_og_type ?? 'website');
if (!in_array($ogType, ['website', 'article'], true)) {
    $ogType = 'website';
}

$indexable = $environment === 'production' && empty($page_noindex);
$robots = $indexable ? 'index,follow' : 'noindex,nofollow';
// GTM ONLY in production; avoid local/staging events polluting real analytics.
$gtmId = (string) ($seo['gtm_id'] ?? '');
$showGtm = $environment === 'production' && preg_match('/^GTM-[A-Z0-9]+$/', $gtmId);
$googleVerification = trim((string) ($seo['google_site_verification'] ?? ''));
$bingVerification = trim((string) ($seo['bing_site_verification'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php if ($showGtm): ?>
        <!-- Google Tag Manager: existing live container -->
        <script>(function (w, d, s, l, i) {
                w[l] = w[l] || []; w[l].push({
                    'gtm.start':
                        new Date().getTime(), event: 'gtm.js'
                }); var f = d.getElementsByTagName(s)[0],
                    j = d.createElement(s), dl = l != 'dataLayer' ? '&l=' + l : ''; j.async = true;
                j.src = 'https://www.googletagmanager.com/gtm.js?id=' + i + dl;
                f.parentNode.insertBefore(j, f);
            })(window, document, 'script', 'dataLayer', <?= json_encode($gtmId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);</script>
        <!-- End Google Tag Manager -->
    <?php endif; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $escape($title) ?></title>
    <meta name="description" content="<?= $escape($description) ?>">
    <meta name="robots" content="<?= $escape($robots) ?>">
    <?php if ($indexable): ?>
        <link rel="canonical" href="<?= $escape($canonicalUrl) ?>">
    <?php endif; ?>
    <meta property="og:site_name" content="<?= $escape($siteName) ?>">
    <meta property="og:title" content="<?= $escape($title) ?>">
    <meta property="og:description" content="<?= $escape($description) ?>">
    <meta property="og:url" content="<?= $escape($canonicalUrl) ?>">
    <meta property="og:type" content="<?= $escape($ogType) ?>">
    <meta property="og:image" content="<?= $escape($ogImageUrl) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= $escape($title) ?>">
    <meta name="twitter:description" content="<?= $escape($description) ?>">
    <meta name="twitter:image" content="<?= $escape($ogImageUrl) ?>">
    <?php if ($googleVerification !== ''): ?>
        <meta name="google-site-verification" content="<?= $escape($googleVerification) ?>">
    <?php endif; ?>
    <?php if ($bingVerification !== ''): ?>
        <meta name="msvalidate.01" content="<?= $escape($bingVerification) ?>">
    <?php endif; ?>
    <link rel="icon" type="image/png" href="/images/astramedic-solutions-logo-favicon.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&amp;family=Open+Sans:wght@400;600;700&amp;display=swap"
        rel="stylesheet">
    <script src="https://kit.fontawesome.com/2ef3355b6b.js" crossorigin="anonymous"></script>
    <link rel="stylesheet" href="/css/universal.css">
    <link rel="stylesheet" href="/css/header.css">
    <?php if (!empty($page_css)): ?>
        <link rel="stylesheet" href="<?= $escape($page_css) ?>">
    <?php endif; ?>
    <script src="/scripts/header.js" defer></script>
</head>

<body>
    <?php if ($showGtm): ?>
        <!-- Google Tag Manager (noscript) -->
        <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=<?= $escape($gtmId) ?>" height="0" width="0"
                style="display:none;visibility:hidden"></iframe></noscript>
        <!-- End Google Tag Manager (noscript) -->
    <?php endif; ?>
    <header class="site-header">
        <div class="nav-wrapper">
            <a href="/" class="logo-link">
                <img src="/images/astramedic-solutions-logo.png" alt="AstraMedic Solutions Logo" class="logo-img">
            </a>
            <button class="mobile-menu-toggle" aria-label="Toggle Navigation Menu" aria-expanded="false">
                <span></span><span></span><span></span>
            </button>
            <nav class="main-nav" aria-label="Main navigation">
                <ul class="nav-menu">
                    <li><a href="/" class="nav-link">Home</a></li>
                    <li><a href="/healthcare-licensing-and-consultants" class="nav-link">Consultants</a></li>
                    <li><a href="https://shop.astramedicsolutions.com" class="nav-link" target="_blank"
                            rel="noopener noreferrer">Shop</a></li>
                    <li class="nav-item-dropdown">
                        <a href="javascript:void(0);" class="nav-link dropdown-toggle" aria-haspopup="true"
                            aria-expanded="false">Digital Solutions</a>
                        <ul class="dropdown-menu">
                            <li><a href="/healthcare-digital-marketing" class="dropdown-link">Digital Marketing</a></li>
                            <li><a href="/web-development" class="dropdown-link">Web Development</a></li>
                            <li><a href="/healthcare-softwares" class="dropdown-link">Healthcare Softwares</a></li>
                        </ul>
                    </li>
                    <li><a href="/astracrew" class="nav-link">AstraCrew</a></li>
                    <li><a href="/about" class="nav-link">About</a></li>
                    <li><a href="/contact" class="nav-link">Contact</a></li>
                    <li><a href="/careers" class="nav-link">Careers</a></li>
                </ul>
            </nav>
        </div>
    </header>