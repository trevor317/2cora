<?php
/**
 * Database connection configuration for CORA
 * MySQL 8.0+ / MariaDB 10.4+ with PDO
 */

require_once __DIR__ . '/../includes/uuid.php';

$config = [
    'host'     => getenv('DB_HOST') ?: 'localhost',
    'port'     => getenv('DB_PORT') ?: '3306',
    'database' => getenv('DB_NAME') ?: 'cora_db',
    'username' => getenv('DB_USER') ?: 'root',
    'password' => getenv('DB_PASS') ?: '',
    'charset'  => 'utf8mb4',
];

/**
 * Get PDO connection with error mode set to exceptions
 */
function getDbConnection(array $config): PDO
{
    $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']};charset={$config['charset']}";

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => true,
        PDO::ATTR_PERSISTENT         => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
    ];

    return new PDO($dsn, $config['username'], $config['password'], $options);
}

/**
 * Initialize database schema (run once on setup)
 */
function initDatabase(PDO $pdo): void
{
    $sql = file_get_contents(__DIR__ . '/../cora_schema_mysql.sql');
    $pdo->exec($sql);
}