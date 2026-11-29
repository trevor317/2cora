<?php
/**
 * Import step 3 — preview.
 *
 * Shows exactly what validateImportBatch() decided; import happens only when
 * the admin confirms here (step 4 is scoring on import_progress.php).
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
if (in_array($batch['Status'], ['committing', 'committed'], true)) {
    header('Location: import_progress.php?batch_id=' . urlencode($batchId));
    exit;
}
if ($batch['Status'] !== 'previewed') {
    header('Location: import_mapping.php?batch_id=' . urlencode($batchId));
    exit;
}

$headers = json_decode((string)$batch['Headers'], true) ?: [];
$options = json_decode((string)$batch['Options'], true) ?: [];
$csrfToken = csrfGenerateToken();
$error = '';

/* -------------------------------------------------------------------------
 * POST: discard / import
 * ---------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $isAjax = !empty($_POST['ajax']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        if ($isAjax) {
            http_response_code(419);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Session expired. Reload the page and try again.']);
            exit;
        }
        $error = 'Invalid request token. Please reload and try again.';
    } elseif ($action === 'discard') {
        try {
            discardImportBatch($pdo, $batchId, $orgId, $userId);
            header('Location: import.php?discarded=1');
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    } elseif ($action === 'import') {
        try {
            $result = commitImportBatch(
                $pdo,
                $batchId,
                $orgId,
                $userId,
                !empty($_POST['skip_warnings'])
            );

            if ($isAjax) {
                $fresh = importGetBatch($pdo, $batchId, $orgId);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'ok' => true,
                    'batch_id' => $batchId,
                    'created' => (int)$result['created'],
                    'updated' => (int)$result['updated'],
                    'skipped' => (int)$result['skipped'],
                    'scoring_total' => (int)($fresh['Scoring_Total'] ?? 0),
                ]);
                exit;
            }

            header('Location: import_progress.php?batch_id=' . urlencode($batchId)
                . '&created=' . (int)$result['created'] . '&updated=' . (int)$result['updated']);
            exit;
        } catch (Throwable $e) {
            if ($isAjax) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
                exit;
            }
            $error = $e->getMessage();
        }
    }
}

/* -------------------------------------------------------------------------
 * Error rows CSV (before any HTML)
 * ---------------------------------------------------------------------- */
