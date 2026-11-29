<?php
/**
 * Authentication, role and model-scoping tests.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../models/Customer.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../includes/risk_events.php';

$pdo = getDbConnection($config);

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $res = $fn();
        if ($res === true) {
            echo "PASS: $name\n";
            $passed++;
        } else {
            echo "FAIL: $name - $res\n";
            $failed++;
        }
    } catch (Throwable $e) {
        echo "FAIL: $name - " . $e->getMessage() . "\n";
        $failed++;
    }
}

// --- fixtures -------------------------------------------------------------
$orgId  = generateUUID();
$org2Id = generateUUID();
$pdo->prepare("INSERT INTO ORGANIZATION (Organization_ID, Organization_Name) VALUES (?, 'Auth Test MFI')")->execute([$orgId]);
$pdo->prepare("INSERT INTO ORGANIZATION (Organization_ID, Organization_Name) VALUES (?, 'Other MFI')")->execute([$org2Id]);

$adminId   = createUser($pdo, ['organization_id' => $orgId, 'role_id' => ROLE_ADMIN, 'full_name' => 'Admin Person', 'email' => uniqid('admin_') . '@test.local', 'password' => 'AdminPass123']);
$officerId = createUser($pdo, ['organization_id' => $orgId, 'role_id' => ROLE_OFFICER, 'full_name' => 'Officer Person', 'email' => uniqid('officer_') . '@test.local', 'password' => 'OfficerPass123']);
$inactiveId = createUser($pdo, ['organization_id' => $orgId, 'role_id' => ROLE_OFFICER, 'full_name' => 'Inactive Person', 'email' => uniqid('inactive_') . '@test.local', 'password' => 'InactivePass123']);

$pdo->prepare("UPDATE `USER` SET Is_Active = 0 WHERE User_ID = ?")->execute([$inactiveId]);

$adminEmail = $pdo->query("SELECT Email FROM `USER` WHERE User_ID = '$adminId'")->fetchColumn();
$officerEmail = $pdo->query("SELECT Email FROM `USER` WHERE User_ID = '$officerId'")->fetchColumn();
$inactiveEmail = $pdo->query("SELECT Email FROM `USER` WHERE User_ID = '$inactiveId'")->fetchColumn();

// --- tests ----------------------------------------------------------------
test('loginUser rejects a wrong password', function () use ($pdo, $adminEmail) {
    return loginUser($pdo, $adminEmail, 'not-the-password') === null ? true : 'Wrong password was accepted';
});

test('loginUser rejects an unknown email', function () use ($pdo) {
    return loginUser($pdo, 'nobody-' . uniqid() . '@test.local', 'whatever') === null ? true : 'Unknown user was accepted';
});

test('loginUser rejects a deactivated account', function () use ($pdo, $inactiveEmail) {
    return loginUser($pdo, $inactiveEmail, 'InactivePass123') === null ? true : 'Inactive user was accepted';
});

test('loginUser stores the database role in the session (no role picker)', function () use ($pdo, $adminEmail) {
    $user = loginUser($pdo, $adminEmail, 'AdminPass123');
    if (!$user) return 'Login failed';
    if (($_SESSION['role_id'] ?? null) !== ROLE_ADMIN) return 'Session role was not the database role';
    if (($_SESSION['organization_id'] ?? null) === '') return 'Session organization missing';
    return true;
});

test('new staff are flagged for a password change', function () use ($pdo, $adminId) {
    $flag = (int)$pdo->query("SELECT Must_Change_Password FROM `USER` WHERE User_ID = '$adminId'")->fetchColumn();
    return $flag === 1 ? true : 'Must_Change_Password was not set';
});

test('role helpers: admin can administer, officer cannot', function () use ($pdo, $adminEmail, $officerEmail) {
    loginUser($pdo, $officerEmail, 'OfficerPass123');
    if (currentRole() !== ROLE_OFFICER) return 'Officer role not set';
    if (isAdmin()) return 'Officer reported as admin';
    if (hasRole(ROLE_ADMIN)) return 'Officer satisfied an admin requirement';

    loginUser($pdo, $adminEmail, 'AdminPass123');
    if (!isAdmin()) return 'Admin not recognised';
    if (!hasRole(ROLE_ADMIN)) return 'Admin failed its own requirement';
    return true;
});

test('super admin satisfies every role requirement', function () {
    $saved = $_SESSION['role_id'] ?? null;
    $_SESSION['role_id'] = ROLE_SUPER_ADMIN;
    $ok = isSuperAdmin() && isAdmin() && hasRole(ROLE_OFFICER) && hasRole(ROLE_ADMIN);
    $_SESSION['role_id'] = $saved;
    return $ok ? true : 'Super admin did not satisfy all roles';
});

test('landingPageForRole routes each role to its own page', function () {
    return landingPageForRole(ROLE_SUPER_ADMIN) === 'organizations.php'
        && landingPageForRole(ROLE_ADMIN) === 'dashboard.php'
        && landingPageForRole(ROLE_OFFICER) === 'my_tasks.php'
        ? true : 'Unexpected landing pages';
});

test('changeOwnPassword enforces the current password', function () use ($pdo, $officerId) {
    $bad = changeOwnPassword($pdo, $officerId, 'wrong-current', 'BrandNewPass1');
    if ($bad['ok']) return 'Wrong current password was accepted';
    $good = changeOwnPassword($pdo, $officerId, 'OfficerPass123', 'BrandNewPass1');
    if (!$good['ok']) return $good['error'] ?? 'Password change failed';
    $again = loginUser($pdo, '', '');
    if ($again !== null) return 'Empty credentials were accepted';
    return true;
});

test('customer and account lookups are organization-scoped', function () use ($pdo, $orgId, $org2Id) {
    $custId = customerCreate($pdo, $orgId, 'Scoped Customer', '+256700000001');
    if (strlen($custId) !== 36) return 'customerCreate did not return a UUID';

    $local = customerGetById($pdo, $custId, $orgId);
    if (!$local) return 'Customer not found in its own organization';
    if (customerGetById($pdo, $custId, $org2Id) !== null) return 'Customer leaked across organizations';

    $accId = accountCreate($pdo, $custId, 250000, date('Y-m-d', strtotime('+14 days')));
    if (strlen($accId) !== 36) return 'accountCreate did not return a UUID';
    if (accountGetById($pdo, $accId, $orgId) === null) return 'Account not found in its own organization';
    if (accountGetById($pdo, $accId, $org2Id) !== null) return 'Account leaked across organizations';

    // Same call the account_add page makes after creating the account.
    $event = handleAccountEvent($pdo, $accId, $orgId, 'account_created');
    if (empty($event['saved'])) return 'account_created event did not save a score';
    $score = $pdo->query("SELECT COUNT(*) FROM risk_score WHERE account_id = '$accId'")->fetchColumn();
    return (int)$score > 0 ? true : 'New account was not scored';
});

// --- cleanup --------------------------------------------------------------
$pdo->prepare("DELETE FROM ORGANIZATION WHERE Organization_ID IN (?, ?)")->execute([$orgId, $org2Id]);

echo "\nAuth/model tests: Passed: $passed, Failed: $failed\n";
exit($failed > 0 ? 1 : 0);
