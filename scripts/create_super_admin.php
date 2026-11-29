<?php
/**
 * Create the first platform administrator.
 *
 * A fresh database has no users at all — cora_schema_mysql.sql is structure
 * only, with no seeded logins — so nothing can sign in until this runs.
 *
 *   php scripts/create_super_admin.php <email> <password> [full name] [company]
 *
 * Example:
 *   php scripts/create_super_admin.php you@company.com 'a-strong-password' 'Your Name' 'Company Ltd'
 *
 * The account is created with Must_Change_Password = 1, so the password given
 * here is only ever a first key and is replaced at the first sign-in.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';

$args       = array_slice($argv, 1);
$email      = trim((string)($args[0] ?? ''));
$password   = (string)($args[1] ?? '');
$fullName   = trim((string)($args[2] ?? 'Platform Administrator'));
$companyName = trim((string)($args[3] ?? 'Platform'));

if ($email === '' || $password === '') {
    fwrite(STDERR, "Usage: php scripts/create_super_admin.php <email> <password> [full name] [company]\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "That is not a valid email address.\n");
    exit(1);
}
if (strlen($password) < 10) {
    fwrite(STDERR, "Choose a password of at least 10 characters.\n");
    exit(1);
}

try {
    $pdo = getDbConnection($config);
} catch (Throwable $e) {
    fwrite(STDERR, "Cannot reach the database: " . $e->getMessage() . "\n");
    exit(1);
}

$exists = $pdo->prepare("SELECT COUNT(*) FROM `USER` WHERE Email = ?");
$exists->execute([$email]);
if ((int)$exists->fetchColumn() > 0) {
    fwrite(STDERR, "An account with that email already exists. Use a different address, or\n");
    fwrite(STDERR, "change the password from My account after signing in.\n");
    exit(1);
}

$orgStmt = $pdo->prepare("SELECT Organization_ID FROM ORGANIZATION WHERE Organization_Name = ? LIMIT 1");
$orgStmt->execute([$companyName]);
$orgId = (string)($orgStmt->fetchColumn() ?: '');

if ($orgId === '') {
    $orgId = generateUUID();
    $insOrg = $pdo->prepare("
        INSERT INTO ORGANIZATION (Organization_ID, Organization_Name, Organization_Type)
        VALUES (?, ?, 'microfinance')
    ");
    $insOrg->execute([$orgId, $companyName]);
    echo "Created company: {$companyName}\n";
} else {
    echo "Using existing company: {$companyName}\n";
}

$userId = generateUUID();
$insUser = $pdo->prepare("
    INSERT INTO `USER` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active, Must_Change_Password)
    VALUES (?, ?, 'super_admin', ?, ?, ?, 'offline', 1, 1)
");
$insUser->execute([$userId, $orgId, $fullName, $email, password_hash($password, PASSWORD_DEFAULT)]);

echo "Created platform administrator: {$email}\n";
echo "Sign in at /login.php and you will be asked to choose a new password.\n";
