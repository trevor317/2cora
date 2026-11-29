<?php
/**
 * Activity log — the audit trail every action writes to.
 *
 * Two scopes:
 *   - platform owner (super admin): EVERY company, filterable and paged, so they
 *     can see each step taken across the system and work out what went wrong.
 *   - company staff: their own company only.
 *
 * Labels, categories and severity come from includes/activity_actions.php.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/activity_actions.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';

requireRole(ROLE_ADMIN);

$isSuper = currentRole() === ROLE_SUPER_ADMIN;
if (!$isSuper) {
    requireCompanyScope();
}

$pdo      = getDbConnection($config);
$orgId    = currentOrganizationId();
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

/* ---------- filter vocabulary ---------- */

$actions    = [];
$categories = [];
foreach (ACTIVITY_REGISTRY as $key => $meta) {
    $actions[$key] = $meta['label'];
    $categories[$meta['category']] = true;
}
$categories = array_keys($categories);
sort($categories);

/* ---------- read + validate filters ---------- */

$companyFilter  = $isSuper ? trim((string)($_GET['company'] ?? '')) : '';
$actionFilter   = trim((string)($_GET['action'] ?? ''));
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$search         = trim((string)($_GET['q'] ?? ''));
$fromFilter     = trim((string)($_GET['from'] ?? ''));
$toFilter       = trim((string)($_GET['to'] ?? ''));
$page           = max(1, (int)($_GET['page'] ?? 1));
$perPage        = 100;

if ($actionFilter !== '' && !isset(ACTIVITY_REGISTRY[$actionFilter])
    && !preg_match('/^[a-z0-9_]{1,100}$/', $actionFilter)) {
    $actionFilter = '';
}
if ($categoryFilter !== '' && !in_array($categoryFilter, $categories, true)) {
    $categoryFilter = '';
}
$isDate = fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
if (!$isDate($fromFilter)) { $fromFilter = ''; }
if (!$isDate($toFilter))   { $toFilter = ''; }

