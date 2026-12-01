<?php
/**
 * CSV downloads of inquiries and career applications.
 * This file must be included only by a role-protected admin endpoint.
 * Filters reuse the listing helpers so exports match the displayed search.
 */
declare(strict_types=1);

function amExportFilters(PDO $db, string $kind, string $scope, array $post): array
{
    if (!in_array($scope, ['all', 'filtered'], true)) {
        throw new InvalidArgumentException('Unknown export scope.');
    }

    if ($scope === 'all') {
        return $kind === 'inquiry' ? inquiryFilterInput([]) : careerFilterInput([]);
    }

    $field = $kind === 'inquiry' ? 'service' : 'position';
    foreach (['q' => 120, 'status' => 32, $field => $kind === 'inquiry' ? 100 : 150] as $key => $limit) {
        $value = $post[$key] ?? '';
        if (!is_string($value) || strlen($value) > $limit) {
            throw new InvalidArgumentException('Invalid export filters. Reload the list.');
        }
    }

    $filters = $kind === 'inquiry' ? inquiryFilterInput($post) : careerFilterInput($post);
    if (trim($post['status'] ?? '') !== '' && $filters['status'] === '') {
        throw new InvalidArgumentException('Invalid status filter. Reload the list.');
    }
    if ($filters[$field] !== '') {
        $available = $kind === 'inquiry' ? inquiryServices($db) : careerPositions($db);
        if (!in_array($filters[$field], $available, true)) {
            throw new InvalidArgumentException('Invalid service or position filter. Reload the list.');
        }
    }
    $filters['page'] = 1; // Export all matches, irrespective of current pagination.
    return $filters;
}

/** Prefix dangerous spreadsheet-cell prefixes to prevent CSV formula execution. */
function amExportCsvCell(mixed $value): string
{
    $text = (string) ($value ?? '');
    $text = str_replace("\0", '', $text);
    // Include ASCII whitespace/control prefixes and common Unicode invisible spaces.
    $formula = preg_match('/\A(?:[\x00-\x20\x7f]|\x{00A0}|\x{200B}|\x{FEFF})*[=+\-@]/u', $text);
    $control = preg_match('/\A[\x00-\x1f\x7f]/', $text);
    return ($formula === 1 || $control === 1) ? "'" . $text : $text;
}

/** Unknown dynamic fields are retained in an additional raw JSON column. */
function amExportJsonFields(?string $value): array
{
    if (!$value) {
        return [];
    }
    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : [];
}

function amExportJsonValue(array $extra, string $key): string
{
    $value = $extra[$key] ?? null;
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        return $value ? 'Yes' : 'No';
    }
    if (is_scalar($value)) {
        return (string) $value;
    }
    return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

function amExportInquiryColumns(): array
{
    return [
        'ID', 'Full name', 'Email', 'Phone', 'Service', 'Form source', 'Message',
        'Healthcare business type', 'Marketing package', 'SEO goal', 'Website package',
        'Existing website URL', 'Software type', 'Licensing assistance',
        'Additional fields (JSON)', 'Status', 'Internal notes', 'Received at', 'Updated at',
    ];
}

function amExportCareerColumns(): array
{
    return [
        'ID', 'Full name', 'Email', 'Phone', 'Position applied', 'First name', 'Last name',
        'Residential address', 'Portfolio / LinkedIn', 'Current profession', 'Education',
        'Experience', 'Cover letter', 'Additional fields (JSON)', 'CV attached',
        'Original CV filename', 'CV MIME type', 'CV size (bytes)', 'Status',
        'Internal HR notes', 'Applied at', 'Updated at',
    ];
}

function amExportInquiryRow(array $r, array $formDefinitions): array
{
    $extra = amExportJsonFields($r['extra_fields']);
    $definitions = $formDefinitions[(string) $r['form_key']]['extra_fields'] ?? [];
    $mapped = static function (string $name) use ($extra, $definitions): string {
        $value = amExportJsonValue($extra, $name);
        $options = $definitions[$name]['options'] ?? [];
        return (string) ($options[$value] ?? $value);
    };
    return [
        $r['id'], $r['full_name'], $r['email'], $r['phone'], $r['service'],
        $r['form_key'], $r['message'], $mapped('business_type'), $mapped('marketing_package'),
        $mapped('seo_goal'), $mapped('website_package'), $mapped('website_url'),
        $mapped('software_type'), $mapped('assistance_type'), $r['extra_fields'],
        $r['status'], $r['admin_notes'], $r['created_at'], $r['updated_at'],
    ];
}

