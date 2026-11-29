<?php
/**
 * Customer list page - styled with CORA Aurex dashboard design
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../models/Customer.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/customer_drawer.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/customer_modal.php';

requireLogin();
requireCompanyScope();

$pdo = getDbConnection($config);
$orgId = $_SESSION['organization_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

$search = trim((string)($_GET['q'] ?? ''));
$allowedScopes = ['all', 'with_balance', 'overdue', 'no_accounts'];
$scopeInput = (string)($_GET['scope'] ?? 'all');
$scope = in_array($scopeInput, $allowedScopes, true) ? $scopeInput : 'all';
$allowedSorts = ['newest', 'oldest', 'name_asc', 'name_desc'];
$sortInput = (string)($_GET['sort'] ?? 'newest');
$sort = in_array($sortInput, $allowedSorts, true) ? $sortInput : 'newest';

$customers = customerGetAll($pdo, $orgId, ['search' => $search, 'scope' => $scope, 'sort' => $sort]);
$filteredCount  = count($customers);
$totalCustomers = customerCount($pdo, $orgId);
$isFiltered     = ($search !== '' || $scope !== 'all' || $sort !== 'newest');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customers - CORA</title>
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
            <div class="col-span-8 glass-card p-6 rounded-3xl flex justify-between items-center">
                <div>
                    <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Customer Portfolio</h1>
                    <p class="text-xs text-orange-600 font-medium mt-1">Manage and view registered organization clients</p>
                </div>
                <a href="customer_add.php" data-customer-modal class="orange-gradient text-white px-6 py-3 rounded-2xl font-bold text-xs shadow-lg hover:opacity-95 transition flex items-center space-x-2">
                    <?= coraIcon('user-plus', 'cora-icon') ?>
                    <span>Add Customer</span>
                </a>
            </div>

            <div class="col-span-4 glass-card p-6 rounded-3xl flex items-center justify-between">
                <div>
                    <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Total Customers</span>
                    <div class="text-3xl font-bold mt-1 text-slate-950"><?= coraCountUp($totalCustomers) ?></div>
                </div>
                <div class="w-12 h-12 rounded-2xl orange-gradient text-white flex items-center justify-center text-xl shadow-md">
                    <?= coraIcon('team', 'cora-icon') ?>
                </div>
            </div>
        </div>

        <!-- Main Customers Table Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <!-- Filter / Search Bar -->
            <form method="GET" id="customerFilters" class="flex items-center justify-between flex-wrap gap-3">
                <div class="flex items-center flex-wrap gap-3">
                    <div class="relative">
                        <select name="scope" onchange="this.form.submit()" aria-label="Filter customers"
                                class="glass-pill appearance-none pl-4 pr-9 py-2.5 rounded-xl text-xs font-semibold text-slate-700 outline-none cursor-pointer shadow-inner">
                            <option value="all" <?= $scope === 'all' ? 'selected' : '' ?>>All customers</option>
                            <option value="with_balance" <?= $scope === 'with_balance' ? 'selected' : '' ?>>With open balance</option>
                            <option value="overdue" <?= $scope === 'overdue' ? 'selected' : '' ?>>Overdue</option>
                            <option value="no_accounts" <?= $scope === 'no_accounts' ? 'selected' : '' ?>>No accounts yet</option>
                        </select>
                    </div>
                    <div class="relative">
                        <select name="sort" onchange="this.form.submit()" aria-label="Sort customers"
                                class="glass-pill appearance-none pl-4 pr-9 py-2.5 rounded-xl text-xs font-semibold text-slate-700 outline-none cursor-pointer shadow-inner">
                            <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest first</option>
                            <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
                            <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Name A → Z</option>
                            <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Name Z → A</option>
                        </select>
                    </div>
                    <?php if ($isFiltered): ?>
                        <a href="customers.php" class="glass-pill px-4 py-2.5 rounded-xl text-xs font-semibold text-orange-600 hover:bg-white shadow-sm transition">Clear filters</a>
                    <?php endif; ?>
                </div>
            </form>
            <div class="flex items-center justify-end">
                <?php renderTableSearch($search, ['scope' => $scope, 'sort' => $sort], 'Search name or phone…'); ?>
            </div>
            <p class="text-[11px] font-semibold text-slate-500" aria-live="polite">
                <?php if ($isFiltered || $filteredCount !== $totalCustomers): ?>
                    Showing <?= number_format($filteredCount) ?> of <?= number_format($totalCustomers) ?> customers
                <?php else: ?>
                    <?= number_format($totalCustomers) ?> customers registered
                <?php endif; ?>
            </p>

            <!-- Table -->
            <div class="overflow-x-auto pt-1">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                            <th class="pb-3">Customer Name</th>
                            <th class="pb-3">Phone Number</th>
                            <th class="pb-3">Added Date</th>
                            <th class="pb-3 text-right">Outstanding (UGX)</th>
                            <th class="pb-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($customers as $c): ?>
                        <tr>
                            <td class="py-3.5 flex items-center space-x-3">
                                <div class="w-10 h-10 rounded-xl orange-gradient text-white flex items-center justify-center font-bold text-sm shadow-sm">
                                    <?= coraIcon('user', 'cora-icon') ?>
                                </div>
                                <div>
                                    <a href="customer_view.php?id=<?= urlencode($c['Customer_ID']) ?>"
                                       data-customer-drawer="<?= htmlspecialchars($c['Customer_ID']) ?>"
                                       class="font-bold text-slate-950 hover:text-orange-600 transition"><?= htmlspecialchars($c['Full_Name']) ?></a>
                                    <div class="text-[10px] text-slate-500 font-medium">ID: <?= substr($c['Customer_ID'], 0, 8) ?></div>
                                </div>
                            </td>
                            <td><?= htmlspecialchars($c['Phone'] ?? '—') ?></td>
                            <td><?= date('M j, Y', strtotime($c['Created_At'])) ?></td>
                            <td class="text-right font-bold text-slate-950"><?= (float)($c['Outstanding'] ?? 0) > 0 ? number_format((float)$c['Outstanding'], 0) : '—' ?></td>
                            <td class="text-right">
                                <a href="customer_view.php?id=<?= urlencode($c['Customer_ID']) ?>"
                                   data-customer-drawer="<?= htmlspecialchars($c['Customer_ID']) ?>"
                                   class="glass-pill px-4 py-2 rounded-xl text-orange-600 hover:bg-white shadow-sm font-bold transition">View Profile</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($customers)): ?>
                        <tr>
                            <td colspan="5" class="text-center py-8 text-slate-500 font-medium">
                                <?= $isFiltered ? 'No customers match this filter.' : 'No customers registered yet.' ?>
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <?php renderCustomerModal(); ?>

    <script>
    (function () {
        var form = document.getElementById('customerFilters');
        var input = document.getElementById('customerSearch');
        if (!form || !input) return;
        var timer = null;
        var last = input.value;
        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                if (input.value === last) return;
                last = input.value;
                form.submit();
            }, 400);
        });
    })();
    </script>

    <?php renderCustomerDrawer(); ?>

</body>
</html>
