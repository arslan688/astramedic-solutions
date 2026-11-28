<?php

declare(strict_types=1);

// Temporary database connection test
// Remove this file after testing.

header('Content-Type: text/plain; charset=UTF-8');

// Load your private database configuration
// require_once dirname(__DIR__, 3) . '/astramedic-private/config/database.php';
require_once 'C:/xampp/astramedic-private/config/database.php';

try {

    // Establish database connection
    $pdo = getDatabaseConnection();

    echo "DATABASE CONNECTION SUCCESSFUL!\n\n";

    // Display connected database
    $stmt = $pdo->query(
        "SELECT DATABASE() AS db_name, VERSION() AS db_version"
    );

    $databaseInfo = $stmt->fetch(PDO::FETCH_ASSOC);

    echo "Database: " . $databaseInfo['db_name'] . "\n";
    echo "MariaDB Version: " . $databaseInfo['db_version'] . "\n";
    echo "PHP Version: " . PHP_VERSION . "\n\n";

    // Check all available tables
    echo "DATABASE TABLES:\n";
    echo "-------------------------\n";

    $tables = $pdo->query("SHOW TABLES")
        ->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        echo "[OK] " . $table . "\n";
    }

    echo "\nTotal Tables: " . count($tables);

} catch (Throwable $e) {

    http_response_code(500);

    // Log detailed errors privately
    error_log(
        "AstraMedic Database Test Error: " . $e->getMessage()
    );

    echo "DATABASE CONNECTION FAILED.\n";
    echo "Check the database configuration and PHP error log.";
}