function amExportCareerRow(array $r): array
{
    $extra = amExportJsonFields($r['extra_fields']);
    return [
        $r['id'], $r['full_name'], $r['email'], $r['phone'], $r['position_applied'],
        amExportJsonValue($extra, 'first_name'), amExportJsonValue($extra, 'last_name'),
        amExportJsonValue($extra, 'address'), amExportJsonValue($extra, 'portfolio'),
        amExportJsonValue($extra, 'profession'), amExportJsonValue($extra, 'education'),
        amExportJsonValue($extra, 'experience'), $r['cover_letter'], $r['extra_fields'],
        ($r['cv_stored_name'] ?? '') !== '' ? 'Yes' : 'No', $r['cv_original_name'],
        $r['cv_mime_type'], $r['cv_file_size'], $r['status'], $r['admin_notes'],
        $r['created_at'], $r['updated_at'],
    ];
}

function amExportAudit(PDO $db, array $actor, string $kind, string $scope, array $filters, int $count): void
{
    // Log only filter presence, not potentially sensitive search strings.
    $metadata = [
        'format' => 'csv',
        'scope' => $scope,
        'matching_records_at_start' => $count,
        'search_applied' => $filters['q'] !== '',
        'status_filter_applied' => $filters['status'] !== '',
        'category_filter_applied' => $filters[$kind === 'inquiry' ? 'service' : 'position'] !== '',
    ];
    $agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $agent = is_string($agent) ? preg_replace('/[^\x20-\x7E]/', '', substr($agent, 0, 500)) : '';

    $stmt = $db->prepare(
        'INSERT INTO admin_activity_logs
            (admin_user_id, actor_name, action, entity_type, entity_id, details, ip_address, user_agent)
         VALUES (:actor_id, :name, :action, :entity_type, NULL, :details, :ip, :agent)'
    );
    $stmt->execute([
        ':actor_id' => (int) $actor['id'],
        ':name' => (string) $actor['full_name'],
        ':action' => 'csv_export_started',
        ':entity_type' => $kind === 'inquiry' ? 'contact_inquiry' : 'career_application',
        ':details' => json_encode($metadata, JSON_THROW_ON_ERROR),
        ':ip' => adminRequestIp(),
        ':agent' => $agent,
    ]);
}

/** Stream all matching records in 300-row batches without loading the whole export in memory. */
function amExportDownload(PDO $db, array $actor, string $kind, string $scope, array $filters): void
{
    if (!in_array($kind, ['inquiry', 'career'], true)) {
        throw new InvalidArgumentException('Invalid export record type.');
    }
    $table = $kind === 'inquiry' ? 'contact_inquiries' : 'career_applications';
    [$where, $params] = $kind === 'inquiry' ? inquirySearchWhere($filters) : careerSearchWhere($filters);

    $countStmt = $db->prepare('SELECT COUNT(*) FROM ' . $table . $where);
    foreach ($params as $key => $value) {
        $countStmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $count = (int) $countStmt->fetchColumn();
    $countStmt->closeCursor();

    $out = fopen('php://output', 'wb');
    if ($out === false) {
        throw new RuntimeException('Unable to start CSV export.');
    }

    // If audit persistence fails, do not start exporting personal information.
    amExportAudit($db, $actor, $kind, $scope, $filters, $count);

    $formDefinitions = [];
    if ($kind === 'inquiry') {
        $configPath = dirname(__DIR__, 2) . '/php/contact-form-config.php';
        if (is_file($configPath)) {
            $config = require $configPath;
            $formDefinitions = $config['forms'] ?? [];
        }
    }

    $filename = 'AstraMedic-' . ($kind === 'inquiry' ? 'Inquiries' : 'Career-Applications') .
        '-' . $scope . '-' . date('Y-m-d-His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    // UTF-8 BOM supports Excel opening Unicode names and notes correctly.
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $kind === 'inquiry' ? amExportInquiryColumns() : amExportCareerColumns(), ',', '"', '', "\r\n");

    $lastId = null;
    do {
        $range = $lastId === null ? '' : ($where === '' ? ' WHERE ' : ' AND ') . 'id < :last_id';
        // Table is chosen from a fixed internal allow-list. No user-supplied identifiers enter SQL.
        $query = $db->prepare(
            'SELECT * FROM ' . $table . $where . $range . ' ORDER BY id DESC LIMIT 300'
        );
        foreach ($params as $key => $value) {
            $query->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if ($lastId !== null) {
            $query->bindValue(':last_id', $lastId, PDO::PARAM_INT);
        }
        $query->execute();
        $batch = $query->fetchAll(PDO::FETCH_ASSOC);
        $query->closeCursor();
        foreach ($batch as $record) {
            $cells = $kind === 'inquiry'
                ? amExportInquiryRow($record, $formDefinitions)
                : amExportCareerRow($record);
            fputcsv($out, array_map('amExportCsvCell', $cells), ',', '"', '', "\r\n");
        }
        if ($batch) {
            $lastId = (int) $batch[count($batch) - 1]['id'];
        }
        if (connection_aborted()) {
            break;
        }
    } while (count($batch) === 300);
    fclose($out);
}
