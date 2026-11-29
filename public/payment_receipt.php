<?php
/**
 * Printable payment receipt with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/theme.php';

requireLogin();
requireCompanyScope();

$pdo    = getDbConnection($config);
$orgId  = $_SESSION['organization_id'];

$paymentId = $_GET['payment_id'] ?? '';
if (empty($paymentId)) {
    header('Location: payments.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT p.*, a.Account_ID, a.Outstanding_Balance,
           c.Full_Name as Customer_Name, c.Customer_ID,
           o.Organization_Name, u.Full_Name as Recorded_By_Name
    FROM payment p
    JOIN account a ON p.Account_ID = a.Account_ID
    JOIN customer c ON a.Customer_ID = c.Customer_ID
    JOIN organization o ON c.Organization_ID = o.Organization_ID
    LEFT JOIN `user` u ON p.Recorded_By = u.User_ID
    WHERE p.Payment_ID = ? AND c.Organization_ID = ?
");
$stmt->execute([$paymentId, $orgId]);
$payment = $stmt->fetch();

if (!$payment) {
    http_response_code(404);
    echo "Payment not found";
    exit;
}

$successNotice = isset($_GET['success']);
$receiptNo = strtoupper(substr($payment['Payment_ID'], 0, 8));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt #<?= $receiptNo ?> - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme('@media print {
            .no-print { display: none; }
            body { background: #fff; }
            .glass-card { border: none; box-shadow: none; background: #fff; }
        }'); ?>
</head>
<body class="min-h-screen p-6 flex flex-col items-center justify-center relative">

    <div class="no-print w-[600px] max-w-[90%] flex justify-between items-center mb-6">
        <a href="account_view.php?id=<?= $payment['Account_ID'] ?>" class="glass-pill px-5 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm transition">Back to Account</a>
        <button onclick="window.print()" class="orange-gradient text-white px-6 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Print Receipt</button>
    </div>

    <?php if ($successNotice): ?>
        <div class="no-print w-[600px] max-w-[90%] mb-4 glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs text-center">
            Payment successfully recorded!
        </div>
    <?php endif; ?>

    <div class="glass-card w-[600px] max-w-[90%] p-8 rounded-3xl relative overflow-hidden space-y-6 shadow-xl">
        <?php if ($payment['Status'] === 'voided'): ?>
            <div class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 text-7xl font-bold text-red-500/25 rotate-[-25deg] pointer-events-none border-4 border-red-500/25 px-6 py-2 rounded-2xl">VOIDED</div>
        <?php endif; ?>

        <div class="text-center border-b border-orange-200/60 pb-5 space-y-1">
            <h2 class="text-lg font-bold text-slate-950"><?= htmlspecialchars($payment['Organization_Name']) ?></h2>
            <p class="text-xs text-orange-600 font-medium">Official Payment Receipt</p>
            <h3 class="text-xl font-bold text-slate-900 pt-1">Receipt #: <?= $receiptNo ?></h3>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs font-semibold text-slate-800 cora-data-table">
                <tbody class="divide-y divide-orange-100">
                    <tr>
                        <td class="py-3 text-orange-600 font-bold w-1/3">Date</td>
                        <td class="py-3 font-medium text-slate-950"><?= date('M j, Y H:i', strtotime($payment['Created_At'] ?? $payment['Date'] ?? 'now')) ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Client Name</td>
                        <td class="py-3 font-bold text-slate-950"><?= htmlspecialchars($payment['Customer_Name']) ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Loan Reference</td>
                        <td class="py-3 font-mono text-slate-950"><?= substr($payment['Account_ID'], 0, 8) ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Amount Paid</td>
                        <td class="py-3 font-bold text-sm text-emerald-600">UGX <?= number_format($payment['Amount'], 0) ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Payment Method</td>
                        <td class="py-3 font-medium text-slate-950"><?= ucwords(str_replace('_', ' ', $payment['Method'] ?? 'cash')) ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Reference / TxID</td>
                        <td class="py-3 font-mono text-slate-950"><?= htmlspecialchars($payment['Reference'] ?? '—') ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Recorded By</td>
                        <td class="py-3 font-medium text-slate-950"><?= htmlspecialchars($payment['Recorded_By_Name'] ?? 'System') ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Outstanding Balance</td>
                        <td class="py-3 font-bold text-slate-950">UGX <?= number_format($payment['Outstanding_Balance'], 0) ?></td>
                    </tr>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Status</td>
                        <td class="py-3">
                            <span class="px-3 py-1 rounded-full font-bold text-[10px] <?= $payment['Status'] === 'voided' ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700' ?>">
                                <?= ucfirst($payment['Status']) ?>
                            </span>
                        </td>
                    </tr>
                    <?php if ($payment['Status'] === 'voided'): ?>
                    <tr>
                        <td class="py-3 text-orange-600 font-bold">Void Reason</td>
                        <td class="py-3 text-red-600 font-bold"><?= htmlspecialchars($payment['Void_Reason']) ?></td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="text-center text-[10px] text-slate-500 font-medium border-t border-orange-200/60 pt-4">
            Thank you for your payment. Powered by CORA.
        </div>
    </div>

</body>
</html>
