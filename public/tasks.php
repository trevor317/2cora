<?php
/**
 * Task Board — company admins see the distribution pool, officer workload, and
 * can distribute, reassign or release collection tasks.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/theme.php';

requireRole(ROLE_ADMIN);
requireCompanyScope();

$pdo      = getDbConnection($config);
$orgId    = currentOrganizationId();
$userId   = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

touchLastSeen($pdo, $userId);

$error   = '';
$success = '';
$prioOptions = ['Critical', 'High', 'Medium', 'Low'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid request token. Please reload.';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            if ($action === 'distribute') {
                $priorities = array_values(array_intersect($prioOptions, (array)($_POST['priorities'] ?? [])));
                if (empty($priorities)) {
                    $error = 'Select at least one priority band to distribute.';
                } else {
                    $res = distributeTasks($pdo, $orgId, $userId, ['priorities' => $priorities]);
                    $assigned = array_sum(array_map('count', $res['assignments']));
                    $success = "Distributed $assigned task(s). "
                        . "{$res['leftover_count']} account(s) left over (officer caps reached).";
                }
            } elseif ($action === 'reassign') {
                reassignTask($pdo, $_POST['task_id'] ?? '', $_POST['officer_id'] ?? '', $orgId, $userId, $_POST['reason'] ?? '');
                $success = 'Task reassigned.';
            } elseif ($action === 'release_officer') {
                $count = releaseTasks($pdo, $_POST['officer_id'] ?? '', $orgId, $userId, $_POST['reason'] ?? '');
                $success = "Released $count open task(s) back to the pool.";
            }
        } catch (Exception $e) {
            $error = $e->getMessage();
        }
    }
}

releaseStaleOfficers($pdo, $orgId);

$officers = getOfficerLoads($pdo, $orgId);

// Preview the pool for the default bands unless the user picked some.
$previewPriorities = array_values(array_intersect(
    $prioOptions,
    (array)($_GET['priorities'] ?? DEFAULT_DISTRIBUTE_PRIORITIES)
));
if (empty($previewPriorities)) {
    $previewPriorities = DEFAULT_DISTRIBUTE_PRIORITIES;
}
$poolData = getAssignmentPool($pdo, $orgId, $previewPriorities);
$pool = $poolData['pool'];

$searchTasks = coraSearchTerm();
$stmt = $pdo->prepare("
    SELECT t.*, c.Full_Name AS Customer_Name, u.Full_Name AS Officer_Name, a.Account_ID
    FROM task_assignment t
    JOIN account a ON t.Account_ID = a.Account_ID
    JOIN customer c ON a.Customer_ID = c.Customer_ID
    JOIN `user` u ON t.Officer_ID = u.User_ID
    WHERE t.Organization_ID = ? AND t.Status IN ('open', 'in_progress')
    " . ($searchTasks !== '' ? " AND (c.Full_Name LIKE ? OR u.Full_Name LIKE ?)" : "") . "
    ORDER BY
        CASE t.Priority_At_Assignment
            WHEN 'Critical' THEN 1 WHEN 'High' THEN 2 WHEN 'Medium' THEN 3 ELSE 4
        END,
        t.Assigned_At ASC
");
$paramsTasks = [$orgId];
if ($searchTasks !== '') {
    $likeTasks = coraSearchLike($searchTasks);
    $paramsTasks[] = $likeTasks;
    $paramsTasks[] = $likeTasks;
}
$stmt->execute($paramsTasks);
$activeTasks = $stmt->fetchAll();

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Task Board - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-start justify-center relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="glass-card p-6 rounded-3xl">
            <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Task Board</h1>
            <p class="text-xs text-orange-600 font-medium mt-1">Distribute overdue, high-risk accounts to available officers. Workload is balanced by priority points.</p>
        </div>

        <?php if ($success): ?><div class="glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <!-- Distribution -->
        <div class="grid grid-cols-12 gap-6">
            <div class="col-span-7 glass-card p-6 rounded-3xl space-y-4">
                <div class="flex justify-between items-center">
                    <h2 class="font-bold text-base text-slate-950">Distribution pool</h2>
                    <span class="text-[10px] font-bold uppercase tracking-widest text-orange-600"><?= count($pool) ?> eligible</span>
                </div>

                <form method="GET" class="flex flex-wrap items-center gap-3">
                    <?php foreach ($prioOptions as $p): ?>
                        <label class="glass-pill px-3 py-2 rounded-xl text-[11px] font-bold text-slate-700 flex items-center space-x-2 cursor-pointer">
                            <input type="checkbox" name="priorities[]" value="<?= $p ?>" <?= in_array($p, $previewPriorities, true) ? 'checked' : '' ?> class="rounded text-orange-600">
                            <span><?= $p ?></span>
                        </label>
                    <?php endforeach; ?>
                    <button type="submit" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-orange-600 hover:bg-white">Preview</button>
                </form>

                <?php if (empty($pool)): ?>
                    <p class="text-xs text-slate-500 font-medium py-4">No accounts match these bands right now. Accounts need a current risk score, a balance, no open task, and no do-not-contact flag.</p>
                <?php else: ?>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left border-collapse cora-data-table">
                            <thead>
                                <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                                    <th class="pb-2">Customer</th>
                                    <th class="pb-2">Priority</th>
                                    <th class="pb-2">Score</th>
                                    <th class="pb-2">Overdue</th>
                                    <th class="pb-2 text-right">Outstanding</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                                <?php foreach (array_slice($pool, 0, 15) as $acc): ?>
                                <tr>
                                    <td class="py-2.5"><?= htmlspecialchars($acc['Full_Name']) ?></td>
                                    <td><span class="px-2 py-0.5 rounded-full bg-orange-100 text-orange-700 text-[10px] font-bold"><?= htmlspecialchars($acc['priority_level']) ?></span></td>
                                    <td><?= (int)$acc['score'] ?></td>
                                    <td><?= (int)$acc['days_overdue'] ?> d</td>
                                    <td class="text-right"><?= number_format((float)$acc['Outstanding_Balance'], 0) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (count($pool) > 15): ?>
                        <p class="text-[11px] text-slate-500 font-medium">Showing 15 of <?= count($pool) ?>.</p>
                    <?php endif; ?>
                <?php endif; ?>

                <form method="POST" class="flex flex-wrap items-center gap-3 pt-2 border-t border-orange-200/60">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="distribute">
                    <?php foreach ($prioOptions as $p): ?>
                        <label class="text-[11px] font-bold text-slate-700 flex items-center space-x-1">
                            <input type="checkbox" name="priorities[]" value="<?= $p ?>" <?= in_array($p, $previewPriorities, true) ? 'checked' : '' ?> class="rounded text-orange-600">
                            <span><?= $p ?></span>
                        </label>
                    <?php endforeach; ?>
                    <button type="submit" class="orange-gradient text-white px-5 py-2.5 rounded-xl text-xs font-bold shadow-md hover:opacity-95">Distribute now</button>
                    <span class="text-[10px] text-slate-500 font-medium">Tasks go to staff who are signed in — availability is not a setting.</span>
                </form>
            </div>

            <!-- Officer workload -->
            <div class="col-span-5 glass-card p-6 rounded-3xl space-y-4">
                <h2 class="font-bold text-base text-slate-950">Officer workload</h2>
                <?php if (empty($officers)): ?>
                    <p class="text-xs text-slate-500 font-medium">No active officers yet. Add them from Staff.</p>
                <?php else: ?>
                    <div class="space-y-3">
                        <?php foreach ($officers as $o):
                            // presence, not a preference: signed in or not
                            $present  = coraPresenceState((string)($o['Status'] ?? ''), $o['Last_Seen_At'] ?? null) === 'available';
                            $statusTag = $present ? 'fy-tag-medium' : 'fy-tag-low';
                        ?>
                        <div class="glass-pill p-3 rounded-2xl flex items-center justify-between">
                            <div>
                                <span class="block text-xs font-bold text-slate-900"><?= htmlspecialchars($o['Full_Name']) ?></span>
                                <span class="block text-[10px] text-slate-500 font-medium"><?= htmlspecialchars($o['Role_ID']) ?> · <?= (int)$o['open_tasks_count'] ?> open · <?= (int)$o['open_points'] ?> pts</span>
                            </div>
                            <span class="fy-tag <?= $statusTag ?>"><?= $present ? 'Available' : 'Offline' ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="text-[10px] text-slate-500 font-medium">Caps: <?= MAX_OPEN_TASKS_PER_OFFICER ?> open tasks or <?= MAX_POINTS_PER_OFFICER ?> points per officer.</p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Active tasks -->
        <div class="glass-card p-6 rounded-3xl space-y-4">
            <div class="flex justify-between items-center flex-wrap gap-3">
                <h2 class="font-bold text-base text-slate-950">Active tasks</h2>
                <?php renderTableSearch($searchTasks, ['priorities' => $previewPriorities], 'Search client or officer…'); ?>
                <span class="text-[10px] font-bold uppercase tracking-widest text-orange-600"><?= count($activeTasks) ?> open</span>
            </div>

            <?php if (empty($activeTasks)): ?>
                <p class="text-xs text-slate-500 font-medium py-4">Nothing assigned yet.</p>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse cora-data-table">
                        <thead>
                            <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                                <th class="pb-3">Customer</th>
                                <th class="pb-3">Officer</th>
                                <th class="pb-3">Priority</th>
                                <th class="pb-3">Status</th>
                                <th class="pb-3">Assigned</th>
                                <th class="pb-3 text-right">Reassign</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                            <?php foreach ($activeTasks as $t): ?>
                            <tr>
                                <td class="py-3">
                                    <a href="account_view.php?id=<?= urlencode($t['Account_ID']) ?>" class="font-bold text-slate-950 hover:text-orange-600">
                                        <?= htmlspecialchars($t['Customer_Name']) ?>
                                    </a>
                                </td>
                                <td><?= htmlspecialchars($t['Officer_Name']) ?></td>
                                <td><?= htmlspecialchars((string)$t['Priority_At_Assignment']) ?></td>
                                <td><?= htmlspecialchars(str_replace('_', ' ', $t['Status'])) ?></td>
                                <td><?= date('d M H:i', strtotime($t['Assigned_At'])) ?></td>
                                <td class="text-right">
                                    <form method="POST" class="flex items-center justify-end space-x-1">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <input type="hidden" name="action" value="reassign">
                                        <input type="hidden" name="task_id" value="<?= htmlspecialchars($t['Task_ID']) ?>">
                                        <select name="officer_id" class="text-[10px] rounded-lg px-1.5 py-1 border border-orange-200 bg-white outline-none max-w-[130px]">
                                            <?php foreach ($officers as $o): if ($o['User_ID'] === $t['Officer_ID']) continue; ?>
                                                <option value="<?= htmlspecialchars($o['User_ID']) ?>"><?= htmlspecialchars($o['Full_Name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <input type="text" name="reason" required minlength="5" maxlength="255" placeholder="reason"
                                               class="text-[10px] rounded-lg px-1.5 py-1 border border-orange-200 bg-white outline-none w-24">
                                        <button type="submit" class="glass-pill px-2 py-1 rounded-lg text-[10px] font-bold text-orange-600 hover:bg-white">Move</button>
                                    </form>
                                </td>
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
