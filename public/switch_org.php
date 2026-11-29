<?php
/**
 * Switch the active company for a super admin.
 *
 * Only POST, CSRF-protected, and only for accounts holding the super_admin
 * role. Regular staff are pinned to their own organization.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/activity.php';

requireRole(ROLE_SUPER_ADMIN);

$orgId = trim($_POST['organization_id'] ?? '');
$next  = $_POST['next'] ?? 'dashboard.php';

if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
    $_SESSION['flash_error'] = 'Invalid request token. Please try again.';
    header('Location: organizations.php');
    exit;
}

if (!in_array($next, ['dashboard.php', 'dashboard.php?scope=company', 'organizations.php', 'accounts.php', 'ranked_accounts.php'], true)) {
    $next = 'dashboard.php';
}

$pdo = getDbConnection($config);
$stmt = $pdo->prepare("SELECT Organization_ID, Organization_Name, Is_Active FROM ORGANIZATION WHERE Organization_ID = ?");
$stmt->execute([$orgId]);
$org = $stmt->fetch();

if (!$org) {
    $_SESSION['flash_error'] = 'That company is not available.';
    header('Location: organizations.php');
    exit;
}

$_SESSION['organization_id']   = $org['Organization_ID'];
$_SESSION['organization_name'] = $org['Organization_Name'];
$_SESSION['cora_company_view'] = true;

// An inactive company still opens — that is how the platform owner inspects a
// lapsed account, and how its own staff keep reading their book in read-only
// mode. Remember which state this company is in so the banner is not delayed.
require_once __DIR__ . '/../includes/subscription.php';
coraRememberOrgActive($org['Organization_ID'], (int)$org['Is_Active'] === 1);

// Platform-owner accountability: record every company they open so the audit
// trail shows the context in which later actions were taken.
logActivity(
    $pdo,
    $org['Organization_ID'],
    $_SESSION['user_id'] ?? null,
    null,
    'company_viewed',
    'Platform owner opened ' . $org['Organization_Name'] . ' from the portfolio'
);

header('Location: ' . $next);
exit;
