<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("This script must be run from the command line.
");
}

/**
 * Database setup script — run this once to initialize CORA's database
 *
 * Usage: php setup_database.php
 *
 * Requires: MySQL 8.0+ with the following privileges:
 * - CREATE DATABASE
 * - CREATE TABLE
 */

require_once __DIR__ . '/config/database.php';

echo "Setting up CORA database...\n";

try {
    $configNoDb = $config;
    $dbName = $configNoDb['database'];
    unset($configNoDb['database']);

    $dsn = "mysql:host={$configNoDb['host']};port={$configNoDb['port']}";
    $pdo = new PDO($dsn, $configNoDb['username'], $configNoDb['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // Create database
    $pdo->exec("CREATE DATABASE IF NOT EXISTS $dbName");
    $pdo->exec("USE $dbName");

    // Run schema
    $sql = file_get_contents(__DIR__ . '/cora_schema_mysql.sql');
    // Remove CREATE DATABASE and USE statements from schema
    $sql = preg_replace('/^(CREATE DATABASE|USE).*$/m', '', $sql);

    // Execute each CREATE TABLE statement
    preg_match_all('/CREATE TABLE\s+\S+\s*\([^;]+\);/s', $sql, $matches);
    foreach ($matches[0] as $statement) {
        $pdo->exec($statement);
    }

    echo "Database setup complete.\n";

} catch (PDOException $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}