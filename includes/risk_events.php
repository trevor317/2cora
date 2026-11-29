<?php
/**
 * Central event handler for account risk scoring.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/risk_engine.php';
require_once __DIR__ . '/risk_save.php';
require_once __DIR__ . '/risk_weights.php';
require_once __DIR__ . '/risk_inputs.php';

/** Human labels for risk event triggers (used by activity and history views). */
const RISK_EVENT_LABELS = [
    'promise_broken'    => 'Promise broken',
    'payment_recorded'  => 'Payment recorded',
    'payment_voided'    => 'Payment voided',
    'attempt_logged'    => 'Attempt logged',
    'account_created'   => 'Account created',
    'account_updated'   => 'Account updated',
    'manual'            => 'Manual rescore',
    'daily_refresh'     => 'Daily refresh',
    'import_applied'    => 'Imported',
    'promise_fulfilled' => 'Promise fulfilled',
    'promise_recorded'  => 'Promise recorded',
];

const EVENT_MAP = [
    'promise_broken'    => true,
    'payment_recorded'  => true,
    'payment_voided'    => true,
    'attempt_logged'    => true,
    'account_created'   => true,
    'account_updated'   => true,
    'manual'            => true,
    'daily_refresh'     => true,
    'import_applied'    => true,
    'promise_fulfilled' => false,
    'promise_recorded'  => false,
];

function handleAccountEvent(PDO $db, string $accountId, string $orgId, string $eventType, ?string $userId = null, array $context = []): array
{
    if (!isset(EVENT_MAP[$eventType])) {
        return ['rescored' => false, 'error' => 'Unknown event type'];
    }

    if (!EVENT_MAP[$eventType]) {
        return ['rescored' => false, 'saved' => false];
    }

    try {
        $lastScore = getLatestScore($db, $accountId);
        $weights = getOrganizationWeights($db, $orgId);
        $inputs  = getAccountRiskInputs($db, $accountId, $orgId);
        $res     = calculateRiskScore($inputs, $weights);

        // Check for dupe save: skip if score/priority/weights are same (unless manual)
        if ($eventType !== 'manual' && $lastScore) {
            $lastWeights = json_decode($lastScore['weights_snapshot'] ?? '[]', true);
            ksort($lastWeights);
            ksort($weights);
            if ((int)($lastScore['score'] ?? 0) === $res['score'] &&
                ($lastScore['priority_level'] ?? '') === $res['priority'] &&
                $lastWeights === $weights) {
                return ['rescored' => true, 'saved' => false];
            }
        }

        // Save new score
        saveRiskScore($db, $accountId, $res, $weights, null, $eventType);

        // Calculate direction
        $dir = 'same';
        if ($lastScore) {
            $prior = $lastScore['priority_level'] ?? 'Low';
            $new   = $res['priority'];
            $oldSc = (int)($lastScore['score'] ?? 0);
            $scoreDir = $res['score'] <=> $oldSc;

            // Check band movement
            $ranks = ['Low' => 1, 'Medium' => 2, 'High' => 3, 'Critical' => 4];
            if ($ranks[$new] > ($ranks[$prior] ?? 0)) {
                $dir = 'up';
                writeEscalationLog($db, $orgId, $userId, $accountId, $prior, $new, $eventType);
            } elseif ($ranks[$new] < ($ranks[$prior] ?? 0)) {
                $dir = 'down';
            } elseif ($scoreDir > 0) {
                $dir = 'up';
            } elseif ($scoreDir < 0) {
                $dir = 'down';
            }
        }

        return [
            'rescored' => true, 'saved' => true,
            'old_score' => $lastScore['score'] ?? null,
            'old_priority' => $lastScore['priority_level'] ?? null,
            'new_score' => $res['score'],
            'new_priority' => $res['priority'],
            'direction' => $dir
        ];
    } catch (Exception $e) {
        writeErrorLog($db, $orgId, $userId, $accountId, $eventType, $e->getMessage());
        return ['rescored' => false, 'error' => $e->getMessage()];
    }
}

function getLatestScore(PDO $db, string $accountId): ?array
{
    $stmt = $db->prepare("SELECT * FROM risk_score WHERE account_id = ? ORDER BY calculation_date DESC LIMIT 1");
    $stmt->execute([$accountId]);
    return $stmt->fetch() ?: null;
}

function writeEscalationLog(PDO $db, string $orgId, ?string $userId, string $accId, string $old, string $new, string $event)
{
    $desc = "Priority escalation: $old -> $new (Trigger: $event)";
    $stmt = $db->prepare("INSERT INTO activity_log (log_id, organization_id, user_id, account_id, action, description) VALUES (?, ?, ?, ?, 'priority_escalated', ?)");
    $stmt->execute([generateUUID(), $orgId, $userId, $accId, $desc]);
}

function writeErrorLog(PDO $db, string $orgId, ?string $userId, string $accId, string $event, string $err)
{
    $stmt = $db->prepare("INSERT INTO activity_log (log_id, organization_id, user_id, account_id, action, description) VALUES (?, ?, ?, ?, 'rescore_failed', ?)");
    $stmt->execute([generateUUID(), $orgId, $userId, $accId, "Event: $event, Error: $err"]);
}
