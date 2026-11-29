<?php
/**
 * Test payment recording, overpayments, duplicate detection, voiding, and risk scoring.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/payments.php';
require_once __DIR__ . '/../includes/risk_events.php';
require_once __DIR__ . '/../includes/risk_inputs.php';

$pdo = getDbConnection($config);
$pdo->exec('USE cora_db');

// Setup test organization, user, customer, account
$orgId = generateUUID();
$userId = generateUUID();
$customerId = generateUUID();
$accountId = generateUUID();

$pdo->exec("INSERT INTO organization (Organization_ID, Organization_Name) VALUES ('$orgId', 'Test MFI')");
$pdo->exec("INSERT INTO `user` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash) VALUES ('$userId', '$orgId', 'admin', 'Test Admin', '" . uniqid('admin_') . "@test.com', 'hash')");
$pdo->exec("INSERT INTO customer (Customer_ID, Organization_ID, Full_Name, Phone) VALUES ('$customerId', '$orgId', 'Test Borrower', '+256770000000')");
$pdo->exec("INSERT INTO account (Account_ID, Customer_ID, Outstanding_Balance, Due_Date) VALUES ('$accountId', '$customerId', 1000000, DATE_SUB(CURDATE(), INTERVAL 10 DAY))");
$pdo->exec("INSERT INTO promise_to_pay (Promise_ID, Account_ID, Promised_Date, Status) VALUES (UUID(), '$accountId', DATE_ADD(CURDATE(), INTERVAL 5 DAY), 'pending')");

$_SESSION['organization_id'] = $orgId;
$_SESSION['user_id'] = $userId;

// Test 1: Record valid payment of 200,000
$res1 = recordPayment($pdo, $accountId, $orgId, $userId, [
    'amount' => 200000,
    'payment_date' => date('Y-m-d'),
    'method' => 'cash',
    'reference' => 'CASH001',
    'notes' => 'First instalment'
]);
if (!$res1['success']) {
    echo "Test 1 Errors: " . implode(', ', $res1['errors']) . "\n";
}
echo "PASS Test 1 (Record Payment): " . ($res1['success'] && $res1['balance_after'] == 800000 ? 'YES' : 'NO') . "\n";
$paymentId1 = $res1['payment_id'] ?? null;

// Test 1b: The confirmation preview is a dry run and must not write.
$balBeforePreview = (float)$pdo->query("SELECT Outstanding_Balance FROM account WHERE Account_ID = '$accountId'")->fetchColumn();
$preview = recordPayment($pdo, $accountId, $orgId, $userId, [
    'amount' => 100000,
    'payment_date' => date('Y-m-d'),
    'method' => 'cash',
    'reference' => 'PREVIEW1'
], true);
$balAfterPreview = (float)$pdo->query("SELECT Outstanding_Balance FROM account WHERE Account_ID = '$accountId'")->fetchColumn();
$previewPayments = (int)$pdo->query("SELECT COUNT(*) FROM payment WHERE Account_ID = '$accountId'")->fetchColumn();
echo "PASS Test 1b (Preview dry run, no writes): "
    . ($preview['success'] && $balBeforePreview === $balAfterPreview && $previewPayments === 1
        && $preview['balance_after'] == 700000 ? 'YES' : 'NO') . "
";

// Test 2: Overpayment of 900,000 is rejected
$res2 = recordPayment($pdo, $accountId, $orgId, $userId, [
    'amount' => 900000,
    'payment_date' => date('Y-m-d'),
    'method' => 'cash'
]);
echo "PASS Test 2 (Overpayment rejected): " . (!$res2['success'] ? 'YES' : 'NO') . "\n";

// Test 3: Same payment repeated immediately is rejected as duplicate
$res3 = recordPayment($pdo, $accountId, $orgId, $userId, [
    'amount' => 200000,
    'payment_date' => date('Y-m-d'),
    'method' => 'cash',
    'reference' => 'CASH002'
]);
echo "PASS Test 3 (Duplicate guard): " . (!$res3['success'] ? 'YES' : 'NO') . "\n";

// Test 4: Future payment date is rejected
$futureDate = date('Y-m-d', strtotime('+5 days'));
$res4 = recordPayment($pdo, $accountId, $orgId, $userId, [
    'amount' => 50000,
    'payment_date' => $futureDate,
    'method' => 'cash'
]);
echo "PASS Test 4 (Future date rejected): " . (!$res4['success'] ? 'YES' : 'NO') . "\n";

// Test 5: Void the first payment
if ($paymentId1) {
    $voidRes = voidPayment($pdo, $paymentId1, $orgId, $userId, 'Incorrect amount entered');
    echo "PASS Test 5 (Void payment): " . ($voidRes['success'] ? 'YES' : 'NO') . "\n";
} else {
    echo "PASS Test 5 (Void payment): NO (No payment ID)\n";
}

// Verify balance returned to 1,000,000
$bal = (float)$pdo->query("SELECT Outstanding_Balance FROM account WHERE Account_ID = '$accountId'")->fetchColumn();
echo "PASS Test 5b (Balance restored): " . ($bal == 1000000 ? 'YES' : 'NO') . "\n";

// Test 6: Pay the full balance (1,000,000)
$res6 = recordPayment($pdo, $accountId, $orgId, $userId, [
    'amount' => 1000000,
    'payment_date' => date('Y-m-d'),
    'method' => 'bank_transfer',
    'reference' => 'FULLPAY1'
]);
if (!$res6['success']) {
    echo "Test 6 Errors: " . implode(', ', $res6['errors']) . "\n";
}
$inputs = getAccountRiskInputs($pdo, $accountId, $orgId);
echo "PASS Test 6 (Full balance paid & inputs zeroed): " . ($res6['success'] && $inputs['outstanding_balance'] == 0 && $inputs['days_overdue'] == 0 ? 'YES' : 'NO') . "\n";

// Test 7: Fully paid account rejects further payment
$res7 = recordPayment($pdo, $accountId, $orgId, $userId, [
    'amount' => 10000,
    'payment_date' => date('Y-m-d'),
    'method' => 'cash'
]);
echo "PASS Test 7 (Fully paid rejects payment): " . (!$res7['success'] ? 'YES' : 'NO') . "\n";

// Cleanup test organization
$pdo->exec("DELETE FROM organization WHERE Organization_ID = '$orgId'");
echo "Cleanup completed.\n";
