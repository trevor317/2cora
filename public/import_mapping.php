<?php
/**
 * Import step 2 — column mapping.
 *
 * Auto-detects headers, lets the admin correct them, then validates every
 * staged row (nothing is written to customer/account).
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

$headers = json_decode((string)$batch['Headers'], true) ?: [];
$options = json_decode((string)$batch['Options'], true) ?: [];
$mapping = json_decode((string)$batch['Mapping'], true) ?: [];
$errors  = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid request token. Please reload and try again.';
    } elseif (($_POST['action'] ?? '') === 'discard') {
        try {
            discardImportBatch($pdo, $batchId, $orgId, $userId);
            header('Location: import.php?discarded=1');
            exit;
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    } elseif (($_POST['action'] ?? '') === 'save_mapping') {
        $submitted = [];
        foreach (array_keys(IMPORT_FIELD_DEFS) as $field) {
            $value = $_POST['map'][$field] ?? '-1';
            $submitted[$field] = ($value === '-1' || $value === '') ? null : (int)$value;
        }

        [$clean, $mapErrors] = importValidateMapping($submitted, count($headers));
        if ($mapErrors !== []) {
            $errors = $mapErrors;
            $mapping = $submitted;
        } else {
            try {
                $stmt = $pdo->prepare("
                    UPDATE import_batch SET Mapping = ?, Status = 'mapped'
                    WHERE Batch_ID = ? AND Organization_ID = ? AND Status IN ('uploaded','mapped','previewed')
                ");
                $stmt->execute([json_encode($clean), $batchId, $orgId]);

                validateImportBatch($pdo, $batchId, $orgId);
                header('Location: import_preview.php?batch_id=' . urlencode($batchId));
                exit;
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
    }
} else {
    $detected = importDetectMapping($headers);
    if ($mapping === []) {
        $mapping = $detected;
    } else {
        // A batch staged before detection improved keeps its saved choices, but
        // any required/optional field left empty is filled from the headers so
        // the admin does not have to notice the gap by hand.
        foreach ($detected as $field => $index) {
            if (!array_key_exists($field, $mapping) || $mapping[$field] === null || $mapping[$field] === '') {
                $mapping[$field] = $index;
            }
        }
    }
}

// Duplicate upload warning: same hash already committed for this organization.
$dupStmt = $pdo->prepare("
    SELECT Batch_ID, Committed_At FROM import_batch
    WHERE Organization_ID = ? AND File_Hash = ? AND Status = 'committed' AND Batch_ID <> ?
    ORDER BY Committed_At DESC LIMIT 1
");
$dupStmt->execute([$orgId, $batch['File_Hash'], $batchId]);
$duplicate = $dupStmt->fetch() ?: null;

// First rows for the sample previews.
$sampleStmt = $pdo->prepare("SELECT Raw_Data FROM import_row WHERE Batch_ID = ? ORDER BY Row_ID ASC LIMIT 3");
$sampleStmt->execute([$batchId]);
$sampleRows = [];
foreach ($sampleStmt->fetchAll() as $r) {
    $sampleRows[] = json_decode((string)$r['Raw_Data'], true) ?: [];
}

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Map import columns - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-4 md:p-6 relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="mx-auto max-w-[1100px] space-y-5 z-10 relative">
        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <p class="text-[10px] font-extrabold uppercase tracking-widest text-orange-600">Step 2 of 4 · Column mapping</p>
                <h1 class="text-2xl font-extrabold text-slate-950 tracking-tight"><?= htmlspecialchars($batch['File_Name'], ENT_QUOTES, 'UTF-8') ?></h1>
                <p class="text-xs text-slate-600 font-medium mt-1"><?= count($headers) ?> columns · <?= (int)$batch['Rows_Total'] ?> data rows</p>
            </div>
            <a href="import.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">Cancel upload</a>
        </div>

        <?php if ($errors !== []): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs space-y-1">
                <?php foreach ($errors as $e): ?>
                    <p><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($duplicate): ?>
            <div class="glass-card p-4 rounded-2xl text-amber-800 bg-amber-50 font-bold text-xs">
                This exact file was imported on
                <?= htmlspecialchars(date('d M Y H:i', strtotime($duplicate['Committed_At'])), ENT_QUOTES, 'UTF-8') ?>.
                You can continue (existing loans will be matched and updated), or cancel.
            </div>
        <?php endif; ?>

        <form method="POST" class="glass-card p-5 rounded-3xl space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save_mapping">

            <div class="space-y-3">
                <?php foreach (IMPORT_FIELD_DEFS as $field => $def):
                    $selected = isset($mapping[$field]) && $mapping[$field] !== null && $mapping[$field] !== '' ? (int)$mapping[$field] : -1;
                ?>
                <div class="glass-pill p-3 rounded-2xl grid grid-cols-12 gap-3 items-start">
                    <div class="col-span-12 md:col-span-4">
                        <label class="block text-[11px] font-extrabold text-slate-800" for="map_<?= $field ?>">
                            <?= htmlspecialchars($def['label'], ENT_QUOTES, 'UTF-8') ?>
                            <?php if ($def['required']): ?><span class="text-orange-600">*</span><?php endif; ?>
                        </label>
                        <span class="block text-[9px] text-slate-500 font-medium"><?= htmlspecialchars($field, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="col-span-12 md:col-span-5">
                        <select id="map_<?= $field ?>" name="map[<?= $field ?>]" data-import-map
                                class="glass-pill w-full text-xs rounded-xl px-2.5 py-2 outline-none">
                            <option value="-1">(not in file)</option>
                            <?php foreach ($headers as $index => $header): ?>
                                <option value="<?= (int)$index ?>" <?= $selected === (int)$index ? 'selected' : '' ?>>
                                    <?= htmlspecialchars((string)$header, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-span-12 md:col-span-3">
                        <div class="text-[9px] text-slate-500 font-bold uppercase tracking-wider">Sample</div>
                        <ul class="text-[10px] text-slate-700 font-semibold space-y-0.5 mt-0.5" data-import-samples="<?= $field ?>">
                            <?php if ($selected >= 0): ?>
                                <?php for ($i = 0; $i < 3; $i++):
                                    $value = $sampleRows[$i][$selected] ?? '';
                                ?>
                                    <li class="truncate"><?= $value === '' ? '—' : htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') ?></li>
                                <?php endfor; ?>
                            <?php else: ?>
                                <li class="text-slate-400">—</li>
                            <?php endif; ?>
                        </ul>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="flex flex-wrap items-center gap-2 pt-1">
                <button type="submit" class="orange-gradient text-white px-5 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">
                    Save mapping and validate
                </button>
                <span class="text-[10px] text-slate-500 font-medium">Required fields are marked *. One column per field.</span>
            </div>
        </form>

        <form method="POST" onsubmit="return confirm('Discard this upload? Nothing has been imported.');">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="discard">
            <button type="submit" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-red-600 hover:bg-white">Discard upload</button>
        </form>
    </div>

    <?php renderCoraClientScripts(); ?>
    <script>
    (function () {
        var samples = <?= json_encode(array_map(static function ($row) {
            return array_map(static fn($v) => $v === null ? '' : (string)$v, $row);
        }, $sampleRows), JSON_UNESCAPED_UNICODE) ?>;

        document.querySelectorAll('[data-import-map]').forEach(function (select) {
            var field = select.name.replace('map[', '').replace(']', '');
            var list = document.querySelector('[data-import-samples="' + field + '"]');
            if (!list) { return; }

            function paint() {
                var index = parseInt(select.value, 10);
                list.innerHTML = '';
                if (isNaN(index) || index < 0) {
                    var dash = document.createElement('li');
                    dash.className = 'text-slate-400';
                    dash.textContent = '—';
                    list.appendChild(dash);
                    return;
                }
                for (var i = 0; i < 3; i++) {
                    var item = document.createElement('li');
                    item.className = 'truncate';
                    var value = (samples[i] && samples[i][index] !== undefined) ? samples[i][index] : '';
                    item.textContent = value === '' ? '—' : value;
                    list.appendChild(item);
                }
            }
            select.addEventListener('change', paint);
        });
    })();
    </script>
</body>
</html>
