<?php
/**
 * Import step 1 — upload.
 *
 * Validates the upload (extension, size, real MIME), parses it into staged
 * import_row records, deletes the file immediately and sends the admin to
 * column mapping. Nothing is written to customer/account here.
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

importCleanupStale($pdo);

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $movedPath = null;
    try {
        if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
            throw new RuntimeException('Invalid request token. Please reload and try again.');
        }

        $file = $_FILES['file'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = $file['error'] ?? UPLOAD_ERR_NO_FILE;
            throw new RuntimeException(match ($code) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'That file is larger than the server allows. Maximum size is 5 MB.',
                UPLOAD_ERR_PARTIAL    => 'The upload stopped before it finished. Please try again.',
                UPLOAD_ERR_NO_FILE    => 'Choose a spreadsheet to import.',
                default               => 'The upload failed. Please try again.',
            });
        }

        if ((int)$file['size'] <= 0) {
            throw new RuntimeException('That file is empty.');
        }
        if ((int)$file['size'] > IMPORT_MAX_BYTES) {
            throw new RuntimeException('That file is larger than 5 MB. Please split it into smaller batches.');
        }

        $originalName = basename((string)$file['name']);
        $originalName = preg_replace('/[^\w .()\-]+/u', '_', $originalName) ?: 'import';
        $extension    = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($extension, ['xlsx', 'csv'], true)) {
            throw new RuntimeException('Only .xlsx and .csv files can be imported. That file is ".' . $extension . '".');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string)$finfo->file($file['tmp_name']);

        $allowedMimes = [
            'xlsx' => [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
                'application/octet-stream',
            ],
            'csv'  => ['text/plain', 'text/csv', 'text/x-csv', 'application/csv', 'application/vnd.ms-excel'],
        ];
        $mimeOk = in_array($mime, $allowedMimes[$extension], true)
            || ($extension === 'csv' && str_starts_with($mime, 'text/'));
        if (!$mimeOk) {
            throw new RuntimeException('That file does not look like a real .' . $extension . ' file (detected ' . $mime . ').');
        }

        $hash = (string)hash_file('sha256', $file['tmp_name']);
        $mode = ($_POST['mode'] ?? '') === 'create_only' ? 'create_only' : 'create_update';
        $updatePhones = !empty($_POST['update_phones']);

        $movedPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'cora_import_' . bin2hex(random_bytes(8)) . '.' . $extension;
        if (!move_uploaded_file($file['tmp_name'], $movedPath)) {
            throw new RuntimeException('The upload could not be stored for parsing. Please try again.');
        }

        $parsed = importReadSpreadsheet($movedPath, $extension);

        $batchId = importStageBatch($pdo, $orgId, $userId, $originalName, $hash, $parsed, [
            'mode'          => $mode,
            'update_phones' => $updatePhones,
        ]);

        logActivity($pdo, $orgId, $userId, null, 'import_uploaded', json_encode([
            'file' => $originalName,
            'rows' => count($parsed['rows']),
        ]));

        header('Location: import_mapping.php?batch_id=' . urlencode($batchId));
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    } finally {
        if ($movedPath !== null && is_file($movedPath)) {
            @unlink($movedPath);
        }
    }
}

$recent = importRecentBatches($pdo, $orgId, 10);
$csrfToken = csrfGenerateToken();

$statusMeta = [
    'uploaded'   => ['label' => 'Uploaded', 'class' => 'bg-sky-100 text-sky-700'],
    'mapped'     => ['label' => 'Mapped', 'class' => 'bg-sky-100 text-sky-700'],
    'previewed'  => ['label' => 'Previewed', 'class' => 'bg-amber-100 text-amber-700'],
    'committing' => ['label' => 'Importing…', 'class' => 'bg-amber-100 text-amber-700'],
    'committed'  => ['label' => 'Committed', 'class' => 'bg-emerald-100 text-emerald-700'],
    'discarded'  => ['label' => 'Discarded', 'class' => 'bg-slate-100 text-slate-600'],
    'failed'     => ['label' => 'Failed', 'class' => 'bg-red-100 text-red-700'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Import borrowers and loans - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-4 md:p-6 relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="mx-auto max-w-[1200px] space-y-5 z-10 relative">
        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-extrabold text-slate-950 tracking-tight">Import borrowers and loans</h1>
                <p class="text-xs text-slate-600 font-medium mt-1">
                    Upload → map columns → preview → import. Nothing is saved until you confirm the preview.
                </p>
            </div>
            <a href="import_template.php" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-orange-600 hover:bg-white inline-flex items-center gap-2">
                <?= coraIcon('download', 'cora-icon') ?> Download template
            </a>
        </div>

        <?php if ($error !== ''): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-12 gap-5">
            <div class="col-span-12 lg:col-span-7 glass-card p-5 rounded-3xl space-y-4">
                <h2 class="font-bold text-base text-slate-950">1. Choose a spreadsheet</h2>
                <form method="POST" enctype="multipart/form-data" class="space-y-4">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                    <div>
                        <label class="text-[11px] font-bold text-slate-700" for="importFile">File (.xlsx or .csv, max 5 MB, 2,000 rows)</label>
                        <input type="file" id="importFile" name="file" required accept=".xlsx,.csv"
                               class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                    </div>

                    <fieldset class="space-y-2">
                        <legend class="text-[11px] font-bold text-slate-700">Existing loans</legend>
                        <label class="flex items-start gap-2 text-[11px] font-semibold text-slate-700">
                            <input type="radio" name="mode" value="create_update" checked class="mt-0.5 accent-orange-600">
                            <span>Create new and update existing <span class="text-slate-500 font-medium">(default)</span></span>
                        </label>
                        <label class="flex items-start gap-2 text-[11px] font-semibold text-slate-700">
                            <input type="radio" name="mode" value="create_only" class="mt-0.5 accent-orange-600">
                            <span>Create new only <span class="text-slate-500 font-medium">(skip loans already in CORA)</span></span>
                        </label>
                    </fieldset>

                    <label class="flex items-start gap-2 text-[11px] font-semibold text-slate-700">
                        <input type="checkbox" name="update_phones" value="1" class="mt-0.5 accent-orange-600">
                        <span>Also update phone numbers of existing borrowers</span>
                    </label>

                    <button type="submit" class="orange-gradient text-white px-5 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">
                        Upload and continue
                    </button>
                    <p class="text-[10px] text-slate-500 font-medium">
                        The uploaded file is parsed and deleted straight away; only a hash is kept.
                    </p>
                </form>
            </div>

            <div class="col-span-12 lg:col-span-5 glass-card p-5 rounded-3xl space-y-3">
                <h2 class="font-bold text-base text-slate-950">What the file needs</h2>
                <ul class="text-[11px] text-slate-600 font-medium space-y-1.5 list-disc pl-4">
                    <li>One header row in the first 10 rows, at least 3 column titles.</li>
                    <li>Loan reference, borrower name, phone, total payable and due date.</li>
                    <li>Either amount paid or outstanding balance.</li>
                    <li>Day-first dates (12/10/2026) and plain money like 1,200,000.</li>
                </ul>
                <p class="text-[10px] text-slate-500 font-medium">
                    Rows with errors are skipped; rows with warnings are imported and flagged.
                </p>
            </div>
        </div>

        <div class="glass-card p-5 rounded-3xl space-y-3">
            <h2 class="font-bold text-base text-slate-950">Recent imports</h2>
            <?php if ($recent === []): ?>
                <p class="text-xs text-slate-500 font-medium">No imports yet.</p>
            <?php else: ?>
                <div class="cora-table-scroll">
                    <table class="w-full text-left border-collapse cora-data-table">
                        <thead>
                            <tr class="text-[10px] text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60">
                                <th class="pb-2 pr-3">Date</th>
                                <th class="pb-2 pr-3">File</th>
                                <th class="pb-2 pr-3">By</th>
                                <th class="pb-2 pr-3">Status</th>
                                <th class="pb-2 pr-3">Rows</th>
                                <th class="pb-2">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                            <?php foreach ($recent as $b):
                                $meta = $statusMeta[$b['Status']] ?? ['label' => $b['Status'], 'class' => 'bg-slate-100 text-slate-600'];
                                $link = match ($b['Status']) {
                                    'uploaded', 'mapped' => 'import_mapping.php?batch_id=' . urlencode($b['Batch_ID']),
                                    'previewed'          => 'import_preview.php?batch_id=' . urlencode($b['Batch_ID']),
                                    'committed'          => 'import_progress.php?batch_id=' . urlencode($b['Batch_ID']),
                                    default              => null,
                                };
                            ?>
                            <tr>
                                <td class="py-2.5 pr-3 whitespace-nowrap"><?= htmlspecialchars(date('d M Y H:i', strtotime($b['Created_At'])), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 pr-3"><?= htmlspecialchars($b['File_Name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 pr-3"><?= htmlspecialchars((string)($b['Uploaded_By_Name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="py-2.5 pr-3">
                                    <span class="px-2.5 py-1 rounded-full text-[9px] font-extrabold uppercase <?= $meta['class'] ?>"><?= htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') ?></span>
                                </td>
                                <td class="py-2.5 pr-3 whitespace-nowrap text-[10px] text-slate-600">
                                    <?= (int)$b['Rows_Total'] ?> rows
                                    <?php if ((int)$b['Rows_Committed'] > 0): ?>
                                        · <?= (int)$b['Rows_Committed'] ?> imported
                                    <?php endif; ?>
                                </td>
                                <td class="py-2.5">
                                    <?php if ($link !== null): ?>
                                        <a href="<?= htmlspecialchars($link, ENT_QUOTES, 'UTF-8') ?>" class="glass-pill px-3 py-1.5 rounded-lg text-[10px] font-bold text-orange-700 hover:bg-white">
                                            <?= $b['Status'] === 'committed' && (int)$b['Scoring_Done'] < (int)$b['Scoring_Total'] ? 'Resume scoring' : 'Open' ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-[10px] text-slate-400 font-bold">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php renderCoraClientScripts(); ?>
</body>
</html>
