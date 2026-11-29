<?php
/**
 * Save risk score to database
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/risk_engine.php';

/**
 * Save a risk score calculation result
 *
 * @param PDO $db Database connection
 * @param string $accountId Account ID
 * @param array $result Result from calculateRiskScore()
 * @param array $weights The weights used (will be JSON serialized)
 * @param string $paramId Optional parameter set ID (can be NULL)
 * @return string The new RiskScore_ID
 */
function saveRiskScore(PDO $db, string $accountId, array $result, array $weights, ?string $paramId = null, string $triggerEvent = 'recalculate'): string
{
    $scoreId = generateUUID();
    $weightsSnapshot = json_encode($weights);

    // Determine priority level string
    $priorityLevel = match ($result['priority']) {
        'Low' => 'Low',
        'Medium' => 'Medium',
        'High' => 'High',
        'Critical' => 'Critical',
        default => 'Medium',
    };

    $stmt = $db->prepare("
        INSERT INTO risk_score (
            riskscore_id,
            account_id,
            param_id,
            score,
            priority_level,
            calculation_date,
            weights_snapshot,
            trigger_event
        ) VALUES (?, ?, ?, ?, ?, NOW(), ?, ?)
    ");

    $stmt->execute([
        $scoreId,
        $accountId,
        $paramId,
        $result['score'],
        $priorityLevel,
        $weightsSnapshot,
        $triggerEvent,
    ]);

    // Log the activity
    $orgId = $_SESSION['organization_id'] ?? null;
    if ($orgId && isset($_SESSION['user_id'])) {
        $stmt = $db->prepare("
            INSERT INTO activity_log (
                log_id, organization_id, user_id, account_id, action, description
            ) VALUES (?, ?, ?, ?, 'risk_score_calculated', ?)
        ");
        $stmt->execute([
            generateUUID(),
            $orgId,
            $_SESSION['user_id'],
            $accountId,
            "Score: {$result['score']}, Priority: {$result['priority']}, Trigger: $triggerEvent",
        ]);
    }

    return $scoreId;
}

/**
 * Generate a UUID for database records
 *
 * Implemented once in includes/uuid.php, which config/database.php loads for
 * every entry point.
 */