$companies = [];
if ($isSuper) {
    $companies = $pdo->query("SELECT Organization_ID, Organization_Name FROM ORGANIZATION
                              ORDER BY Organization_Name")->fetchAll();
    if ($companyFilter !== '' && !in_array($companyFilter, array_column($companies, 'Organization_ID'), true)) {
        $companyFilter = '';
    }
}

/* ---------- build the query ---------- */

$where  = [];
$params = [];

if ($isSuper) {
    if ($companyFilter !== '') {
        $where[]  = 'l.Organization_ID = ?';
        $params[] = $companyFilter;
    }
} else {
    $where[]  = 'l.Organization_ID = ?';
    $params[] = $orgId;
}

if ($actionFilter !== '') {
    $where[]  = 'l.Action = ?';
    $params[] = $actionFilter;
}

if ($categoryFilter !== '') {
    $inCategory = [];
    $outsideAll = [];
    foreach (ACTIVITY_REGISTRY as $key => $meta) {
        if ($meta['category'] === $categoryFilter) {
            $inCategory[] = $key;
        }
    }
    $outsideAll = array_keys(ACTIVITY_REGISTRY);

    if ($inCategory) {
        $where[] = 'l.Action IN (' . implode(',', array_fill(0, count($inCategory), '?')) . ')';
        $params  = array_merge($params, $inCategory);
    } else {
        // "Other" = anything the registry does not know about.
        $where[] = 'l.Action NOT IN (' . implode(',', array_fill(0, count($outsideAll), '?')) . ')';
        $params  = array_merge($params, $outsideAll);
    }
}

if ($search !== '') {
    $where[] = '(l.Description LIKE ? OR l.Action LIKE ? OR u.Full_Name LIKE ? OR u.Email LIKE ?)';
    $like    = '%' . $search . '%';
    $params  = array_merge($params, [$like, $like, $like, $like]);
}

if ($fromFilter !== '') {
    $where[]  = 'l.Timestamp >= ?';
    $params[] = $fromFilter . ' 00:00:00';
}
if ($toFilter !== '') {
    $where[]  = 'l.Timestamp <= ?';
    $params[] = $toFilter . ' 23:59:59';
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$fromClause = "
    FROM ACTIVITY_LOG l
    LEFT JOIN `USER` u         ON l.User_ID = u.User_ID
    LEFT JOIN ORGANIZATION o   ON l.Organization_ID = o.Organization_ID
    LEFT JOIN ACCOUNT a        ON l.Account_ID = a.Account_ID
    LEFT JOIN CUSTOMER c       ON a.Customer_ID = c.Customer_ID
    {$whereSql}
";

$countStmt = $pdo->prepare("SELECT COUNT(*) " . $fromClause);
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();

$pages = max(1, (int)ceil($total / $perPage));
$page  = min($page, $pages);
$offset = ($page - 1) * $perPage;

$sql = "SELECT l.Log_ID, l.Organization_ID, l.Action, l.Description, l.Timestamp, l.IP_Address,
               u.Full_Name, u.Email, o.Organization_Name, c.Full_Name AS Customer_Name
        {$fromClause}
        ORDER BY l.Timestamp DESC, l.Log_ID DESC
        LIMIT {$perPage} OFFSET {$offset}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

/* ---------- links that keep the current filters ---------- */

$filterState = [
    'company'  => $companyFilter,
    'category' => $categoryFilter,
    'action'   => $actionFilter,
    'q'        => $search,
    'from'     => $fromFilter,
    'to'       => $toFilter,
];

$pageUrl = function (array $overrides = []) use ($filterState): string {
    $merged = array_merge($filterState, $overrides);
    $merged = array_filter($merged, fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'activity_log.php' . ($merged ? '?' . http_build_query($merged) : '');
};

$severityClass = [
    'important' => 'bg-red-100 text-red-700',
    'notice'    => 'bg-orange-100 text-orange-700',
    'info'      => 'bg-sky-100 text-sky-700',
];

$firstOnPage = $total === 0 ? 0 : $offset + 1;
$lastOnPage  = min($offset + $perPage, $total);

$title    = $isSuper ? 'System log' : 'Activity log';
$subtitle = $isSuper
    ? 'Every recorded step across every company — sign-ins, staff changes, imports, payments, scoring and platform actions.'
    : 'Who did what, when. Everything recorded in this company.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?> - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-start justify-center relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="glass-card p-6 rounded-3xl flex items-start justify-between flex-wrap gap-4">
            <div>
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight"><?= htmlspecialchars($title) ?></h1>
                <p class="text-xs text-orange-600 font-medium mt-1 max-w-3xl"><?= htmlspecialchars($subtitle) ?></p>
            </div>
            <div class="text-right">
                <p class="text-2xl font-bold text-slate-950"><?= number_format($total) ?></p>
                <p class="text-[10px] font-bold uppercase tracking-widest text-orange-600">
                    event<?= $total === 1 ? '' : 's' ?><?= $isSuper ? ' across all companies' : '' ?>
                </p>
            </div>
        </div>

        <div class="glass-card p-6 rounded-3xl">
            <form method="GET" class="grid grid-cols-1 md:grid-cols-6 gap-4 items-end">
                <?php if ($isSuper): ?>
                <div class="md:col-span-2">
                    <label for="company" class="text-xs font-bold text-slate-700">Company</label>
                    <select id="company" name="company" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <option value="">All companies</option>
                        <?php foreach ($companies as $co): ?>
                            <option value="<?= htmlspecialchars($co['Organization_ID']) ?>"
                                <?= $co['Organization_ID'] === $companyFilter ? 'selected' : '' ?>>
                                <?= htmlspecialchars($co['Organization_Name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div class="<?= $isSuper ? '' : 'md:col-span-2' ?>">
                    <label for="category" class="text-xs font-bold text-slate-700">Category</label>
                    <select id="category" name="category" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <option value="">All categories</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= htmlspecialchars($cat) ?>" <?= $cat === $categoryFilter ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cat) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="action" class="text-xs font-bold text-slate-700">Action</label>
                    <select id="action" name="action" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <option value="">All actions</option>
                        <?php foreach ($actions as $key => $label): ?>
                            <option value="<?= htmlspecialchars($key) ?>" <?= $key === $actionFilter ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="q" class="text-xs font-bold text-slate-700">Search</label>
                    <input id="q" name="q" value="<?= htmlspecialchars($search) ?>"
                           placeholder="who, what, detail…"
                           class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>

                <div>
                    <label for="from" class="text-xs font-bold text-slate-700">From</label>
                    <input type="date" id="from" name="from" value="<?= htmlspecialchars($fromFilter) ?>"
                           class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>

                <div>
                    <label for="to" class="text-xs font-bold text-slate-700">To</label>
                    <input type="date" id="to" name="to" value="<?= htmlspecialchars($toFilter) ?>"
                           class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                </div>

                <div class="flex space-x-2 md:col-span-6">
                    <button type="submit" class="orange-gradient text-white px-5 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95">
                        Apply filters
                    </button>
                    <a href="activity_log.php" class="glass-pill px-4 py-2.5 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm">
                        Reset
                    </a>
                    <span class="text-[11px] font-semibold text-slate-500 self-center ml-2">
                        Showing <?= number_format($firstOnPage) ?>–<?= number_format($lastOnPage) ?> of <?= number_format($total) ?>
                        · page <?= $page ?> of <?= $pages ?>
                    </span>
                </div>
            </form>
        </div>

        <div class="glass-card p-6 rounded-3xl space-y-4">
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                            <th class="pb-3 whitespace-nowrap pr-4">When</th>
                            <?php if ($isSuper): ?><th class="pb-3 whitespace-nowrap pr-4">Company</th><?php endif; ?>
                            <th class="pb-3 whitespace-nowrap pr-4">Category</th>
                            <th class="pb-3 whitespace-nowrap pr-4">Action</th>
                            <th class="pb-3 whitespace-nowrap pr-4">Who</th>
                            <th class="pb-3 whitespace-nowrap pr-4">Account</th>
                            <?php if ($isSuper): ?><th class="pb-3 whitespace-nowrap pr-6">IP</th><?php endif; ?>
                            <th class="pb-3">Detail</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($rows as $r):
                            $info = getActionInfo($r['Action']);
                            $sev  = $severityClass[$info['severity']] ?? $severityClass['info'];
                        ?>
                        <tr>
                            <td class="py-3 whitespace-nowrap"><?= date('d M Y H:i:s', strtotime($r['Timestamp'])) ?></td>
                            <?php if ($isSuper): ?>
                                <td class="text-[11px] pr-4"><?= htmlspecialchars($r['Organization_Name'] ?? '—') ?></td>
                            <?php endif; ?>
                            <td class="text-[11px] text-slate-500 whitespace-nowrap"><?= htmlspecialchars($info['category']) ?></td>
                            <td class="whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $sev ?>">
                                    <?= htmlspecialchars($info['label']) ?>
                                </span>
                            </td>
                            <td>
                                <?= htmlspecialchars($r['Full_Name'] ?? 'System') ?>
                                <?php if ($isSuper && !empty($r['Email'])): ?>
                                    <span class="block text-[10px] font-medium text-slate-500"><?= htmlspecialchars($r['Email']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($r['Customer_Name'] ?? '—') ?></td>
                            <?php if ($isSuper): ?>
                                <td class="text-[10px] text-slate-500 whitespace-nowrap pr-6"><?= htmlspecialchars($r['IP_Address'] ?? '—') ?></td>
                            <?php endif; ?>
                            <td class="text-[11px] text-slate-600 max-w-[420px] truncate pl-3"
                                title="<?= htmlspecialchars(($r['Description'] ?? '') . ' · ' . $r['Action']) ?>">
                                <?= htmlspecialchars(describeActivity($r)) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="<?= $isSuper ? 8 : 6 ?>" class="text-center py-8 text-slate-500 font-medium">
                                No activity matches these filters.
                            </td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($pages > 1): ?>
            <div class="flex items-center justify-between pt-2">
                <?php if ($page > 1): ?>
                    <a href="<?= htmlspecialchars($pageUrl(['page' => $page - 1])) ?>"
                       class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">
                        ← Newer
                    </a>
                <?php else: ?>
                    <span class="text-[11px] font-semibold text-slate-400">Newest events</span>
                <?php endif; ?>

                <span class="text-[11px] font-semibold text-slate-500">Page <?= $page ?> of <?= $pages ?></span>

                <?php if ($page < $pages): ?>
                    <a href="<?= htmlspecialchars($pageUrl(['page' => $page + 1])) ?>"
                       class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">
                        Older →
                    </a>
                <?php else: ?>
                    <span class="text-[11px] font-semibold text-slate-400">Oldest events</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

    </div>

</body>
</html>
