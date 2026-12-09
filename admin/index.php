<?php
/** AstraMedic admin overview: read-only dashboard for authenticated staff. */
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/dashboard-data.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');

$user = adminRequireAuth();
$role = (string) $user['role'];
$roleLabels = [
    'super_admin' => 'Super Admin',
    'sub_admin' => 'Sub Admin',
];
$roleName = $roleLabels[$role] ?? 'Staff';
$csrf = adminCsrfToken();

try {
    $dashboard = dashboardData(adminDb(), $role);
} catch (Throwable $error) {
    error_log('AstraMedic dashboard error: ' . $error->getMessage());
    http_response_code(503);
    exit('The dashboard is temporarily unavailable. Please try again later.');
}

$showInquiries = $dashboard['inquiries'] !== null;
$showApplications = $dashboard['applications'] !== null;
$showActivity = $dashboard['activity'] !== null;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Overview | AstraMedic Admin</title>
    <link rel="stylesheet" href="/css/universal.css">
    <link rel="stylesheet" href="/css/admin-dashboard.css">
</head>
<body class="am-dashboard">
    <div class="am-layout">
        <aside class="am-sidebar" aria-label="Admin navigation">
            <a class="am-sidebar-brand" href="/admin/index.php">
                <span class="am-brand-icon" aria-hidden="true">A</span>
                <span>AstraMedic <small>Administration</small></span>
            </a>
            <nav class="am-navigation" aria-label="Main navigation">
                <span class="am-nav-caption">WORKSPACE</span>
                <a class="am-nav-link am-active" href="/admin/index.php" aria-current="page">
                    <span aria-hidden="true">▦</span> Overview
                </a>
                <?php if ($showInquiries): ?>
                    <a class="am-nav-link" href="/admin/inquiries.php"><span aria-hidden="true">▤</span> Inquiries</a>
                <?php endif; ?>
                <?php if ($showApplications): ?>
                    <a class="am-nav-link" href="/admin/applications.php"><span aria-hidden="true">▥</span> Applications</a>
                <?php endif; ?>
                <a class="am-nav-link" href="/admin/activity-logs.php"><span aria-hidden="true">≡</span> Activity logs</a>
                <a class="am-nav-link" href="/admin/records.php"><span aria-hidden="true">⌫</span> Data cleanup</a>
                <a class="am-nav-link" href="/admin/email-notifications.php"><span aria-hidden="true">✉</span> Email queue</a>
                <?php if ($role === 'super_admin'): ?>
                    <a class="am-nav-link" href="/admin/staff.php"><span aria-hidden="true">◎</span> Staff accounts</a>
                <?php endif; ?>
                <a class="am-nav-link" href="/admin/change-password.php"><span aria-hidden="true">&#128274;</span> My password</a>
            </nav>
            <div class="am-sidebar-bottom">Authorized AstraMedic staff only.</div>
        </aside>

        <div class="am-content-area">
            <header class="am-topbar">
                <div class="am-topbar-heading">Admin / <strong>Overview</strong></div>
                <div class="am-topbar-actions">
                    <span class="am-topbar-user" title="Signed-in staff">
                        <?= adminEscape((string) $user['full_name']) ?> <span class="am-role-tag"><?= adminEscape($roleName) ?></span>
                    </span>
                    <form action="/admin/logout.php" method="post">
                        <input type="hidden" name="csrf_token" value="<?= adminEscape($csrf) ?>">
                        <button type="submit" class="am-logout">Log out</button>
                    </form>
                </div>
            </header>

            <main class="am-main">
                <div class="am-page-heading">
                    <div>
                        <p class="am-eyebrow">ASTRAMEDIC SOLUTIONS</p>
                        <h1>Dashboard overview</h1>
                        <p>Live numbers from your database, limited to your account permissions.</p>
                    </div>
                    <span class="am-live-pill"><span aria-hidden="true"></span> Live database</span>
                </div>

                <div class="am-kpi-grid" aria-label="Dashboard statistics">
                    <?php foreach ($dashboard['metrics'] as $metric): ?>
                        <section class="am-kpi">
                            <div class="am-kpi-top">
                                <span class="am-kpi-label"><?= adminEscape($metric['label']) ?></span>
                                <span class="am-kpi-symbol" aria-hidden="true"><?= adminEscape($metric['symbol']) ?></span>
                            </div>
                            <div class="am-kpi-value"><?= number_format($metric['value']) ?></div>
                            <p><?= adminEscape($metric['hint']) ?></p>
                        </section>
                    <?php endforeach; ?>
                </div>

                <div class="am-panel-grid">
                    <?php if ($showInquiries): ?>
                        <section class="am-panel" aria-labelledby="inquiries-title">
                            <div class="am-panel-heading">
                                <div><h2 id="inquiries-title">Recent contact inquiries</h2><p>Latest six submissions</p></div>
                                <a class="am-readonly" href="/admin/inquiries.php">View all inquiries</a>
                            </div>
                            <?php if (count($dashboard['inquiries']) === 0): ?>
                                <p class="am-empty">No contact inquiries have been submitted yet.</p>
                            <?php else: ?>
                                <div class="am-table-scroll">
                                    <table class="am-table">
                                        <thead><tr><th scope="col">Name</th><th scope="col">Service</th><th scope="col">Status</th><th scope="col">Received</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($dashboard['inquiries'] as $inquiry): ?>
                                                <?php [$statusLabel, $statusClass] = dashboardStatus((string) $inquiry['status']); ?>
                                                <tr>
                                                    <td><strong><a href="/admin/inquiry.php?id=<?= (int) $inquiry['id'] ?>"><?= adminEscape((string) $inquiry['full_name']) ?></a></strong><small>#<?= (int) $inquiry['id'] ?></small></td>
                                                    <td><?= adminEscape((string) $inquiry['service']) ?></td>
                                                    <td><span class="am-status am-status-<?= adminEscape($statusClass) ?>"><?= adminEscape($statusLabel) ?></span></td>
                                                    <td class="am-date"><?= adminEscape(dashboardDate($inquiry['created_at'])) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>

                    <?php if ($showApplications): ?>
                        <section class="am-panel" aria-labelledby="applications-title">
                            <div class="am-panel-heading">
                                <div><h2 id="applications-title">Recent career applications</h2><p>Latest six submissions</p></div>
                                <a class="am-readonly" href="/admin/applications.php">View all applications</a>
                            </div>
                            <?php if (count($dashboard['applications']) === 0): ?>
                                <p class="am-empty">No career applications have been submitted yet.</p>
                            <?php else: ?>
                                <div class="am-table-scroll">
                                    <table class="am-table">
                                        <thead><tr><th scope="col">Applicant</th><th scope="col">Position</th><th scope="col">Status</th><th scope="col">Received</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($dashboard['applications'] as $application): ?>
                                                <?php [$statusLabel, $statusClass] = dashboardStatus((string) $application['status']); ?>
                                                <tr>
                                                    <td><strong><a href="/admin/application.php?id=<?= (int) $application['id'] ?>"><?= adminEscape((string) $application['full_name']) ?></a></strong><small>#<?= (int) $application['id'] ?></small></td>
                                                    <td><?= adminEscape((string) ($application['position_applied'] ?? 'General application')) ?></td>
                                                    <td><span class="am-status am-status-<?= adminEscape($statusClass) ?>"><?= adminEscape($statusLabel) ?></span></td>
                                                    <td class="am-date"><?= adminEscape(dashboardDate($application['created_at'])) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>
                </div>

                <?php if ($showActivity): ?>
                    <section class="am-panel am-activity-panel" aria-labelledby="activity-title">
                        <div class="am-panel-heading"><div><h2 id="activity-title">Recent admin activity</h2><p>Latest six recorded actions</p></div><a class="am-readonly" href="/admin/activity-logs.php">View all activity</a></div>
                        <?php if (count($dashboard['activity']) === 0): ?>
                            <p class="am-empty">No admin activity has been recorded yet.</p>
                        <?php else: ?>
                            <div class="am-table-scroll">
                                <table class="am-table">
                                    <thead><tr><th scope="col">Staff member</th><th scope="col">Action</th><th scope="col">Record type</th><th scope="col">When</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($dashboard['activity'] as $activity): ?>
                                            <tr>
                                                <td><strong><?= adminEscape((string) ($activity['actor_name'] ?? 'Unknown / unauthenticated')) ?></strong></td>
                                                <td><?= adminEscape(dashboardAction((string) $activity['action'])) ?></td>
                                                <td><?= adminEscape(ucwords(str_replace('_', ' ', (string) $activity['entity_type']))) ?></td>
                                                <td class="am-date"><?= adminEscape(dashboardDate($activity['created_at'])) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <p class="am-footer-note">Data is refreshed whenever you load this page. Times are shown in the database server's configured time zone. Use Inquiries to manage leads and Applications to review applicants.</p>
            </main>
        </div>
    </div>
</body>
</html>
