<?php
/**
 * Account detail page with risk score breakdown and promise-to-pay management with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/risk_inputs.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/risk_engine.php';
require_once __DIR__ . '/../includes/risk_save.php';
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

$accountId = $_GET['id'] ?? '';
if (empty($accountId)) {
    header('Location: accounts.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT a.*, c.Customer_ID, c.Full_Name as Customer_Name, c.Phone
    FROM ACCOUNT a
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    WHERE a.Account_ID = ? AND c.Organization_ID = ?
");
$stmt->execute([$accountId, $orgId]);
$account = $stmt->fetch();

if (!$account) {
    http_response_code(404);
    echo "Account not found";
    exit;
}

// Officers may open any account in their own company (e.g. from Ranked Accounts),
// but they can only act on accounts assigned to them: open, in progress, or
// completed within the last 7 days. Everyone else is read-only until assigned.
$canWork    = in_array($userRole, ADMIN_ROLES, true)
    || canAccessAccount($pdo, $userId, $userRole, $accountId, $orgId);
$isReadOnly = ($userRole === ROLE_OFFICER && !$canWork);

$success = null;
$error   = null;
$promiseBanner = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if ($isReadOnly) {
        $error = 'This account is not assigned to you. Read-only view — actions unlock once an administrator assigns it.';
    } elseif (!csrfValidateToken($token)) {
        $error = 'Invalid CSRF token. Please reload and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'recalculate') {
            try {
                $diff = rescoreAccount($pdo, $accountId, $orgId);
                $success = "Account scored: {$diff['new_score']}/100 – {$diff['new_priority']}";
            } catch (Exception $e) {
                $error = 'Error: ' . $e->getMessage();
            }
        } elseif ($action === 'record_promise') {
            $rawDate = trim($_POST['promised_date'] ?? '');
            $note    = substr(trim($_POST['note'] ?? ''), 0, 255);

            $dateObj = DateTime::createFromFormat('Y-m-d', $rawDate);
            $today   = new DateTime('today');
            $maxDate = (new DateTime('today'))->modify('+90 days');

            if (!$dateObj || $dateObj->format('Y-m-d') !== $rawDate) {
                $error = 'Please enter a valid date.';
            } elseif ($dateObj < $today) {
                $error = 'Promised date must be today or later.';
            } elseif ($dateObj > $maxDate) {
                $error = 'Promised date cannot be more than 90 days ahead.';
            } else {
                $chk = $pdo->prepare("
                    SELECT Promise_ID FROM PROMISE_TO_PAY
                    WHERE Account_ID = ? AND Status = 'pending'
                    LIMIT 1
                ");
                $chk->execute([$accountId]);
                if ($chk->fetch()) {
                    $error = 'This account already has a pending promise to pay.';
                } else {
                    $ins = $pdo->prepare("
                        INSERT INTO PROMISE_TO_PAY
                            (Account_ID, Promised_Date, Status, Recorded_By, Notes)
                        VALUES (?, ?, 'pending', ?, ?)
                    ");
                    $ins->execute([$accountId, $rawDate, $userId, $note ?: null]);

                    $log = $pdo->prepare("
                        INSERT INTO ACTIVITY_LOG
                            (Organization_ID, User_ID, Account_ID, Action, Description)
                        VALUES (?, ?, ?, 'promise_recorded', ?)
                    ");
                    $log->execute([
                        $orgId, $userId, $accountId,
                        json_encode(['promised_date' => $rawDate, 'note' => $note]),
                    ]);

                    $success = "Promise recorded for " . date('d M Y', strtotime($rawDate)) . ".";
                }
            }
        }

        if ($action === 'resolve_promise') {
            $promiseId  = $_POST['promise_id'] ?? '';
            $resolution = $_POST['resolution'] ?? '';

            if (!in_array($resolution, ['fulfilled', 'broken'], true) || empty($promiseId)) {
                $error = 'Invalid request.';
            } else {
                $upd = $pdo->prepare("
                    UPDATE promise_to_pay
                    SET Status = ?, Resolved_At = NOW()
                    WHERE Promise_ID = ? AND Account_ID = ? AND Status = 'pending'
                ");
                $upd->execute([$resolution, $promiseId, $accountId]);

                if ($upd->rowCount() === 0) {
                    $error = 'That promise is no longer pending.';
                } else {
                    if ($resolution === 'broken') {
                        $evt = handleAccountEvent($pdo, $accountId, $orgId, 'promise_broken', $userId);
                        if (!empty($evt['error'])) {
                            $error = 'Promise saved, but score update failed: ' . $evt['error'];
                        } elseif ($evt['rescored'] && $evt['saved']) {
                             $promiseBanner = [
                                'type' => 'warning',
                                'msg'  => "Promise marked broken. Score changed from "
                                          . "{$evt['old_score']} ({$evt['old_priority']}) "
                                          . "to {$evt['new_score']} ({$evt['new_priority']}).",
                            ];
                        }
                    } else {
                        handleAccountEvent($pdo, $accountId, $orgId, 'promise_fulfilled', $userId);
                        $success = "Promise marked fulfilled.";
                    }
                }
            }
        }
    }
}

$csrfToken = csrfGenerateToken();

$stmt = $pdo->prepare("
    SELECT * FROM RISK_SCORE
    WHERE Account_ID = ?
    ORDER BY Calculation_Date DESC, RiskScore_ID DESC
    LIMIT 1
");
$stmt->execute([$accountId]);
$latestScore = $stmt->fetch();

$stmt = $pdo->prepare("
    SELECT * FROM RISK_SCORE
    WHERE Account_ID = ?
    ORDER BY Calculation_Date DESC, RiskScore_ID DESC
");
$stmt->execute([$accountId]);
$scoreHistory = $stmt->fetchAll();

$breakdown = null;
$weightsUsedNote = null;
if ($latestScore) {
    if (!empty($latestScore['weights_snapshot'])) {
        $weights = json_decode($latestScore['weights_snapshot'], true);
    } else {
        $weights = getOrganizationWeights($pdo, $orgId);
        $weightsUsedNote = "Note: Weights snapshot missing; showing current organization weights.";
    }

    $inputs  = getAccountRiskInputs($pdo, $accountId, $orgId);
    if (!empty($inputs)) {
        $result    = calculateRiskScore($inputs, $weights);
        $breakdown = $result['breakdown'] ?? [];
    }
}

$stmt = $pdo->prepare("
    SELECT p.*, u.Full_Name AS Recorded_By_Name
    FROM PROMISE_TO_PAY p
    LEFT JOIN `USER` u ON u.User_ID = p.Recorded_By
    WHERE p.Account_ID = ?
    ORDER BY p.Created_At DESC
");
$stmt->execute([$accountId]);
$promises = $stmt->fetchAll();

$pendingPromise = null;
foreach ($promises as $p) {
    if ($p['Status'] === 'pending') {
        $pendingPromise = $p;
        break;
    }
}

$dueDate    = new DateTime($account['Due_Date']);
$now        = new DateTime();
$daysOverdue = $dueDate > $now ? 0 : $dueDate->diff($now)->days;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account Details - CORA</title>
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
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Account Reference: <?= substr($accountId, 0, 8) ?></h1>
                <p class="text-xs text-orange-600 font-medium mt-1">Loan portfolio details, risk scoring breakdown & commitments</p>
            </div>
            <a href="accounts.php" class="glass-pill px-5 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm transition">Back to Accounts</a>
        </div>

        <?php if ($promiseBanner): ?>
            <div class="glass-card p-4 rounded-2xl text-amber-700 bg-amber-50 font-bold text-xs"><?= htmlspecialchars($promiseBanner['msg']) ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($isReadOnly): ?>
            <div class="glass-card p-4 rounded-2xl bg-amber-50 text-amber-800 font-bold text-xs">
                Read-only view: this account is not assigned to you. Contact, payment and promise actions unlock once an administrator assigns it.
            </div>
        <?php endif; ?>

        <!-- Details Grid -->
        <div class="grid grid-cols-12 gap-6">
            <!-- Client Info -->
            <div class="col-span-6 glass-card p-6 rounded-3xl space-y-4">
                <h3 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Client Information</h3>
                <div class="space-y-2 text-xs font-semibold text-slate-800">
                    <p><strong>Name:</strong> <a href="customer_view.php?id=<?= $account['Customer_ID'] ?>" class="text-orange-600 hover:underline"><?= htmlspecialchars($account['Customer_Name']) ?></a></p>
                    <p><strong>Phone:</strong> <?= htmlspecialchars($account['Phone']) ?></p>
                </div>
                <?php if (!$isReadOnly): ?>
                <div class="pt-2">
                    <a href="contact_account.php?id=<?= $accountId ?>" class="glass-pill px-4 py-2.5 rounded-xl text-orange-600 font-bold text-xs hover:bg-white shadow-sm transition inline-block">Send SMS Reminder</a>
                </div>
                <?php endif; ?>
            </div>

            <!-- Loan Info -->
            <div class="col-span-6 glass-card p-6 rounded-3xl space-y-4">
                <h3 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Loan Summary</h3>
                <div class="space-y-2 text-xs font-semibold text-slate-800">
                    <p><strong>Outstanding Balance:</strong> UGX <?= number_format($account['Outstanding_Balance'], 0) ?></p>
                    <p><strong>Due Date:</strong> <?= date('M j, Y', strtotime($account['Due_Date'])) ?></p>
                    <p><strong>Days Overdue:</strong> <span class="<?= $daysOverdue > 0 ? 'text-red-600 font-bold' : '' ?>"><?= $daysOverdue ?> days</span></p>
                    <?php
                    $brokenImported = (int)($account['Imported_Broken_Promises'] ?? 0);
                    $failedImported = (int)($account['Imported_Failed_Attempts'] ?? 0);
                    $brokenTotal = (int)($inputs['broken_promises'] ?? $brokenImported);
                    $failedTotal = (int)($inputs['failed_attempts'] ?? $failedImported);
                    ?>
                    <?php if ($brokenTotal > 0): ?>
                        <p><strong>Broken promises:</strong> <?= $brokenTotal ?>
                            <?php if ($brokenImported > 0): ?>
                                <span class="text-[10px] font-medium text-slate-500">(includes <?= $brokenImported ?> from before CORA)</span>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <?php if ($failedTotal > 0): ?>
                        <p><strong>Failed contact attempts:</strong> <?= $failedTotal ?>
                            <?php if ($failedImported > 0): ?>
                                <span class="text-[10px] font-medium text-slate-500">(includes <?= $failedImported ?> from before CORA)</span>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                </div>
                <?php if ((float)$account['Outstanding_Balance'] > 0 && !$isReadOnly): ?>
                    <div class="pt-2">
                        <a href="record_payment.php?account_id=<?= $accountId ?>" class="orange-gradient text-white px-5 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition inline-block">Record Payment</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Risk Score Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <div class="flex justify-between items-center border-b border-orange-200/60 pb-3">
                <h3 class="font-bold text-base text-slate-950">Current Risk Score</h3>
                <?php if (!$isReadOnly): ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="recalculate">
                    <button type="submit" class="orange-gradient text-white px-4 py-2 rounded-xl text-xs font-bold shadow-md hover:opacity-95 transition">Recalculate Score</button>
                </form>
                <?php endif; ?>
            </div>

            <?php if ($latestScore):
                $scoreVal = $latestScore['score'] ?? $latestScore['Score'] ?? 0;
                $priorityVal = $latestScore['priority_level'] ?? $latestScore['Priority_Level'] ?? 'Low';
                $calcDate = $latestScore['calculation_date'] ?? $latestScore['Calculation_Date'] ?? 'now';
            ?>
            <div class="flex items-center space-x-6 py-2">
                <div class="text-3xl font-bold text-slate-950"><?= $scoreVal ?>/100</div>
                <div>
                    <?php
                    $pColor = match($priorityVal) {
                        'Critical' => 'bg-red-100 text-red-700',
                        'High' => 'bg-orange-100 text-orange-700',
                        'Medium' => 'bg-amber-100 text-amber-700',
                        default => 'bg-sky-100 text-sky-700'
                    };
                    ?>
                    <span class="px-3.5 py-1 rounded-full font-bold text-xs <?= $pColor ?>"><?= $priorityVal ?> Priority</span>
                    <span class="block text-[10px] text-slate-500 mt-1">Calculated: <?= date('M j, Y H:i', strtotime($calcDate)) ?></span>
                </div>
            </div>

            <?php if ($breakdown): ?>
                <?php if ($weightsUsedNote): ?>
                    <div class="text-xs text-amber-700 bg-amber-50 p-3 rounded-xl font-semibold"><?= htmlspecialchars($weightsUsedNote) ?></div>
                <?php endif; ?>
                <div class="overflow-x-auto pt-1">
                    <table class="w-full text-left border-collapse cora-data-table">
                        <thead>
                            <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                                <th class="pb-3">Parameter</th>
                                <th class="pb-3">Normalised</th>
                                <th class="pb-3">Weight</th>
                                <th class="pb-3 text-right">Points</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                            <?php foreach ($breakdown as $param => $data): ?>
                            <tr>
                                <td class="py-3 font-bold text-slate-950"><?= htmlspecialchars(str_replace('_', ' ', $param)) ?></td>
                                <td><?= $data['normalized'] ?>%</td>
                                <td><?= $data['weight'] ?>%</td>
                                <td class="text-right font-bold"><?= $data['contribution'] ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php else: ?>
                <div class="text-center py-6 text-slate-500 font-medium">This account has not been scored yet. Click "Recalculate Score".</div>
            <?php endif; ?>
        </div>

        <!-- Promises to Pay Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <h3 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Promises to Pay</h3>

            <?php if ($pendingPromise): ?>
                <div class="glass-pill p-4 rounded-2xl space-y-3 bg-orange-50/50">
                    <div class="text-xs font-bold text-slate-900">
                        Pending promise for <strong><?= date('d M Y', strtotime($pendingPromise['Promised_Date'])) ?></strong>.
                        <?php if ($pendingPromise['Notes']): ?>
                            <span class="block text-slate-600 font-normal mt-0.5">Note: <?= htmlspecialchars($pendingPromise['Notes']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!$isReadOnly): ?>
                    <div class="flex space-x-3">
                        <form method="POST" onsubmit="return confirm('Mark as fulfilled?')">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="resolve_promise">
                            <input type="hidden" name="promise_id" value="<?= htmlspecialchars($pendingPromise['Promise_ID']) ?>">
                            <input type="hidden" name="resolution" value="fulfilled">
                            <button type="submit" class="orange-gradient text-white px-4 py-2 rounded-xl text-xs font-bold shadow-md hover:opacity-95 transition">Mark Fulfilled</button>
                        </form>
                        <form method="POST" onsubmit="return confirm('Mark as broken? The account will be rescored.')">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="resolve_promise">
                            <input type="hidden" name="promise_id" value="<?= htmlspecialchars($pendingPromise['Promise_ID']) ?>">
                            <input type="hidden" name="resolution" value="broken">
                            <button type="submit" class="glass-pill px-4 py-2 rounded-xl text-red-600 font-bold text-xs hover:bg-white shadow-sm transition">Mark Broken</button>
                        </form>
                    </div>
                    <?php else: ?>
                    <p class="text-[11px] font-semibold text-slate-500">Awaiting resolution by the assigned officer.</p>
                    <?php endif; ?>
                </div>
            <?php elseif (!$isReadOnly): ?>
                <form method="POST" class="grid grid-cols-3 gap-4 items-end">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="record_promise">
                    <div>
                        <label class="text-xs font-bold text-slate-700">Promised Date</label>
                        <input type="date" name="promised_date" min="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d', strtotime('+90 days')) ?>" value="<?= htmlspecialchars($_POST['promised_date'] ?? '') ?>" required class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                    </div>
                    <div>
                        <label class="text-xs font-bold text-slate-700">Note (Optional)</label>
                        <input type="text" name="note" maxlength="255" value="<?= htmlspecialchars($_POST['note'] ?? '') ?>" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner" placeholder="Commitment details...">
                    </div>
                    <div>
                        <button type="submit" class="orange-gradient text-white w-full py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Record Promise</button>
                    </div>
                </form>
            <?php endif; ?>

            <?php if (!empty($promises)): ?>
            <div class="overflow-x-auto pt-2">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                            <th class="pb-3">Promised Date</th>
                            <th class="pb-3">Status</th>
                            <th class="pb-3">Recorded By</th>
                            <th class="pb-3">Resolved At</th>
                            <th class="pb-3">Note</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($promises as $p): ?>
                        <tr>
                            <td class="py-3.5"><?= date('d M Y', strtotime($p['Promised_Date'])) ?></td>
                            <td>
                                <?php
                                $statusClass = match($p['Status']) {
                                    'fulfilled' => 'bg-emerald-100 text-emerald-700',
                                    'broken' => 'bg-red-100 text-red-700',
                                    default => 'bg-orange-100 text-orange-700'
                                };
                                ?>
                                <span class="px-3 py-1 rounded-full font-bold text-[10px] <?= $statusClass ?>"><?= ucfirst($p['Status']) ?></span>
                            </td>
                            <td><?= htmlspecialchars($p['Recorded_By_Name'] ?? '—') ?></td>
                            <td><?= $p['Resolved_At'] ? date('d M Y H:i', strtotime($p['Resolved_At'])) : '—' ?></td>
                            <td><?= htmlspecialchars($p['Notes'] ?? '') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

    </div>

</body>
</html>
