<?php
/**
 * Read-only, role-filtered dashboard queries for AstraMedic Solutions.
 * This file must only be included by authenticated admin pages.
 */
declare(strict_types=1);

function dashboardData(PDO $db, string $role): array
{
    $result = [
        'metrics' => [],
        'inquiries' => null,
        'applications' => null,
        'activity' => null,
    ];

    if (in_array($role, ['super_admin', 'sub_admin'], true)) {
        $contactCounts = $db->query(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = 'new' THEN 1 ELSE 0 END), 0) AS new_count,
                    COALESCE(SUM(CASE WHEN status = 'contacted' THEN 1 ELSE 0 END), 0) AS contacted_count,
                    COALESCE(SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END), 0) AS progress_count
             FROM contact_inquiries"
        )->fetch(PDO::FETCH_ASSOC);

        $result['metrics'][] = ['label' => 'Total inquiries', 'value' => (int) $contactCounts['total'], 'hint' => 'All submitted contact forms', 'symbol' => 'IN'];
        $result['metrics'][] = ['label' => 'New inquiries', 'value' => (int) $contactCounts['new_count'], 'hint' => 'Awaiting first response', 'symbol' => 'NW'];
        if (in_array($role, ['super_admin', 'sub_admin'], true)) {
            $result['metrics'][] = ['label' => 'Contacted', 'value' => (int) $contactCounts['contacted_count'], 'hint' => 'Initial response made', 'symbol' => 'CT'];
            $result['metrics'][] = ['label' => 'In progress', 'value' => (int) $contactCounts['progress_count'], 'hint' => 'Currently being handled', 'symbol' => 'IP'];
        }

        $result['inquiries'] = $db->query(
            'SELECT id, full_name, service, status, created_at
             FROM contact_inquiries
             ORDER BY created_at DESC, id DESC
             LIMIT 6'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    if (in_array($role, ['super_admin', 'sub_admin'], true)) {
        $careerCounts = $db->query(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = 'new' THEN 1 ELSE 0 END), 0) AS new_count,
                    COALESCE(SUM(CASE WHEN status = 'reviewing' THEN 1 ELSE 0 END), 0) AS reviewing_count,
                    COALESCE(SUM(CASE WHEN status = 'shortlisted' THEN 1 ELSE 0 END), 0) AS shortlisted_count
             FROM career_applications"
        )->fetch(PDO::FETCH_ASSOC);

        $result['metrics'][] = ['label' => 'Applications', 'value' => (int) $careerCounts['total'], 'hint' => 'All career submissions', 'symbol' => 'AP'];
        $result['metrics'][] = ['label' => 'New applications', 'value' => (int) $careerCounts['new_count'], 'hint' => 'Awaiting HR review', 'symbol' => 'HR'];
        if (in_array($role, ['super_admin', 'sub_admin'], true)) {
            $result['metrics'][] = ['label' => 'Reviewing', 'value' => (int) $careerCounts['reviewing_count'], 'hint' => 'Currently under review', 'symbol' => 'RV'];
            $result['metrics'][] = ['label' => 'Shortlisted', 'value' => (int) $careerCounts['shortlisted_count'], 'hint' => 'Potential candidates', 'symbol' => 'SL'];
        }

        $result['applications'] = $db->query(
            'SELECT id, full_name, position_applied, status, created_at
             FROM career_applications
             ORDER BY created_at DESC, id DESC
             LIMIT 6'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    if (in_array($role, ['super_admin', 'sub_admin'], true)) {
        $notificationCounts = $db->query(
            "SELECT COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_count,
                    COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_count
             FROM email_notifications"
        )->fetch(PDO::FETCH_ASSOC);

        $result['metrics'][] = ['label' => 'Pending email', 'value' => (int) $notificationCounts['pending_count'], 'hint' => 'Awaiting queue worker', 'symbol' => 'EM'];
        $result['metrics'][] = ['label' => 'Failed email', 'value' => (int) $notificationCounts['failed_count'], 'hint' => 'Requires attention', 'symbol' => 'FL'];

        $result['activity'] = $db->query(
            'SELECT actor_name, action, entity_type, entity_id, created_at
             FROM admin_activity_logs
             ORDER BY created_at DESC, id DESC
             LIMIT 6'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    return $result;
}

/** MariaDB DATETIME values are displayed in the database server's time zone. */
function dashboardDate(mixed $raw): string
{
    if (!is_string($raw) || $raw === '') {
        return '—';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw);
    return $date instanceof DateTimeImmutable ? $date->format('d M Y, H:i') : '—';
}

function dashboardStatus(string $status): array
{
    return match ($status) {
        'new' => ['New', 'new'],
        'contacted' => ['Contacted', 'contacted'],
        'in_progress' => ['In progress', 'progress'],
        'closed' => ['Closed', 'closed'],
        'spam' => ['Spam', 'muted'],
        'reviewing' => ['Reviewing', 'progress'],
        'shortlisted' => ['Shortlisted', 'shortlisted'],
        'rejected' => ['Rejected', 'muted'],
        'hired' => ['Hired', 'closed'],
        default => ['Unknown', 'muted'],
    };
}

function dashboardAction(string $action): string
{
    return match ($action) {
        'login_success' => 'Signed in',
        'login_failed' => 'Failed sign-in',
        'logout' => 'Signed out',
        default => ucfirst(str_replace('_', ' ', $action)),
    };
}
