<?php
/**
 * Import step 4 — scoring progress.
 *
 * The import itself is already committed; this page rescores the created and
 * changed accounts in chunks of 100 so no request can hit the PHP time limit.
 * Progress is stored in Scoring_Done, so a refresh or closed tab resumes.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/import.php';

requireLogin();
requireCompanyScope();
requireRole(ROLE_ADMIN);

$pdo      = getDbConnection($config);
$orgId    = currentOrganizationId();
$userId   = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

$batchId = (string)($_GET['batch_id'] ?? '');
$batch   = importGetBatch($pdo, $batchId, $orgId);

if (!$batch) {
    header('Location: import.php');
    exit;
}
if ($batch['Status'] === 'previewed') {
    header('Location: import_preview.php?batch_id=' . urlencode($batchId));
    exit;
}

$csrfToken = csrfGenerateToken();

$isAjaxChunk = ($_SERVER['REQUEST_METHOD'] === 'POST')
    && (($_POST['action'] ?? '') === 'score_chunk')
    && (!empty($_POST['ajax']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest');

if ($isAjaxChunk) {
    header('Content-Type: application/json; charset=utf-8');
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        http_response_code(419);
        echo json_encode(['ok' => false, 'error' => 'Session expired. Reload the page.']);
        exit;
    }
    try {
        $result = importScoreChunk($pdo, $batchId, $orgId, $userId, 100);
        echo json_encode(['ok' => true] + $result);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$total = (int)$batch['Scoring_Total'];
$done  = min((int)$batch['Scoring_Done'], $total);
$finished = $total === 0 || $done >= $total;
$percent  = $total > 0 ? (int)floor($done / $total * 100) : 100;

$created = (int)($_GET['created'] ?? 0);
$updated = (int)($_GET['updated'] ?? 0);
$statusLabel = $batch['Status'] === 'failed' ? 'Failed' : ($batch['Status'] === 'committed' ? 'Committed' : ucfirst((string)$batch['Status']));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Import scoring - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-4 md:p-6 relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="mx-auto max-w-[900px] space-y-5 z-10 relative">
        <?php renderCoraHeader($userRole, $userName); ?>

        <div>
            <p class="text-[10px] font-extrabold uppercase tracking-widest text-orange-600">Step 4 of 4 · Scoring</p>
            <h1 class="text-2xl font-extrabold text-slate-950 tracking-tight"><?= htmlspecialchars($batch['File_Name'], ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="text-xs text-slate-600 font-medium mt-1">
                <?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?> ·
                <?= (int)$batch['Rows_Committed'] ?> rows imported
                <?php if ($created || $updated): ?>
                    (<?= (int)$created ?> created, <?= (int)$updated ?> updated)
                <?php endif; ?>
            </p>
        </div>

        <div class="glass-card p-5 rounded-3xl space-y-4">
            <div class="flex items-center justify-between gap-3">
                <h2 class="font-bold text-base text-slate-950">Risk scoring</h2>
                <span class="text-[11px] font-bold text-slate-600" id="scoreCount"><?= $done ?> / <?= $total ?></span>
            </div>

            <div class="w-full bg-orange-100 h-3.5 rounded-full overflow-hidden shadow-inner">
                <div id="scoreBar" class="orange-gradient h-full rounded-full transition-all duration-300" style="width: <?= $percent ?>%"></div>
            </div>

            <p class="text-xs font-medium <?= $finished ? 'text-emerald-700' : 'text-slate-600' ?>" id="scoreMessage">
                <?php if ($batch['Status'] === 'failed'): ?>
                    This import failed before it was applied; nothing was imported.
                <?php elseif ($total === 0): ?>
                    Nothing needed rescoring.
                <?php elseif ($finished): ?>
                    Scoring finished for all <?= $total ?> accounts.
                <?php else: ?>
                    Scoring <?= $total ?> accounts in chunks of 100 — keep this tab open.
                <?php endif; ?>
            </p>

            <?php if (!$finished && $batch['Status'] === 'committed'): ?>
                <button type="button" id="startScoring" class="orange-gradient text-white px-5 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95">
                    <?= $done > 0 ? 'Resume scoring' : 'Start scoring' ?>
                </button>
            <?php endif; ?>

            <p class="text-[10px] text-red-700 font-bold hidden" id="scoreError" role="alert"></p>
        </div>

        <?php if ($finished): ?>
            <div class="glass-card p-5 rounded-3xl space-y-3">
                <h2 class="font-bold text-base text-slate-950">Done</h2>
                <div class="flex flex-wrap gap-2">
                    <a href="ranked_accounts.php" class="orange-gradient text-white px-4 py-2 rounded-xl font-bold text-xs shadow-md hover:opacity-95">View ranked accounts</a>
                    <a href="tasks.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">Distribute tasks</a>
                    <a href="import.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-600 hover:bg-white">Back to import</a>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php renderCoraClientScripts(); ?>
    <script>
    (function () {
        var btn = document.getElementById('startScoring');
        if (!btn) { return; }

        var bar = document.getElementById('scoreBar');
        var countEl = document.getElementById('scoreCount');
        var message = document.getElementById('scoreMessage');
        var errorEl = document.getElementById('scoreError');
        var total = <?= (int)$total ?>;
        var running = false;

        function paint(done, total) {
            var pct = total > 0 ? Math.floor(done / total * 100) : 100;
            bar.style.width = pct + '%';
            countEl.textContent = done + ' / ' + total;
        }

        btn.addEventListener('click', function () {
            if (running) { return; }
            running = true;
            btn.disabled = true;
            btn.textContent = 'Scoring…';
            errorEl.classList.add('hidden');

            function chunk() {
                var body = new FormData();
                body.append('csrf_token', <?= json_encode($csrfToken) ?>);
                body.append('action', 'score_chunk');
                body.append('ajax', '1');
                body.append('batch_id', <?= json_encode($batchId) ?>);

                fetch('import_progress.php?batch_id=<?= rawurlencode($batchId) ?>', {
                    method: 'POST',
                    body: body,
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (!data.ok) { throw new Error(data.error || 'Scoring failed.'); }
                        paint(data.done, data.total);
                        if (!data.finished) {
                            setTimeout(chunk, 150);
                            return;
                        }
                        message.textContent = 'Scoring finished for all ' + data.total + ' accounts.';
                        message.className = 'text-xs font-bold text-emerald-700';
                        var host = btn.closest('.glass-card');
                        var done = document.createElement('div');
                        done.className = 'glass-card p-5 rounded-3xl space-y-3';
                        done.innerHTML = '<h2 class="font-bold text-base text-slate-950">Done</h2>'
                            + '<div class="flex flex-wrap gap-2">'
                            + '<a href="ranked_accounts.php" class="orange-gradient text-white px-4 py-2 rounded-xl font-bold text-xs shadow-md">View ranked accounts</a>'
                            + '<a href="tasks.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700">Distribute tasks</a>'
                            + '<a href="import.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-600">Back to import</a>'
                            + '</div>';
                        if (host) {
                            host.after(done);
                        } else if (message.parentNode) {
                            message.parentNode.appendChild(done);
                        }
                        btn.remove();
                    })
                    .catch(function (err) {
                        running = false;
                        btn.disabled = false;
                        btn.textContent = 'Resume scoring';
                        errorEl.textContent = err.message || 'Scoring failed. You can reload and resume.';
                        errorEl.classList.remove('hidden');
                    });
            }

            chunk();
        });
    })();
    </script>
</body>
</html>
