<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("This script must be run from the command line.
");
}

require_once __DIR__ . '/../config/database.php';
$pdo = getDbConnection($config);
try {
    $pdo->exec("ALTER TABLE payment ADD COLUMN Status VARCHAR(20) NOT NULL DEFAULT 'valid'");
} catch (Exception $e) {}
try {
    $pdo->exec("ALTER TABLE payment ADD COLUMN Method VARCHAR(50) NOT NULL DEFAULT 'cash'");
} catch (Exception $e) {}
try {
    $pdo->exec("ALTER TABLE payment ADD COLUMN Reference VARCHAR(100) NULL");
} catch (Exception $e) {}
try {
    $pdo->exec("ALTER TABLE payment ADD COLUMN Recorded_By CHAR(36) NULL");
} catch (Exception $e) {}
try {
    $pdo->exec("ALTER TABLE payment ADD COLUMN Notes TEXT NULL");
} catch (Exception $e) {}
try {
    $pdo->exec("ALTER TABLE payment ADD COLUMN Void_Reason VARCHAR(255) NULL");
} catch (Exception $e) {}
echo "Payment table columns updated successfully!";
?>
