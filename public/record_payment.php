<?php
/**
 * Record payment page (two-step confirmation flow) with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/payments.php';
require_once __DIR__ . '/../includes/tasks.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';

requireLogin();
requireCompanyScope();

$pdo    = getDbConnection($config);
$orgId  = $_SESSION['organization_id'];
$userId = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

$accountId = $_GET['account_id'] ?? '';
if (empty($accountId)) {
    header('Location: accounts.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT a.*, c.Customer_ID, c.Full_Name as Customer_Name, c.Phone,
           COALESCE((SELECT SUM(Amount) FROM payment WHERE Account_ID = a.Account_ID), 0) as amount_paid_total
    FROM account a
    JOIN customer c ON a.Customer_ID = c.Customer_ID
    WHERE a.Account_ID = ? AND c.Organization_ID = ?
");
$stmt->execute([$accountId, $orgId]);
$account = $stmt->fetch();

if (!$account) {
    http_response_code(404);
    echo "Account not found";
    exit;
}

if ($userRole === ROLE_OFFICER && !canAccessAccount($pdo, $userId, $userRole, $accountId, $orgId)) {
    http_response_code(403);
    include __DIR__ . '/../includes/403.php';
    exit;
}

$stmt = $pdo->prepare("
    SELECT * FROM promise_to_pay
    WHERE Account_ID = ? AND Status = 'pending'
    LIMIT 1
");
$stmt->execute([$accountId]);
$pendingPromise = $stmt->fetch();

$dueDate = new DateTime($account['Due_Date']);
$now = new DateTime('today');
$daysOverdue = $dueDate > $now ? 0 : $dueDate->diff($now)->days;

$errors = [];
$success = null;
$summaryData = null;

$amount = $_POST['amount'] ?? '';
$paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
$method = $_POST['method'] ?? 'cash';
$reference = $_POST['reference'] ?? '';
$notes = $_POST['notes'] ?? '';
$newDueDate = $_POST['new_due_date'] ?? '';
$missedInstalmentsAfter = $_POST['missed_instalments_after'] ?? '';
$resolvePromise = isset($_POST['resolve_promise']) ? true : false;

$step = $_POST['step'] ?? 'form';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!csrfValidateToken($token)) {
        $errors[] = 'Invalid CSRF token. Please reload and try again.';
    } else {
        if ($step === 'confirm') {
            $result = recordPayment($pdo, $accountId, $orgId, $userId, [
                'amount' => $amount,
                'payment_date' => $paymentDate,
                'method' => $method,
                'reference' => $reference,
                'notes' => $notes,
                'new_due_date' => $newDueDate,
                'missed_instalments_after' => $missedInstalmentsAfter,
                'resolve_promise' => $resolvePromise
            ]);

            if ($result['success']) {
                header("Location: payment_receipt.php?payment_id=" . $result['payment_id'] . "&success=1");
                exit;
            } else {
                $errors = $result['errors'];
                $step = 'form';
            }
        } elseif ($step === 'preview') {
            // Dry run: validates and projects the balance without writing anything.
            $simResult = recordPayment($pdo, $accountId, $orgId, $userId, [
                'amount' => $amount,
                'payment_date' => $paymentDate,
                'method' => $method,
                'reference' => $reference,
                'notes' => $notes,
                'new_due_date' => $newDueDate,
                'missed_instalments_after' => $missedInstalmentsAfter,
                'resolve_promise' => $resolvePromise
            ], true);

            if (!$simResult['success']) {
                $errors = $simResult['errors'];
                $step = 'form';
            } else {
                $step = 'confirm_screen';
                $summaryData = [
                    'amount' => (float)$amount,
                    'balance_before' => (float)$simResult['balance_before'],
                    'balance_after' => (float)$simResult['balance_after']
                ];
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
    <title>Record Payment - CORA</title>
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
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Record Payment: <?= htmlspecialchars($account['Customer_Name']) ?></h1>
                <p class="text-xs text-orange-600 font-medium mt-1">Process instalment payment against loan portfolio account</p>
            </div>
            <a href="account_view.php?id=<?= $accountId ?>" class="glass-pill px-5 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm transition">Back to Account</a>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs">
                <ul class="list-disc pl-4 space-y-1">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- Summary Grid -->
        <div class="grid grid-cols-12 gap-6">
            <div class="col-span-6 glass-card p-6 rounded-3xl space-y-3">
                <h3 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Loan Status</h3>
                <div class="space-y-2 text-xs font-semibold text-slate-800">
                    <p><strong>Outstanding Balance:</strong> UGX <?= number_format($account['Outstanding_Balance'], 0) ?></p>
                    <p><strong>Total Paid:</strong> UGX <?= number_format($account['amount_paid_total'], 0) ?></p>
                    <p><strong>Due Date:</strong> <?= date('M j, Y', strtotime($account['Due_Date'])) ?> <span class="<?= $daysOverdue > 0 ? 'text-red-600 font-bold' : '' ?>">(<?= $daysOverdue ?> days overdue)</span></p>
                </div>
            </div>
            <?php if ($pendingPromise): ?>
            <div class="col-span-6 glass-card p-6 rounded-3xl space-y-3">
                <h3 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Pending Promise</h3>
                <div class="text-xs font-semibold text-slate-800">
                    <p>Promise to pay logged for <strong><?= date('M j, Y', strtotime($pendingPromise['Promised_Date'])) ?></strong></p>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($step === 'confirm_screen'): ?>
            <div class="glass-card p-8 rounded-3xl space-y-5">
                <h3 class="font-bold text-base text-slate-950">Confirm Payment Details</h3>
                <p class="text-xs text-slate-700 leading-relaxed">
                    Record <strong>UGX <?= number_format($summaryData['amount'], 0) ?></strong> for <strong><?= htmlspecialchars($account['Customer_Name']) ?></strong>?<br>
                    Outstanding balance will transition from <strong>UGX <?= number_format($summaryData['balance_before'], 0) ?></strong> to <strong>UGX <?= number_format($summaryData['balance_after'], 0) ?></strong>.
                </p>
                <form method="POST" onsubmit="this.querySelector('button[type=submit]').disabled = true;" class="space-y-4">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="step" value="confirm">
                    <input type="hidden" name="amount" value="<?= htmlspecialchars($amount) ?>">
                    <input type="hidden" name="payment_date" value="<?= htmlspecialchars($paymentDate) ?>">
                    <input type="hidden" name="method" value="<?= htmlspecialchars($method) ?>">
                    <input type="hidden" name="reference" value="<?= htmlspecialchars($reference) ?>">
                    <input type="hidden" name="notes" value="<?= htmlspecialchars($notes) ?>">
                    <input type="hidden" name="new_due_date" value="<?= htmlspecialchars($newDueDate) ?>">
                    <input type="hidden" name="missed_instalments_after" value="<?= htmlspecialchars($missedInstalmentsAfter) ?>">
                    <?php if ($resolvePromise): ?>
                        <input type="hidden" name="resolve_promise" value="1">
                    <?php endif; ?>
                    <div class="flex space-x-3 pt-2">
                        <button type="submit" class="orange-gradient text-white px-6 py-3 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Confirm & Record</button>
                        <a href="record_payment.php?account_id=<?= $accountId ?>" class="glass-pill px-6 py-3 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm transition">Back to Edit</a>
                    </div>
                </form>
            </div>
        <?php else: ?>
            <div class="glass-card p-8 rounded-3xl space-y-6">
                <form method="POST" class="space-y-5">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="step" value="preview">

                    <div class="grid grid-cols-2 gap-6">
                        <div>
                            <label class="text-xs font-bold text-slate-700">Payment Amount (UGX) *</label>
                            <div class="flex space-x-2 mt-1">
                                <input type="number" step="1" min="1" max="<?= $account['Outstanding_Balance'] ?>" id="amount" name="amount" value="<?= htmlspecialchars($amount) ?>" required class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 outline-none shadow-inner font-bold">
                                <button type="button" class="glass-pill px-4 py-2.5 rounded-xl text-orange-600 font-bold text-xs hover:bg-white shadow-sm transition whitespace-nowrap" onclick="document.getElementById('amount').value = '<?= $account['Outstanding_Balance'] ?>'">Pay Full</button>
                            </div>
                        </div>
                        <div>
                            <label class="text-xs font-bold text-slate-700">Payment Date *</label>
                            <input type="date" id="payment_date" name="payment_date" max="<?= date('Y-m-d') ?>" min="<?= date('Y-m-d', strtotime('-90 days')) ?>" value="<?= htmlspecialchars($paymentDate ?: date('Y-m-d')) ?>" required class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-6">
                        <div>
                            <label class="text-xs font-bold text-slate-700">Payment Method *</label>
                            <select id="method" name="method" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                                <option value="cash" <?= $method === 'cash' ? 'selected' : '' ?>>Cash</option>
                                <option value="mobile_money" <?= $method === 'mobile_money' ? 'selected' : '' ?>>Mobile Money</option>
                                <option value="bank_transfer" <?= $method === 'bank_transfer' ? 'selected' : '' ?>>Bank Transfer</option>
                                <option value="other" <?= $method === 'other' ? 'selected' : '' ?>>Other</option>
                            </select>
                        </div>
                        <div>
                            <label class="text-xs font-bold text-slate-700">Reference / Transaction ID</label>
                            <input type="text" id="reference" name="reference" maxlength="100" value="<?= htmlspecialchars($reference) ?>" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner" placeholder="e.g. MOMO123456">
                        </div>
                    </div>

                    <div>
                        <label class="text-xs font-bold text-slate-700">Notes (Optional)</label>
                        <textarea id="notes" name="notes" rows="2" class="glass-pill w-full text-xs rounded-xl p-3 mt-1 outline-none shadow-inner" placeholder="Optional comments..."><?= htmlspecialchars($notes) ?></textarea>
                    </div>

                    <div class="glass-pill p-5 rounded-2xl space-y-4">
                        <h4 class="font-bold text-xs text-slate-950 uppercase tracking-wider">Update Account After Payment</h4>
                        <div class="grid grid-cols-2 gap-6">
                            <div>
                                <label class="text-xs font-bold text-slate-700">Next Due Date (Optional)</label>
                                <input type="date" id="new_due_date" name="new_due_date" value="<?= htmlspecialchars($newDueDate) ?>" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                            </div>
                            <div>
                                <label class="text-xs font-bold text-slate-700">Missed Instalments After Payment</label>
                                <input type="number" id="missed_instalments_after" name="missed_instalments_after" min="0" value="<?= htmlspecialchars($missedInstalmentsAfter) ?>" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner" placeholder="Leave blank to auto">
                            </div>
                        </div>
                    </div>

                    <?php if ($pendingPromise): ?>
                    <div>
                        <label class="text-xs font-bold text-slate-700 flex items-center space-x-2">
                            <input type="checkbox" name="resolve_promise" value="1" <?= $resolvePromise ? 'checked' : '' ?> class="rounded text-orange-600">
                            <span>Mark pending promise as fulfilled</span>
                        </label>
                    </div>
                    <?php endif; ?>

                    <div>
                        <button type="submit" class="orange-gradient text-white px-6 py-3 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Review Payment</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

    </div>

</body>
</html>
