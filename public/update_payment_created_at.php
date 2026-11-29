<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("This script must be run from the command line.
");
}

require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection($config);
try {
    $pdo->exec("ALTER TABLE payment ADD COLUMN Created_At DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
} catch (Exception $e) {}
try {
    $pdo->exec("UPDATE payment SET Created_At = NOW() WHERE Created_At IS NULL OR Created_At = '0000-00-00 00:00:00'");
} catch (Exception $e) {}
echo "Payment Created_At column checked and populated!";
?>
