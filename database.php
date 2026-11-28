<?php

declare(strict_types=1);

function getDatabaseConnection(): PDO
{
    $host = 'localhost';
    $database = 'astramedic_db';
    $username = 'astramedic_app';
    $password = 'Arslan000;';

    $dsn = "mysql:host={$host};dbname={$database};charset=utf8mb4";

    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}