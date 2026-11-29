<?php
/**
 * Company management — super admin only.
 *
 * The platform owner uses this page to see every company, switch into one, and
 * create a new company together with its first company administrator.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/company_types.php';

requireRole(ROLE_SUPER_ADMIN);

$pdo       = getDbConnection($config);
$userId    = $_SESSION['user_id'];
$userName  = $_SESSION['full_name'] ?? 'Super Admin';
$userRole  = currentRole();
$activeOrg = currentOrganizationId();

$error   = $_SESSION['flash_error'] ?? '';
$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_error'], $_SESSION['flash_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_company') {
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid request token. Please try again.';
    } else {
        $companyName = trim($_POST['company_name'] ?? '');
        // Only a type we offer may be stored; anything else falls back to the
        // default rather than writing arbitrary text into the column.
        $companyType = strtolower(trim((string)($_POST['company_type'] ?? '')));
        if (!coraCompanyTypeIsValid($companyType)) {
            $companyType = CORA_DEFAULT_COMPANY_TYPE;
        }
        $adminName   = trim($_POST['admin_name'] ?? '');
        $adminEmail  = trim($_POST['admin_email'] ?? '');
        $tempPass    = (string)($_POST['admin_password'] ?? '');

        if ($companyName === '' || $adminName === '' || $adminEmail === '') {
            $error = 'Company name, administrator name and email are required.';
        } elseif (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid administrator email address.';
        } elseif (strlen($tempPass) < 8) {
            $error = 'The temporary password must be at least 8 characters.';
        } else {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM `USER` WHERE Email = ?");
            $chk->execute([$adminEmail]);
            if ((int)$chk->fetchColumn() > 0) {
                $error = 'That email is already in use.';
            } else {
                try {
                    $pdo->beginTransaction();

                    $orgId = generateUUID();
                    $insOrg = $pdo->prepare("
                        INSERT INTO ORGANIZATION (Organization_ID, Organization_Name, Organization_Type)
                        VALUES (?, ?, ?)
                    ");
                    $insOrg->execute([$orgId, $companyName, $companyType]);

                    createUser($pdo, [
                        'organization_id' => $orgId,
                        'role_id'         => ROLE_ADMIN,
                        'full_name'       => $adminName,
                        'email'           => $adminEmail,
                        'password'        => $tempPass,
                    ]);

                    $weights = [
                        'days_overdue'            => 25,
                        'outstanding_balance'     => 20,
                        'missed_instalments'      => 15,
                        'failed_contact_attempts' => 10,
                        'broken_promises'         => 20,
                        'repayment_history'       => 10,
                    ];
                    $insW = $pdo->prepare("
                        INSERT INTO RISK_PARAMETERS (Param_ID, Organization_ID, Parameter_Name, Weight, Updated_By)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    foreach ($weights as $name => $weight) {
                        $insW->execute([generateUUID(), $orgId, $name, $weight, $userId]);
                    }

                    $log = $pdo->prepare("
                        INSERT INTO ACTIVITY_LOG (Log_ID, Organization_ID, User_ID, Action, Description)
                        VALUES (?, ?, ?, 'organization_created', ?)
                    ");
                    $log->execute([generateUUID(), $orgId, $userId, json_encode([
                        'company' => $companyName,
                        'admin_email' => $adminEmail,
                    ])]);

                    $pdo->commit();
                    $success = "Company \"$companyName\" created. $adminName can sign in as its administrator and must set a new password.";
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error = 'Could not create the company: ' . $e->getMessage();
                }
            }
        }
    }
}

// Deactivate / reactivate a company. Nothing is deleted and nobody is locked
// out: a deactivated company signs in to a read-only workspace with a notice
// asking it to contact CORA, and can be reactivated at any time.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_company') {
    $returnTo = ($_POST['return'] ?? '') === 'dashboard.php?scope=companies'
        ? 'dashboard.php?scope=companies'
        : 'organizations.php';

    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = 'Invalid request token. Please try again.';
    } else {
        $targetId = trim((string)($_POST['organization_id'] ?? ''));
        $activate = ($_POST['activate'] ?? '') === '1';

        $stmt = $pdo->prepare("SELECT Organization_ID, Organization_Name, Is_Active FROM ORGANIZATION WHERE Organization_ID = ?");
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();

        if (!$target) {
            $_SESSION['flash_error'] = 'That company no longer exists.';
        } elseif ((int)$target['Is_Active'] === ($activate ? 1 : 0)) {
            $_SESSION['flash_success'] = 'Nothing to change: '
                . $target['Organization_Name'] . ' is already ' . ($activate ? 'active' : 'deactivated') . '.';
        } else {
            $blocked  = false;
            $fallback = null;

            if (!$activate && $target['Organization_ID'] === $activeOrg) {
                $fb = $pdo->prepare("SELECT Organization_ID, Organization_Name FROM ORGANIZATION
                    WHERE Is_Active = 1 AND Organization_ID <> ? ORDER BY Created_At ASC LIMIT 1");
                $fb->execute([$targetId]);
                $fallback = $fb->fetch() ?: null;
                if (!$fallback) {
                    $blocked = true;
                    $_SESSION['flash_error'] = 'You need at least one active company. Create or activate another company first.';
                }
            }

            if (!$blocked) {
                try {
                    $pdo->beginTransaction();

                    $upd = $pdo->prepare("UPDATE ORGANIZATION SET Is_Active = ? WHERE Organization_ID = ?");
                    $upd->execute([$activate ? 1 : 0, $targetId]);

                    // Presence is untouched: staff stay signed in to a read-only
                    // workspace, so they are still "available" while they read.

                    $log = $pdo->prepare("INSERT INTO activity_log (log_id, organization_id, user_id, action, description)
                        VALUES (?, ?, ?, ?, ?)");
                    $log->execute([
                        generateUUID(),
                        $targetId,
                        $userId,
                        $activate ? 'company_activated' : 'company_deactivated',
                        $activate
                            ? 'Company activated by platform administrator'
                            : 'Company deactivated by platform administrator (data kept, workspace read-only)',
                    ]);

                    $pdo->commit();
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $_SESSION['flash_error'] = 'Could not update the company: ' . $e->getMessage();
                }

                if (empty($_SESSION['flash_error'])) {
                    if ($fallback) {
                        $_SESSION['organization_id']   = $fallback['Organization_ID'];
                        $_SESSION['organization_name'] = $fallback['Organization_Name'];
                        unset($_SESSION['cora_company_view']);
                        $_SESSION['flash_success'] = $target['Organization_Name']
                            . ' is deactivated. You are now working in ' . $fallback['Organization_Name'] . '.';
                    } else {
                        $_SESSION['flash_success'] = $activate
                            ? $target['Organization_Name'] . ' is active again. Its staff can save changes.'
                            : $target['Organization_Name'] . ' is deactivated. Its staff can still sign in and read their data, but nothing can be saved until you activate it again.';
                    }
                }
            }
        }
    }

    header('Location: ' . $returnTo);
    exit;
}

$searchOrgs = coraSearchTerm();
$stmtOrgs = $pdo->prepare("
    SELECT
        o.Organization_ID,
        o.Organization_Name,
        o.Organization_Type,
        o.Is_Active,
        o.Created_At,
        (SELECT COUNT(*) FROM CUSTOMER c WHERE c.Organization_ID = o.Organization_ID) AS customers,
        (SELECT COUNT(*) FROM ACCOUNT a JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = o.Organization_ID) AS accounts,
        (SELECT COALESCE(SUM(a.Outstanding_Balance), 0) FROM ACCOUNT a JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = o.Organization_ID) AS outstanding,
        (SELECT COALESCE(SUM(p.Amount), 0) FROM PAYMENT p
            JOIN ACCOUNT a ON p.Account_ID = a.Account_ID
            JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = o.Organization_ID AND p.Status = 'valid') AS collected,
        (SELECT COUNT(*) FROM `USER` u WHERE u.Organization_ID = o.Organization_ID AND u.Is_Active = 1) AS staff,
        (SELECT COUNT(*) FROM `USER` u WHERE u.Organization_ID = o.Organization_ID AND u.Role_ID = 'admin') AS admins
    FROM ORGANIZATION o
    " . ($searchOrgs !== '' ? " WHERE o.Organization_Name LIKE ?" : "") . "
    ORDER BY o.Created_At ASC
");
$stmtOrgs->execute($searchOrgs !== '' ? [coraSearchLike($searchOrgs)] : []);
$companies = $stmtOrgs->fetchAll();

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Companies - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-center justify-center relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="glass-card p-6 rounded-3xl">
            <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Companies</h1>
            <p class="text-xs text-orange-600 font-medium mt-1">Every organisation running CORA. Switch into one to work on its portfolio, or onboard a new company.</p>
        </div>

        <?php if ($success): ?>
            <div class="glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="glass-card p-6 rounded-3xl space-y-4">
            <div class="flex items-center justify-between flex-wrap gap-3">
                <h2 class="font-bold text-base text-slate-950">Portfolio by company</h2>
                <?php renderTableSearch($searchOrgs, [], 'Search company…'); ?>
                <span class="text-[10px] font-bold uppercase tracking-widest text-orange-600"><?= count($companies) ?> companies</span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                            <th class="pb-3">Company</th>
                            <th class="pb-3">Customers</th>
                            <th class="pb-3">Accounts</th>
                            <th class="pb-3">Outstanding (UGX)</th>
                            <th class="pb-3">Collected (UGX)</th>
                            <th class="pb-3">Staff</th>
                            <th class="pb-3">Status</th>
                            <th class="pb-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($companies as $c):
                            $isActive = $c['Organization_ID'] === $activeOrg;
                            $enabled  = (int)$c['Is_Active'] === 1;
                        ?>
                        <tr class="<?= $isActive ? 'bg-orange-50/60' : '' ?>">
                            <td class="py-3.5">
                                <span class="font-bold text-slate-950"><?= htmlspecialchars($c['Organization_Name']) ?></span>
                                <?php if ($isActive): ?>
                                    <span class="ml-2 px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[9px] font-bold uppercase tracking-wide">Working in</span>
                                <?php endif; ?>
                                <span class="block text-[10px] text-slate-500 font-medium"><?= htmlspecialchars(coraCompanyTypeLabel($c['Organization_Type'])) ?> · <?= (int)$c['admins'] ?> admin(s) · since <?= date('M Y', strtotime($c['Created_At'])) ?></span>
                            </td>
                            <td><?= number_format((int)$c['customers']) ?></td>
                            <td><?= number_format((int)$c['accounts']) ?></td>
                            <td class="font-bold text-slate-950"><?= number_format((float)$c['outstanding'], 0) ?></td>
                            <td><?= number_format((float)$c['collected'], 0) ?></td>
                            <td><?= number_format((int)$c['staff']) ?></td>
                            <td>
                                <?php if ($enabled): ?>
                                    <span class="px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-700 text-[9px] font-bold uppercase tracking-wide">Active</span>
                                <?php else: ?>
                                    <span class="px-2.5 py-1 rounded-full bg-slate-200 text-slate-700 text-[9px] font-bold uppercase tracking-wide">Deactivated</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right">
                                <div class="flex items-center justify-end gap-2 flex-wrap">
                                    <?php if ($enabled && $isActive): ?>
                                        <a href="dashboard.php?scope=company" class="orange-gradient text-white px-3 py-1.5 rounded-xl text-[10px] font-bold shadow-sm">Open</a>
                                    <?php else: ?>
                                        <form method="POST" action="switch_org.php" class="inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="organization_id" value="<?= htmlspecialchars($c['Organization_ID']) ?>">
                                            <input type="hidden" name="next" value="dashboard.php">
                                            <button type="submit" class="glass-pill px-3 py-1.5 rounded-xl text-orange-600 hover:bg-white shadow-sm font-bold text-[10px]">Switch in</button>
                                        </form>
                                    <?php endif; ?>

                                    <form method="POST" class="inline"
                                          onsubmit="return confirm(<?= $enabled
                                                ? "'Deactivate " . htmlspecialchars($c['Organization_Name'], ENT_QUOTES) . "? Staff keep their sign-in and can still read everything, but cannot save any changes until you activate it again. No data is deleted.'"
                                                : "'Activate " . htmlspecialchars($c['Organization_Name'], ENT_QUOTES) . "? Staff can save changes again immediately.'" ?>);">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="toggle_company">
                                        <input type="hidden" name="organization_id" value="<?= htmlspecialchars($c['Organization_ID']) ?>">
                                        <input type="hidden" name="activate" value="<?= $enabled ? '0' : '1' ?>">
                                        <input type="hidden" name="return" value="organizations.php">
                                        <button type="submit" class="glass-pill px-3 py-1.5 rounded-xl shadow-sm font-bold text-[10px] <?= $enabled ? 'text-red-600 hover:bg-white' : 'text-emerald-700 hover:bg-white' ?>">
                                            <?= $enabled ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="text-[11px] text-slate-500 font-medium">Switching changes the active company only for your session. Company admins always stay inside their own company.</p>
            <p class="text-[11px] text-slate-500 font-medium"><strong>Deactivate</strong> puts a company into read-only mode without deleting anything: its staff can still sign in and read their own customers, accounts and payments, but every change is refused and they are shown a notice asking them to contact CORA.</p>
        </div>

        <div class="glass-card p-6 rounded-3xl space-y-4">
            <h2 class="font-bold text-base text-slate-950">Onboard a new company</h2>
            <p class="text-xs text-slate-500 font-medium">Creates the organisation and its first company administrator. They will be asked to choose a new password at first sign-in.</p>
            <form method="POST" class="grid grid-cols-2 gap-4 items-end">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="create_company">
                <div>
                    <label class="text-xs font-bold text-slate-700">Company name</label>
                    <input type="text" name="company_name" required maxlength="150"
                           value="<?= htmlspecialchars($_POST['company_name'] ?? '') ?>"
                           class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Company type</label>
                    <select name="company_type" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <?= coraCompanyTypeOptions($_POST['company_type'] ?? CORA_DEFAULT_COMPANY_TYPE) ?>
                    </select>
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Administrator name</label>
                    <input type="text" name="admin_name" required maxlength="150"
                           value="<?= htmlspecialchars($_POST['admin_name'] ?? '') ?>"
                           class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Administrator email</label>
                    <input type="email" name="admin_email" required maxlength="150"
                           value="<?= htmlspecialchars($_POST['admin_email'] ?? '') ?>"
                           class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Temporary password (min 8 characters)</label>
                    <input type="text" name="admin_password" required minlength="8" maxlength="100"
                           class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>
                <div>
                    <button type="submit" class="orange-gradient w-full text-white py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Create company</button>
                </div>
            </form>
        </div>

    </div>

</body>
</html>
