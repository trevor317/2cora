<?php
/**
 * Team presence and manual work assignment.
 *
 * Supervisors and admins see who is online right now (available / busy /
 * paused / offline, plus last-seen), their current workload, and can push an
 * unassigned overdue account straight to a working officer.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/table_search.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/tasks.php';
require_once __DIR__ . '/../includes/presence.php';
require_once __DIR__ . '/../includes/risk_events.php';

requireLogin();
requireCompanyScope();
requireRole(ROLE_ADMIN);

$pdo     = getDbConnection($config);
$orgId   = currentOrganizationId();
$userId  = $_SESSION['user_id'];
$role    = currentRole();
$name    = $_SESSION['full_name'] ?? 'Staff Member';
$company = (string)($_SESSION['organization_name'] ?? '');
$isSuper = $role === ROLE_SUPER_ADMIN;

$error   = '';
$success = '';

/* -------------------------------------------------------------------------
 * Manual assignment
 * ---------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid request token. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'assign_bulk') {
        $officerId = (string)($_POST['officer_id'] ?? '');
        $ids = array_values(array_unique(array_filter(
            array_map('strval', (array)($_POST['account_ids'] ?? [])),
            static fn(string $id): bool => $id !== ''
        )));

        if ($officerId === '' || !$ids) {
            $error = 'Select at least one waiting account and an officer.';
        } elseif (count($ids) > 50) {
            $error = 'Too many accounts selected at once — assign at most 50.';
        } else {
            $done    = 0;
            $skipped = [];

            foreach ($ids as $accountId) {
                try {
                    assignAccountToOfficer($pdo, $accountId, $officerId, $orgId, $userId);
                    $done++;
                } catch (Throwable $e) {
                    $reason = $e->getMessage();
                    $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
                }
            }

            if ($done > 0) {
                $success = $done . ' account' . ($done === 1 ? '' : 's') . ' assigned to '
                    . (staffName($pdo, $officerId) ?: 'the selected officer') . '.';
            }
            if ($skipped) {
                $parts = [];
                foreach ($skipped as $reason => $count) {
                    $parts[] = $count . ' skipped (' . lcfirst($reason) . ')';
                }
                $error = implode(' · ', $parts);
            }
        }
    } elseif (($_POST['action'] ?? '') === 'assign') {
        $accountId = (string)($_POST['account_id'] ?? '');
        $officerId = (string)($_POST['officer_id'] ?? '');

        if ($accountId === '' || $officerId === '') {
            $error = 'Choose an officer before assigning work.';
        } else {
            try {
                assignAccountToOfficer($pdo, $accountId, $officerId, $orgId, $userId);
                $success = 'Work assigned and added to the officer\'s task list.';
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    }
}

/* -------------------------------------------------------------------------
 * Who is online
 * ---------------------------------------------------------------------- */
$staff = getOfficerLoads($pdo, $orgId);
// The fresh-heartbeat window lives in includes/presence.php so the rail, the
// team page and the assignment pool cannot drift apart.

// Presence, not a setting: signed in and still sending heartbeats is available.
$presence = ['available' => 0, 'offline' => 0];
foreach ($staff as &$person) {
    $bucket = coraPresenceState((string)($person['Status'] ?? ''), $person['Last_Seen_At'] ?? null);

    $person['presence']  = $bucket;
    $person['is_online'] = $bucket === 'available';
    $presence[$bucket]   = ($presence[$bucket] ?? 0) + 1;
}
unset($person);

