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

/*
 * Shared hosts (InfinityFree, HelioHost, cPanel) give you no way to set
 * environment variables, so the connection details have to live in a file.
 * Copy config/database.local.example.php to config/database.local.php and fill
 * it in — that file is gitignored, so credentials never reach the repository
 * and never have to be typed into code that is tracked.
 *
 * The environment always wins, so the container and any host with real env
 * vars keep working untouched.
 */
$localConfigFile = __DIR__ . '/database.local.php';
if (is_file($localConfigFile)) {
    $localConfig = require $localConfigFile;
    if (is_array($localConfig)) {
        foreach ($localConfig as $key => $value) {
            if (getenv('DB_' . strtoupper($key)) !== false) {
                continue; // an environment variable is the stronger signal
            }
            if (is_string($value) && $value !== '') {
                $config[$key] = $value;
            }
        }
    }
}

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