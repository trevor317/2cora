<?php
/**
 * Score all accounts for an organization
 *
 * Usage: php tests/score_accounts.php [org_id]
 * If org_id not provided, uses first organization in database
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/risk_engine.php';
require_once __DIR__ . '/../includes/risk_inputs.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/risk_save.php';

echo "=== Account Risk Scoring ===\n\n";

try {
    $pdo = getDbConnection($config);

    // Get organization
    $orgId = $argv[1] ?? null;

    if (!$orgId) {
        $stmt = $pdo->query("SELECT Organization_ID FROM ORGANIZATION LIMIT 1");
        $orgId = $stmt->fetchColumn();
    }

    if (!$orgId) {
        echo "Error: No organization found\n";
        exit(1);
    }

    echo "Organization: $orgId\n\n";

    // Get organization details
    $stmt = $pdo->prepare("SELECT Organization_Name FROM ORGANIZATION WHERE Organization_ID = ?");
    $stmt->execute([$orgId]);
    $orgName = $stmt->fetchColumn();
    echo "Name: $orgName\n\n";

    // Get weights
    $weights = getOrganizationWeights($pdo, $orgId);
    echo "Weights: " . json_encode($weights) . "\n\n";

    // Get all accounts for organization
    $stmt = $pdo->prepare("
        SELECT a.Account_ID, a.Outstanding_Balance, a.Due_Date, c.Full_Name
        FROM ACCOUNT a
        JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
        WHERE c.Organization_ID = ?
        ORDER BY a.Created_At DESC
    ");
    $stmt->execute([$orgId]);
    $accounts = $stmt->fetchAll();

    if (empty($accounts)) {
        echo "No accounts found for this organization\n";
        exit(0);
    }

    echo "Scoring " . count($accounts) . " accounts...\n\n";

    $totalScore = 0;
    $scored = 0;

    foreach ($accounts as $account) {
        // Get risk inputs
        $inputs = getAccountRiskInputs($pdo, $account['Account_ID'], $orgId);

        if (empty($inputs)) {
            echo "[SKIP] {$account['Full_Name']} - Could not load inputs\n";
            continue;
        }

        // Calculate score
        $result = calculateRiskScore($inputs, $weights);

        // Save result
        saveRiskScore($pdo, $account['Account_ID'], $result, $weights);

        // Display
        echo sprintf(
            "[%s] %s - Score: %d, Priority: %s\n",
            substr($account['Account_ID'], 0, 8),
            $account['Full_Name'],
            $result['score'],
            $result['priority']
        );

        $totalScore += $result['score'];
        $scored++;
    }

    echo "\n=== Summary ===\n";
    echo "Scored: $scored accounts\n";
    echo "Average Score: " . round($totalScore / $scored, 1) . "\n";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}