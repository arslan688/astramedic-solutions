<?php
/** AstraMedic staff administration layout. Authentication must run before output. */
declare(strict_types=1);

function staffPageOpen(array $user, string $title, string $csrf, string $section = 'staff'): void
{
    $role = (string)$user['role'];
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title><?= adminEscape($title) ?> | AstraMedic Admin</title>
    <link rel="stylesheet" href="/css/universal.css">
    <link rel="stylesheet" href="/css/admin-dashboard.css">
    <link rel="stylesheet" href="/css/admin-staff.css">
</head>
<body class="am-dashboard">
<div class="am-layout">
    <aside class="am-sidebar" aria-label="Admin navigation">
        <a class="am-sidebar-brand" href="/admin/index.php"><span class="am-brand-icon" aria-hidden="true">A</span><span>AstraMedic <small>Administration</small></span></a>
        <nav class="am-navigation" aria-label="Main navigation">
            <span class="am-nav-caption">WORKSPACE</span>
            <a class="am-nav-link" href="/admin/index.php"><span aria-hidden="true">▦</span> Overview</a>
            <?php if (in_array($role, ['super_admin', 'sub_admin'], true)): ?>
            <a class="am-nav-link" href="/admin/inquiries.php"><span aria-hidden="true">▤</span> Inquiries</a>
            <?php endif; ?>
            <?php if (in_array($role, ['super_admin', 'sub_admin'], true)): ?>
            <a class="am-nav-link" href="/admin/applications.php"><span aria-hidden="true">▥</span> Applications</a>
            <?php endif; ?>
            <a class="am-nav-link" href="/admin/activity-logs.php"><span aria-hidden="true">≡</span> Activity logs</a>
            <a class="am-nav-link" href="/admin/records.php"><span aria-hidden="true">⌫</span> Data cleanup</a>
            <a class="am-nav-link" href="/admin/email-notifications.php"><span aria-hidden="true">✉</span> Email queue</a>
            <?php if ($role === 'super_admin'): ?>
            <a class="am-nav-link <?= $section === 'staff' ? 'am-active' : '' ?>" href="/admin/staff.php" <?= $section === 'staff' ? 'aria-current="page"' : '' ?>><span aria-hidden="true">◎</span> Staff accounts</a>
            <?php endif; ?>
            <a class="am-nav-link <?= $section === 'password' ? 'am-active' : '' ?>" href="/admin/change-password.php" <?= $section === 'password' ? 'aria-current="page"' : '' ?>><span aria-hidden="true">🔒</span> My password</a>
        </nav>
        <div class="am-sidebar-bottom">Authorized AstraMedic staff only.</div>
    </aside>
    <div class="am-content-area">
        <header class="am-topbar">
            <div class="am-topbar-heading">Admin / <strong><?= adminEscape($title) ?></strong></div>
            <div class="am-topbar-actions">
                <span class="am-topbar-user"><?= adminEscape((string)$user['full_name']) ?><span class="am-role-tag"><?= adminEscape(staffRoleLabel($role)) ?></span></span>
                <form method="post" action="/admin/logout.php">
                    <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
                    <button type="submit" class="am-logout">Log out</button>
                </form>
            </div>
        </header>
        <main class="am-main am-staff-main">
    <?php
}

function staffPageClose(): void
{
    ?>
        </main>
    </div>
</div>
</body>
</html>
    <?php
}
