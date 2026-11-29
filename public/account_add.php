<?php
/**
 * Add account (loan) page with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../models/Customer.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../includes/risk_events.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';

requireLogin();
requireCompanyScope();

$pdo    = getDbConnection($config);
$orgId  = currentOrganizationId();
$userId = $_SESSION['user_id'];

$customerId = $_GET['customer_id'] ?? '';
if (empty($customerId)) {
    header('Location: customers.php');
    exit;
}

$customer = customerGetById($pdo, $customerId, $orgId);

if (!$customer) {
    header('Location: customers.php');
    exit;
}

$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

$error = '';
$balance = '';
$dueDate = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!csrfValidateToken($token)) {
        $error = 'Invalid request';
    } else {
        $balance = trim($_POST['balance'] ?? '');
        $dueDate = trim($_POST['due_date'] ?? '');

        if ($balance === '' || $dueDate === '') {
            $error = 'Balance and due date are required';
        } elseif (!is_numeric($balance) || (float)$balance <= 0) {
            $error = 'Outstanding balance must be a positive number';
        } elseif ((float)$balance > 1000000000000) {
            $error = 'Outstanding balance is too large';
        } else {
            try {
                $accountId = accountCreate($pdo, $customerId, round((float)$balance, 2), $dueDate);

                // Score immediately so the new loan appears on the ranked queue.
                handleAccountEvent($pdo, $accountId, $orgId, 'account_created', $userId);

                header('Location: account_view.php?id=' . urlencode($accountId));
                exit;
            } catch (Exception $e) {
                $error = $e->getMessage();
            }
        }
    }
}

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Account - CORA</title>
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
        <div class="glass-card p-6 rounded-3xl">
            <h1 class="text-2xl font-bold text-slate-950 tracking-tight">New Loan Account</h1>
            <p class="text-xs text-orange-600 font-medium mt-1">Provision a loan account for client: <strong><?= htmlspecialchars($customer['Full_Name']) ?></strong></p>
        </div>

        <?php if ($error): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <!-- Form Card -->
        <div class="glass-card p-8 rounded-3xl space-y-6 max-w-xl mx-auto">
            <form method="POST" class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                <div>
                    <label for="balance" class="text-xs font-bold text-slate-700">Initial Outstanding Balance (UGX)</label>
                    <input type="number" id="balance" name="balance" step="1" min="0" value="<?= htmlspecialchars($balance) ?>" required class="glass-pill w-full text-xs rounded-xl px-4 py-3 mt-1 outline-none shadow-inner font-bold text-slate-900">
                </div>

                <div>
                    <label for="due_date" class="text-xs font-bold text-slate-700">Due Date</label>
                    <input type="date" id="due_date" name="due_date" value="<?= htmlspecialchars($dueDate) ?>" required class="glass-pill w-full text-xs rounded-xl px-4 py-3 mt-1 outline-none shadow-inner font-bold text-slate-900">
                </div>

                <div class="flex space-x-3 pt-4">
                    <button type="submit" class="orange-gradient text-white flex-1 py-3 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Create Account</button>
                    <a href="customer_view.php?id=<?= $customerId ?>" class="glass-pill px-6 py-3 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm text-center">Cancel</a>
                </div>
            </form>
        </div>

    </div>

</body>
</html>