if (($_GET['download'] ?? '') === 'errors') {
    $stmt = $pdo->prepare("
        SELECT Source_Row, Raw_Data, Messages FROM import_row
        WHERE Batch_ID = ? AND Row_Status = 'error'
        ORDER BY Source_Row ASC
    ");
    $stmt->execute([$batchId]);

    $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', pathinfo($batch['File_Name'], PATHINFO_FILENAME));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($safeName ?: 'import') . '-errors.csv"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $headerRow = $headers;
    $headerRow[] = 'Messages';
    fputcsv($out, array_map('importCsvCell', $headerRow));

    while ($row = $stmt->fetch()) {
        $cells = json_decode((string)$row['Raw_Data'], true) ?: [];
        $cells = array_pad(array_slice($cells, 0, count($headers)), count($headers), '');
        $texts = array_map(static fn($m) => $m['text'], importMessages($row));
        $cells[] = implode(' | ', $texts);
        fputcsv($out, array_map('importCsvCell', $cells));
    }
    fclose($out);
    exit;
}

/* -------------------------------------------------------------------------
 * Filter + pagination
 * ---------------------------------------------------------------------- */
$filter = (string)($_GET['status'] ?? 'all');
if (!in_array($filter, ['all', 'valid', 'warning', 'error', 'unchanged'], true)) {
    $filter = 'all';
}
$page = max(1, (int)($_GET['page'] ?? 1));

$where  = 'Batch_ID = ?';
$params = [$batchId];
if ($filter !== 'all') {
    $where   .= ' AND Row_Status = ?';
    $params[] = $filter;
}

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM import_row WHERE $where");
$countStmt->execute($params);
$filtered = (int)$countStmt->fetchColumn();

$pages = max(1, (int)ceil($filtered / 50));
$page  = min($page, $pages);
$offset = ($page - 1) * 50;

$rowStmt = $pdo->prepare("
    SELECT Row_ID, Source_Row, Raw_Data, Parsed_Data, Row_Status, Action, Messages
    FROM import_row
    WHERE $where
    ORDER BY Source_Row ASC
    LIMIT 50 OFFSET $offset
");
$rowStmt->execute($params);
$rows = $rowStmt->fetchAll();

$counters = [
    'total'     => (int)$batch['Rows_Total'],
    'create'    => (int)$batch['Rows_Create'],
    'update'    => (int)$batch['Rows_Update'],
    'unchanged' => (int)$batch['Rows_Unchanged'],
    'warning'   => (int)$batch['Rows_Warning'],
    'error'     => (int)$batch['Rows_Error'],
];
$importable = $counters['create'] + $counters['update'];

$statusBadge = static function (string $status): string {
    return match ($status) {
        'error'     => 'bg-red-100 text-red-700',
        'warning'   => 'bg-amber-100 text-amber-700',
        'unchanged' => 'bg-slate-100 text-slate-600',
        default     => 'bg-emerald-100 text-emerald-700',
    };
};

$money = static fn($v) => $v === null ? '—' : 'UGX ' . number_format((float)$v, 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Import preview - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-4 md:p-6 relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="mx-auto max-w-[1400px] space-y-5 z-10 relative">
        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <p class="text-[10px] font-extrabold uppercase tracking-widest text-orange-600">Step 3 of 4 · Preview</p>
                <h1 class="text-2xl font-extrabold text-slate-950 tracking-tight"><?= htmlspecialchars($batch['File_Name'], ENT_QUOTES, 'UTF-8') ?></h1>
                <p class="text-xs text-slate-600 font-medium mt-1">
                    <?= (int)$batch['Rows_Total'] ?> rows ·
                    hash <?= htmlspecialchars(substr((string)$batch['File_Hash'], 0, 12), ENT_QUOTES, 'UTF-8') ?> ·
                    uploaded <?= htmlspecialchars(date('d M Y H:i', strtotime($batch['Created_At'])), ENT_QUOTES, 'UTF-8') ?>
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <a href="import_mapping.php?batch_id=<?= urlencode($batchId) ?>" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">Back to mapping</a>
                <a href="import_preview.php?batch_id=<?= urlencode($batchId) ?>&download=errors" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-orange-700 hover:bg-white">Download error rows (CSV)</a>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3">
            <?php foreach ([
                ['Total rows', $counters['total'], 'text-slate-950'],
                ['Will create', $counters['create'], 'text-emerald-700'],
                ['Will update', $counters['update'], 'text-sky-700'],
                ['Unchanged', $counters['unchanged'], 'text-slate-600'],
                ['Warnings', $counters['warning'], 'text-amber-700'],
                ['Errors', $counters['error'], 'text-red-700'],
            ] as [$label, $value, $class]): ?>
                <div class="glass-card p-3.5 rounded-2xl">
                    <span class="block text-[9px] font-extrabold uppercase tracking-wider text-slate-500"><?= $label ?></span>
                    <span class="block text-xl font-extrabold <?= $class ?>"><?= (int)$value ?></span>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="glass-card p-4 rounded-2xl flex flex-wrap items-center gap-3">
            <form method="POST" id="importForm" class="flex items-center gap-3 flex-wrap">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="import">
                <label class="flex items-center gap-2 text-[11px] font-bold text-slate-700">
                    <input type="checkbox" name="skip_warnings" value="1" class="accent-orange-600">
                    Skip rows with warnings
                </label>
                <?php if ($importable > 0): ?>
                    <button type="submit" id="importSubmit"
                            class="orange-gradient text-white px-5 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition"
                            data-created="<?= (int)$counters['create'] ?>" data-updated="<?= (int)$counters['update'] ?>"
                            data-skipped="<?= (int)$counters['unchanged'] + (int)$counters['error'] ?>"
                            onclick="return confirm('Import ' + <?= (int)$importable ?> + ' rows? ' + <?= (int)$counters['create'] ?> + ' will be created, ' + <?= (int)$counters['update'] ?> + ' updated and ' + <?= (int)$counters['unchanged'] + (int)$counters['error'] ?> + ' skipped.');">
                        Import <?= (int)$importable ?> rows
                    </button>
                <?php else: ?>
                    <span class="text-[11px] font-bold text-amber-700">No importable rows — everything is unchanged or has errors.</span>
                <?php endif; ?>
            </form>
            <span class="text-[10px] text-slate-500 font-medium">Error rows are always skipped. Nothing is written before you click Import.</span>
            <form method="POST" class="ml-auto" onsubmit="return confirm('Discard this batch and its staged rows?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="discard">
                <button type="submit" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-red-600 hover:bg-white">Discard</button>
            </form>
        </div>

        <div class="glass-card p-4 rounded-3xl space-y-3">
            <div class="flex flex-wrap items-center gap-2">
                <?php foreach (['all' => 'All', 'valid' => 'Valid', 'warning' => 'Warnings', 'error' => 'Errors', 'unchanged' => 'Unchanged'] as $key => $label): ?>
                    <a href="import_preview.php?batch_id=<?= urlencode($batchId) ?>&status=<?= urlencode($key) ?>"
                       class="px-3 py-1.5 rounded-full text-[10px] font-extrabold uppercase tracking-wider <?= $filter === $key ? 'orange-gradient text-white' : 'glass-pill text-slate-700 hover:bg-white' ?>">
                        <?= $label ?>
                    </a>
                <?php endforeach; ?>
                <span class="ml-auto text-[10px] font-bold text-slate-500"><?= $filtered ?> row<?= $filtered === 1 ? '' : 's' ?></span>
            </div>

            <div class="cora-table-scroll">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-[9px] text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                            <th class="pb-2 pr-2">Row</th>
                            <th class="pb-2 pr-2">Status</th>
                            <th class="pb-2 pr-2">Action</th>
                            <th class="pb-2 pr-2">Loan ref</th>
                            <th class="pb-2 pr-2">Borrower</th>
                            <th class="pb-2 pr-2">Phone</th>
                            <th class="pb-2 pr-2">Total payable</th>
                            <th class="pb-2 pr-2">Amount paid</th>
                            <th class="pb-2 pr-2">Balance</th>
                            <th class="pb-2 pr-2">Due</th>
                            <th class="pb-2">Messages / changes</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-[11px] font-semibold text-slate-800">
                        <?php if ($rows === []): ?>
                            <tr><td colspan="11" class="py-5 text-center text-slate-500">No rows match this filter.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $row):
                            $p = json_decode((string)$row['Parsed_Data'], true) ?: [];
                            $msgs = importMessages($row);
                            $level = importRowLevel($row);
                        ?>
                            <tr>
                                <td class="py-2.5 pr-2 text-slate-500"><?= (int)$row['Source_Row'] ?></td>
                                <td class="py-2.5 pr-2">
                                    <span class="px-2 py-0.5 rounded-full text-[8px] font-extrabold uppercase <?= $statusBadge($level) ?>">
                                        <?= htmlspecialchars($level, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </td>
                                <td class="py-2.5 pr-2 text-[9px] uppercase font-bold text-slate-600"><?= htmlspecialchars((string)$row['Action'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 pr-2 whitespace-nowrap"><?= htmlspecialchars((string)($p['loan_reference'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 pr-2"><?= htmlspecialchars((string)($p['customer_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 pr-2 whitespace-nowrap"><?= htmlspecialchars((string)($p['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 pr-2 whitespace-nowrap"><?= $money($p['total_payable'] ?? null) ?></td>
                                <td class="py-2.5 pr-2 whitespace-nowrap"><?= $money($p['amount_paid'] ?? null) ?></td>
                                <td class="py-2.5 pr-2 whitespace-nowrap"><?= $money($p['outstanding_balance'] ?? null) ?></td>
                                <td class="py-2.5 pr-2 whitespace-nowrap"><?= htmlspecialchars((string)($p['due_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 space-y-1 min-w-[160px]">
                                    <?php foreach (($p['diff'] ?? []) as $change): ?>
                                        <div class="text-[10px] text-sky-700">
                                            <?= htmlspecialchars((string)$change['label'], ENT_QUOTES, 'UTF-8') ?>:
                                            <span class="text-slate-500"><?= htmlspecialchars((string)$change['old'], ENT_QUOTES, 'UTF-8') ?></span>
                                            →
                                            <span class="font-bold"><?= htmlspecialchars((string)$change['new'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php foreach ($msgs as $m): ?>
                                        <div class="text-[10px] <?= $m['level'] === 'error' ? 'text-red-700' : ($m['level'] === 'warning' ? 'text-amber-700' : 'text-slate-500') ?>">
                                            <?= htmlspecialchars((string)$m['text'], ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($pages > 1): ?>
                <div class="flex items-center justify-between gap-2 pt-1">
                    <?php $q = 'import_preview.php?batch_id=' . urlencode($batchId) . '&status=' . urlencode($filter) . '&page='; ?>
                    <a href="<?= htmlspecialchars($q . max(1, $page - 1), ENT_QUOTES, 'UTF-8') ?>"
                       class="glass-pill px-3 py-1.5 rounded-lg text-[10px] font-bold <?= $page <= 1 ? 'opacity-40 pointer-events-none' : 'hover:bg-white' ?>">Previous</a>
                    <span class="text-[10px] font-bold text-slate-500">Page <?= $page ?> of <?= $pages ?></span>
                    <a href="<?= htmlspecialchars($q . min($pages, $page + 1), ENT_QUOTES, 'UTF-8') ?>"
                       class="glass-pill px-3 py-1.5 rounded-lg text-[10px] font-bold <?= $page >= $pages ? 'opacity-40 pointer-events-none' : 'hover:bg-white' ?>">Next</a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php renderCoraClientScripts(); ?>

    <?php if ($importable > 0): ?>
    <div id="importModal" class="fixed inset-0 z-[70] hidden items-center justify-center p-4 bg-slate-950/45 backdrop-blur-sm" role="dialog" aria-modal="true" aria-labelledby="importModalTitle" aria-live="polite">
        <div class="glass-card w-full max-w-md rounded-3xl p-6 space-y-4 bg-white/95 shadow-2xl">
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-2xl orange-gradient text-white flex items-center justify-center shrink-0 shadow-md">
                    <?= coraIcon('file-import', 'cora-icon') ?>
                </div>
                <div class="min-w-0">
                    <h2 id="importModalTitle" class="text-base font-extrabold text-slate-950">Importing your sheet</h2>
                    <p id="importModalStatus" class="text-xs text-slate-600 font-medium mt-0.5">Writing rows into CORA…</p>
                </div>
                <button type="button" id="importModalClose" class="ml-auto glass-pill w-8 h-8 rounded-full text-slate-500 hover:bg-white hidden" aria-label="Close">&times;</button>
            </div>

            <div>
                <div class="w-full bg-orange-100 h-3 rounded-full overflow-hidden shadow-inner">
                    <div id="importModalBar" class="orange-gradient h-full rounded-full transition-all duration-300" style="width: 0%"></div>
                </div>
                <div class="flex items-center justify-between mt-1.5 text-[10px] font-bold text-slate-500">
                    <span id="importModalCount">0 / <?= (int)$importable ?></span>
                    <span id="importModalPhase">Import</span>
                </div>
            </div>

            <p id="importModalError" class="hidden text-[11px] font-bold text-red-700 bg-red-50 rounded-xl p-3"></p>

            <div id="importModalActions" class="hidden flex flex-wrap items-center gap-2 pt-1">
                <a href="ranked_accounts.php" class="orange-gradient text-white px-4 py-2 rounded-xl font-bold text-xs shadow-md hover:opacity-95">View ranked accounts</a>
                <a href="import.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">Back to import</a>
                <a href="import_progress.php?batch_id=<?= urlencode($batchId) ?>" id="importModalResume" class="hidden glass-pill px-4 py-2 rounded-xl text-xs font-bold text-orange-700 hover:bg-white">Resume scoring</a>
            </div>
        </div>
    </div>

    <script>
    (function () {
        var form = document.getElementById('importForm');
        if (!form || !window.fetch || !window.FormData) { return; }

        var btn      = document.getElementById('importSubmit');
        var modal    = document.getElementById('importModal');
        var closeBtn = document.getElementById('importModalClose');
        var title    = document.getElementById('importModalTitle');
        var status   = document.getElementById('importModalStatus');
        var bar      = document.getElementById('importModalBar');
        var countEl  = document.getElementById('importModalCount');
        var phaseEl  = document.getElementById('importModalPhase');
        var errorEl  = document.getElementById('importModalError');
        var actions  = document.getElementById('importModalActions');
        var resume   = document.getElementById('importModalResume');
        var csrf     = (form.querySelector('[name="csrf_token"]') || {}).value || '';
        var running  = true;

        function show() {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
            document.body.classList.add('overflow-hidden');
        }
        function hide() {
            if (running) { return; }
            modal.classList.add('hidden');
            modal.classList.remove('flex');
            document.body.classList.remove('overflow-hidden');
        }
        function paint(done, total, phase) {
            var pct = total > 0 ? Math.max(0, Math.min(100, Math.floor(done / total * 100))) : 100;
            bar.style.width = pct + '%';
            countEl.textContent = done + ' / ' + total;
            if (phase) { phaseEl.textContent = phase; }
        }
        function finish() {
            running = false;
            closeBtn.classList.remove('hidden');
            actions.classList.remove('hidden');
        }
        function done(data) {
            title.textContent = 'Import complete';
            status.textContent = data.created + ' created · ' + data.updated + ' updated · '
                + data.skipped + ' skipped. Risk scores are up to date.';
            paint(1, 1, 'Done');
            finish();
        }
        function scoringStopped(data, message) {
            title.textContent = 'Imported — scoring stopped';
            status.textContent = data.created + ' created · ' + data.updated + ' updated · '
                + data.skipped + ' skipped. Rows are saved; scoring can be resumed.';
            errorEl.textContent = message;
            errorEl.classList.remove('hidden');
            resume.href = 'import_progress.php?batch_id=' + encodeURIComponent(data.batch_id);
            resume.classList.remove('hidden');
            finish();
        }
        function failed(message) {
            title.textContent = 'Import failed';
            status.textContent = 'Nothing was written to customers or accounts.';
            errorEl.textContent = message || 'Please try again.';
            errorEl.classList.remove('hidden');
            phaseEl.textContent = 'Failed';
            finish();
        }
        function readJson(response) {
            return response.json().catch(function () {
                throw new Error('The server did not return JSON (HTTP ' + response.status + '). Reload and try again.');
            });
        }
        function scoreLoop(data, total) {
            if (total <= 0) { done(data); return; }

            var body = new FormData();
            body.append('csrf_token', csrf);
            body.append('action', 'score_chunk');
            body.append('ajax', '1');
            body.append('batch_id', data.batch_id);

            fetch('import_progress.php?batch_id=' + encodeURIComponent(data.batch_id), {
                method: 'POST', body: body, credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(readJson)
                .then(function (chunk) {
                    if (!chunk.ok) { throw new Error(chunk.error || 'Scoring failed.'); }
                    paint(chunk.done, chunk.total, 'Scoring accounts');
                    if (chunk.finished) { done(data); return; }
                    setTimeout(function () { scoreLoop(data, total); }, 120);
                })
                .catch(function (err) { scoringStopped(data, err.message); });
        }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!running) { return; }

            btn.disabled = true;
            btn.textContent = 'Importing…';
            errorEl.classList.add('hidden');
            actions.classList.add('hidden');
            show();
            title.textContent = 'Importing your sheet';
            status.textContent = 'Writing rows into CORA…';
            paint(0, <?= (int)$importable ?>, 'Import');

            var body = new FormData(form);
            body.append('ajax', '1');

            fetch(window.location.href, {
                method: 'POST', body: body, credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(readJson)
                .then(function (data) {
                    if (!data.ok) { throw new Error(data.error || 'Import failed.'); }
                    var total = data.scoring_total || 0;
                    status.textContent = 'Rows written. Scoring ' + total + ' account' + (total === 1 ? '' : 's') + '…';
                    paint(0, total, 'Scoring accounts');
                    scoreLoop(data, total);
                })
                .catch(function (err) { failed(err.message); });
        });

        closeBtn.addEventListener('click', hide);
    })();
    </script>
    <?php endif; ?>
</body>
</html>
