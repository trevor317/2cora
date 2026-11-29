<?php
/**
 * Send SMS message to account customer with prefilled scenario templates with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/messaging.php';
require_once __DIR__ . '/../includes/tasks.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/sms_receipt.php';

requireLogin();
requireCompanyScope();

$pdo    = getDbConnection($config);
$orgId  = $_SESSION['organization_id'];
$userId = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

$accountId = $_GET['id'] ?? '';
if (empty($accountId)) {
    header('Location: accounts.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT a.*, c.Full_Name as Customer_Name, c.Phone
    FROM account a
    JOIN customer c ON a.customer_id = c.customer_id
    WHERE a.account_id = ? AND c.organization_id = ?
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

$dueDate = new DateTime($account['Due_Date']);
$now = new DateTime();
$daysOverdue = $dueDate > $now ? 0 : $dueDate->diff($now)->days;
$balance = number_format($account['Outstanding_Balance'], 0, '.', ',');

if ($daysOverdue === 0) {
    $prefilledMessage = "Dear {$account['Customer_Name']}, your loan payment of UGX {$balance} is due on " . date('d M Y', strtotime($account['Due_Date'])) . ". Please clear to maintain a good standing. Thank you.";
} elseif ($daysOverdue <= 7) {
    $prefilledMessage = "Dear {$account['Customer_Name']}, your loan payment of UGX {$balance} is now {$daysOverdue} days overdue. Please make a payment today to avoid escalation. Thank you.";
} else {
    $prefilledMessage = "URGENT: Dear {$account['Customer_Name']}, your account is now {$daysOverdue} days overdue with an outstanding balance of UGX {$balance}. Immediate action is required. Contact us now.";
}

$error = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!csrfValidateToken($token)) {
        $error = 'Invalid CSRF token.';
    } else {
        $messageBody = trim($_POST['message'] ?? '');
        if (empty($messageBody)) {
            $error = 'Message content cannot be empty.';
        } else {
            $res = sendSms($pdo, $accountId, $account['Phone'], $messageBody, $userId);
            if (!empty($res['success'])) {
                // Post/redirect/get: a refresh must not send the same text twice,
                // and the confirmation rides on the next page view.
                coraSmsReceiptStore(
                    (string)$account['Customer_Name'],
                    (string)$account['Phone'],
                    $messageBody,
                    (int)($res['segments'] ?? 1),
                    coraMessagingIsSimulated()
                );
                header('Location: contact_account.php?id=' . urlencode($accountId) . '&sent=1');
                exit;
            }

            $error = 'Failed to send SMS: ' . ($res['error'] ?? 'unknown error');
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
    <title>Send SMS - Account <?= substr($accountId, 0, 8) ?></title>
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
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Send SMS to <?= htmlspecialchars($account['Customer_Name']) ?></h1>
                <p class="text-xs text-orange-600 font-medium mt-1">Direct communication & scenario messaging gateway</p>
            </div>
            <a href="account_view.php?id=<?= $accountId ?>" class="glass-pill px-5 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm transition">Back to Account</a>
        </div>

        <?php if ($error): ?><div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- Form Card -->
        <div class="glass-card p-8 rounded-3xl space-y-6 max-w-xl mx-auto">
            <div class="text-xs font-semibold text-slate-700">
                <p><strong>Phone:</strong> <?= htmlspecialchars($account['Phone']) ?> | <strong>Days Overdue:</strong> <?= $daysOverdue ?> days</p>
            </div>

            <form method="POST" class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <div>
                    <label class="text-xs font-bold text-slate-700">Pre-written Scenario Message (Editable)</label>
                    <textarea name="message" rows="5" required class="glass-pill w-full text-xs rounded-xl p-3 mt-1 outline-none shadow-inner font-semibold text-slate-900"><?= htmlspecialchars($prefilledMessage) ?></textarea>
                </div>
                <div>
                    <button type="submit" id="coraSendSms" class="orange-gradient text-white w-full py-3 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition disabled:opacity-70">Send SMS</button>
                </div>
            </form>
        </div>

    </div>

    <?php renderSmsSentModal(); ?>

    <script>
    (function () {
        var form = document.querySelector('form');
        var btn  = document.getElementById('coraSendSms');
        if (!form || !btn) { return; }
        form.addEventListener('submit', function () {
            btn.disabled = true;
            btn.textContent = 'Sending…';
        });
    })();
    </script>

</body>
</html>
