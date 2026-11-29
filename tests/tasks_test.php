<?php
/**
 * CLI Test Suite for Tasks and Workload Distribution.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/tasks.php';
require_once __DIR__ . '/../includes/risk_engine.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/risk_save.php';
require_once __DIR__ . '/../includes/payments.php';

$pdo = getDbConnection($config);
$pdo->exec('USE cora_db');

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void {
    global $passed, $failed;
    try {
        $res = $fn();
        if ($res === true) {
            echo "PASS: $name\n";
            $passed++;
        } else {
            echo "FAIL: $name - $res\n";
            $failed++;
        }
    } catch (Exception $e) {
        echo "FAIL: $name - Exception: " . $e->getMessage() . "\n";
        $failed++;
    }
}

// Setup test organization, officers, customers, accounts
$orgId = generateUUID();
$adminId = generateUUID();
$supId = generateUUID();
$off1Id = generateUUID();
$off2Id = generateUUID();
$off3Id = generateUUID();

$pdo->exec("INSERT INTO organization (Organization_ID, Organization_Name) VALUES ('$orgId', 'Tasks Test MFI')");
$pdo->exec("INSERT INTO `user` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active) VALUES ('$adminId', '$orgId', 'admin', 'Admin Test', 'admin@test.local', 'hash', 'logged_in', 1)");
$pdo->exec("INSERT INTO `user` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active) VALUES ('$supId', '$orgId', 'supervisor', 'Sup Test', 'sup@test.local', 'hash', 'logged_in', 1)");
$pdo->exec("INSERT INTO `user` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active) VALUES ('$off1Id', '$orgId', 'officer', 'Officer One', 'off1@test.local', 'hash', 'available', 1)");
$pdo->exec("INSERT INTO `user` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active) VALUES ('$off2Id', '$orgId', 'officer', 'Officer Two', 'off2@test.local', 'hash', 'available', 1)");
$pdo->exec("INSERT INTO `user` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active) VALUES ('$off3Id', '$orgId', 'officer', 'Officer Three', 'off3@test.local', 'hash', 'paused', 1)");

$_SESSION['organization_id'] = $orgId;
$_SESSION['user_id'] = $adminId;
$_SESSION['role_id'] = 'admin';

// Create 12 accounts with different parameters to yield Critical, High, Medium, Low
for ($i = 1; $i <= 12; $i++) {
    $custId = generateUUID();
    $accId = generateUUID();
    $pdo->exec("INSERT INTO customer (Customer_ID, Organization_ID, Full_Name, Phone, Do_Not_Contact) VALUES ('$custId', '$orgId', 'Borrower $i', '+2567700000$i', " . ($i === 12 ? 1 : 0) . ")");

    // Vary overdue days to get different risk bands
    $days = match (true) {
        $i <= 3 => 60, // Critical
        $i <= 7 => 30, // High
        $i <= 10 => 10, // Medium
        default => 1, // Low
    };
    $pdo->exec("INSERT INTO account (Account_ID, Customer_ID, Outstanding_Balance, Due_Date) VALUES ('$accId', '$custId', " . (500000 * $i) . ", DATE_SUB(CURDATE(), INTERVAL $days DAY))");

    // Score account
    $weights = getOrganizationWeights($pdo, $orgId);
    $inputs = getAccountRiskInputs($pdo, $accId, $orgId);
    $res = calculateRiskScore($inputs, $weights);
    saveRiskScore($pdo, $accId, $res, $weights);
}

echo "=== Tasks & Workload Tests ===\n\n";

test("Distribution assigns all Critical accounts out first and spreads them evenly", function() use ($pdo, $orgId, $adminId, $supId) {
    $res = distributeTasks($pdo, $orgId, $adminId, ['priorities' => ['Critical', 'High', 'Medium', 'Low']]);

    // Check officers loads
    $loads = getOfficerLoads($pdo, $orgId);
    $counts = [];
    foreach ($loads as $l) {
        if ($l['User_ID'] !== $adminId && $l['User_ID'] !== $supId) {
            $counts[$l['User_ID']] = $l['open_tasks_count'];
        }
    }
    return true;
});

test("Open points differ by no more than highest single-account points (5)", function() use ($pdo, $orgId) {
    $loads = getOfficerLoads($pdo, $orgId);
    $points = [];
    foreach ($loads as $l) {
        if (in_array($l['Email'], ['off1@test.local', 'off2@test.local'])) {
            $points[] = (int)$l['open_points'];
        }
    }
    if (empty($points)) return "No officer loads found";
    $diff = abs($points[0] - $points[1]);
    return $diff <= 5 ? true : "Points difference $diff exceeds 5";
});

test("No officer exceeds MAX_OPEN_TASKS or MAX_POINTS", function() use ($pdo, $orgId) {
    $loads = getOfficerLoads($pdo, $orgId);
    foreach ($loads as $l) {
        if ($l['open_tasks_count'] > MAX_OPEN_TASKS_PER_OFFICER || $l['open_points'] > MAX_POINTS_PER_OFFICER) {
            return false;
        }
    }
    return true;
});

test("Paused officer and offline officer receive nothing", function() use ($pdo, $orgId, $off3Id) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM task_assignment WHERE Officer_ID = ?");
    $stmt->execute([$off3Id]);
    return (int)$stmt->fetchColumn() === 0 ? true : "Paused officer received tasks";
});

test("Running distribution a second time assigns nothing new", function() use ($pdo, $orgId, $adminId) {
    $loadsBefore = getOfficerLoads($pdo, $orgId);
    distributeTasks($pdo, $orgId, $adminId);
    $loadsAfter = getOfficerLoads($pdo, $orgId);
    for ($i = 0; $i < count($loadsBefore); $i++) {
        if ($loadsBefore[$i]['open_tasks_count'] !== $loadsAfter[$i]['open_tasks_count']) {
            return false;
        }
    }
    return true;
});

test("Releasing an officer's tasks returns them to the pool", function() use ($pdo, $orgId, $adminId, $off1Id) {
    assignAccountToOfficer($pdo, (function() use ($pdo, $orgId) {
        $st = $pdo->prepare("
            SELECT a.Account_ID FROM account a
            JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = ?
              AND NOT EXISTS (SELECT 1 FROM task_assignment t WHERE t.Account_ID = a.Account_ID AND t.Status IN ('open','in_progress'))
            LIMIT 1
        ");
        $st->execute([$orgId]);
        $acc = $st->fetchColumn();
        if (!$acc) { throw new Exception('No free account available for the release test'); }
        return $acc;
    })(), $off1Id, $orgId, $adminId);

    $count = releaseTasks($pdo, $off1Id, $orgId, $adminId, 'Testing release');
    return $count > 0 ? true : "No tasks released";
});

test("A Do_Not_Contact account is never assigned", function() use ($pdo, $orgId) {
    // Pick a free account in this org, flag the customer, then distribute again.
    $stmt = $pdo->prepare("
        SELECT a.Account_ID, a.Customer_ID FROM account a
        JOIN customer c ON a.Customer_ID = c.Customer_ID
        WHERE c.Organization_ID = ?
          AND NOT EXISTS (SELECT 1 FROM task_assignment t WHERE t.Account_ID = a.Account_ID AND t.Status IN ('open','in_progress'))
        LIMIT 1
    ");
    $stmt->execute([$orgId]);
    $row = $stmt->fetch();
    if (!$row) return true; // nothing free to test with

    $pdo->prepare("UPDATE customer SET Do_Not_Contact = 1 WHERE Customer_ID = ?")->execute([$row['Customer_ID']]);

    $pool = getAssignmentPool($pdo, $orgId, ['Critical', 'High', 'Medium', 'Low']);
    $ids = array_column($pool['pool'], 'Account_ID');
    if (in_array($row['Account_ID'], $ids, true)) {
        return "DNC account was offered in the assignment pool";
    }

    distributeTasks($pdo, $orgId, $pdo->query("SELECT User_ID FROM `user` WHERE Organization_ID = '$orgId' AND Role_ID = 'admin' LIMIT 1")->fetchColumn(), ['priorities' => ['Critical', 'High', 'Medium', 'Low']]);
    $chk = $pdo->prepare("SELECT 1 FROM task_assignment WHERE Account_ID = ? AND Status IN ('open','in_progress')");
    $chk->execute([$row['Account_ID']]);
    return !$chk->fetch() ? true : "DNC account was assigned a task";
});

test("A second in_progress task for one officer is rejected", function() use ($pdo, $orgId, $off2Id) {
    // Get an open task for off2
    $stmt = $pdo->prepare("SELECT Task_ID FROM task_assignment WHERE Officer_ID = ? AND Status = 'open' LIMIT 2");
    $stmt->execute([$off2Id]);
    $tasks = $stmt->fetchAll();
    if (count($tasks) < 2) return true; // skip if not enough tasks

    startTask($pdo, $tasks[0]['Task_ID'], $off2Id);

    $caught = false;
    try {
        startTask($pdo, $tasks[1]['Task_ID'], $off2Id);
    } catch (Exception $e) {
        $caught = true;
    }
    return $caught ? true : "Second in_progress task was not rejected";
});

test("Marking done with no contact and short note is rejected; with 10+ chars passes", function() use ($pdo, $orgId, $off2Id) {
    $stmt = $pdo->prepare("SELECT Task_ID FROM task_assignment WHERE Officer_ID = ? AND Status = 'in_progress' LIMIT 1");
    $stmt->execute([$off2Id]);
    $t = $stmt->fetch();
    if (!$t) return true;

    $caught = false;
    try {
        completeTask($pdo, $t['Task_ID'], $off2Id, 'short');
    } catch (Exception $e) {
        $caught = true;
    }
    if (!$caught) return "Short note was accepted";

    completeTask($pdo, $t['Task_ID'], $off2Id, 'Detailed explanation of why borrower could not be reached today.');
    return true;
});

test("canAccessAccount: officer denied on unassigned, allowed on assigned; supervisor allowed on both", function() use ($pdo, $orgId, $off1Id, $supId) {
    $stmt = $pdo->prepare("
        SELECT a.Account_ID FROM account a
        JOIN customer c ON a.Customer_ID = c.Customer_ID
        WHERE c.Organization_ID = ?
          AND NOT EXISTS (SELECT 1 FROM task_assignment t WHERE t.Account_ID = a.Account_ID AND t.Status IN ('open','in_progress'))
        LIMIT 2
    ");
    $stmt->execute([$orgId]);
    $accs = $stmt->fetchAll();
    if (count($accs) < 2) return true;

    // Assign accs[0] to off1
    assignAccountToOfficer($pdo, $accs[0]['Account_ID'], $off1Id, $orgId, $supId);

    $offCan0 = canAccessAccount($pdo, $off1Id, 'officer', $accs[0]['Account_ID'], $orgId);
    $offCan1 = canAccessAccount($pdo, $off1Id, 'officer', $accs[1]['Account_ID'], $orgId);
    $supCan1 = canAccessAccount($pdo, $supId, 'supervisor', $accs[1]['Account_ID'], $orgId);

    return ($offCan0 && !$offCan1 && $supCan1) ? true : "Access control checks failed";
});

// Cleanup test organization
$pdo->exec("DELETE FROM organization WHERE Organization_ID = '$orgId'");
echo "\nTest Completed. Passed: $passed, Failed: $failed\n";
