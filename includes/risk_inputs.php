<?php
/**
 * Get risk inputs for an account from the database
 */

require_once __DIR__ . '/../config/database.php';

/**
 * Get all risk calculation inputs for an account
 *
 * @param PDO $db Database connection
 * @param string $accountId The account ID
 * @param string $orgId Organization ID for scoping
 * @return array Risk inputs
 */
function getAccountRiskInputs(PDO $db, string $accountId, string $orgId): array
{
    // Get account and customer data
    $stmt = $db->prepare("
        SELECT
            a.Outstanding_Balance,
            a.Due_Date,
            a.Created_At,
            a.Missed_Instalments,
            a.Imported_Broken_Promises,
            a.Imported_Failed_Attempts,
            COALESCE(SUM(p.Amount), 0) AS amount_paid,
            COALESCE((a.Outstanding_Balance + COALESCE(SUM(p.Amount), 0)), 0) AS total_payable,
            a.Outstanding_Balance AS outstanding_balance
        FROM ACCOUNT a
        JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
        LEFT JOIN PAYMENT p ON a.Account_ID = p.Account_ID AND p.Status = 'valid'
        WHERE a.Account_ID = ? AND c.Organization_ID = ?
        GROUP BY a.Account_ID, a.Outstanding_Balance, a.Due_Date, a.Created_At, a.Missed_Instalments,
                 a.Imported_Broken_Promises, a.Imported_Failed_Attempts
    ");
    $stmt->execute([$accountId, $orgId]);
    $account = $stmt->fetch();

    if (!$account) {
        return [];
    }

    // If outstanding balance <= 0, return days_overdue = 0 and missed_instalments = 0
    if ((float)$account['outstanding_balance'] <= 0) {
        return [
            'days_overdue' => 0,
            'outstanding_balance' => 0.0,
            'total_payable' => (float)$account['total_payable'],
            'missed_instalments' => 0,
            'failed_attempts' => 0,
            'broken_promises' => 0,
            'amount_paid' => (float)$account['amount_paid'],
        ];
    }

    // Calculate days overdue from Due_Date (not stored column)
    $dueDate = new DateTime($account['Due_Date']);
    $now = new DateTime();
    $daysOverdue = $dueDate > $now ? 0 : $dueDate->diff($now)->days;

    // Count broken promises
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM PROMISE_TO_PAY
        WHERE Account_ID = ? AND Status = 'broken'
    ");
    $stmt->execute([$accountId]);
    $brokenPromises = (int)$stmt->fetchColumn()
        + (int)($account['Imported_Broken_Promises'] ?? 0);

    // Count failed collection attempts
    $placeholders = implode(',', array_fill(0, count(FAILURE_OUTCOMES), '?'));
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM COLLECTION_ATTEMPT
        WHERE Account_ID = ? AND Outcome IN ($placeholders)
    ");
    $params = array_merge([$accountId], FAILURE_OUTCOMES);
    $stmt->execute($params);
    $failedAttempts = (int)$stmt->fetchColumn()
        + (int)($account['Imported_Failed_Attempts'] ?? 0);

    // Missed instalments are recorded on the account (payments page lets the
    // collector set the estimate). If never set, fall back to a conservative
    // count of payments that were not enough to clear the balance.
    $missedInstalments = (int)($account['Missed_Instalments'] ?? 0);
    if ($missedInstalments === 0) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM PAYMENT WHERE Account_ID = ? AND Status = 'valid'");
        $stmt->execute([$accountId]);
        $paymentsCount = (int)$stmt->fetchColumn();
        $missedInstalments = $paymentsCount > 0 && (float)$account['outstanding_balance'] > 0
            ? (int)floor($paymentsCount / 3)
            : 0;
    }

    return [
        'days_overdue' => $daysOverdue,
        'outstanding_balance' => (float)$account['outstanding_balance'],
        'total_payable' => (float)$account['total_payable'],
        'missed_instalments' => $missedInstalments,
        'failed_attempts' => $failedAttempts,
        'broken_promises' => $brokenPromises,
        'amount_paid' => (float)$account['amount_paid'],
    ];
}