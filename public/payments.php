<?php
/**
 * Payments overview page with filtering and admin void action with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/payments.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/customer_drawer.php';
require_once __DIR__ . '/../includes/table_search.php';

requireLogin();

$pdo    = getDbConnection($config);
$orgId  = $_SESSION['organization_id'];
$userId = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';
$isAdmin = isAdmin();
$isSuper = isSuperAdmin();

// The platform owner can review payments across every company. Everyone else
// (and a super admin who is inside a company) sees the active company only.
$scope = ($isSuper && ($_GET['scope'] ?? '') === 'all') ? 'all' : 'company';
if ($scope !== 'all') {
    requireCompanyScope();
}
$canVoid = $isAdmin && $scope === 'company';

$error = null;
$success = null;

// Handle Void POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'void_payment') {
    if (!$canVoid) {
        $error = 'Open a company first — payments are voided inside their own company.';
    } else {
        $token = $_POST['csrf_token'] ?? '';
        if (!csrfValidateToken($token)) {
            $error = 'Invalid CSRF token.';
        } else {
            $paymentId = $_POST['payment_id'] ?? '';
            $reason = $_POST['void_reason'] ?? '';
            $res = voidPayment($pdo, $paymentId, $orgId, $userId, $reason);
            if ($res['success']) {
                $success = 'Payment successfully voided.';
            } else {
                $error = 'Failed to void payment: ' . $res['error'];
            }
        }
    }
}

// Filters whitelist
$search    = coraSearchTerm();
$startDate = trim($_GET['start_date'] ?? '');
$endDate = trim($_GET['end_date'] ?? '');
$method = trim($_GET['method'] ?? 'all');
$status = trim($_GET['status'] ?? 'all');

$validMethods = ['all', 'cash', 'mobile_money', 'bank_transfer', 'other'];
if (!in_array($method, $validMethods, true)) $method = 'all';

$validStatuses = ['all', 'valid', 'voided'];
if (!in_array($status, $validStatuses, true)) $status = 'all';

// Company shortlist for the consolidated (platform) view.
$orgOptions    = [];
$companyFilter = trim($_GET['company'] ?? '');
if ($scope === 'all') {
    $orgOptions = $pdo->query("SELECT Organization_ID, Organization_Name, Is_Active FROM ORGANIZATION ORDER BY Organization_Name ASC")->fetchAll();
    if (!in_array($companyFilter, array_column($orgOptions, 'Organization_ID'), true)) {
        $companyFilter = '';
    }
}

// Build query
$sql = "
    SELECT p.*, a.Account_ID, c.Customer_ID, c.Full_Name as Customer_Name,
           c.Organization_ID, o.Organization_Name, '' as Recorded_By_Name
    FROM payment p
    JOIN account a ON p.Account_ID = a.Account_ID
    JOIN customer c ON a.Customer_ID = c.Customer_ID
    JOIN organization o ON c.Organization_ID = o.Organization_ID
";
$params = [];

if ($scope === 'all') {
    $sql .= " WHERE 1=1";
    if ($companyFilter !== '') {
        $sql .= " AND c.Organization_ID = ?";
        $params[] = $companyFilter;
    }
} else {
    $sql .= " WHERE c.Organization_ID = ?";
    $params[] = $orgId;
}

if ($startDate !== '') {
    $sql .= " AND p.Date >= ?";
    $params[] = $startDate;
}
if ($endDate !== '') {
    $sql .= " AND p.Date <= ?";
    $params[] = $endDate;
}
if ($method !== 'all') {
    $sql .= " AND p.Method = ?";
    $params[] = $method;
}
if ($status !== 'all') {
    $sql .= " AND p.Status = ?";
    $params[] = $status;
}
if ($search !== '') {
    $sql .= " AND (c.Full_Name LIKE ? OR p.Reference LIKE ?)";
    $like = coraSearchLike($search);
    $params[] = $like;
    $params[] = $like;
}

$sql .= " ORDER BY p.Date DESC, p.Payment_ID DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$payments = $stmt->fetchAll();

// Totals for valid payments in current filter results
$validPayments = array_filter($payments, fn($p) => isset($p['Status']) && $p['Status'] === 'valid');
$totalCount = count($validPayments);
$totalSum = array_sum(array_column($validPayments, 'Amount'));

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payments Overview - CORA</title>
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
            <div class="col-span-8 glass-card p-6 rounded-3xl flex justify-between items-center flex-wrap gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Payments Overview</h1>
                    <p class="text-xs text-orange-600 font-medium mt-1">
                        <?= $scope === 'all'
                            ? 'Every company on the platform - newest 200 transactions'
                            : 'Review ledger transactions, collection metrics, and verify receipts' ?>
                    </p>
                </div>
                <?php if ($isSuper): ?>
                <div class="flex items-center gap-2">
                    <?php if (!empty($_SESSION['cora_company_view'])): ?>
                        <a href="payments.php" class="<?= $scope === 'company'
                            ? 'orange-gradient text-white'
                            : 'glass-pill text-slate-700 hover:bg-white' ?> px-4 py-2 rounded-xl text-[11px] font-bold shadow-sm transition">
                            This company
                        </a>
                    <?php endif; ?>
                    <a href="payments.php?scope=all" class="<?= $scope === 'all'
                        ? 'orange-gradient text-white'
                        : 'glass-pill text-slate-700 hover:bg-white' ?> px-4 py-2 rounded-xl text-[11px] font-bold shadow-sm transition">
                        All companies
                    </a>
                </div>
                <?php endif; ?>
            </div>

            <div class="col-span-2 glass-card p-5 rounded-3xl text-center">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Valid Payments</span>
                <div class="text-2xl font-bold mt-1 text-slate-950"><?= $totalCount ?></div>
            </div>

            <div class="col-span-2 glass-card p-5 rounded-3xl text-center">
                <span class="text-xs font-bold text-orange-600 uppercase tracking-wider">Total Collected</span>
                <div class="text-lg font-bold mt-1 text-slate-950"><?= coraCountUp($totalSum, 'UGX ') ?></div>
            </div>
        </div>

        <?php if ($success): ?><div class="glass-card p-4 rounded-2xl text-emerald-700 font-bold text-xs bg-emerald-50"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="glass-card p-4 rounded-2xl text-red-700 font-bold text-xs bg-red-50"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- Filters Card -->
        <div class="glass-card p-6 rounded-3xl">
            <form method="GET" class="grid <?= $scope === 'all' ? 'grid-cols-6' : 'grid-cols-5' ?> gap-4 items-end">
                <input type="hidden" name="scope" value="<?= htmlspecialchars($scope) ?>">
                <?php if ($scope === 'all'): ?>
                <div>
                    <label class="text-xs font-bold text-slate-700">Company</label>
                    <select name="company" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <option value="">All companies</option>
                        <?php foreach ($orgOptions as $o): ?>
                            <option value="<?= htmlspecialchars($o['Organization_ID']) ?>" <?= $companyFilter === $o['Organization_ID'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($o['Organization_Name']) ?><?= (int)$o['Is_Active'] === 1 ? '' : ' (paused)' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div>
                    <label class="text-xs font-bold text-slate-700">Start Date</label>
                    <input type="date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">End Date</label>
                    <input type="date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Method</label>
                    <select name="method" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <option value="all">All Methods</option>
                        <option value="cash" <?= $method === 'cash' ? 'selected' : '' ?>>Cash</option>
                        <option value="mobile_money" <?= $method === 'mobile_money' ? 'selected' : '' ?>>Mobile Money</option>
                        <option value="bank_transfer" <?= $method === 'bank_transfer' ? 'selected' : '' ?>>Bank Transfer</option>
                        <option value="other" <?= $method === 'other' ? 'selected' : '' ?>>Other</option>
                    </select>
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Status</label>
                    <select name="status" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <option value="all">All Statuses</option>
                        <option value="valid" <?= $status === 'valid' ? 'selected' : '' ?>>Valid</option>
                        <option value="voided" <?= $status === 'voided' ? 'selected' : '' ?>>Voided</option>
                    </select>
                </div>
                <div class="flex space-x-2">
                    <button type="submit" class="orange-gradient text-white px-4 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition flex-1">Filter</button>
                    <a href="payments.php<?= $scope === 'all' ? '?scope=all' : '' ?>" class="glass-pill px-4 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm text-center flex-1">Reset</a>
                </div>
            </form>
        </div>

        <!-- Payments Table Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <?php renderTableSearch($search, [
                'scope'      => $scope,
                'company'    => $companyFilter,
                'method'     => $method === 'all' ? '' : $method,
                'status'     => $status === 'all' ? '' : $status,
                'start_date' => $startDate,
                'end_date'   => $endDate,
            ], 'Search client or receipt…'); ?>
            <div class="overflow-x-auto pt-1">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                            <th class="pb-3">Date</th>
                            <?php if ($scope === 'all'): ?><th class="pb-3">Company</th><?php endif; ?>
                            <th class="pb-3">Client</th>
                            <th class="pb-3">Reference</th>
                            <th class="pb-3">Amount (UGX)</th>
                            <th class="pb-3">Method</th>
                            <th class="pb-3">Tx Ref</th>
                            <th class="pb-3">Recorded By</th>
                            <th class="pb-3">Status</th>
                            <?php if ($canVoid): ?><th class="pb-3 text-right">Action</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                            <?php foreach ($payments as $p):
                            $statusVal = $p['Status'] ?? 'valid';
                            $isVoided = $statusVal === 'voided';
                        ?>
                        <tr class="<?= $isVoided ? 'opacity-60 bg-slate-50' : '' ?>">
                            <td class="py-3.5"><?= date('M j, Y', strtotime($p['Date'])) ?></td>
                            <?php if ($scope === 'all'): ?>
                            <td class="font-bold text-slate-950"><?= htmlspecialchars($p['Organization_Name']) ?></td>
                            <?php endif; ?>
                            <td>
                                <?php if ($scope === 'all'): ?>
                                    <span class="font-bold text-slate-950"><?= htmlspecialchars($p['Customer_Name']) ?></span>
                                <?php else: ?>
                                <a href="customer_view.php?id=<?= urlencode($p['Customer_ID']) ?>"
                                   data-customer-drawer="<?= htmlspecialchars($p['Customer_ID']) ?>"
                                   class="font-bold text-slate-950 hover:text-orange-600 transition">
                                    <?= htmlspecialchars($p['Customer_Name']) ?>
                                </a>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($scope === 'all'): ?>
                                    <span class="font-mono text-slate-600" title="Open the company to print this receipt"><?= strtoupper(substr($p['Payment_ID'], 0, 8)) ?></span>
                                <?php else: ?>
                                <a href="payment_receipt.php?payment_id=<?= $p['Payment_ID'] ?>" class="font-mono text-orange-600 hover:underline">
                                    <?= strtoupper(substr($p['Payment_ID'], 0, 8)) ?>
                                </a>
                                <?php endif; ?>
                            </td>
                            <td class="font-bold text-slate-950"><?= number_format($p['Amount'], 0) ?></td>
                            <td><?= ucwords(str_replace('_', ' ', $p['Method'] ?? 'cash')) ?></td>
                            <td class="font-mono text-slate-600"><?= htmlspecialchars($p['Reference'] ?? '—') ?></td>
                            <td>System</td>
                            <td>
                                <span class="px-3 py-1 rounded-full text-[10px] <?= $isVoided ? 'fy-tag fy-tag-critical' : 'fy-tag fy-tag-medium' ?>">
                                    <?= ucfirst($statusVal) ?>
                                </span>
                                <?php if ($isVoided && !empty($p['Void_Reason'])): ?>
                                    <br><span class="text-[10px] text-red-600">Reason: <?= htmlspecialchars($p['Void_Reason']) ?></span>
                                <?php endif; ?>
                            </td>
                            <?php if ($canVoid): ?>
                            <td class="text-right">
                                <?php if (!$isVoided): ?>
                                    <button type="button" class="glass-pill px-3 py-1.5 rounded-xl text-red-600 hover:bg-white shadow-sm font-bold transition" onclick="openVoidModal('<?= $p['Payment_ID'] ?>')">Void</button>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($payments)): ?>
                        <tr>
                            <td colspan="<?= 8 + ($scope === 'all' ? 1 : 0) + ($canVoid ? 1 : 0) ?>" class="text-center py-8 text-slate-500 font-medium">
                                No payments found<?= $scope === 'all' ? ' across the selected companies' : '' ?>.
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($scope === 'all'): ?>
            <p class="text-[11px] font-semibold text-slate-500">
                Consolidated platform ledger (read-only). Open a company to void a payment or print its receipt.
            </p>
            <?php endif; ?>
        </div>

        <!-- Void Modal -->
        <?php if ($canVoid): ?>
        <div id="voidModal" class="fixed inset-0 bg-slate-900/40 backdrop-blur-sm hidden items-center justify-center z-50">
            <div class="glass-card p-6 rounded-3xl w-[400px] max-w-[90%] space-y-4 shadow-2xl">
                <h3 class="font-bold text-base text-slate-950">Void Payment</h3>
                <form method="POST" class="space-y-4">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="void_payment">
                    <input type="hidden" name="payment_id" id="modalPaymentId" value="">
                    <div>
                        <label class="text-xs font-bold text-slate-700">Reason for Voiding (5-255 chars) *</label>
                        <textarea name="void_reason" rows="3" required minlength="5" maxlength="255" class="glass-pill w-full text-xs rounded-xl p-3 mt-1 outline-none shadow-inner" placeholder="Enter detailed reason..."></textarea>
                    </div>
                    <div class="flex space-x-3 justify-end">
                        <button type="button" class="glass-pill px-4 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm" onclick="closeVoidModal()">Cancel</button>
                        <button type="submit" class="bg-red-600 text-white px-4 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Confirm Void</button>
                    </div>
                </form>
            </div>
        </div>
        <script>
            function openVoidModal(id) {
                document.getElementById('modalPaymentId').value = id;
                document.getElementById('voidModal').style.display = 'flex';
            }
            function closeVoidModal() {
                document.getElementById('voidModal').style.display = 'none';
            }
        </script>
        <?php endif; ?>

    </div>

    <?php renderCustomerDrawer(); ?>

</body>
</html>
