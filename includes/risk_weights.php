<?php
/**
 * Get organization risk weights from database
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/risk_engine.php';

/**
 * Get risk parameters for an organization
 *
 * @param PDO $db Database connection
 * @param string $orgId Organization ID
 * @return array Weights keyed by parameter name
 */
function getOrganizationWeights(PDO $db, string $orgId): array
{
    $stmt = $db->prepare("
        SELECT Parameter_Name, Weight
        FROM RISK_PARAMETERS
        WHERE Organization_ID = ?
    ");
    $stmt->execute([$orgId]);

    $weights = [];
    while ($row = $stmt->fetch()) {
        $weights[$row['Parameter_Name']] = (int)$row['Weight'];
    }

    // Return defaults if none configured
    if (empty($weights)) {
        return [
            'days_overdue' => 25,
            'outstanding_balance' => 20,
            'missed_instalments' => 15,
            'failed_contact_attempts' => 10,
            'broken_promises' => 20,
            'repayment_history' => 10,
        ];
    }

    return $weights;
}

/**
 * Get priority thresholds (customizable per organization)
 */
function getPriorityThresholds(PDO $db, string $orgId): array
{
    // For now, use defaults
    // Could extend RISK_PARAMETERS or add a new table for thresholds
    return [
        'low' => 39,
        'medium' => 59,
        'high' => 79,
    ];
}