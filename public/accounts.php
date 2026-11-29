<?php
/**
 * Accounts list page - all loan accounts for the organization with CORA Aurex styling
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../models/Customer.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/customer_drawer.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/account_drawer.php';

requireLogin();
requireCompanyScope();

$pdo = getDbConnection($config);
$orgId = $_SESSION['organization_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';
$search = coraSearchTerm();

// Get accounts with customer info, sorted by days overdue (highest first)
$stmt = $pdo->prepare("
    SELECT
        a.Account_ID,
        a.Outstanding_Balance,
        a.Due_Date,
        a.Created_At,
        c.Customer_ID,
        c.Full_Name,
        (
            SELECT COUNT(*) FROM PAYMENT p WHERE p.Account_ID = a.Account_ID
        ) AS instalments_paid,
        (
            SELECT COALESCE(SUM(p.Amount), 0) FROM PAYMENT p WHERE p.Account_ID = a.Account_ID
        ) AS amount_paid,
        GREATEST(0, DATEDIFF(CURRENT_DATE, a.Due_Date)) AS days_overdue
    FROM ACCOUNT a
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    WHERE c.Organization_ID = ?
    " . ($search !== '' ? " AND (c.Full_Name LIKE ? OR c.Phone LIKE ?)" : "") . "
    ORDER BY days_overdue DESC, a.Created_At DESC
");
$params = [$orgId];
if ($search !== '') {
    $like = coraSearchLike($search);
    $params[] = $like;
    $params[] = $like;
}
$stmt->execute($params);
$accounts = $stmt->fetchAll();

// Calculate totals
$totalOutstanding = array_sum(array_column($accounts, 'Outstanding_Balance'));
$totalOverdue = count(array_filter($accounts, fn($a) => $a['days_overdue'] > 0));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Accounts - CORA</title>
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

        <!-- Page Header & Stats Row -->
        <div class="grid grid-cols-12 gap-6 items-center">
            <div class="col-span-6 glass-card p-6 rounded-3xl flex justify-between items-center">
                <div>
                    <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Loan Accounts</h1>
                    <p class="text-xs text-orange-600 font-medium mt-1">Track portfolio balances, due dates, and overdue records</p>
                </div>
                <a href="account_add.php" class="orange-gradient text-white px-5 py-3 rounded-2xl font-bold text-xs shadow-lg hover:opacity-95 transition flex items-center space-x-2">
                    <?= coraIcon('file-plus', 'cora-icon') ?>
                    <span>New Account</span>
                </a>
            </div>

            <div class="col-span-2 glass-card p-5 rounded-3xl text-center">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Total Accounts</span>
                <div class="text-2xl font-bold mt-1 text-slate-950"><?= count($accounts) ?></div>
            </div>

            <div class="col-span-2 glass-card p-5 rounded-3xl text-center">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Outstanding</span>
                <div class="text-xl font-bold mt-1 text-slate-950"><?= coraCountUp($totalOutstanding, 'UGX ') ?></div>
            </div>

            <div class="col-span-2 glass-card p-5 rounded-3xl text-center">
                <span class="text-xs font-bold text-red-600 uppercase tracking-wider">Overdue</span>
                <div class="text-2xl font-bold mt-1 text-red-600"><?= $totalOverdue ?></div>
            </div>
        </div>

        <!-- Accounts Table Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <?php renderTableSearch($search, [], 'Search client or phone…'); ?>
            <div class="overflow-x-auto pt-1">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                            <th class="pb-3">Client</th>
                            <th class="pb-3">Reference</th>
                            <th class="pb-3 text-right">Total Payable (UGX)</th>
                            <th class="pb-3 text-right">Paid (UGX)</th>
                            <th class="pb-3 text-right">Outstanding (UGX)</th>
                            <th class="pb-3">Due Date</th>
                            <th class="pb-3">Overdue</th>
                            <th class="pb-3 text-right">Instalments</th>
                            <th class="pb-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($accounts as $acc): ?>
                        <tr>
                            <td class="py-3.5">
                                <a href="customer_view.php?id=<?= urlencode($acc['Customer_ID']) ?>"
                                   data-customer-drawer="<?= htmlspecialchars($acc['Customer_ID']) ?>"
                                   class="font-bold text-slate-950 hover:text-orange-600 transition">
                                    <?= htmlspecialchars($acc['Full_Name']) ?>
                                </a>
                            </td>
                            <td class="font-mono text-slate-600"><?= substr($acc['Account_ID'], 0, 8) ?></td>
                            <td class="text-right"><?= number_format($acc['Outstanding_Balance'] + $acc['amount_paid'], 0) ?></td>
                            <td class="text-right text-emerald-600 font-bold"><?= number_format($acc['amount_paid'], 0) ?></td>
                            <td class="text-right font-bold text-slate-950"><?= number_format($acc['Outstanding_Balance'], 0) ?></td>
                            <td><?= date('M j, Y', strtotime($acc['Due_Date'])) ?></td>
                            <td>
                                <?php if ($acc['days_overdue'] > 0): ?>
                                    <span class="px-3 py-1 rounded-full fy-tag fy-tag-critical text-[10px]"><?= $acc['days_overdue'] ?> days</span>
                                <?php else: ?>
                                    <span class="px-3 py-1 rounded-full fy-tag fy-tag-medium text-[10px]">Current</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-right font-bold"><?= $acc['instalments_paid'] ?></td>
                            <td class="text-right">
                                <a href="account_view.php?id=<?= urlencode($acc['Account_ID']) ?>"
                                   data-account-drawer="<?= htmlspecialchars($acc['Account_ID']) ?>"
                                   class="glass-pill px-3 py-1.5 rounded-xl text-orange-600 hover:bg-white shadow-sm font-bold">Details</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($accounts)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-8 text-slate-500 font-medium">No accounts registered yet.</td>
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
