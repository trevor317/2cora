<?php
/**
 * CORA Dashboard - Exact replica of Aurex dashboard layout with CORA microfinance data.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/subscription.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/customer_modal.php';
require_once __DIR__ . '/../includes/account_drawer.php';

requireLogin();

$pdo    = getDbConnection($config);
$orgId  = $_SESSION['organization_id'];
$userId = $_SESSION['user_id'];
$userRole = currentRole();
$isAdmin  = isAdmin();
$isSuper  = isSuperAdmin();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

// The super admin does not belong to one company: their dashboard is the
// platform portfolio until they explicitly open a company.
if ($isSuper) {
    $scopeParam = $_GET['scope'] ?? '';
    if ($scopeParam === 'companies') {
        unset($_SESSION['cora_company_view']);
    } elseif ($scopeParam === 'company') {
        $_SESSION['cora_company_view'] = true;
    }
    if (empty($_SESSION['cora_company_view'])) {
        require_once __DIR__ . '/../includes/super_admin_portfolio.php';
        renderSuperAdminPortfolio($pdo, $userRole, $userName);
        exit;
    }
}

// Import health (admin dashboard cards).
$lastImport = null;
$unscoredAccounts = 0;
if ($isAdmin) {
    $stmt = $pdo->prepare("
        SELECT File_Name, Committed_At, Rows_Committed, Rows_Total, Batch_ID
        FROM import_batch
        WHERE Organization_ID = ? AND Status = 'committed'
        ORDER BY Committed_At DESC LIMIT 1
    ");
    $stmt->execute([$orgId]);
    $lastImport = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM ACCOUNT a
        JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
        WHERE c.Organization_ID = ?
          AND NOT EXISTS (SELECT 1 FROM risk_score rs WHERE rs.account_id = a.Account_ID)
    ");
    $stmt->execute([$orgId]);
    $unscoredAccounts = (int)$stmt->fetchColumn();
}

// Metrics
$stmt = $pdo->prepare("SELECT SUM(Outstanding_Balance) as total_outstanding, COUNT(*) as total_accounts FROM ACCOUNT a JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID WHERE c.Organization_ID = ?");
$stmt->execute([$orgId]);
$portfolio = $stmt->fetch();
$totalOutstanding = $portfolio['total_outstanding'] ?? 0;
$totalAccounts = $portfolio['total_accounts'] ?? 0;

// All-time collected (valid payments only).
$stmt = $pdo->prepare("
    SELECT COALESCE(SUM(p.Amount), 0) AS total_collected, COUNT(*) AS payment_count
    FROM PAYMENT p
    JOIN ACCOUNT a ON p.Account_ID = a.Account_ID
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    WHERE c.Organization_ID = ? AND p.Status = 'valid'
");
$stmt->execute([$orgId]);
$collections = $stmt->fetch();
$totalCollected = $collections['total_collected'] ?? 0;

// Last 30 days — the numbers the dashboard cards label as recent.
$stmt = $pdo->prepare("
    SELECT COALESCE(SUM(p.Amount), 0) AS collected, COUNT(*) AS payment_count
    FROM PAYMENT p
    JOIN ACCOUNT a ON p.Account_ID = a.Account_ID
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    WHERE c.Organization_ID = ? AND p.Status = 'valid'
      AND p.Date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
");
$stmt->execute([$orgId]);
$recent = $stmt->fetch();
$collected30 = (float)($recent['collected'] ?? 0);
$payments30 = (int)($recent['payment_count'] ?? 0);

$stmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN p.Status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
        COALESCE(SUM(CASE WHEN p.Status = 'fulfilled' THEN 1 ELSE 0 END), 0) AS fulfilled,
        COALESCE(SUM(CASE WHEN p.Status = 'broken' THEN 1 ELSE 0 END), 0) AS broken
    FROM PROMISE_TO_PAY p
    JOIN ACCOUNT a ON p.Account_ID = a.Account_ID
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    WHERE c.Organization_ID = ?
");
$stmt->execute([$orgId]);
$promiseStats = $stmt->fetch();
$pendingPromises = (int)$promiseStats['pending'];

// Lifetime principal ever issued (paid-off loans included). Drives the two hero
// progress bars; falls back to collected + outstanding for un-backfilled books.
$stmt = $pdo->prepare("
    SELECT COALESCE(SUM(a.Principal_Amount), 0) AS issued
    FROM ACCOUNT a
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    WHERE c.Organization_ID = ?
");
$stmt->execute([$orgId]);
$issuedTotal = (float)$stmt->fetchColumn();
if ($issuedTotal <= 0) {
    $issuedTotal = (float)$totalOutstanding + (float)$totalCollected;
}
$recoveryRate    = $issuedTotal > 0 ? min(100, round((float)$totalCollected / $issuedTotal * 100, 1)) : 0.0;
$outstandingRate = max(0, 100 - $recoveryRate);
$resolvedPromises = (int)$promiseStats['fulfilled'] + (int)$promiseStats['broken'];
$fulfillmentRate = $resolvedPromises > 0
    ? round(((int)$promiseStats['fulfilled'] / $resolvedPromises) * 100, 1)
    : 0.0;

// Is every open account scored?
$stmt = $pdo->prepare("
    SELECT
        COUNT(DISTINCT a.Account_ID) AS accounts,
        COUNT(DISTINCT CASE WHEN rs.riskscore_id IS NOT NULL THEN a.Account_ID END) AS scored
    FROM ACCOUNT a
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    LEFT JOIN (
        SELECT rs1.account_id, rs1.riskscore_id
        FROM risk_score rs1
        LEFT JOIN risk_score rs2
            ON rs1.account_id = rs2.account_id
            AND (rs1.calculation_date < rs2.calculation_date
                 OR (rs1.calculation_date = rs2.calculation_date AND rs1.riskscore_id < rs2.riskscore_id))
        WHERE rs2.riskscore_id IS NULL
    ) rs ON a.Account_ID = rs.account_id
    WHERE c.Organization_ID = ? AND a.Outstanding_Balance > 0
");
$stmt->execute([$orgId]);
$coverage = $stmt->fetch();
$riskCoverage = (int)$coverage['accounts'] > 0
    ? round(((int)$coverage['scored'] / (int)$coverage['accounts']) * 100, 1)
    : 100.0;

// Priority mix for the distribution panel.
$stmt = $pdo->prepare("
    SELECT rs.priority_level, COUNT(*) AS n
    FROM risk_score rs
    JOIN ACCOUNT a ON rs.account_id = a.account_id
    JOIN CUSTOMER c ON a.customer_id = c.customer_id
    WHERE c.organization_id = ? AND a.outstanding_balance > 0
      AND rs.riskscore_id IN (
          SELECT latest.riskscore_id FROM (
              SELECT rs2.account_id, rs2.riskscore_id,
                     ROW_NUMBER() OVER (PARTITION BY rs2.account_id ORDER BY rs2.calculation_date DESC, rs2.riskscore_id DESC) AS rn
              FROM risk_score rs2
          ) latest WHERE latest.rn = 1
      )
    GROUP BY rs.priority_level
");
$stmt->execute([$orgId]);
$priorityMix = [];
foreach ($stmt->fetchAll() as $row) {
    $priorityMix[$row['priority_level']] = (int)$row['n'];
}
$mixTotal = array_sum($priorityMix);

// Fetch accounts with latest exact risk score & priority from RISK_SCORE
$stmt = $pdo->prepare("
    SELECT
        a.Account_ID,
        a.Outstanding_Balance,
        a.Due_Date,
        c.Customer_ID,
        c.Full_Name as Customer_Name,
        c.Phone,
        rs.Score,
        rs.Priority_Level
    FROM ACCOUNT a
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    LEFT JOIN (
        SELECT rs1.Account_ID, rs1.Score, rs1.Priority_Level
        FROM risk_score rs1
        LEFT JOIN risk_score rs2
            ON rs1.account_id = rs2.account_id
            AND (rs1.calculation_date < rs2.calculation_date
                 OR (rs1.calculation_date = rs2.calculation_date AND rs1.riskscore_id < rs2.riskscore_id))
        WHERE rs2.riskscore_id IS NULL
    ) rs ON a.Account_ID = rs.Account_ID
    WHERE c.Organization_ID = ?
    ORDER BY rs.Score DESC, a.Due_Date ASC
    LIMIT 10
");
$stmt->execute([$orgId]);
$accountsList = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en" class="cora-fernly">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CORA - Collection & Risk Assessment Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-center justify-center relative overflow-x-hidden">

    <!-- Background Floating Rings & Gradient -->
    <div class="fixed inset-0 z-[-2] h-screen w-screen bg-gradient-to-br from-orange-50/70 via-white to-sky-50/30 pointer-events-none overflow-hidden">
        <div class="absolute -top-20 -left-20 w-96 h-96 rounded-full border-[35px] border-orange-500/15 pointer-events-none animate-float-1"></div>
        <div class="absolute top-1/3 -right-24 w-[450px] h-[450px] rounded-full border-[40px] border-orange-400/12 pointer-events-none animate-float-2"></div>
        <div class="absolute -bottom-32 left-1/4 w-80 h-80 rounded-full border-[30px] border-sky-400/10 pointer-events-none animate-float-1"></div>
    </div>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <!-- Side navigation -->
        <?php renderCoraHeader($userRole, $userName); ?>

        <?php renderSubscriptionCard(); ?>

        <?php if ($isSuper): ?>
        <div class="glass-card px-6 py-3.5 rounded-2xl flex items-center justify-between flex-wrap gap-3">
            <span class="text-[11px] font-semibold text-slate-700">
                Viewing <strong><?= htmlspecialchars($_SESSION['organization_name'] ?? 'company') ?></strong> — client records from this company only.
            </span>
            <a href="dashboard.php?scope=companies" class="orange-gradient text-white px-4 py-2 rounded-xl text-[11px] font-bold shadow-md hover:opacity-95 transition">
                <?= coraIcon('arrow-left', 'cora-icon mr-1') ?> All companies
            </a>
        </div>
        <?php endif; ?>

        <!-- Admin command strip: every tool the company admin owns, one click away -->
        <?php if ($isAdmin): ?>
        <div class="glass-card px-6 py-3.5 rounded-2xl flex items-center justify-between flex-wrap gap-3">
            <span class="text-[10px] font-bold uppercase tracking-widest text-orange-600">Admin tools</span>
            <div class="flex flex-wrap items-center gap-2">
                <a href="tasks.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Task Board</a>
                <a href="officers.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Staff</a>
                <a href="risk_settings.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Risk Settings</a>
                <a href="activity_log.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Activity</a>
                <a href="import.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Import</a>
                <a href="payments.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Payments &amp; voids</a>
                <a href="customer_add.php" data-customer-modal class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Add customer</a>
                <a href="account_add.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-slate-700 hover:text-orange-600 hover:bg-white shadow-sm">Add account</a>
                <?php if ($isSuper): ?>
                    <a href="organizations.php" class="orange-gradient text-white px-3 py-1.5 rounded-lg text-[11px] font-bold shadow-md">Companies</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($isAdmin): ?>
        <div class="grid grid-cols-12 gap-5">
            <div class="col-span-12 lg:col-span-7 glass-card p-5 rounded-3xl">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <span class="text-[10px] font-bold uppercase tracking-widest text-orange-600">Last import</span>
                        <?php if ($lastImport): ?>
                            <p class="text-sm font-extrabold text-slate-950 mt-1"><?= htmlspecialchars((string)$lastImport['File_Name'], ENT_QUOTES, 'UTF-8') ?></p>
                            <p class="text-[11px] text-slate-600 font-medium">
                                <?= (int)$lastImport['Rows_Committed'] ?> of <?= (int)$lastImport['Rows_Total'] ?> rows imported ·
                                <?= htmlspecialchars(date('d M Y H:i', strtotime((string)$lastImport['Committed_At'])), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        <?php else: ?>
                            <p class="text-sm font-extrabold text-slate-950 mt-1">No imports yet</p>
                            <p class="text-[11px] text-slate-600 font-medium">Bring in borrowers and loans from a spreadsheet.</p>
                        <?php endif; ?>
                    </div>
                    <a href="import.php" class="glass-pill px-3 py-1.5 rounded-lg text-[11px] font-bold text-orange-700 hover:bg-white whitespace-nowrap">Import</a>
                </div>
            </div>
            <div class="col-span-12 lg:col-span-5 glass-card p-5 rounded-3xl">
                <span class="text-[10px] font-bold uppercase tracking-widest text-orange-600">Scoring gap</span>
                <p class="text-sm font-extrabold text-slate-950 mt-1">
                    <?= (int)$unscoredAccounts ?> account<?= $unscoredAccounts === 1 ? '' : 's' ?> with no score yet
                </p>
                <a href="ranked_accounts.php" class="text-[11px] font-bold text-orange-700 hover:underline">Open ranked accounts</a>
            </div>
        </div>
        <?php endif; ?>

        <!-- Top Hero Row: Sold/Rented Stats & Architecture Image -->
        <div class="grid grid-cols-12 gap-6 items-center">
            <!-- Left Stats Box -->
            <div class="col-span-5 glass-card fy-hero p-8 rounded-3xl flex flex-col justify-between space-y-5 min-h-[240px]">
                <div class="grid grid-cols-2 gap-6">
                    <div>
                        <span class="text-xs font-bold fy-hero-eyebrow uppercase tracking-wider">Total Portfolio</span>
                        <div class="text-2xl font-bold mt-2 text-slate-950 tracking-tight"><?= coraCountUp($totalOutstanding, 'UGX ') ?></div>
                    </div>
                    <div>
                        <span class="text-xs font-bold fy-hero-eyebrow uppercase tracking-wider">Total Collected</span>
                        <div class="text-2xl font-bold mt-2 text-slate-950 tracking-tight"><?= coraCountUp($totalCollected, 'UGX ') ?></div>
                    </div>
                </div>
                <!-- Bottom Status Indicator Bars (real portfolio recovery) -->
                <div class="space-y-3 pt-2">
                    <div class="w-full fy-hero-track h-3.5 rounded-full overflow-hidden"
                         title="<?= htmlspecialchars(number_format($recoveryRate, 1)) ?>% of UGX <?= number_format($issuedTotal) ?> lifetime issued recovered">
                        <div class="fy-hero-fill h-full rounded-full" data-cora-bar="<?= (int)round($recoveryRate) ?>%" style="width: <?= $recoveryRate ?>%"></div>
                    </div>
                    <div class="flex w-full h-3.5 rounded-full overflow-hidden"
                         title="Recovered <?= htmlspecialchars(number_format($recoveryRate, 1)) ?>% · outstanding <?= htmlspecialchars(number_format($outstandingRate, 1)) ?>%">
                        <div class="fy-hero-fill h-full" data-cora-bar="<?= (int)round($recoveryRate) ?>%" style="width: <?= $recoveryRate ?>%"></div>
                        <div class="fy-hero-hatch h-full" data-cora-bar="<?= (int)round($outstandingRate) ?>%" style="width: <?= $outstandingRate ?>%"></div>
                    </div>
                    <p class="text-[10px] font-semibold text-slate-500">
                        Lifetime issued <span class="font-bold text-slate-800">UGX <?= number_format($issuedTotal, 0) ?></span>
                        · <?= coraCountUp($recoveryRate, '', '%', 1) ?> recovered
                    </p>
                </div>
            </div>

            <!-- Right Hero Photo -->
            <div class="col-span-7 p-0">
                <figure class="cora-hero-photo relative overflow-hidden rounded-3xl h-[240px]">
                    <img src="assets/hero-collections.jpg"
                         alt="A loan officer signing a customer agreement at a desk"
                         class="w-full h-full object-cover pointer-events-none">
                </figure>
            </div>
        </div>

        <!-- Second Row: Total Revenue, Completed Deals, Average Sale Value, Property Objects -->
        <div class="grid grid-cols-12 gap-6">
            <!-- Total Revenue -->
            <div class="col-span-3 glass-card p-6 rounded-3xl flex flex-col justify-between">
                <div>
                    <div class="flex justify-between items-center">
                        <span class="font-bold text-sm text-slate-800">Total Recovered</span>
                        <a href="payments.php" class="w-7 h-7 rounded-full glass-pill flex items-center justify-center text-orange-600 hover:bg-white transition"><?= coraIcon('external-link', 'cora-icon text-[10px]') ?></a>
                    </div>
                    <div class="text-2xl font-bold mt-3 text-slate-950"><?= coraCountUp($collected30, 'UGX ') ?></div>
                    <span class="text-xs text-orange-600 font-medium">Last 30 days · <?= coraCountUp($totalCollected, 'UGX ') ?> all time</span>
                </div>
                <div class="mt-6">
                    <?php $share = (float)$totalCollected > 0 ? min(100, round($collected30 / (float)$totalCollected * 100)) : 0; ?>
                    <div class="flex justify-between text-[10px] font-bold text-slate-500 mb-1">
                        <span>30-day share</span><span><?= coraCountUp($share, '', '%') ?></span>
                    </div>
                    <div class="w-full bg-orange-100 h-3 rounded-full overflow-hidden shadow-inner">
                        <div class="orange-gradient h-full rounded-full" data-cora-bar="<?= (int)round((float)$share) ?>%" style="width: <?= $share ?>%"></div>
                    </div>
                    <?php if ((int)$payments30 === 0): ?>
                        <p class="text-[10px] font-semibold text-slate-500 pt-1">No valid payments in the last 30 days.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Completed Deals -->
            <div class="col-span-3 glass-card p-6 rounded-3xl flex flex-col justify-between">
                <div>
                    <div class="flex justify-between items-center">
                        <span class="font-bold text-sm text-slate-800">Completed Payments</span>
                        <a href="payments.php" class="w-7 h-7 rounded-full glass-pill flex items-center justify-center text-orange-600 hover:bg-white transition"><?= coraIcon('external-link', 'cora-icon text-[10px]') ?></a>
                    </div>
                    <div class="text-2xl font-bold mt-3 text-slate-950"><?= coraCountUp($payments30) ?></div>
                    <span class="text-xs text-orange-600 font-medium">Valid payments, last 30 days</span>
                </div>
                <div class="mt-6 space-y-2">
                    <div class="flex items-center justify-between text-[11px] font-semibold text-slate-700">
                        <span>Open accounts</span><span class="text-slate-950 font-bold"><?= coraCountUp((int)$totalAccounts) ?></span>
                    </div>
                    <div class="flex items-center justify-between text-[11px] font-semibold text-slate-700">
                        <span>Outstanding</span><span class="text-slate-950 font-bold"><?= coraCountUp((float)$totalOutstanding, 'UGX ') ?></span>
                    </div>
                </div>
            </div>

            <!-- Average Sale Value -->
            <div class="col-span-3 glass-card p-6 rounded-3xl flex flex-col justify-between">
                <div>
                    <div class="flex justify-between items-center">
                        <span class="font-bold text-sm text-slate-800">Pending Promises</span>
                        <span class="text-xs font-semibold px-3 py-1 rounded-full glass-pill text-orange-600">Active</span>
                    </div>
                    <div class="text-2xl font-bold mt-3 text-slate-950"><?= coraCountUp($pendingPromises) ?></div>
                    <span class="text-xs text-orange-600 font-medium">Promises to pay</span>
                </div>
                <!-- Horizontal Bar Chart -->
                <div class="space-y-2 mt-3">
                    <div class="flex items-center justify-between text-[11px] font-semibold text-slate-700">
                        <span>Fulfillment Rate</span>
                        <span class="orange-gradient text-white px-2 py-0.5 rounded text-[9px] font-bold"><?= coraCountUp($fulfillmentRate, '', '%') ?></span>
                    </div>
                    <div class="w-full bg-orange-100 h-2 rounded-full overflow-hidden shadow-inner">
                        <div class="orange-gradient h-full rounded-full" data-cora-bar="<?= (int)round(min(100, (float)$fulfillmentRate)) ?>%" style="width: <?= min(100, $fulfillmentRate) ?>%"></div>
                    </div>
                    <div class="flex items-center justify-between text-[11px] font-semibold text-slate-700 pt-0.5">
                        <span>Risk Coverage</span>
                        <span class="orange-gradient text-white px-2 py-0.5 rounded text-[9px] font-bold"><?= coraCountUp($riskCoverage, '', '%') ?></span>
                    </div>
                    <div class="w-full bg-orange-100 h-2.5 rounded-full overflow-hidden shadow-inner">
                        <div class="orange-gradient h-full rounded-full" data-cora-bar="<?= (int)round(min(100, (float)$riskCoverage)) ?>%" style="width: <?= min(100, $riskCoverage) ?>%"></div>
                    </div>
                    <p class="text-[10px] text-slate-500 font-medium pt-1">
                        <?= (int)$promiseStats['fulfilled'] ?> fulfilled / <?= (int)$promiseStats['broken'] ?> broken promises ·
                        <?= (int)$coverage['scored'] ?> of <?= (int)$coverage['accounts'] ?> open accounts scored
                    </p>
                </div>
            </div>

            <!-- Property Object Cards -->
            <div class="col-span-3 glass-card p-6 rounded-3xl space-y-4">
                <div class="flex justify-between items-center">
                    <span class="font-bold text-base text-slate-900">Top Risk Account</span>
                    <a href="accounts.php" class="w-8 h-8 rounded-full glass-pill flex items-center justify-center text-orange-600 hover:bg-white transition"><?= coraIcon('expand', 'cora-icon text-xs') ?></a>
                </div>
                <!-- Property Carousel Cards -->
                <div class="flex space-x-3 overflow-x-auto pb-1">
                    <?php if (!empty($accountsList)): $topAcc = $accountsList[0]; ?>
                    <div class="min-w-[190px] glass-pill p-2.5 rounded-2xl space-y-2 shadow-sm border border-orange-200">
                        <div class="relative h-24 rounded-xl overflow-hidden shadow-sm orange-gradient flex items-center justify-center text-white">
                            <?= coraIcon('user-shield', 'cora-icon text-3xl') ?>
                            <div class="absolute bottom-2 left-2 flex space-x-1">
                                <span class="bg-white/90 text-orange-600 text-[9px] font-bold px-2 py-0.5 rounded-md">Score <?= $topAcc['Score'] ?? '0' ?></span>
                            </div>
                        </div>
                        <div class="flex justify-between items-center gap-2 text-xs font-bold pt-1">
                            <span class="text-slate-950 truncate min-w-0"><?= htmlspecialchars($topAcc['Customer_Name']) ?></span>
                            <span class="text-orange-600 whitespace-nowrap">UGX <?= number_format($topAcc['Outstanding_Balance'], 0) ?></span>
                        </div>
                        <div class="text-[9px] text-slate-500 truncate">Due: <?= htmlspecialchars($topAcc['Due_Date']) ?></div>
                        <div class="flex justify-between text-[9px] text-slate-600 font-semibold pt-1 border-t border-orange-200/60">
                            <span>Priority: <strong><?= htmlspecialchars($topAcc['Priority_Level'] ?? 'Low') ?></strong></span>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Third Row: Filters, Table & Map -->
        <div class="grid grid-cols-12 gap-6">
            <!-- Table & Filters Section -->
            <div class="col-span-8 glass-card p-6 rounded-3xl space-y-5">
                <!-- Table heading -->
                <div class="flex items-center justify-between flex-wrap gap-3">
                    <div class="flex items-center space-x-3">
                        <span class="font-bold text-sm text-slate-900">Top 10 by risk score</span>
                        <span class="text-[10px] font-semibold text-slate-500">Highest score first, then earliest due date</span>
                    </div>
                    <div class="flex items-center space-x-2">
                        <a href="ranked_accounts.php" class="glass-pill px-4 py-2.5 rounded-xl text-xs font-bold text-orange-600 hover:bg-white transition shadow-sm">See all ranked accounts</a>
                        <a href="accounts.php" class="glass-pill w-10 h-10 rounded-xl flex items-center justify-center text-orange-600 hover:bg-white transition shadow-sm" title="All accounts"><?= coraIcon('external-link', 'cora-icon text-xs') ?></a>
                    </div>
                </div>

                <!-- Table -->
                <div class="overflow-x-auto pt-1">
                    <table class="w-full text-left border-collapse cora-data-table">
                        <thead>
                            <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                                <th class="pb-3">Customer name</th>
                                <th class="pb-3">Phone</th>
                                <th class="pb-3">Outstanding</th>
                                <th class="pb-3">Due Date</th>
                                <th class="pb-3">Risk Score</th>
                                <th class="pb-3">Priority</th>
                                <th class="pb-3 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                            <?php foreach ($accountsList as $acc): ?>
                            <tr>
                                <td class="py-3.5 flex items-center space-x-3">
                                    <div class="w-10 h-10 rounded-xl orange-gradient text-white flex items-center justify-center font-bold text-sm shadow-sm">
                                        <?= coraIcon('user', 'cora-icon') ?>
                                    </div>
                                    <div>
                                        <div class="font-bold text-slate-950"><?= htmlspecialchars($acc['Customer_Name']) ?></div>
                                        <div class="text-[10px] text-slate-500 font-medium">ID: <?= substr($acc['Account_ID'], 0, 8) ?></div>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars($acc['Phone'] ?? '—') ?></td>
                                <td class="font-bold text-slate-950">UGX <?= number_format($acc['Outstanding_Balance'], 0) ?></td>
                                <td><?= htmlspecialchars($acc['Due_Date']) ?></td>
                                <td><?= $acc['Score'] ?? '0' ?>/100</td>
                                <td><span class="px-3.5 py-1 rounded-full fy-tag fy-tag-<?= in_array(strtolower((string)($acc['Priority_Level'] ?? 'low')), ['critical', 'high', 'medium', 'low'], true) ? strtolower((string)$acc['Priority_Level']) : 'low' ?> text-[10px] shadow-sm"><?= htmlspecialchars($acc['Priority_Level'] ?? 'Low') ?></span></td>
                                <td class="text-right">
                                    <a href="account_view.php?id=<?= $acc['Account_ID'] ?>"
                                       data-account-drawer="<?= htmlspecialchars($acc['Account_ID']) ?>"
                                       class="glass-pill px-3 py-1.5 rounded-xl text-orange-600 hover:bg-white shadow-sm font-bold">Details</a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Priority mix (real data) -->
            <div class="col-span-4 glass-card p-6 rounded-3xl flex flex-col h-[310px] shadow-lg">
                <div class="flex justify-between items-center">
                    <span class="font-bold text-sm text-slate-900">Risk Distribution</span>
                    <a href="ranked_accounts.php" class="w-8 h-8 rounded-full glass-pill flex items-center justify-center text-orange-600 hover:bg-white transition" title="Open ranked accounts"><?= coraIcon('external-link', 'cora-icon text-xs') ?></a>
                </div>

                <?php if ($mixTotal === 0): ?>
                    <div class="flex-1 flex items-center justify-center text-xs font-semibold text-slate-500 text-center px-4">
                        No scored accounts yet. Recalculate scores from Ranked Accounts.
                    </div>
                <?php else: ?>
                    <div class="mt-5 space-y-4 flex-1">
                        <?php
                        $bandStyles = [
                            'Critical' => ['bar' => 'fy-band-bar fy-band-critical', 'chip' => 'fy-tag fy-tag-critical'],
                            'High'     => ['bar' => 'fy-band-bar fy-band-high',     'chip' => 'fy-tag fy-tag-high'],
                            'Medium'   => ['bar' => 'fy-band-bar fy-band-medium',   'chip' => 'fy-tag fy-tag-medium'],
                            'Low'      => ['bar' => 'fy-band-bar fy-band-low',      'chip' => 'fy-tag fy-tag-low'],
                        ];
                        foreach (['Critical', 'High', 'Medium', 'Low'] as $band):
                            $n = $priorityMix[$band] ?? 0;
                            $pct = $mixTotal > 0 ? round($n / $mixTotal * 100) : 0;
                            $style = $bandStyles[$band];
                        ?>
                        <div>
                            <div class="flex justify-between items-center text-[11px] font-bold text-slate-700 mb-1">
                                <span class="px-2 py-0.5 rounded-full <?= $style['chip'] ?>"><?= $band ?></span>
                                <span><?= coraCountUp($n) ?> · <?= coraCountUp($pct, '', '%') ?></span>
                            </div>
                            <div class="w-full bg-slate-100 h-2.5 rounded-full overflow-hidden">
                                <div class="<?= $style['bar'] ?> h-full rounded-full" data-cora-bar="<?= (int)round((float)$pct) ?>%" style="width: <?= $pct ?>%"></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-[10px] text-slate-500 font-medium pt-3 border-t border-orange-200/60">
                        <?= coraCountUp($mixTotal) ?> open accounts with a current score.
                    </p>
                <?php endif; ?>
            </div>
        </div>

    </div>

    <?php renderCustomerModal(); ?>
    <?php renderAccountDrawer(); ?>

</body>
</html>
