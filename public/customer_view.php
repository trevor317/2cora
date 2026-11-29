<?php
/**
 * View customer page with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../models/Customer.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/account_drawer.php';

requireLogin();
requireCompanyScope();

$customerId = $_GET['id'] ?? '';
if (empty($customerId)) {
    header('Location: customers.php');
    exit;
}

$pdo = getDbConnection($config);
$orgId = currentOrganizationId();
$customer = customerGetById($pdo, $customerId, $orgId);

if (!$customer) {
    http_response_code(404);
    echo 'Customer not found';
    exit;
}

$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

$accounts = accountGetByCustomer($pdo, $customerId, $orgId);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($customer['Full_Name']) ?> - CORA</title>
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

        <!-- Page Header -->
        <div class="glass-card p-6 rounded-3xl flex justify-between items-center">
            <div>
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight"><?= htmlspecialchars($customer['Full_Name']) ?></h1>
                <p class="text-xs text-orange-600 font-medium mt-1">Customer Profile & Loan Portfolio</p>
            </div>
            <a href="customers.php" class="glass-pill px-5 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm transition">Back to Customers</a>
        </div>

        <div class="grid grid-cols-12 gap-6">
            <!-- Contact Info Card -->
            <div class="col-span-4 glass-card p-6 rounded-3xl space-y-4">
                <h3 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Contact Details</h3>
                <div class="space-y-3 text-xs font-semibold text-slate-800">
                    <div>
                        <span class="text-orange-600 uppercase tracking-wider block text-[10px] font-bold">Phone</span>
                        <span class="text-sm font-bold text-slate-950"><?= htmlspecialchars($customer['Phone']) ?></span>
                    </div>
                    <div>
                        <span class="text-orange-600 uppercase tracking-wider block text-[10px] font-bold">Registered Date</span>
                        <span><?= date('M j, Y', strtotime($customer['Created_At'])) ?></span>
                    </div>
                </div>
            </div>

            <!-- Accounts Card -->
            <div class="col-span-8 glass-card p-6 rounded-3xl space-y-5">
                <div class="flex justify-between items-center border-b border-orange-200/60 pb-3">
                    <h3 class="font-bold text-base text-slate-950">Accounts (<?= count($accounts) ?>)</h3>
                    <a href="account_add.php?customer_id=<?= $customer['Customer_ID'] ?>" class="orange-gradient text-white px-4 py-2 rounded-xl text-xs font-bold shadow-md hover:opacity-95 transition">New Account</a>
                </div>

                <?php if (!empty($accounts)): ?>
                <div class="overflow-x-auto pt-1">
                    <table class="w-full text-left border-collapse cora-data-table">
                        <thead>
                            <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                                <th class="pb-3">Account Reference</th>
                                <th class="pb-3">Outstanding (UGX)</th>
                                <th class="pb-3">Due Date</th>
                                <th class="pb-3 text-right">Overdue</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                            <?php foreach ($accounts as $acc):
                                $dueDate = new DateTime($acc['Due_Date']);
                                $now = new DateTime();
                                $daysOverdue = $dueDate > $now ? 0 : $dueDate->diff($now)->days;
                            ?>
                            <tr>
                                <td class="py-3.5">
                                    <a href="account_view.php?id=<?= $acc['Account_ID'] ?>"
                                       data-account-drawer="<?= htmlspecialchars($acc['Account_ID']) ?>"
                                       class="font-mono font-bold text-orange-600 hover:underline">
                                        <?= substr($acc['Account_ID'], 0, 8) ?>
                                    </a>
                                </td>
                                <td class="font-bold text-slate-950"><?= number_format($acc['Outstanding_Balance'], 0) ?></td>
                                <td><?= date('M j, Y', strtotime($acc['Due_Date'])) ?></td>
                                <td class="text-right">
                                    <?php if ($daysOverdue > 0): ?>
                                        <span class="px-3 py-1 rounded-full bg-red-100 text-red-700 font-bold text-[10px]"><?= $daysOverdue ?> days</span>
                                    <?php else: ?>
                                        <span class="text-emerald-600 font-bold">Current</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="text-center py-8 text-slate-500 font-medium">No accounts registered for this customer yet.</div>
                <?php endif; ?>
            </div>
        </div>

    </div>

    <?php renderAccountDrawer(); ?>

</body>
</html>
