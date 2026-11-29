<?php
/**
 * Super admin platform portfolio.
 *
 * The platform owner does not belong to a single company, so their dashboard is
 * the company list with aggregate numbers. Client names and account detail only
 * appear after they open one company (switch_org.php).
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/cora_navigation.php';
require_once __DIR__ . '/company_covers.php';
require_once __DIR__ . '/company_types.php';

function renderSuperAdminPortfolio(PDO $pdo, string $userRole, string $userName): void
{
    $activeOrg = currentOrganizationId();
    $flashError   = $_SESSION['flash_error'] ?? '';
    $flashSuccess = $_SESSION['flash_success'] ?? '';
    unset($_SESSION['flash_error'], $_SESSION['flash_success']);

    $companies = $pdo->query("
        SELECT o.Organization_ID, o.Organization_Name, o.Organization_Type,
               o.Created_At, o.Is_Active,
               (SELECT COUNT(*) FROM CUSTOMER c WHERE c.Organization_ID = o.Organization_ID) AS customers,
               (SELECT COUNT(*) FROM ACCOUNT a JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
                   WHERE c.Organization_ID = o.Organization_ID) AS accounts,
               (SELECT COALESCE(SUM(a.Outstanding_Balance), 0) FROM ACCOUNT a JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
                   WHERE c.Organization_ID = o.Organization_ID) AS outstanding,
               (SELECT COUNT(*) FROM ACCOUNT a JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
                   WHERE c.Organization_ID = o.Organization_ID AND a.Outstanding_Balance > 0
                     AND a.Due_Date < CURDATE()) AS overdue_accounts,
               (SELECT COUNT(*) FROM `USER` u WHERE u.Organization_ID = o.Organization_ID
                   AND u.Is_Active = 1 AND u.Role_ID IN ('admin', 'supervisor', 'officer')) AS staff,
               (SELECT COUNT(*) FROM `USER` u WHERE u.Organization_ID = o.Organization_ID
                   AND u.Is_Active = 1 AND u.Role_ID = 'officer') AS officers
        FROM ORGANIZATION o
        ORDER BY o.Organization_Name ASC
    ")->fetchAll();

    $totalCompanies   = count($companies);
    $totalCustomers   = array_sum(array_column($companies, 'customers'));
    $totalAccounts    = array_sum(array_column($companies, 'accounts'));
    $totalOutstanding = array_sum(array_map('floatval', array_column($companies, 'outstanding')));
    $totalStaff       = array_sum(array_column($companies, 'staff'));

    $csrfToken = csrfGenerateToken();

    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CORA - Platform overview</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-center justify-center relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <?php renderCoraHeader($userRole, $userName); ?>

        <!-- Header -->
        <div class="glass-card p-6 rounded-3xl flex items-center justify-between flex-wrap gap-4">
            <div>
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Platform overview</h1>
                <p class="text-xs text-orange-600 font-medium mt-1">
                    Every company on CORA. Open one to work on its portfolio — client records stay inside their company.
                </p>
            </div>
            <a href="organizations.php" class="orange-gradient text-white px-6 py-3 rounded-2xl font-bold text-xs shadow-lg hover:opacity-95 transition flex items-center space-x-2">
                <?= coraIcon('building', 'cora-icon') ?><span>Manage companies</span>
            </a>
        </div>

        <?php if ($flashError): ?>
            <div class="glass-card p-4 rounded-2xl bg-red-50 text-red-700 font-bold text-xs"><?= htmlspecialchars($flashError) ?></div>
        <?php endif; ?>
        <?php if ($flashSuccess): ?>
            <div class="glass-card p-4 rounded-2xl bg-emerald-50 text-emerald-700 font-bold text-xs"><?= htmlspecialchars($flashSuccess) ?></div>
        <?php endif; ?>

        <!-- Platform totals -->
        <div class="grid grid-cols-12 gap-6">
            <div class="col-span-3 glass-card p-6 rounded-3xl">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Companies</span>
                <div class="text-3xl font-bold mt-1 text-slate-950"><?= coraCountUp($totalCompanies) ?></div>
                <p class="text-[11px] text-slate-500 font-semibold mt-1"><?= (int)$totalStaff ?> active staff</p>
            </div>
            <div class="col-span-3 glass-card p-6 rounded-3xl">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Customers</span>
                <div class="text-3xl font-bold mt-1 text-slate-950"><?= coraCountUp($totalCustomers) ?></div>
                <p class="text-[11px] text-slate-500 font-semibold mt-1">across all companies</p>
            </div>
            <div class="col-span-3 glass-card p-6 rounded-3xl">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Accounts</span>
                <div class="text-3xl font-bold mt-1 text-slate-950"><?= coraCountUp($totalAccounts) ?></div>
                <p class="text-[11px] text-slate-500 font-semibold mt-1">loans on the platform</p>
            </div>
            <div class="col-span-3 glass-card p-6 rounded-3xl">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Outstanding · UGX</span>
                <div class="text-3xl font-bold mt-1 text-slate-950"><?= coraCountUp($totalOutstanding) ?></div>
                <p class="text-[11px] text-slate-500 font-semibold mt-1">combined portfolio</p>
            </div>
        </div>

        <!-- Company cards -->
        <?php if ($totalCompanies === 0): ?>
            <div class="glass-card p-8 rounded-3xl text-center text-slate-500 font-medium text-xs">
                No companies yet. Use <a href="organizations.php" class="text-orange-600 font-bold hover:underline">Manage companies</a> to onboard the first one.
            </div>
        <?php else: ?>
        <div class="fy-co-grid">
            <?php
            // one photograph and one tint per card, chosen by position in the
            // name-sorted list so no two companies on the page look alike
            foreach ($companies as $coverIndex => $c):
                $cover    = coraCompanyCover($coverIndex);
                $isActive = ((string)$c['Organization_ID'] === (string)$activeOrg);
                $enabled  = (int)$c['Is_Active'] === 1;
            ?>
            <div class="fy-co fy-tint-<?= htmlspecialchars($cover['tint']) ?>">
                <div class="fy-co-cover">
                    <img src="assets/companies/<?= htmlspecialchars($cover['file']) ?>"
                         alt="<?= htmlspecialchars($cover['alt']) ?>"
                         style="object-position: <?= htmlspecialchars($cover['focus']) ?>"
                         loading="lazy" decoding="async">
                    <?php if ($isActive): ?>
                        <span class="fy-co-chip is-working">Working in</span>
                    <?php elseif (!$enabled): ?>
                        <span class="fy-co-chip is-paused">Deactivated</span>
                    <?php else: ?>
                        <span class="fy-co-chip">Active</span>
                    <?php endif; ?>
                    <div class="fy-co-head">
                        <span class="fy-co-eyebrow">
                            <?= htmlspecialchars(coraCompanyTypeLabel($c['Organization_Type'])) ?> · since <?= date('M Y', strtotime($c['Created_At'])) ?>
                        </span>
                        <h2 class="fy-co-name"><?= htmlspecialchars($c['Organization_Name']) ?></h2>
                    </div>
                </div>

                <div class="fy-co-body flex-1 flex flex-col justify-between gap-4">
                <div class="grid grid-cols-2 gap-x-3 gap-y-2.5 text-xs font-semibold text-slate-800">
                    <div>
                        <span class="block text-[10px] uppercase tracking-wider text-slate-500 font-bold">Customers</span>
                        <?= number_format((int)$c['customers']) ?>
                    </div>
                    <div>
                        <span class="block text-[10px] uppercase tracking-wider text-slate-500 font-bold">Officers</span>
                        <?= number_format((int)$c['officers']) ?>
                    </div>
                    <div class="col-span-2">
                        <span class="block text-[10px] uppercase tracking-wider text-slate-500 font-bold">Accounts</span>
                        <?= number_format((int)$c['accounts']) ?>
                        <span class="font-normal text-slate-500">on the book</span>
                    </div>
                    <div class="col-span-2">
                        <span class="block text-[10px] uppercase tracking-wider text-slate-500 font-bold">Outstanding</span>
                        <span class="text-sm font-bold text-slate-950">UGX <?= number_format((float)$c['outstanding'], 0) ?></span>
                    </div>
                    <div class="col-span-2 flex items-center gap-2">
                        <span class="text-[10px] uppercase tracking-wider text-slate-500 font-bold">Overdue</span>
                        <?php if ((int)$c['overdue_accounts'] > 0): ?>
                            <span class="fy-tag fy-tag-critical"><?= number_format((int)$c['overdue_accounts']) ?> accounts</span>
                        <?php else: ?>
                            <span class="fy-tag fy-tag-low">none</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="flex items-center gap-2">
                    <form method="POST" action="switch_org.php" class="flex-1">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="organization_id" value="<?= htmlspecialchars($c['Organization_ID']) ?>">
                        <input type="hidden" name="next" value="dashboard.php?scope=company">
                        <button type="submit" class="orange-gradient text-white w-full py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">
                            Open company
                        </button>
                    </form>

                    <form method="POST" action="organizations.php" class="<?= $enabled ? '' : 'flex-1' ?>"
                          onsubmit="return confirm(<?= $enabled
                                ? "'Deactivate " . htmlspecialchars($c['Organization_Name'], ENT_QUOTES) . "? Staff keep their sign-in and can read everything, but cannot save any changes until you activate it again. No data is deleted.'"
                                : "'Activate " . htmlspecialchars($c['Organization_Name'], ENT_QUOTES) . "? Staff can save changes again immediately.'" ?>);">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="toggle_company">
                        <input type="hidden" name="organization_id" value="<?= htmlspecialchars($c['Organization_ID']) ?>">
                        <input type="hidden" name="activate" value="<?= $enabled ? '0' : '1' ?>">
                        <input type="hidden" name="return" value="dashboard.php?scope=companies">
                        <button type="submit" class="<?= $enabled
                                ? 'glass-pill px-4 py-2.5 rounded-xl text-red-600 hover:bg-white shadow-sm font-bold text-xs transition'
                                : 'orange-gradient text-white w-full py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition' ?>">
                            <?= $enabled ? 'Deactivate' : 'Activate' ?>
                        </button>
                    </form>
                </div>
                </div>
            </div>
            <?php endforeach; ?>

            <a href="organizations.php" class="fy-co-add">
                <span class="fy-co-add-mark"><?= coraIcon('plus', 'cora-icon') ?></span>
                <strong>Add a company</strong>
                <span>Onboard another SACCO or microfinance.</span>
            </a>
        </div>
        <?php endif; ?>

    </div>

</body>
</html>
    <?php
}
