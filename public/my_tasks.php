<?php
/**
 * Officer workspace — the tasks assigned to me.
 *
 * Start a task, log the contact attempt, then complete it. Completing a task
 * without any recorded interaction requires an explanatory note (enforced in
 * includes/tasks.php).
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks.php';
require_once __DIR__ . '/../includes/risk_events.php';
require_once __DIR__ . '/../includes/activity.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/theme.php';

requireLogin();
requireCompanyScope();

$pdo      = getDbConnection($config);
$orgId    = currentOrganizationId();
$userId   = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

touchLastSeen($pdo, $userId);

$error   = '';
$success = '';

const ATTEMPT_OUTCOMES = [
    'reached'             => 'Reached customer',
    'promise_given'       => 'Promise to pay given',
    'no_answer'           => 'No answer (counts as failure)',
    'phone_disconnected'  => 'Phone disconnected (failure)',
    'address_not_found'   => 'Address not found (failure)',
    'refused_contact'     => 'Refused contact (failure)',
    'promised_then_blocked' => 'Promised then blocked (failure)',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid request token. Please reload.';
    } else {
        $action = $_POST['action'] ?? '';
        $taskId = $_POST['task_id'] ?? '';

        try {
            if ($action === 'start_task') {
                startTask($pdo, $taskId, $userId);
                $success = 'Task started. You are now marked busy.';
            } elseif ($action === 'complete_task') {
                completeTask($pdo, $taskId, $userId, $_POST['note'] ?? '');
                $success = 'Task completed.';
            } elseif ($action === 'log_attempt') {
                // Only the task owner may log against the task's account.
                $stmt = $pdo->prepare("
                    SELECT t.Account_ID FROM task_assignment t
                    WHERE t.Task_ID = ? AND t.Officer_ID = ? AND t.Organization_ID = ?
                ");
                $stmt->execute([$taskId, $userId, $orgId]);
                $accountId = $stmt->fetchColumn();

                $outcome = $_POST['outcome'] ?? '';
                $channel = $_POST['channel'] ?? 'phone';
                if (!$accountId) {
                    $error = 'Task not found.';
                } elseif (!array_key_exists($outcome, ATTEMPT_OUTCOMES)) {
                    $error = 'Choose a valid outcome.';
                } elseif (!in_array($channel, ['phone', 'sms', 'visit', 'whatsapp'], true)) {
                    $error = 'Choose a valid channel.';
                } else {
                    $ins = $pdo->prepare("
                        INSERT INTO COLLECTION_ATTEMPT
                            (Attempt_ID, Organization_ID, Account_ID, Officer_ID, Channel, Outcome)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $ins->execute([generateUUID(), $orgId, $accountId, $userId, $channel, $outcome]);

                    logActivity($pdo, $orgId, $userId, $accountId, 'attempt_logged', json_encode([
                        'channel' => $channel, 'outcome' => $outcome,
                    ]));

                    handleAccountEvent($pdo, $accountId, $orgId, 'attempt_logged', $userId);
                    $success = 'Contact attempt recorded.';
                }
            }
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}

$searchMyTasks = coraSearchTerm();

// My active tasks, highest priority first.
$stmt = $pdo->prepare("
    SELECT t.*, a.Outstanding_Balance, a.Due_Date,
           c.Full_Name AS Customer_Name, c.Phone, a.Account_ID,
           GREATEST(0, DATEDIFF(CURRENT_DATE, a.Due_Date)) AS days_overdue
    FROM task_assignment t
    JOIN account a ON t.Account_ID = a.Account_ID
    JOIN customer c ON a.Customer_ID = c.Customer_ID
    WHERE t.Officer_ID = ? AND t.Organization_ID = ? AND t.Status IN ('open', 'in_progress')
    " . ($searchMyTasks !== '' ? " AND (c.Full_Name LIKE ? OR c.Phone LIKE ?)" : "") . "
    ORDER BY
        CASE t.Priority_At_Assignment
            WHEN 'Critical' THEN 1 WHEN 'High' THEN 2 WHEN 'Medium' THEN 3 ELSE 4
        END,
        t.Score_At_Assignment DESC
");
$paramsMyTasks = [$userId, $orgId];
if ($searchMyTasks !== '') {
    $likeMyTasks = coraSearchLike($searchMyTasks);
    $paramsMyTasks[] = $likeMyTasks;
    $paramsMyTasks[] = $likeMyTasks;
}
$stmt->execute($paramsMyTasks);
$tasks = $stmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT t.*, c.Full_Name AS Customer_Name, t.Account_ID
    FROM task_assignment t
    JOIN account a ON t.Account_ID = a.Account_ID
    JOIN customer c ON a.Customer_ID = c.Customer_ID
    WHERE t.Officer_ID = ? AND t.Organization_ID = ? AND t.Status = 'completed'
    ORDER BY t.Completed_At DESC
    LIMIT 10
");
$stmt->execute([$userId, $orgId]);
$completed = $stmt->fetchAll();

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Tasks - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-start justify-center relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="glass-card p-6 rounded-3xl flex justify-between items-center flex-wrap gap-3">
            <div>
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight">My Tasks</h1>
                <p class="text-xs text-orange-600 font-medium mt-1">Work the queue: start a task, record what happened, then complete it.</p>
            </div>
            <div class="flex items-center gap-3 flex-wrap">
                <?php renderTableSearch($searchMyTasks, [], 'Search client or phone…'); ?>
                <span class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700"><?= count($tasks) ?> active</span>
                <?php if (currentRole() !== ROLE_SUPER_ADMIN): ?>
                <span class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-600 inline-flex items-center gap-2">
                    <span class="cora-availability-dot is-available" aria-hidden="true"></span>
                    Available — you are signed in
                </span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($success): ?><div class="glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if (empty($tasks)): ?>
            <div class="glass-card p-10 rounded-3xl text-center text-slate-500 font-semibold text-sm">
                No active tasks. A company admin assigns accounts from the Task Board.
            </div>
        <?php endif; ?>

        <?php foreach ($tasks as $t):
            $pColor = match ($t['Priority_At_Assignment']) {
                'Critical' => 'bg-red-100 text-red-700',
                'High'     => 'bg-orange-100 text-orange-700',
                'Medium'   => 'bg-amber-100 text-amber-700',
                default    => 'bg-sky-100 text-sky-700',
            };
            $isInProgress = $t['Status'] === 'in_progress';
        ?>
        <div class="glass-card p-6 rounded-3xl space-y-4">
            <div class="flex justify-between items-start flex-wrap gap-3">
                <div>
                    <div class="flex items-center space-x-3">
                        <h2 class="font-bold text-base text-slate-950"><?= htmlspecialchars($t['Customer_Name']) ?></h2>
                        <span class="px-3 py-1 rounded-full text-[10px] font-bold <?= $pColor ?>"><?= htmlspecialchars((string)$t['Priority_At_Assignment']) ?></span>
                        <span class="px-3 py-1 rounded-full text-[10px] font-bold <?= $isInProgress ? 'bg-blue-100 text-blue-700' : 'bg-slate-100 text-slate-600' ?>"><?= htmlspecialchars(str_replace('_', ' ', $t['Status'])) ?></span>
                    </div>
                    <p class="text-xs text-slate-600 font-semibold mt-1">
                        <?= htmlspecialchars($t['Phone']) ?> · UGX <?= number_format((float)$t['Outstanding_Balance'], 0) ?> outstanding ·
                        <?= (int)$t['days_overdue'] ?> days overdue · score <?= (int)$t['Score_At_Assignment'] ?>
                    </p>
                    <p class="text-[11px] text-slate-500 mt-1">Assigned <?= date('d M H:i', strtotime($t['Assigned_At'])) ?></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="account_view.php?id=<?= urlencode($t['Account_ID']) ?>" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">Open account</a>
                    <a href="contact_account.php?id=<?= urlencode($t['Account_ID']) ?>" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-orange-600 hover:bg-white">Send SMS</a>
                    <a href="record_payment.php?account_id=<?= urlencode($t['Account_ID']) ?>" class="orange-gradient text-white px-4 py-2 rounded-xl text-xs font-bold shadow-md">Record payment</a>
                    <?php if (!$isInProgress): ?>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="start_task">
                            <input type="hidden" name="task_id" value="<?= htmlspecialchars($t['Task_ID']) ?>">
                            <button type="submit" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">Start</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <div class="grid grid-cols-12 gap-4">
                <form method="POST" class="col-span-6 glass-pill p-4 rounded-2xl grid grid-cols-3 gap-3 items-end">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="log_attempt">
                    <input type="hidden" name="task_id" value="<?= htmlspecialchars($t['Task_ID']) ?>">
                    <div>
                        <label class="text-[10px] font-bold text-slate-700">Channel</label>
                        <select name="channel" class="w-full text-xs rounded-lg px-2 py-2 mt-1 border border-orange-200 outline-none bg-white">
                            <option value="phone">Phone call</option>
                            <option value="sms">SMS</option>
                            <option value="whatsapp">WhatsApp</option>
                            <option value="visit">Visit</option>
                        </select>
                    </div>
                    <div>
                        <label class="text-[10px] font-bold text-slate-700">Outcome</label>
                        <select name="outcome" class="w-full text-xs rounded-lg px-2 py-2 mt-1 border border-orange-200 outline-none bg-white">
                            <?php foreach (ATTEMPT_OUTCOMES as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="glass-pill px-3 py-2 rounded-lg text-xs font-bold text-orange-600 hover:bg-white border border-orange-200">Log attempt</button>
                </form>

                <form method="POST" class="col-span-6 glass-pill p-4 rounded-2xl space-y-2">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="complete_task">
                    <input type="hidden" name="task_id" value="<?= htmlspecialchars($t['Task_ID']) ?>">
                    <label class="text-[10px] font-bold text-slate-700">Completion note (required if no interaction was recorded)</label>
                    <div class="flex space-x-2">
                        <input type="text" name="note" maxlength="500" placeholder="What happened on this account?"
                               class="w-full text-xs rounded-lg px-3 py-2 border border-orange-200 outline-none bg-white">
                        <button type="submit" class="orange-gradient text-white px-4 py-2 rounded-lg text-xs font-bold shadow-md whitespace-nowrap">Complete</button>
                    </div>
                </form>
            </div>
        </div>
        <?php endforeach; ?>

        <?php if (!empty($completed)): ?>
        <div class="glass-card p-6 rounded-3xl space-y-4">
            <h2 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Recently completed</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                            <th class="pb-3">Customer</th>
                            <th class="pb-3">Priority</th>
                            <th class="pb-3">Completed</th>
                            <th class="pb-3">Note</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($completed as $c): ?>
                        <tr>
                            <td class="py-3"><?= htmlspecialchars($c['Customer_Name']) ?></td>
                            <td><?= htmlspecialchars((string)$c['Priority_At_Assignment']) ?></td>
                            <td><?= $c['Completed_At'] ? date('d M Y H:i', strtotime($c['Completed_At'])) : '—' ?></td>
                            <td><?= htmlspecialchars((string)($c['Completion_Note'] ?? '')) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

    </div>

</body>
</html>
