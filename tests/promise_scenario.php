<?php
/**
 * CLI scenario: score → promise → break → rescore
 * Run: C:\xampp\php\php.exe tests/promise_scenario.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/risk_inputs.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/risk_engine.php';
require_once __DIR__ . '/../includes/risk_save.php';

$pdo = getDbConnection($config);
$pdo->exec('USE cora_db');

// Pick a test account
$q = $pdo->query("
    SELECT a.Account_ID, c.Organization_ID, c.Full_Name
    FROM ACCOUNT a
    JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
    LIMIT 1
");
$row = $q->fetch();
if (!$row) { die("No accounts found\n"); }

$accountId = $row['Account_ID'];
$orgId     = $row['Organization_ID'];
echo "Test account : " . substr($accountId, 0, 8) . "…\n";
echo "Customer     : {$row['Full_Name']}\n\n";

// saveRiskScore reads session; fake it for CLI
$_SESSION['organization_id'] = $orgId;
$_SESSION['user_id']         = null;

// ── Step 1: initial score ────────────────────────────────────────────────────
$weights = getOrganizationWeights($pdo, $orgId);
$inputs  = getAccountRiskInputs($pdo, $accountId, $orgId);
if (empty($inputs)) { die("Could not load inputs\n"); }

$result = calculateRiskScore($inputs, $weights);
saveRiskScore($pdo, $accountId, $result, $weights);
echo "[1] Initial score  : {$result['score']}/100  ({$result['priority']})\n";
echo "    broken_promises input: {$inputs['broken_promises']}\n\n";

// ── Step 2: record a promise ─────────────────────────────────────────────────
$ins = $pdo->prepare("
    INSERT INTO PROMISE_TO_PAY (Account_ID, Promised_Date, Status, Notes)
    VALUES (?, ?, 'pending', 'CLI scenario test')
");
$ins->execute([$accountId, date('Y-m-d', strtotime('+7 days'))]);

$pFetch = $pdo->prepare("
    SELECT Promise_ID FROM PROMISE_TO_PAY
    WHERE Account_ID = ? AND Status = 'pending'
    ORDER BY Created_At DESC LIMIT 1
");
$pFetch->execute([$accountId]);
$promId = $pFetch->fetchColumn();
echo "[2] Promise recorded: " . substr($promId, 0, 8) . "…  date=" . date('d M Y', strtotime('+7 days')) . "\n\n";

// ── Step 3: mark broken ──────────────────────────────────────────────────────
$upd = $pdo->prepare("
    UPDATE PROMISE_TO_PAY
    SET Status = 'broken', Resolved_At = NOW()
    WHERE Promise_ID = ? AND Status = 'pending'
");
$upd->execute([$promId]);
echo "[3] Promise marked broken  (rows affected: {$upd->rowCount()})\n\n";

// ── Step 4: rescore ──────────────────────────────────────────────────────────
$diff = rescoreAccount($pdo, $accountId, $orgId);

// Fetch updated broken count for verification
$bc = $pdo->prepare("SELECT COUNT(*) FROM PROMISE_TO_PAY WHERE Account_ID = ? AND Status = 'broken'");
$bc->execute([$accountId]);
$brokenCount = (int)$bc->fetchColumn();

echo "[4] Rescore:\n";
echo "    Before : " . ($diff['old_score'] ?? '—') . "/100  (" . ($diff['old_priority'] ?? '—') . ")\n";
echo "    After  : {$diff['new_score']}/100  ({$diff['new_priority']})\n";
echo "    Broken promises in DB now: $brokenCount";
echo " (engine escalates to ≥High when count ≥ 3)\n\n";

if ($brokenCount >= 3) {
    echo "    ✓ Escalation threshold reached — priority forced to at least High\n";
} else {
    echo "    (Need " . (3 - $brokenCount) . " more broken promise(s) to hit escalation threshold)\n";
}
echo "\nDone.\n";
