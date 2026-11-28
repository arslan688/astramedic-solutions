<?php

declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$kind = $_SESSION['astramedic_form_success'] ?? null;
unset($_SESSION['astramedic_form_success']);

header('Cache-Control: no-store');
$page_title = 'Submission Confirmation';
$meta_description = 'AstraMedic Solutions submission confirmation.';
include $_SERVER['DOCUMENT_ROOT'] . '/php/header.php';
?>
<main class="bg-light" style="padding:90px 20px;min-height:55vh">
    <div class="container-narrow" style="text-align:center">
        <?php if ($kind === 'career'): ?>
            <h1 class="h1">Application received</h1>
            <p>Your job application and CV were saved successfully.</p>
            <p>Our HR team can review your application. You will only receive a reply if we contact you directly.</p>
        <?php elseif ($kind === 'contact'): ?>
            <h1 class="h1">Message received</h1>
            <p>Your inquiry was saved successfully. Our team will review your details.</p>
        <?php else: ?>
            <h1 class="h1">AstraMedic Solutions</h1>
            <p>No recent submission confirmation is available in this session.</p>
        <?php endif; ?>
        <a href="/" class="btn-primary">Return to homepage</a>
    </div>
</main>
<?php include $_SERVER['DOCUMENT_ROOT'] . '/php/footer.php'; ?>