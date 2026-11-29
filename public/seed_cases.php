<?php
/**
 * Demo data seeder — CLI only.
 *
 * Creates 50 customers/accounts across the risk bands, with payments, promises
 * and risk scores computed by the real engine (same input keys it expects).
 *
 * Usage:
 *   php public/seed_cases.php            # asks for confirmation
 *   php public/seed_cases.php --force    # no prompt
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("This seeder must be run from the command line.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/risk_engine.php';
require_once __DIR__ . '/../includes/risk_save.php';

$pdo = getDbConnection($config);

$orgStmt = $pdo->query("SELECT Organization_ID, Organization_Name FROM ORGANIZATION ORDER BY Created_At LIMIT 1");
$org = $orgStmt->fetch();
if (!$org) {
    die("No organization found. Run setup_admin.php first.\n");
}
$orgId = $org['Organization_ID'];

$userStmt = $pdo->prepare("SELECT User_ID FROM `USER` WHERE Organization_ID = ? ORDER BY Created_At LIMIT 1");
$userStmt->execute([$orgId]);
$userId = $userStmt->fetchColumn();
if (!$userId) {
    die("No user found in that organization. Run setup_admin.php first.\n");
}

$force = in_array('--force', $argv ?? [], true);
if (!$force) {
    fwrite(STDOUT, "Add 50 demo customers to \"{$org['Organization_Name']}\"? [y/N] ");
    $answer = trim((string)fgets(STDIN));
    if (strtolower($answer) !== 'y') {
        echo "Cancelled.\n";
        exit(0);
    }
}

$weights = getOrganizationWeights($pdo, $orgId);

// name, phone, days overdue, balance, missed instalments, failed attempts,
// broken promises, repayment history percentage (higher = better payer)
$profiles = [
    ["Kayanja Moses", "+256 772 100201", 35, 1250000, 4, 1, 0, 95],
    ["Akwero Grace", "+256 753 100202", 52, 2800000, 6, 2, 2, 85],
    ["Mwesigwa Ronald", "+256 782 100203", 12, 850000, 2, 0, 0, 90],
    ["Namubiru Prossy", "+256 701 100204", 65, 4200000, 8, 3, 3, 70],
    ["Tumwesigye Godfrey", "+256 774 100205", 5, 500000, 1, 0, 0, 98],
    ["Nankya Aisha", "+256 752 100206", 45, 1950000, 5, 2, 1, 88],
    ["Ochieng Denis", "+256 783 100207", 18, 1100000, 3, 1, 0, 92],
    ["Nabagereka Sarah", "+256 702 100208", 88, 5500000, 10, 4, 4, 60],
    ["Byaruhanga Patrick", "+256 776 100209", 2, 350000, 0, 0, 0, 100],
    ["Mukasa David", "+256 754 100210", 30, 1400000, 4, 1, 1, 90],
    ["Amongin Betty", "+256 785 100211", 50, 2300000, 5, 2, 2, 82],
    ["Kigozi Samuel", "+256 704 100212", 8, 750000, 1, 0, 0, 96],
    ["Nalubega Harriet", "+256 778 100213", 75, 4800000, 9, 3, 3, 65],
    ["Ssemakula Joseph", "+256 756 100214", 15, 950000, 2, 1, 0, 93],
    ["Akello Mary", "+256 787 100215", 42, 1800000, 4, 2, 1, 87],
    ["Lubega Richard", "+256 706 100216", 0, 400000, 0, 0, 0, 100],
    ["Nanteza Olivia", "+256 771 100217", 25, 1200000, 3, 1, 0, 94],
    ["Ouma Christopher", "+256 751 100218", 60, 3100000, 7, 3, 2, 75],
    ["Namugenyi Brenda", "+256 781 100219", 10, 600000, 1, 0, 0, 97],
    ["Kato Robert", "+256 703 100220", 95, 6200000, 12, 5, 5, 50],
    ["Nambatya Jackie", "+256 773 100221", 38, 1650000, 4, 2, 1, 89],
    ["Mugenyi Ivan", "+256 755 100222", 20, 1050000, 3, 1, 0, 91],
    ["Akandwanaho Justus", "+256 784 100223", 4, 450000, 0, 0, 0, 99],
    ["Nagawa Phionah", "+256 705 100224", 55, 2750000, 6, 2, 2, 80],
    ["Walusimbi Fred", "+256 777 100225", 82, 5100000, 9, 4, 4, 58],
    ["Nanteza Zulaika", "+256 757 100226", 14, 880000, 2, 1, 0, 94],
    ["Okello Bosco", "+256 788 100227", 32, 1500000, 4, 1, 1, 89],
    ["Namutebi Aisha", "+256 707 100228", 70, 4300000, 8, 3, 3, 68],
    ["Kibirige Ronald", "+256 779 100229", 1, 300000, 0, 0, 0, 100],
    ["Nanyonjo Christine", "+256 759 100230", 48, 2100000, 5, 2, 2, 84],
    ["Ssebagala Medard", "+256 789 100231", 22, 1150000, 3, 1, 0, 92],
    ["Namusoke Juliet", "+256 708 100232", 62, 3400000, 7, 3, 2, 73],
    ["Wandera Moses", "+256 770 100233", 6, 550000, 1, 0, 0, 98],
    ["Nakitto Joan", "+256 750 100234", 40, 1750000, 4, 2, 1, 88],
    ["Musoke Brian", "+256 780 100235", 90, 5800000, 11, 4, 5, 55],
    ["Apio Rebecca", "+256 709 100236", 16, 920000, 2, 1, 0, 93],
    ["Kisakye Edward", "+256 775 100237", 28, 1350000, 3, 1, 1, 90],
    ["Nalwanga Diana", "+256 758 100238", 58, 2900000, 6, 3, 2, 78],
    ["Bukenya Henry", "+256 786 100239", 9, 650000, 1, 0, 0, 97],
    ["Nassozi Gorreti", "+256 700 100240", 78, 4900000, 9, 3, 4, 62],
    ["Muwonge Rogers", "+256 772 100241", 3, 380000, 0, 0, 0, 100],
    ["Nankya Susan", "+256 753 100242", 36, 1600000, 4, 2, 1, 89],
    ["Odongkara Charles", "+256 782 100243", 24, 1250000, 3, 1, 0, 92],
    ["Namata Doreen", "+256 701 100244", 68, 4100000, 8, 3, 3, 70],
    ["Kiggundu Paul", "+256 774 100245", 11, 700000, 1, 0, 0, 96],
    ["Nalubega Racheal", "+256 752 100246", 46, 2050000, 5, 2, 2, 85],
    ["Ssentongo Baker", "+256 783 100247", 19, 980000, 2, 1, 0, 93],
    ["Namubiru Teddy", "+256 702 100248", 85, 5300000, 10, 4, 4, 57],
    ["Kayanja Hakim", "+256 776 100249", 7, 520000, 1, 0, 0, 98],
    ["Akelo Sarah", "+256 754 100250", 33, 1450000, 4, 1, 1, 90],
];

$pdo->beginTransaction();

try {
    $inserted = 0;

    foreach ($profiles as [$fullName, $phone, $daysOverdue, $balance, $missed, $failed, $broken, $repaymentPct]) {
        $custId = generateUUID();
        $accId  = generateUUID();

        $stmtCust = $pdo->prepare("
            INSERT INTO CUSTOMER (Customer_ID, Organization_ID, Full_Name, Phone, Created_At)
            VALUES (?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY))
        ");
        $stmtCust->execute([$custId, $orgId, $fullName, $phone, mt_rand(30, 180)]);

        $dueDate = date('Y-m-d', strtotime("-{$daysOverdue} days"));
        $stmtAcc = $pdo->prepare("
            INSERT INTO ACCOUNT (Account_ID, Customer_ID, Outstanding_Balance, Principal_Amount, Due_Date, Days_Overdue, Missed_Instalments, Created_At)
            VALUES (?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY))
        ");
        $stmtAcc->execute([$accId, $custId, $balance, $balance, $dueDate, max(0, $daysOverdue), $missed, mt_rand(30, 180)]);

        // Turn the profile's repayment percentage into amount_paid/total_payable
        // so the engine's repayment_history factor is meaningful.
        $paidFraction = min(99, max(0, $repaymentPct)) / 100;
        $totalPayable = $paidFraction >= 1
            ? $balance
            : round($balance / (1 - $paidFraction), 2);
        $amountPaid = round($totalPayable - $balance, 2);

        $inputs = [
            'days_overdue'        => max(0, $daysOverdue),
            'outstanding_balance' => (float)$balance,
            'total_payable'       => (float)$totalPayable,
            'missed_instalments'  => (int)$missed,
            'failed_attempts'     => (int)$failed,
            'broken_promises'     => (int)$broken,
            'amount_paid'         => (float)$amountPaid,
        ];

        $scoreResult = calculateRiskScore($inputs, $weights);
        saveRiskScore($pdo, $accId, $scoreResult, $weights);

        // A single historical payment row reflecting part of the amount paid.
        if ($amountPaid > 0 && mt_rand(0, 1) === 1) {
            $payAmount = round(min($amountPaid, (float)$balance * 0.2), 2);
            if ($payAmount > 0) {
                $stmtPay = $pdo->prepare("
                    INSERT INTO PAYMENT (Payment_ID, Account_ID, Amount, Date, Status, Method, Created_At)
                    VALUES (?, ?, ?, DATE_SUB(CURDATE(), INTERVAL ? DAY), 'valid', 'cash', DATE_SUB(NOW(), INTERVAL ? DAY))
                ");
                $daysAgo = mt_rand(1, 15);
                $stmtPay->execute([generateUUID(), $accId, $payAmount, $daysAgo, $daysAgo]);
            }
        }

        // Failed attempts are what the engine counts.
        for ($i = 0; $i < $failed; $i++) {
            $stmtAttempt = $pdo->prepare("
                INSERT INTO COLLECTION_ATTEMPT (Attempt_ID, Organization_ID, Account_ID, Officer_ID, Channel, Outcome, Attempt_Date)
                VALUES (?, ?, ?, ?, 'phone', ?, DATE_SUB(NOW(), INTERVAL ? DAY))
            ");
            $stmtAttempt->execute([
                generateUUID(), $orgId, $accId, $userId,
                ['no_answer', 'phone_disconnected', 'promised_then_blocked'][$i % 3],
                mt_rand(1, 20),
            ]);
        }

        // Sample promise for overdue accounts.
        if ($daysOverdue > 15 && mt_rand(0, 1) === 1) {
            $promDate = date('Y-m-d', strtotime('+' . mt_rand(1, 14) . ' days'));
            $status = $broken > 2 ? 'broken' : 'pending';
            $stmtProm = $pdo->prepare("
                INSERT INTO PROMISE_TO_PAY (Promise_ID, Account_ID, Promised_Date, Status, Recorded_By, Notes)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmtProm->execute([
                generateUUID(), $accId, $promDate, $status, $userId,
                'Promised to clear via mobile money instalment.',
            ]);
        }

        $inserted++;
    }

    $pdo->commit();
    echo "Seeded $inserted demo accounts into \"{$org['Organization_Name']}\".\n";
} catch (Exception $e) {
    $pdo->rollBack();
    echo "Error seeding database: " . $e->getMessage() . "\n";
    exit(1);
}
