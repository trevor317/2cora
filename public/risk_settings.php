<?php
/**
 * Risk Settings – admin screen for editing scoring weights with CORA Aurex styling.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';

requireRole('admin');
requireCompanyScope();

$db    = getDbConnection($config);
$orgId = $_SESSION['organization_id'];
$userId = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

// Canonical parameter keys
const WEIGHT_KEYS = [
    'days_overdue'           => ['label' => 'Days overdue', 'unit' => 'Days (converted to % by system)'],
    'outstanding_balance'    => ['label' => 'Outstanding balance', 'unit' => 'Percentage (%)'],
    'missed_instalments'     => ['label' => 'Missed instalments', 'unit' => 'Days (converted to % by system)'],
    'failed_contact_attempts'=> ['label' => 'Failed contact attempts', 'unit' => 'Count (converted to % by system)'],
    'broken_promises'        => ['label' => 'Broken promises', 'unit' => 'Count (converted to % by system)'],
    'repayment_history'      => ['label' => 'Repayment history', 'unit' => 'Percentage (%)'],
];

// Engine defaults
const DEFAULTS = [
    'days_overdue'            => 25,
    'outstanding_balance'     => 20,
    'missed_instalments'      => 15,
    'failed_contact_attempts' => 10,
    'broken_promises'         => 20,
    'repayment_history'       => 10,
];

// Load current DB weights
$stmt = $db->prepare("
    SELECT rp.Parameter_Name, rp.Weight, rp.Updated_At, u.Full_Name
    FROM RISK_PARAMETERS rp
    LEFT JOIN `USER` u ON u.User_ID = rp.Updated_By
    WHERE rp.Organization_ID = ?
    ORDER BY rp.Updated_At DESC
");
$stmt->execute([$orgId]);
$rows = $stmt->fetchAll();

$savedWeights = [];
$lastChangedBy   = null;
$lastChangedAt   = null;
foreach ($rows as $i => $row) {
    $savedWeights[$row['Parameter_Name']] = (int)$row['Weight'];
    if ($i === 0) {
        $lastChangedBy = $row['Full_Name'];
        $lastChangedAt = $row['Updated_At'];
    }
}

$usingDefaults = empty($savedWeights);
$currentWeights = $usingDefaults ? DEFAULTS : $savedWeights;

// POST handler
$error   = null;
$success = false;
$formValues = $currentWeights;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid CSRF token. Please reload and try again.';
    } else {
        $submitted = [];
        $validationErr = null;
        $allowedKeys = array_keys(WEIGHT_KEYS);

        foreach ($_POST as $k => $v) {
            if ($k === 'csrf_token') continue;
            if (!in_array($k, $allowedKeys, true)) {
                $validationErr = "Unexpected field: " . htmlspecialchars($k);
                break;
            }
        }

        if (!$validationErr) {
            foreach ($allowedKeys as $key) {
                if (!array_key_exists($key, $_POST)) {
                    $validationErr = "Missing field: $key";
                    break;
                }
                $raw = $_POST[$key];
                if (!preg_match('/^\d+$/', trim($raw))) {
                    $validationErr = "\"" . WEIGHT_KEYS[$key]['label'] . "\" must be a whole number (0–100).";
                    break;
                }
                $val = (int)$raw;
                if ($val < 0 || $val > 100) {
                    $validationErr = "\"" . WEIGHT_KEYS[$key]['label'] . "\" must be between 0 and 100.";
                    break;
                }
                $submitted[$key] = $val;
            }
        }

        if (!$validationErr && !$error) {
            $total = array_sum($submitted);
            if ($total !== 100) {
                $validationErr = "Weights must total 100% (currently {$total}%).";
            }
        }

        $formValues = $submitted ?: $formValues;

        if ($validationErr) {
            $error = $validationErr;
        } else {
            try {
                $db->beginTransaction();
                $oldWeights = $currentWeights;

                foreach ($submitted as $paramName => $weight) {
                    $chk = $db->prepare("
                        SELECT Param_ID FROM RISK_PARAMETERS
                        WHERE Organization_ID = ? AND Parameter_Name = ?
                        LIMIT 1
                    ");
                    $chk->execute([$orgId, $paramName]);
                    $existing = $chk->fetchColumn();

                    if ($existing) {
                        $upd = $db->prepare("
                            UPDATE RISK_PARAMETERS
                            SET Weight = ?, Updated_By = ?, Updated_At = NOW()
                            WHERE Param_ID = ?
                        ");
                        $upd->execute([$weight, $userId, $existing]);
                    } else {
                        $ins = $db->prepare("
                            INSERT INTO RISK_PARAMETERS
                                (Organization_ID, Parameter_Name, Weight, Updated_By, Updated_At)
                            VALUES (?, ?, ?, ?, NOW())
                        ");
                        $ins->execute([$orgId, $paramName, $weight, $userId]);
                    }
                }

                $logStmt = $db->prepare("
                    INSERT INTO ACTIVITY_LOG
                        (Organization_ID, User_ID, Account_ID, Action, Description)
                    VALUES (?, ?, NULL, 'risk_weights_changed', ?)
                ");
                $logStmt->execute([
                    $orgId,
                    $userId,
                    json_encode(['old' => $oldWeights, 'new' => $submitted]),
                ]);

                $db->commit();
                $success = true;
                $currentWeights = $submitted;
                $formValues = $submitted;
                $lastChangedBy = $_SESSION['full_name'];
                $lastChangedAt = date('Y-m-d H:i:s');
                $usingDefaults = false;

            } catch (PDOException $e) {
                $db->rollBack();
                $error = 'Database error – changes not saved. Please try again.';
            }
        }
    }
}

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Risk Settings - CORA</title>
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
        <div class="glass-card p-6 rounded-3xl">
            <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Risk Scoring Settings</h1>
            <p class="text-xs text-orange-600 font-medium mt-1">Configure portfolio evaluation weights. Inputs in days/counts are automatically normalized into percentage weights by the system, summing exactly to 100%.</p>
            <?php if ($lastChangedBy && $lastChangedAt): ?>
                <span class="text-[10px] text-slate-500 font-semibold mt-1 block">Last changed by <strong><?= htmlspecialchars($lastChangedBy) ?></strong> on <?= htmlspecialchars(date('d M Y H:i', strtotime($lastChangedAt))) ?></span>
            <?php endif; ?>
        </div>

        <?php if ($usingDefaults && !$success): ?>
            <div class="glass-card p-4 rounded-2xl text-amber-700 bg-amber-50 font-bold text-xs">Using default weighting parameters; nothing customized yet.</div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs flex items-center justify-between">
                <span>Weights successfully saved. Existing scores are unchanged until you recalculate.</span>
                <a href="ranked_accounts.php" class="glass-pill px-4 py-2 rounded-xl text-orange-600 hover:bg-white shadow-sm font-bold transition">View Ranked Accounts</a>
            </div>
        <?php endif; ?>

        <!-- Form Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <form method="post" action="risk_settings.php" id="weightForm" class="space-y-6">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse max-w-3xl cora-data-table">
                        <thead>
                            <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                                <th class="pb-3">Scoring Factor</th>
                                <th class="pb-3">Input Type / Unit</th>
                                <th class="pb-3 w-36">Weight / Value</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                            <?php foreach (WEIGHT_KEYS as $key => $meta): ?>
                            <tr>
                                <td class="py-3.5"><label for="<?= $key ?>" class="font-bold text-slate-950"><?= htmlspecialchars($meta['label']) ?></label></td>
                                <td class="py-3.5 text-slate-500 text-[11px]"><?= htmlspecialchars($meta['unit']) ?></td>
                                <td>
                                    <input
                                        type="number"
                                        id="<?= $key ?>"
                                        name="<?= $key ?>"
                                        class="glass-pill w-32 text-xs rounded-xl px-3 py-2.5 outline-none shadow-inner weight-input font-bold"
                                        min="0" max="100" step="1"
                                        value="<?= (int)($formValues[$key] ?? 0) ?>"
                                        required
                                    >
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div id="totalDisplay" class="text-xs font-bold px-2"></div>

                <div class="flex items-center space-x-3 pt-2">
                    <button type="submit" id="saveBtn" class="orange-gradient text-white px-6 py-3 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Save Weights</button>
                    <button type="button" id="resetBtn" class="glass-pill px-6 py-3 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm transition">Reset to Defaults</button>
                </div>
            </form>
        </div>

    </div>

<script>
const DEFAULTS = <?= json_encode(DEFAULTS) ?>;
const inputs    = Array.from(document.querySelectorAll('.weight-input'));
const totalEl   = document.getElementById('totalDisplay');
const saveBtn   = document.getElementById('saveBtn');
const resetBtn  = document.getElementById('resetBtn');

function recalc() {
    const total = inputs.reduce((sum, el) => {
        const v = parseInt(el.value, 10);
        return sum + (Number.isFinite(v) && v >= 0 ? v : 0);
    }, 0);

    // Colours come from the Fjell tokens in includes/theme.php, so the weight
    // meter never carries its own palette.
    const token = (name) => getComputedStyle(document.documentElement)
        .getPropertyValue(name).trim();

    if (total === 100) {
        totalEl.textContent = 'Total Weight Sum: 100% ✓';
        totalEl.style.color = token('--color-success-ink') || token('--color-text');
        saveBtn.disabled = false;
        saveBtn.style.opacity = '1';
    } else {
        totalEl.textContent = `Invalid configuration: weights must total 100% (currently ${total}%)`;
        totalEl.style.color = token('--color-danger-ink') || token('--color-accent-ink') || token('--color-text');
        saveBtn.disabled = true;
        saveBtn.style.opacity = '0.5';
    }
}

inputs.forEach(el => el.addEventListener('input', recalc));
resetBtn.addEventListener('click', () => {
    inputs.forEach(el => {
        el.value = DEFAULTS[el.name] ?? 0;
    });
    recalc();
});

recalc();
</script>

</body>
</html>
