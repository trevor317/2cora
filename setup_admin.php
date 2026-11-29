<?php
/**
 * Create the first organization and the platform super admin.
 *
 * Usage (CLI only):
 *   php setup_admin.php "Demo Microfinance" you@example.com "a-strong-password" "Your Name"
 *
 * Creates the organization if it does not exist, then creates the super admin
 * account. Existing super admins are never touched.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("This setup script must be run from the command line.\n");
}

require_once __DIR__ . '/config/database.php';

echo "CORA super admin setup\n";

try {
    $pdo = getDbConnection($config);
} catch (PDOException $e) {
    echo "Cannot connect to the database: " . $e->getMessage() . "\n";
    echo "Run setup_database.php first, then scripts/migrations/migrate.php.\n";
    exit(1);
}

$orgName       = $argv[1] ?? 'Demo Microfinance';
$adminEmail    = $argv[2] ?? null;
$adminPassword = $argv[3] ?? null;
$adminName     = $argv[4] ?? 'System Administrator';

if (!$adminEmail || !$adminPassword) {
    echo "\nUsage: php setup_admin.php \"Org Name\" email@example.com \"password\" \"Full Name\"\n";
    exit(1);
}

if (strlen($adminPassword) < 8) {
    echo "Password must be at least 8 characters.\n";
    exit(1);
}

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `USER` WHERE Email = ?");
    $stmt->execute([$adminEmail]);
    if ((int)$stmt->fetchColumn() > 0) {
        echo "A user with $adminEmail already exists. Nothing to do.\n";
        exit(0);
    }

    // Reuse the first organization if one exists, otherwise create it.
    $orgId = $pdo->query("SELECT Organization_ID FROM ORGANIZATION ORDER BY Created_At LIMIT 1")->fetchColumn();
    if (!$orgId) {
        $orgId = generateUUID();
        $stmt = $pdo->prepare("
            INSERT INTO ORGANIZATION (Organization_ID, Organization_Name, Organization_Type)
            VALUES (?, ?, 'microfinance')
        ");
        $stmt->execute([$orgId, $orgName]);
        echo "Created organization: $orgName\n";
    } else {
        echo "Using existing organization: $orgId\n";
    }

    $adminId = generateUUID();
    $stmt = $pdo->prepare("
        INSERT INTO `USER`
            (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active, Must_Change_Password)
        VALUES (?, ?, 'super_admin', ?, ?, ?, 'offline', 1, 1)
    ");
    $stmt->execute([
        $adminId,
        $orgId,
        $adminName,
        $adminEmail,
        password_hash($adminPassword, PASSWORD_DEFAULT),
    ]);

    // Seed the six default risk weights for this organization.
    $weights = [
        'days_overdue'            => 25,
        'outstanding_balance'     => 20,
        'missed_instalments'      => 15,
        'failed_contact_attempts' => 10,
        'broken_promises'         => 20,
        'repayment_history'       => 10,
    ];

    $ins = $pdo->prepare("
        INSERT INTO RISK_PARAMETERS (Param_ID, Organization_ID, Parameter_Name, Weight, Updated_By)
        VALUES (?, ?, ?, ?, ?)
    ");
    foreach ($weights as $name => $weight) {
        $ins->execute([generateUUID(), $orgId, $name, $weight, $adminId]);
    }

    echo "Super admin created: $adminEmail\n";
    echo "You will be asked to change this password on first sign-in.\n";
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