// When each person last authenticated. Presence says whether they are here now;
// this says when their session began, which is what a supervisor asks about an
// officer who has gone quiet. One grouped query, not one per row.
$lastLogins = [];
try {
    $loginStmt = $pdo->prepare("
        SELECT User_ID, MAX(`Timestamp`) AS last_login
          FROM ACTIVITY_LOG
         WHERE Organization_ID = ? AND Action = 'login_success' AND User_ID IS NOT NULL
         GROUP BY User_ID
    ");
    $loginStmt->execute([$orgId]);
    foreach ($loginStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $lastLogins[(string)$row['User_ID']] = $row['last_login'];
    }
} catch (Throwable $e) {
    // The column is decoration: never break the page over it.
    $lastLogins = [];
}

$workingStaff = array_values(array_filter($staff, static function (array $p): bool {
    return $p['presence'] === 'available';
}));

/* -------------------------------------------------------------------------
 * Accounts waiting for an owner (no active task yet)
 * ---------------------------------------------------------------------- */
$searchTeam = coraSearchTerm();
$stmt = $pdo->prepare("
    SELECT a.Account_ID, a.Outstanding_Balance, a.Days_Overdue,
           c.Full_Name, c.Phone,
           (SELECT rs.score FROM RISK_SCORE rs
             WHERE rs.account_id = a.Account_ID
             ORDER BY rs.calculation_date DESC LIMIT 1) AS risk_score,
           (SELECT rs.priority_level FROM RISK_SCORE rs
             WHERE rs.account_id = a.Account_ID
             ORDER BY rs.calculation_date DESC LIMIT 1) AS priority_level
    FROM ACCOUNT a
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    WHERE c.Organization_ID = ?
      AND NOT EXISTS (
          SELECT 1 FROM TASK_ASSIGNMENT t
          WHERE t.Account_ID = a.Account_ID AND t.Status IN ('open', 'in_progress')
      )
    " . ($searchTeam !== '' ? " AND (c.Full_Name LIKE ? OR c.Phone LIKE ?)" : "") . "
    ORDER BY a.Days_Overdue DESC, a.Outstanding_Balance DESC
    LIMIT 20
");
$paramsTeam = [$orgId];
if ($searchTeam !== '') {
    $likeTeam = coraSearchLike($searchTeam);
    $paramsTeam[] = $likeTeam;
    $paramsTeam[] = $likeTeam;
}
$stmt->execute($paramsTeam);
$pool = $stmt->fetchAll();

$csrfToken  = csrfGenerateToken();
$statusMeta = [
    'available' => ['label' => 'Available', 'tag' => 'fy-tag-medium', 'dot' => 'is-available'],
    'offline'   => ['label' => 'Offline',   'tag' => 'fy-tag-low',    'dot' => 'is-offline'],
];

/** Officer display name for the bulk-assignment flash. */
function staffName(PDO $db, string $userId): string
{
    $stmt = $db->prepare("SELECT Full_Name FROM `USER` WHERE User_ID = ?");
    $stmt->execute([$userId]);
    return (string)($stmt->fetchColumn() ?: '');
}

/** "3 min ago" for the last-seen column. */
function teamLastSeen(?string $stamp): string
{
    if (!$stamp) {
        return 'never';
    }
    $diff = time() - strtotime($stamp);
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' min ago';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' h ago';
    }
    return date('j M', strtotime($stamp));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Team and Assignments - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-4 md:p-6 relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="mx-auto max-w-[1400px] space-y-5 z-10 relative">
        <?php renderCoraHeader($role, $name); ?>

        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-extrabold text-slate-950 tracking-tight">Team presence</h1>
                <p class="text-xs text-slate-600 font-medium mt-1">
                    Who is online right now<?= $company !== '' ? ' at ' . htmlspecialchars($company) : '' ?>
                    · assign waiting accounts to a working officer.
                </p>
            </div>
            <a href="tasks.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-orange-600 hover:bg-white inline-flex items-center gap-2">
                <?= coraIcon('diagram-project', 'cora-icon') ?> Task board
            </a>
        </div>

        <?php if ($success): ?>
            <div class="glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-2 gap-3">
            <?php foreach (['available', 'offline'] as $bucket): ?>
                <div class="glass-card p-4 rounded-2xl flex items-center gap-3">
                    <span class="cora-availability-dot <?= $statusMeta[$bucket]['dot'] ?>" aria-hidden="true"></span>
                    <div>
                        <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-500"><?= $statusMeta[$bucket]['label'] ?></span>
                        <span class="block text-xl font-extrabold text-slate-950"><?= (int)$presence[$bucket] ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="grid grid-cols-12 gap-5">
            <div class="col-span-12 xl:col-span-5 glass-card p-5 rounded-3xl space-y-4">
                <h2 class="font-bold text-base text-slate-950">Staff and workload</h2>

                <?php if (empty($staff)): ?>
                    <p class="text-xs text-slate-500 font-medium">No active staff yet. Create officers from Staff.</p>
                <?php else: ?>
                    <div class="space-y-2.5">
                        <?php foreach ($staff as $person):
                            $meta = $statusMeta[$person['presence']];
                        ?>
                        <div class="glass-pill p-3 rounded-2xl flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <span class="block text-xs font-bold text-slate-900 truncate"><?= htmlspecialchars($person['Full_Name']) ?></span>
                                <span class="block text-[10px] text-slate-500 font-medium">
                                    <?= htmlspecialchars(ucwords(str_replace('_', ' ', $person['Role_ID']))) ?>
                                    · <?= (int)$person['open_tasks_count'] ?> open · <?= (int)$person['open_points'] ?> pts
                                    · seen <?= htmlspecialchars(teamLastSeen($person['Last_Seen_At'])) ?>
                                    · signed in <?= htmlspecialchars(teamLastSeen($lastLogins[$person['User_ID']] ?? null)) ?>
                                </span>
                            </div>
                            <span class="fy-tag <?= $meta['tag'] ?> shrink-0"><?= $meta['label'] ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="col-span-12 xl:col-span-7 glass-card p-5 rounded-3xl space-y-4">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="font-bold text-base text-slate-950">Waiting accounts</h2>
                    <span class="text-[10px] font-bold text-slate-500"><?= count($pool) ?> with no active task</span>
                </div>

                <?php if (empty($workingStaff)): ?>
                    <p class="text-xs text-amber-700 bg-amber-50 rounded-xl p-3 font-bold">
                        Nobody is signed in right now. Availability follows sign-in, so once a colleague opens CORA they appear here, or assign from the task board.
                    </p>
                <?php elseif (empty($pool)): ?>
                    <p class="text-xs text-slate-500 font-medium">Every account already has an open task. Nothing waiting.</p>
                <?php else: ?>
                    <form method="POST" id="teamBulkForm" class="flex flex-wrap items-center gap-2 bg-orange-50/60 border border-orange-200/60 rounded-xl px-3 py-2">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="assign_bulk">
                        <span id="teamBulkCount" class="text-[10px] font-extrabold text-orange-700 whitespace-nowrap">0 selected</span>
                        <select name="officer_id" required class="glass-pill text-[11px] rounded-lg px-2 py-1.5 outline-none flex-1 min-w-[140px]">
                            <option value="">Assign selected to…</option>
                            <?php foreach ($workingStaff as $person): ?>
                                <option value="<?= htmlspecialchars($person['User_ID']) ?>">
                                    <?= htmlspecialchars($person['Full_Name']) ?> (<?= (int)$person['open_tasks_count'] ?> open)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" id="teamBulkSubmit" disabled
                                class="orange-gradient text-white px-3 py-1.5 rounded-lg font-bold text-[10px] shadow-sm disabled:opacity-40 disabled:cursor-not-allowed">
                            Assign selected
                        </button>
                    </form>

                    <div class="cora-table-scroll">
                        <?php renderTableSearch($searchTeam, [], 'Search client or phone…'); ?>
                        <table class="w-full text-left border-collapse cora-data-table">
                            <thead>
                                <tr class="text-[10px] text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                                    <th class="pb-2 pr-2 w-6">
                                        <input type="checkbox" id="teamSelectAll" class="rounded accent-orange-600 w-3.5 h-3.5" aria-label="Select all waiting accounts">
                                    </th>
                                    <th class="pb-2 pr-2">Customer</th>
                                    <th class="pb-2 pr-2">Outstanding</th>
                                    <th class="pb-2 pr-2">Overdue</th>
                                    <th class="pb-2 pr-2">Priority</th>
                                    <th class="pb-2">Assign to</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                                <?php foreach ($pool as $row):
                                    $priority = $row['priority_level'] ?: 'Medium';
                                    $prioClass = match ($priority) {
                                        'Critical' => 'bg-red-100 text-red-700',
                                        'High'     => 'bg-orange-100 text-orange-700',
                                        'Low'      => 'bg-slate-100 text-slate-600',
                                        default    => 'bg-amber-100 text-amber-700',
                                    };
                                ?>
                                <tr>
                                    <td class="py-2.5 pr-2">
                                        <input type="checkbox" form="teamBulkForm" name="account_ids[]"
                                               value="<?= htmlspecialchars($row['Account_ID']) ?>"
                                               class="team-account-check rounded accent-orange-600 w-3.5 h-3.5"
                                               aria-label="Select <?= htmlspecialchars($row['Full_Name']) ?>">
                                    </td>
                                    <td class="py-2.5 pr-2">
                                        <span class="block font-bold text-slate-950"><?= htmlspecialchars($row['Full_Name']) ?></span>
                                        <span class="block text-[10px] text-slate-500 font-medium"><?= htmlspecialchars($row['Phone'] ?: 'no phone') ?></span>
                                    </td>
                                    <td class="py-2.5 pr-2 whitespace-nowrap">UGX <?= number_format((float)$row['Outstanding_Balance'], 0) ?></td>
                                    <td class="py-2.5 pr-2 whitespace-nowrap"><?= (int)$row['Days_Overdue'] ?> d</td>
                                    <td class="py-2.5 pr-2">
                                        <span class="px-2 py-0.5 rounded-full text-[9px] font-bold <?= $prioClass ?>"><?= htmlspecialchars($priority) ?></span>
                                    </td>
                                    <td class="py-2.5">
                                        <form method="POST" class="flex flex-col gap-1 w-[150px]">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="action" value="assign">
                                            <input type="hidden" name="account_id" value="<?= htmlspecialchars($row['Account_ID']) ?>">
                                            <select name="officer_id" class="glass-pill text-[11px] rounded-lg px-2 py-1.5 outline-none w-full truncate" required>
                                                <option value="">Officer…</option>
                                                <?php foreach ($workingStaff as $person): ?>
                                                    <option value="<?= htmlspecialchars($person['User_ID']) ?>">
                                                        <?= htmlspecialchars($person['Full_Name']) ?> (<?= (int)$person['open_tasks_count'] ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="orange-gradient text-white px-3 py-1.5 rounded-lg font-bold text-[10px] shadow-sm hover:opacity-95 w-full">Assign</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <p class="text-[10px] text-slate-500 font-medium">
                    Only staff who are <strong>signed in</strong> can receive work — availability follows the session, not a setting.
                </p>
            </div>
        </div>
    </div>

    <?php renderCoraClientScripts(); ?>
    <script>
    (function () {
        var form = document.getElementById('teamBulkForm');
        if (!form) { return; }
        var selectAll = document.getElementById('teamSelectAll');
        var countEl = document.getElementById('teamBulkCount');
        var submitEl = document.getElementById('teamBulkSubmit');

        function boxes() {
            return Array.prototype.slice.call(document.querySelectorAll('.team-account-check'));
        }

        function sync() {
            var checked = boxes().filter(function (b) { return b.checked; }).length;
            countEl.textContent = checked + ' selected';
            submitEl.disabled = checked === 0;
            if (selectAll) {
                selectAll.checked = checked > 0 && checked === boxes().length;
                selectAll.indeterminate = checked > 0 && checked < boxes().length;
            }
        }

        document.addEventListener('change', function (event) {
            if (event.target === selectAll) {
                boxes().forEach(function (b) { b.checked = selectAll.checked; });
                sync();
            } else if (event.target.classList && event.target.classList.contains('team-account-check')) {
                sync();
            }
        });

        form.addEventListener('submit', function (event) {
            if (boxes().filter(function (b) { return b.checked; }).length === 0) {
                event.preventDefault();
                return;
            }
            submitEl.disabled = true;
            submitEl.textContent = 'Assigning…';
        });

        sync();
    })();
    </script>
</body>
</html>
