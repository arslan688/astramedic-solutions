<?php
/** Authorized admins CSV export of audit history, for backup before cleanup. */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/cleanup-data.php';
adminSecurityHeaders();
header('X-Robots-Tag: noindex, nofollow, noarchive');
$user = adminRequireAuth(['super_admin', 'sub_admin']);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET'); http_response_code(405); exit('Method not allowed.');
}
$filters = cleanupLogFilters($_GET);
$where = [];
$params = [];
if ($filters['action'] !== '') {
    $where[] = 'action = :action';
    $params[':action'] = $filters['action'];
}
if ($filters['entity_type'] !== '') {
    $where[] = 'entity_type = :entity';
    $params[':entity'] = $filters['entity_type'];
}
$sql = 'SELECT id, admin_user_id, actor_name, action, entity_type, entity_id, details, ip_address, user_agent, created_at
        FROM admin_activity_logs' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC';
try {
    $query = adminDb()->prepare($sql);
    $query->execute($params);
} catch (Throwable $e) {
    error_log('AstraMedic audit export error: ' . $e->getMessage());
    http_response_code(503); exit('Unable to export audit history.');
}
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="AstraMedic-Admin-Activity-' . date('Y-m-d-His') . '.csv"');
header('X-Content-Type-Options: nosniff');
$out = fopen('php://output', 'wb');
if ($out === false) {
    exit;
}
// Prefix dangerous spreadsheet formula markers, including those following control whitespace.
$escapeCell = static function (mixed $value): string {
    $text = (string) ($value ?? '');
    if (preg_match('/\A[\x00-\x20]*[=+@-]/', $text) || preg_match('/\A[\x00-\x1f]/', $text)) {
        $text = "'" . $text;
    }
    return $text;
};
fputcsv($out, ['id','admin_user_id','actor_name','action','entity_type','entity_id','details','ip_address','user_agent','created_at']);
while (($row = $query->fetch(PDO::FETCH_NUM)) !== false) {
    fputcsv($out, array_map($escapeCell, $row));
}
fclose($out);
exit;
