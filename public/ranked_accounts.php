<?php
/**
 * Ranked accounts page - all accounts sorted by risk score with CORA Aurex styling
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/risk_inputs.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/risk_engine.php';
require_once __DIR__ . '/../includes/risk_save.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/customer_drawer.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/account_drawer.php';

requireLogin();
requireCompanyScope();

$pdo = getDbConnection($config);
$orgId = $_SESSION['organization_id'];
$userId = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

// Priority filter with whitelist
$allowedPriorities = ['Critical', 'High', 'Medium', 'Low', 'All'];
$search = coraSearchTerm();
$filter = $_GET['priority'] ?? 'All';
if (!in_array($filter, $allowedPriorities)) {
    $filter = 'All';
}

$showPaid = isset($_GET['show_paid']) && $_GET['show_paid'] === '1';

$isAdmin = isAdmin();

// Handle "Recalculate All" POST (administrators only)
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['recalculate_all'])) {
    $token = $_POST['csrf_token'] ?? '';
    if (!$isAdmin) {
        $message = 'Only an administrator can recalculate risk scores.';
    } elseif (!csrfValidateToken($token)) {
        $message = 'Invalid CSRF token';
    } else {
        try {
            $weights = getOrganizationWeights($pdo, $orgId);
            $stmt = $pdo->prepare("
                SELECT a.Account_ID, a.Customer_ID, c.Full_Name
                FROM account a
                JOIN customer c ON a.customer_id = c.customer_id
                WHERE c.organization_id = ? AND a.outstanding_balance > 0
            ");
            $stmt->execute([$orgId]);
            $accounts = $stmt->fetchAll();

            $scored = 0;
            foreach ($accounts as $acc) {
                $inputs = getAccountRiskInputs($pdo, $acc['Account_ID'], $orgId);
                if (!empty($inputs)) {
                    $result = calculateRiskScore($inputs, $weights);
                    saveRiskScore($pdo, $acc['Account_ID'], $result, $weights);
                    $scored++;
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO activity_log (log_id, organization_id, user_id, action, description)
                VALUES (?, ?, ?, 'scores_recalculated', ?)
            ");
            $stmt->execute([generateUUID(), $orgId, $userId, "$scored accounts scored"]);

            $message = "$scored accounts scored successfully";
        } catch (Exception $e) {
            $message = 'Error: ' . $e->getMessage();
        }
        $csrfToken = csrfGenerateToken();
    }
}

$csrfToken = csrfGenerateToken();

// Summary counts
$stmt = $pdo->prepare("
    SELECT rs.priority_level, COUNT(*) as count
    FROM risk_score rs
    JOIN account a ON rs.account_id = a.account_id
    JOIN customer c ON a.customer_id = c.customer_id
    WHERE c.organization_id = ? AND a.outstanding_balance > 0
      AND rs.riskscore_id IN (
          -- latest score per account, ordered by date (UUIDs are random, so
          -- MAX(riskscore_id) would pick an arbitrary row)
          SELECT latest.riskscore_id FROM (
              SELECT rs2.account_id, rs2.riskscore_id,
                     ROW_NUMBER() OVER (PARTITION BY rs2.account_id ORDER BY rs2.calculation_date DESC, rs2.riskscore_id DESC) AS rn
              FROM risk_score rs2
          ) latest WHERE latest.rn = 1
      )
    GROUP BY rs.priority_level
");
$stmt->execute([$orgId]);
$priorityCounts = [];
while ($row = $stmt->fetch()) {
    $priorityCounts[$row['priority_level']] = (int)$row['count'];
}

// Latest calculation time
$stmt = $pdo->prepare("
    SELECT MAX(rs.calculation_date) as latest
    FROM risk_score rs
    JOIN account a ON rs.account_id = a.account_id
    JOIN customer c ON a.customer_id = c.customer_id
    WHERE c.organization_id = ?
");
$stmt->execute([$orgId]);
$latestCalc = $stmt->fetchColumn();

// Get accounts
$sql = "
    SELECT
        a.account_id,
        a.outstanding_balance,
        a.due_date,
        c.customer_id,
        c.full_name,
        rs.score,
        rs.priority_level,
        rs.calculation_date,
        GREATEST(0, DATEDIFF(CURRENT_DATE, a.due_date)) as days_overdue
    FROM account a
    JOIN customer c ON a.customer_id = c.customer_id
    LEFT JOIN (
        SELECT rs1.*
        FROM risk_score rs1
        LEFT JOIN risk_score rs2
            ON rs1.account_id = rs2.account_id
            AND (rs1.calculation_date < rs2.calculation_date
                 OR (rs1.calculation_date = rs2.calculation_date AND rs1.riskscore_id < rs2.riskscore_id))
        WHERE rs2.riskscore_id IS NULL
    ) rs ON a.account_id = rs.account_id
    WHERE c.organization_id = ?
";

if (!$showPaid) {
    $sql .= " AND a.outstanding_balance > 0";
}

if ($search !== '') {
    $sql .= " AND (c.full_name LIKE ? OR c.phone LIKE ?)";
}

if ($filter !== 'All') {
    $sql .= " AND rs.priority_level = " . $pdo->quote($filter);
}

$sql .= " ORDER BY rs.score DESC, rs.calculation_date DESC";

$stmt = $pdo->prepare($sql);
$params = [$orgId];
if ($search !== '') {
    $like = coraSearchLike($search);
    $params[] = $like;
    $params[] = $like;
}
$stmt->execute($params);
$accounts = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ranked Accounts - CORA</title>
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

        <!-- Top Navigation Header Component -->
        <?php renderCoraHeader($userRole, $userName); ?>

        <!-- Page Header & Action Controls -->
        <div class="glass-card p-6 rounded-3xl flex justify-between items-center flex-wrap gap-4">
            <div>
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Ranked Accounts & Risk Scoring</h1>
                <p class="text-xs text-orange-600 font-medium mt-1">Portfolio segmentation sorted by risk scores and priority tiers</p>
                <?php if ($latestCalc): ?>
                    <span class="text-[10px] text-slate-500 font-semibold mt-1 block">Last scored: <?= date('M j, Y H:i', strtotime($latestCalc)) ?></span>
                <?php endif; ?>
            </div>
            <div class="flex items-center space-x-4">
                <label class="text-xs font-bold text-slate-700 flex items-center space-x-2 glass-pill px-4 py-2.5 rounded-xl cursor-pointer">
                    <input type="checkbox" <?= $showPaid ? 'checked' : '' ?> onchange="window.location.href='?priority=<?= $filter ?>&show_paid=' + (this.checked ? '1' : '0')" class="rounded text-orange-600">
                    <span>Show fully paid accounts</span>
                </label>
                <?php if ($isAdmin): ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <button type="submit" name="recalculate_all" class="orange-gradient text-white px-5 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Recalculate All</button>
                </form>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="glass-card p-4 rounded-2xl <?= strpos($message, 'Error') === 0 ? 'text-red-700 bg-red-50' : 'text-emerald-700 bg-emerald-50' ?> font-bold text-xs">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <!-- Priority Badges Summary Bar -->
        <div class="glass-card p-4 rounded-3xl flex items-center justify-between flex-wrap gap-3">
            <div class="flex items-center space-x-3">
                <?php foreach (['Critical', 'High', 'Medium', 'Low'] as $p): ?>
                    <a href="?priority=<?= $p ?>&show_paid=<?= $showPaid ? '1' : '0' ?>" class="px-4 py-2 rounded-xl text-xs font-bold shadow-sm transition <?= $filter === $p ? 'orange-gradient text-white shadow-md' : 'glass-pill text-slate-700 hover:text-orange-600' ?>">
                        <?= $p ?>: <?= $priorityCounts[$p] ?? 0 ?>
                    </a>
                <?php endforeach; ?>
                <a href="?priority=All&show_paid=<?= $showPaid ? '1' : '0' ?>" class="px-4 py-2 rounded-xl text-xs font-bold shadow-sm transition <?= $filter === 'All' ? 'orange-gradient text-white shadow-md' : 'glass-pill text-slate-700 hover:text-orange-600' ?>">
                    All: <?= array_sum($priorityCounts) ?>
                </a>
            </div>
        </div>

        <!-- Ranked Table Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <?php renderTableSearch($search, ['priority' => $filter, 'show_paid' => $showPaid ? '1' : '0'], 'Search client or phone…'); ?>
            <div class="overflow-x-auto pt-1">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                            <th class="pb-3">Rank</th>
                            <th class="pb-3">Client</th>
                            <th class="pb-3">Reference</th>
                            <th class="pb-3">Score</th>
                            <th class="pb-3">Priority</th>
                            <th class="pb-3">Outstanding (UGX)</th>
                            <th class="pb-3">Overdue</th>
                            <th class="pb-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php
                        $rank = 0;
                        foreach ($accounts as $acc):
                            $isPaid = (float)$acc['outstanding_balance'] <= 0;
                            if (!$showPaid && $isPaid) continue;
                            $rank++;
                        ?>
                        <tr class="<?= $isPaid ? 'opacity-60 bg-slate-50' : '' ?>">
                            <td class="py-3.5 font-bold text-slate-950"><?= $isPaid ? '—' : $rank ?></td>
                            <td>
                                <a href="customer_view.php?id=<?= urlencode($acc['customer_id']) ?>"
                                   data-customer-drawer="<?= htmlspecialchars($acc['customer_id']) ?>"
                                   class="font-bold text-slate-950 hover:text-orange-600 transition">
                                    <?= htmlspecialchars($acc['full_name']) ?>
                                </a>
                            </td>
                            <td>
                                <a href="account_view.php?id=<?= $acc['account_id'] ?>"
                                   data-account-drawer="<?= htmlspecialchars($acc['account_id']) ?>"
                                   class="font-mono text-orange-600 hover:underline">
                                    <?= substr($acc['account_id'], 0, 8) ?>
                                </a>
                            </td>
                            <td class="font-bold text-slate-950"><?= isset($acc['score']) && $acc['score'] !== null ? $acc['score'] . '/100' : '—' ?></td>
                            <td>
                                <?php if ($isPaid): ?>
                                    <span class="px-3 py-1 rounded-full fy-tag fy-tag-medium text-[10px]">Paid</span>
                                <?php elseif (!empty($acc['priority_level'])): ?>
                                    <?php
                                    $pColor = match($acc['priority_level']) {
                                        'Critical' => 'fy-tag fy-tag-critical',
                                        'High' => 'fy-tag fy-tag-high',
                                        'Medium' => 'fy-tag fy-tag-medium',
                                        default => 'fy-tag fy-tag-low'
                                    };
                                    ?>
                                    <span class="px-3 py-1 rounded-full text-[10px] <?= $pColor ?>">
                                        <?= $acc['priority_level'] ?>
                                    </span>
                                <?php else: ?>
                                    <span class="px-3 py-1 rounded-full fy-tag fy-tag-low text-[10px]">Unscored</span>
                                <?php endif; ?>
                            </td>
                            <td class="font-bold text-slate-950"><?= number_format($acc['outstanding_balance'], 0) ?></td>
                            <td><?= $acc['days_overdue'] ?> days</td>
                            <td class="text-right">
                                <?php if (!$isPaid): ?>
                                    <a href="record_payment.php?account_id=<?= $acc['account_id'] ?>" class="glass-pill px-3 py-1.5 rounded-xl text-orange-600 hover:bg-white shadow-sm font-bold transition">Pay</a>
                                <?php else: ?>
                                    <span class="text-slate-400">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if ($rank === 0): ?>
                        <tr>
                            <td colspan="8" class="text-center py-8 text-slate-500 font-medium">
                                <?php if ($userRole === ROLE_OFFICER): ?>
                                    No assigned accounts yet. Your administrator distributes work from the Task Board.
                                <?php else: ?>
                                    No accounts found.
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <?php renderAccountDrawer(); ?>
    <?php renderCustomerDrawer(); ?>

</body>
</html>
