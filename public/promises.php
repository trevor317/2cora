<?php
/**
 * Promise overview – all promises in the organization with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/account_drawer.php';

requireLogin();
requireCompanyScope();

$pdo   = getDbConnection($config);
$orgId = $_SESSION['organization_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

// Whitelist filter
$search  = coraSearchTerm();
$allowed = ['', 'pending', 'fulfilled', 'broken'];
$filter  = in_array($_GET['status'] ?? '', $allowed, true) ? ($_GET['status'] ?? '') : '';

$sql = '
    SELECT
        p.Promise_ID,
        p.Promised_Date,
        p.Status,
        p.Created_At,
        p.Resolved_At,
        p.Notes,
        recorder.Full_Name  AS Recorded_By_Name,
        c.Full_Name         AS Customer_Name,
        a.Account_ID
    FROM PROMISE_TO_PAY p
    JOIN ACCOUNT   a ON a.Account_ID   = p.Account_ID
    JOIN CUSTOMER  c ON c.Customer_ID  = a.Customer_ID
    LEFT JOIN `USER` recorder ON recorder.User_ID = p.Recorded_By
    WHERE c.Organization_ID = ?
';
$params = [$orgId];

if ($filter !== '') {
    $sql .= " AND p.Status = ?";
    $params[] = $filter;
}

if ($search !== '') {
    $sql .= " AND (c.Full_Name LIKE ? OR p.Notes LIKE ?)";
    $like = coraSearchLike($search);
    $params[] = $like;
    $params[] = $like;
}

$sql .= "
    ORDER BY
        (p.Status = 'pending' AND p.Promised_Date < CURDATE()) DESC,
        p.Promised_Date ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$promises = $stmt->fetchAll();

$today = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Promises – CORA</title>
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

        <!-- Page Header & Filters -->
        <div class="glass-card p-6 rounded-3xl space-y-4">
            <div class="flex justify-between items-center">
                <div>
                    <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Promises to Pay</h1>
                    <p class="text-xs text-orange-600 font-medium mt-1">Review active and historical customer commitment pledges</p>
                </div>
            </div>

            <div class="flex items-center space-x-3 pt-2">
                <?php
                $labels = ['' => 'All Promises', 'pending' => 'Pending', 'fulfilled' => 'Fulfilled', 'broken' => 'Broken'];
                foreach ($labels as $val => $label):
                    $active = ($filter === $val);
                    $href = $val === '' ? 'promises.php' : 'promises.php?status=' . $val;
                ?>
                    <a href="<?= $href ?>" class="<?= $active ? 'orange-gradient text-white shadow-md' : 'glass-pill text-slate-700 hover:text-orange-600' ?> px-5 py-2.5 rounded-full font-bold text-xs transition"><?= $label ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Table Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <?php renderTableSearch($search, ['status' => $filter], 'Search client or note…'); ?>
            <?php if (empty($promises)): ?>
                <div class="text-center py-10 text-slate-500 font-medium">No promises found<?= $filter ? ' with status "' . htmlspecialchars($filter) . '"' : '' ?>.</div>
            <?php else: ?>
            <div class="overflow-x-auto pt-1">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                            <th class="pb-3">Client</th>
                            <th class="pb-3">Loan Ref</th>
                            <th class="pb-3">Promised Date</th>
                            <th class="pb-3">Status</th>
                            <th class="pb-3">Recorded By</th>
                            <th class="pb-3">Resolved</th>
                            <th class="pb-3">Note</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($promises as $p):
                            $isOverdue = ($p['Status'] === 'pending' && $p['Promised_Date'] < $today);
                        ?>
                        <tr class="">
                            <td class="py-3.5">
                                <a href="account_view.php?id=<?= urlencode($p['Account_ID']) ?>"
                                   data-account-drawer="<?= htmlspecialchars($p['Account_ID']) ?>"
                                   class="font-bold text-slate-950 hover:text-orange-600 transition">
                                    <?= htmlspecialchars($p['Customer_Name']) ?>
                                </a>
                            </td>
                            <td class="font-mono text-slate-600"><?= htmlspecialchars(substr($p['Account_ID'], 0, 8)) ?></td>
                            <td>
                                <?= date('d M Y', strtotime($p['Promised_Date'])) ?>
                                <?php if ($isOverdue): ?>
                                    <span class="block text-[10px] text-red-600 font-bold">Overdue - needs review</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                $statusClass = match($p['Status']) {
                                    'fulfilled' => 'fy-tag fy-tag-medium',
                                    'broken' => 'fy-tag fy-tag-critical',
                                    default => 'fy-tag fy-tag-high'
                                };
                                ?>
                                <span class="px-3 py-1 rounded-full text-[10px] <?= $statusClass ?>"><?= ucfirst($p['Status']) ?></span>
                            </td>
                            <td><?= htmlspecialchars($p['Recorded_By_Name'] ?? '—') ?></td>
                            <td><?= $p['Resolved_At'] ? date('d M Y', strtotime($p['Resolved_At'])) : '—' ?></td>
                            <td class="max-w-[260px] truncate" title="<?= htmlspecialchars($p['Notes'] ?? '') ?>"><?= htmlspecialchars($p['Notes'] ?? '') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

    </div>

    <?php renderAccountDrawer(); ?>

</body>
</html>
