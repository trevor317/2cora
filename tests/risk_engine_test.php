<?php
/**
 * Risk engine test suite - CLI script with hardcoded test cases
 */

require_once __DIR__ . '/../includes/risk_engine.php';

$passed = 0;
$failed = 0;

function test(string $name, callable $testFn): void {
    global $passed, $failed;
    try {
        $result = $testFn();
        if ($result === true) {
            echo "PASS: $name\n";
            $passed++;
        } else {
            echo "FAIL: $name - $result\n";
            $failed++;
        }
    } catch (Exception $e) {
        echo "FAIL: $name - Exception: " . $e->getMessage() . "\n";
        $failed++;
    }
}

echo "=== Risk Engine Tests ===\n\n";

// Test 1: Low-risk account
test("Low-risk account", function() {
    $inputs = [
        'days_overdue' => 5,
        'outstanding_balance' => 100,
        'total_payable' => 500,
        'missed_instalments' => 0,
        'failed_attempts' => 0,
        'broken_promises' => 0,
        'amount_paid' => 400,
    ];

    $weights = [
        'days_overdue' => 25,
        'outstanding_balance' => 20,
        'missed_instalments' => 15,
        'failed_contact_attempts' => 10,
        'broken_promises' => 20,
        'repayment_history' => 10,
    ];

    $result = calculateRiskScore($inputs, $weights);

    if ($result['priority'] !== 'Low') {
        return "Expected priority 'Low', got '{$result['priority']}' (score: {$result['score']})";
    }
    return true;
});

// Test 2: High-risk account
test("High-risk account", function() {
    $inputs = [
        'days_overdue' => 60,
        'outstanding_balance' => 800,
        'total_payable' => 1000,
        'missed_instalments' => 4,
        'failed_attempts' => 3,
        'broken_promises' => 2,
        'amount_paid' => 200,
    ];

    $weights = [
        'days_overdue' => 25,
        'outstanding_balance' => 20,
        'missed_instalments' => 15,
        'failed_contact_attempts' => 10,
        'broken_promises' => 20,
        'repayment_history' => 10,
    ];

    $result = calculateRiskScore($inputs, $weights);

    if (in_array($result['priority'], ['High', 'Critical'])) {
        return true;
    }
    return "Expected 'High' or 'Critical', got '{$result['priority']}' (score: {$result['score']})";
});

// Test 3: Weights totaling 115 (must throw)
test("Weights totaling 115 throws exception", function() {
    $inputs = [
        'days_overdue' => 0,
        'outstanding_balance' => 0,
        'total_payable' => 100,
        'missed_instalments' => 0,
        'failed_attempts' => 0,
        'broken_promises' => 0,
        'amount_paid' => 0,
    ];

    $weights = [
        'days_overdue' => 30,
        'outstanding_balance' => 25,
        'missed_instalments' => 20,
        'failed_attempts' => 15,
        'broken_promises' => 15,
        'repayment_history' => 10,
    ];

    try {
        calculateRiskScore($inputs, $weights);
        return "Expected exception but none thrown";
    } catch (InvalidArgumentException $e) {
        return true;
    }
});

// Test 4: 3 broken promises escalates to High or above
test("3 broken promises escalates to High", function() {
    $inputs = [
        'days_overdue' => 0,
        'outstanding_balance' => 100,
        'total_payable' => 500,
        'missed_instalments' => 0,
        'failed_attempts' => 0,
        'broken_promises' => 3,
        'amount_paid' => 400,
    ];

    $weights = [
        'days_overdue' => 25,
        'outstanding_balance' => 20,
        'missed_instalments' => 15,
        'failed_contact_attempts' => 10,
        'broken_promises' => 20,
        'repayment_history' => 10,
    ];

    $result = calculateRiskScore($inputs, $weights);

    if (in_array($result['priority'], ['High', 'Critical'])) {
        return true;
    }
    return "Expected 'High' or 'Critical', got '{$result['priority']}' (score: {$result['score']})";
});

// Test 5: total_payable = 0 must not crash
test("total_payable = 0 does not crash", function() {
    $inputs = [
        'days_overdue' => 0,
        'outstanding_balance' => 0,
        'total_payable' => 0,
        'missed_instalments' => 0,
        'failed_attempts' => 0,
        'broken_promises' => 0,
        'amount_paid' => 0,
    ];

    $weights = [
        'days_overdue' => 25,
        'outstanding_balance' => 20,
        'missed_instalments' => 15,
        'failed_contact_attempts' => 10,
        'broken_promises' => 20,
        'repayment_history' => 10,
    ];

    $result = calculateRiskScore($inputs, $weights);

    if (isset($result['score']) && isset($result['priority'])) {
        return true;
    }
    return "Result missing score or priority";
});

// Test 6: Max values stay at 100
test("Max values cap at 100", function() {
    $inputs = [
        'days_overdue' => 120,    // More than 90 cap
        'outstanding_balance' => 2000,
        'total_payable' => 2000,  // 100%
        'missed_instalments' => 10,
        'failed_attempts' => 10,
        'broken_promises' => 5,
        'amount_paid' => 0,
    ];

    $weights = [
        'days_overdue' => 25,
        'outstanding_balance' => 20,
        'missed_instalments' => 15,
        'failed_contact_attempts' => 10,
        'broken_promises' => 20,
        'repayment_history' => 10,
    ];

    $result = calculateRiskScore($inputs, $weights);

    if ($result['score'] <= 100) {
        return true;
    }
    return "Score {$result['score']} exceeds 100";
});

// Summary
echo "\n=== Results ===\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";
echo "Total: " . ($passed + $failed) . "\n";

exit($failed > 0 ? 1 : 0);