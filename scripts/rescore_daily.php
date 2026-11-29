<?php
/**
 * Daily rescore task.
 * Schedule with Windows Task Scheduler:
 * C:\xampp\php\php.exe C:\xampp\htdocs\CORA\scripts\rescore_daily.php
 */

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/risk_events.php';

$pdo = getDbConnection($config);
// No hardcoded database name: the DSN already selects DB_NAME, so this script
// works against whatever database the host gives us.

$orgs = $pdo->query("SELECT Organization_ID FROM organization")->fetchAll();

foreach ($orgs as $org) {
    $orgId = $org['Organization_ID'];
    $stmt = $pdo->prepare("
        SELECT a.account_id
        FROM account a
        JOIN customer c ON a.customer_id = c.customer_id
        WHERE c.organization_id = ? AND a.outstanding_balance > 0
    ");
    $stmt->execute([$orgId]);
    $accounts = $stmt->fetchAll();

    $stats = ['checked' => 0, 'saved' => 0, 'same' => 0, 'escalated' => 0, 'errors' => 0];

    foreach ($accounts as $acc) {
        $stats['checked']++;
        $res = handleAccountEvent($pdo, $acc['account_id'], $orgId, 'daily_refresh');
        
        if (!empty($res['error'])) {
            $stats['errors']++;
        } elseif ($res['rescored']) {
            if ($res['saved']) {
                $stats['saved']++;
                if (($res['direction'] ?? '') === 'up') $stats['escalated']++;
            } else {
                $stats['same']++;
            }
        }
    }

    $summary = "Daily refresh: Checked {$stats['checked']}, Saved {$stats['saved']}, Unchanged {$stats['same']}, Escalated {$stats['escalated']}, Errors {$stats['errors']}";
    echo "Org $orgId: $summary\n";
    
    $log = $pdo->prepare("INSERT INTO activity_log (log_id, organization_id, action, description) VALUES (UUID(), ?, 'daily_refresh_stats', ?)");
    $log->execute([$orgId, $summary]);
}
