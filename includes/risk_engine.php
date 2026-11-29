<?php
/**
 * Risk scoring engine - pure functions for calculating risk scores
 *
 * rescoreAccount() depends on getOrganizationWeights() (risk_weights.php),
 * getAccountRiskInputs() (risk_inputs.php), and saveRiskScore() (risk_save.php).
 * Callers must require_once those files before calling rescoreAccount().
 */

// Normalization caps
const CAP_DAYS_OVERDUE = 90;      // 90 days = 100
const CAP_MISSED_INSTALMENTS = 6; // 6 missed = 100
const CAP_FAILED_ATTEMPTS = 5;    // 5 failed = 100
const CAP_BROKEN_PROMISES = 3;    // 3 broken promises triggers escalation

// Priority bands
const PRIORITY_LOW = 'Low';
const PRIORITY_MEDIUM = 'Medium';
const PRIORITY_HIGH = 'High';
const PRIORITY_CRITICAL = 'Critical';

// Collection attempt outcomes that indicate failure
const FAILURE_OUTCOMES = [
    'no_answer',
    'phone_disconnected',
    'address_not_found',
    'refused_contact',
    'promised_then_blocked',
];

/**
 * Calculate risk score from inputs and weights
 *
 * @param array $inputs Normalized inputs: days_overdue, outstanding_balance,
 *                      total_payable, missed_instalments, failed_attempts,
 *                      broken_promises, amount_paid
 * @param array $weights Weights keyed by parameter name, must total 100
 * @param array $thresholds Priority thresholds: [low => 40, medium => 60, high => 80]
 * @return array ['score' => int, 'priority' => string, 'breakdown' => array]
 * @throws InvalidArgumentException If weights don't total 100
 */
function calculateRiskScore(array $inputs, array $weights, array $thresholds = []): array
{
    // Default thresholds
    $thresholds += [
        'low' => 39,
        'medium' => 59,
        'high' => 79,
    ];

    // Validate weights total exactly 100
    $weightSum = array_sum($weights);
    if ($weightSum !== 100) {
        throw new InvalidArgumentException("Weights must total 100, got: $weightSum");
    }

    // Extract inputs with defaults
    $daysOverdue = (int)($inputs['days_overdue'] ?? 0);
    $outstandingBalance = (float)($inputs['outstanding_balance'] ?? 0);
    $totalPayable = (float)($inputs['total_payable'] ?? 0);
    $missedInstalments = (int)($inputs['missed_instalments'] ?? 0);
    $failedAttempts = (int)($inputs['failed_attempts'] ?? 0);
    $brokenPromises = (int)($inputs['broken_promises'] ?? 0);
    $amountPaid = (float)($inputs['amount_paid'] ?? 0);

    // Normalize each factor to 0-100
    $normalized = [];

    // Days overdue: capped at 90 days = 100
    $normalized['days_overdue'] = min(100, ($daysOverdue / CAP_DAYS_OVERDUE) * 100);

    // Outstanding balance: outstanding / total_payable * 100
    if ($totalPayable > 0) {
        $normalized['outstanding_balance'] = min(100, ($outstandingBalance / $totalPayable) * 100);
    } else {
        $normalized['outstanding_balance'] = 0;
    }

    // Missed instalments: capped at 6 = 100
    $normalized['missed_instalments'] = min(100, ($missedInstalments / CAP_MISSED_INSTALMENTS) * 100);

    // Failed attempts: capped at 5 = 100
    $normalized['failed_contact_attempts'] = min(100, ($failedAttempts / CAP_FAILED_ATTEMPTS) * 100);

    // Broken promises: used for escalation, also contribute to score
    $normalized['broken_promises'] = min(100, ($brokenPromises / CAP_BROKEN_PROMISES) * 100);

    // Repayment history: 100 - (amount_paid / total_payable * 100)
    if ($totalPayable > 0) {
        $normalized['repayment_history'] = 100 - min(100, ($amountPaid / $totalPayable) * 100);
    } else {
        $normalized['repayment_history'] = 0;
    }

    // Calculate weighted score
    $score = 0;
    $breakdown = [];

    foreach ($weights as $key => $weight) {
        $value = $normalized[$key] ?? 0;
        $contribution = ($value * $weight) / 100;
        $score += $contribution;
        $breakdown[$key] = [
            'normalized' => round($value, 2),
            'weight' => $weight,
            'contribution' => round($contribution, 2),
        ];
    }

    $score = (int)round($score);

    // Escalation override: 3+ broken promises = at least High
    $basePriority = getPriorityFromScore($score, $thresholds);
    $priority = $brokenPromises >= CAP_BROKEN_PROMISES
        ? maxPriority($basePriority, PRIORITY_HIGH)
        : $basePriority;

    return [
        'score' => $score,
        'priority' => $priority,
        'breakdown' => $breakdown,
    ];
}

/**
 * Determine priority from raw score
 */
function getPriorityFromScore(int $score, array $thresholds): string
{
    if ($score <= $thresholds['low']) {
        return PRIORITY_LOW;
    }
    if ($score <= $thresholds['medium']) {
        return PRIORITY_MEDIUM;
    }
    if ($score <= $thresholds['high']) {
        return PRIORITY_HIGH;
    }
    return PRIORITY_CRITICAL;
}

/**
 * Get the higher priority of two
 */
function maxPriority(string $a, string $b): string
{
    $order = [PRIORITY_LOW => 1, PRIORITY_MEDIUM => 2, PRIORITY_HIGH => 3, PRIORITY_CRITICAL => 4];
    return ($order[$a] ?? 0) > ($order[$b] ?? 0) ? $a : $b;
}

/**
 * Get failure outcomes constant
 */
function getFailureOutcomes(): array
{
    return FAILURE_OUTCOMES;
}

/**
 * Rescore an account: load weights + inputs, calculate, save, return diff.
 *
 * @return array ['old_score', 'old_priority', 'new_score', 'new_priority']
 *               old_* are null when no prior score exists.
 */
function rescoreAccount(PDO $db, string $accountId, string $orgId): array
{
    // Fetch current latest score before overwriting it
    $stmt = $db->prepare("
        SELECT Score, Priority_Level FROM RISK_SCORE
        WHERE Account_ID = ?
        ORDER BY Calculation_Date DESC, RiskScore_ID DESC
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    $prior = $stmt->fetch();

    $weights = getOrganizationWeights($db, $orgId);
    $inputs  = getAccountRiskInputs($db, $accountId, $orgId);

    if (empty($inputs)) {
        throw new RuntimeException("Could not load risk inputs for account $accountId");
    }

    $result = calculateRiskScore($inputs, $weights);
    saveRiskScore($db, $accountId, $result, $weights);

    return [
        'old_score'    => $prior ? (int)$prior['Score']          : null,
        'old_priority' => $prior ? $prior['Priority_Level']       : null,
        'new_score'    => $result['score'],
        'new_priority' => $result['priority'],
    ];
}