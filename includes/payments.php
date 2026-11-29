<?php
/**
 * Payment recording and voiding.
 *
 * recordPayment() is used for both the confirmation preview (dry run, no
 * writes) and the real thing. It is also safe to call from inside a caller's
 * transaction: it only opens/commits a transaction when it owns one.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/risk_events.php';
require_once __DIR__ . '/risk_inputs.php';
require_once __DIR__ . '/risk_save.php';
require_once __DIR__ . '/activity.php';

const PAYMENT_METHODS = ['cash', 'mobile_money', 'bank_transfer', 'other'];

/**
 * Load the account with its valid-paid total, scoped to the organization.
 */
function loadPayableAccount(PDO $db, string $accountId, string $orgId): ?array
{
    $stmt = $db->prepare("
        SELECT a.*, c.Organization_ID, c.Full_Name AS Customer_Name,
               COALESCE((SELECT SUM(p.Amount) FROM payment p
                         WHERE p.Account_ID = a.Account_ID AND p.Status = 'valid'), 0) AS paid_sum
        FROM account a
        JOIN customer c ON a.Customer_ID = c.Customer_ID
        WHERE a.Account_ID = ? AND c.Organization_ID = ?
    ");
    $stmt->execute([$accountId, $orgId]);
    $account = $stmt->fetch();
    return $account ?: null;
}

/**
 * Validate a payment submission.
 *
 * @return array{errors: string[], amount: ?float, payment_date: string, method: string,
 *               reference: string, notes: string, new_due_date: string,
 *               missed_instalments: ?int, resolve_promise: bool}
 */
function validatePaymentInput(PDO $db, array $account, string $orgId, array $input): array
{
    $errors = [];

    $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $paymentDate = trim((string)($input['payment_date'] ?? date('Y-m-d')));
    $method = trim((string)($input['method'] ?? 'cash'));
    $reference = trim((string)($input['reference'] ?? ''));
    $notes = trim((string)($input['notes'] ?? ''));
    $newDueDate = trim((string)($input['new_due_date'] ?? ''));
    $missedAfter = (isset($input['missed_instalments_after']) && $input['missed_instalments_after'] !== '')
        ? (int)$input['missed_instalments_after']
        : null;
    $resolvePromise = !empty($input['resolve_promise']);

    $outstanding = (float)($account['Outstanding_Balance'] ?? 0);

    if ($outstanding <= 0) {
        $errors[] = 'This account is already fully paid.';
    }

    if ($amount === false || $amount === null || $amount <= 0) {
        $errors[] = 'Amount must be a positive number.';
        $amount = null;
    } elseif (round((float)$amount, 2) != $amount) {
        $errors[] = 'Amount can have at most 2 decimal places.';
    } elseif ($amount > $outstanding) {
        $errors[] = 'Overpayment rejected: amount (' . number_format((float)$amount, 2)
            . ') exceeds the current outstanding balance (' . number_format($outstanding, 2) . ').';
    }

    $dateObj = DateTime::createFromFormat('Y-m-d', $paymentDate);
    $today = new DateTime('today');
    $minDate = (clone $today)->modify('-90 days');

    if (!$dateObj || $dateObj->format('Y-m-d') !== $paymentDate) {
        $errors[] = 'Please enter a valid payment date.';
    } elseif ($paymentDate > $today->format('Y-m-d')) {
        $errors[] = 'Payment date cannot be in the future.';
    } elseif ($paymentDate < $minDate->format('Y-m-d')) {
        $errors[] = 'Payment date cannot be more than 90 days in the past.';
    }

    if (!in_array($method, PAYMENT_METHODS, true)) {
        $errors[] = 'Invalid payment method.';
    }

    if ($reference !== '') {
        if (mb_strlen($reference) > 100) {
            $errors[] = 'Reference must not exceed 100 characters.';
        } else {
            $refStmt = $db->prepare("
                SELECT p.Payment_ID FROM payment p
                JOIN account a ON p.Account_ID = a.Account_ID
                JOIN customer c ON a.Customer_ID = c.Customer_ID
                WHERE c.Organization_ID = ? AND p.Reference = ? AND p.Status = 'valid'
                LIMIT 1
            ");
            $refStmt->execute([$orgId, $reference]);
            if ($refStmt->fetch()) {
                $errors[] = 'This payment reference already exists for another valid payment in your organization.';
            }
        }
    }

    // 2-minute duplicate guard (same account, amount and date).
    if ($amount !== null) {
        $dupeStmt = $db->prepare("
            SELECT Payment_ID FROM payment
            WHERE Account_ID = ? AND Amount = ? AND Date = ? AND Status = 'valid'
              AND Created_At >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)
            LIMIT 1
        ");
        $dupeStmt->execute([$account['Account_ID'], $amount, $paymentDate]);
        if ($dupeStmt->fetch()) {
            $errors[] = 'A duplicate payment with the same amount and date was recorded within the last 2 minutes.';
        }
    }

    if ($newDueDate !== '') {
        $dueDateObj = DateTime::createFromFormat('Y-m-d', $newDueDate);
        if (!$dueDateObj || $dueDateObj->format('Y-m-d') !== $newDueDate) {
            $errors[] = 'Invalid new due date format.';
        } elseif ($dateObj && $dueDateObj <= $dateObj) {
            $errors[] = 'New due date must be after the payment date.';
        }
    }

    if ($missedAfter !== null && ($missedAfter < 0 || $missedAfter > 999)) {
        $errors[] = 'Missed instalments must be between 0 and 999.';
    }

    return [
        'errors' => $errors,
        'amount' => $amount === null ? null : (float)$amount,
        'payment_date' => $paymentDate,
        'method' => $method,
        'reference' => $reference,
        'notes' => $notes,
        'new_due_date' => $newDueDate,
        'missed_instalments' => $missedAfter,
        'resolve_promise' => $resolvePromise,
    ];
}

/**
 * Record a payment with validation and an atomic transaction.
 *
 * @param bool $dryRun When true nothing is written: the function validates and
 *                      returns the projected balances so the UI can show a
 *                      confirmation screen without touching the database.
 *
 * @return array{success: bool, errors?: string[], payment_id?: string,
 *               balance_before?: float, balance_after?: float,
 *               resolved_promises?: int, rescore?: array, dry_run?: bool}
 */
function recordPayment(PDO $db, string $accountId, string $orgId, string $userId, array $input, bool $dryRun = false): array
{
    $account = loadPayableAccount($db, $accountId, $orgId);
    if (!$account) {
        return ['success' => false, 'errors' => ['Account not found or access denied.']];
    }

    $v = validatePaymentInput($db, $account, $orgId, $input);
    if (!empty($v['errors'])) {
        return ['success' => false, 'errors' => $v['errors']];
    }

    $amount = $v['amount'];
    $currentBalance = (float)$account['Outstanding_Balance'];
    $projectedBalance = max(0, round($currentBalance - $amount, 2));

    if ($dryRun) {
        return [
            'success' => true,
            'dry_run' => true,
            'balance_before' => $currentBalance,
            'balance_after' => $projectedBalance,
            'resolved_promises' => 0,
            'amount' => $amount,
        ];
    }

    // Only own the transaction if the caller does not already have one open.
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }

    try {
        // Lock the account row and re-check the balance.
        $lockStmt = $db->prepare("SELECT Outstanding_Balance FROM account WHERE Account_ID = ? FOR UPDATE");
        $lockStmt->execute([$accountId]);
        $currentBalance = (float)$lockStmt->fetchColumn();

        if ($amount > $currentBalance) {
            throw new RuntimeException('Overpayment rejected after locking: balance is now '
                . number_format($currentBalance, 2) . '.');
        }

        $paymentId = generateUUID();

        $insPay = $db->prepare("
            INSERT INTO payment (
                Payment_ID, Account_ID, Amount, Date, Status,
                Recorded_By, Method, Reference, Notes, Created_At
            ) VALUES (?, ?, ?, ?, 'valid', ?, ?, ?, ?, NOW())
        ");
        $insPay->execute([
            $paymentId, $accountId, $amount, $v['payment_date'],
            $userId, $v['method'], $v['reference'] !== '' ? $v['reference'] : null,
            $v['notes'] !== '' ? $v['notes'] : null,
        ]);

        $newBalance = max(0, round($currentBalance - $amount, 2));

        $fields = ['Outstanding_Balance = ?'];
        $params = [$newBalance];

        if ($v['new_due_date'] !== '') {
            $fields[] = 'Due_Date = ?';
            $params[] = $v['new_due_date'];
        }

        // Persist the collector's estimate so the risk engine stops guessing.
        if ($v['missed_instalments'] !== null) {
            $fields[] = 'Missed_Instalments = ?';
            $params[] = $v['missed_instalments'];
        }

        $params[] = $accountId;
        $updAcc = $db->prepare('UPDATE account SET ' . implode(', ', $fields) . ' WHERE Account_ID = ?');
        $updAcc->execute($params);

        // Resolve promises.
        $resolvedPromises = 0;
        if ($newBalance <= 0) {
            $promUpd = $db->prepare("
                UPDATE promise_to_pay
                SET Status = 'fulfilled', Resolved_At = NOW(),
                    Notes = CONCAT(COALESCE(Notes, ''), ' [Closed: account fully paid]')
                WHERE Account_ID = ? AND Status = 'pending'
            ");
            $promUpd->execute([$accountId]);
            $resolvedPromises = $promUpd->rowCount();
        } elseif ($v['resolve_promise']) {
            $promUpd = $db->prepare("
                UPDATE promise_to_pay
                SET Status = 'fulfilled', Resolved_At = NOW()
                WHERE Account_ID = ? AND Status = 'pending'
            ");
            $promUpd->execute([$accountId]);
            $resolvedPromises = $promUpd->rowCount();
        }

        logActivity($db, $orgId, $userId, $accountId, 'payment_recorded', json_encode([
            'amount' => $amount,
            'method' => $v['method'],
            'reference' => $v['reference'],
            'balance_before' => $currentBalance,
            'balance_after' => $newBalance,
        ]));

        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Exception $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'errors' => [$e->getMessage()]];
    }

    // Rescoring happens outside the write transaction (only for real writes).
    $rescoreResult = handleAccountEvent($db, $accountId, $orgId, 'payment_recorded', $userId);
    if ($resolvedPromises > 0) {
        handleAccountEvent($db, $accountId, $orgId, 'promise_fulfilled', $userId);
    }

    return [
        'success' => true,
        'payment_id' => $paymentId,
        'balance_before' => $currentBalance,
        'balance_after' => $newBalance,
        'resolved_promises' => $resolvedPromises,
        'rescore' => $rescoreResult,
    ];
}

/**
 * Void a payment (admin / super admin only — enforced by the caller).
 */
function voidPayment(PDO $db, string $paymentId, string $orgId, string $userId, string $reason): array
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
        return ['success' => false, 'error' => 'Void reason must be between 5 and 255 characters.'];
    }

    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }

    try {
        $stmt = $db->prepare("
            SELECT p.*, a.Account_ID, a.Outstanding_Balance, c.Organization_ID
            FROM payment p
            JOIN account a ON p.Account_ID = a.Account_ID
            JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE p.Payment_ID = ? AND c.Organization_ID = ?
            FOR UPDATE
        ");
        $stmt->execute([$paymentId, $orgId]);
        $payment = $stmt->fetch();

        if (!$payment) {
            throw new RuntimeException('Payment not found or access denied.');
        }
        if ($payment['Status'] !== 'valid') {
            throw new RuntimeException('Only valid payments can be voided.');
        }

        $accountId = $payment['Account_ID'];
        $amount = (float)$payment['Amount'];
        $currentBalance = (float)$payment['Outstanding_Balance'];

        $updPay = $db->prepare("
            UPDATE payment
            SET Status = 'voided', Voided_By = ?, Voided_At = NOW(), Void_Reason = ?
            WHERE Payment_ID = ?
        ");
        $updPay->execute([$userId, $reason, $paymentId]);

        $newBalance = round($currentBalance + $amount, 2);
        $updAcc = $db->prepare("UPDATE account SET Outstanding_Balance = ? WHERE Account_ID = ?");
        $updAcc->execute([$newBalance, $accountId]);

        logActivity($db, $orgId, $userId, $accountId, 'payment_voided', json_encode([
            'payment_id' => $paymentId,
            'amount' => $amount,
            'reason' => $reason,
            'balance_before' => $currentBalance,
            'balance_after' => $newBalance,
        ]));

        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Exception $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        return ['success' => false, 'error' => $e->getMessage()];
    }

    $rescoreResult = handleAccountEvent($db, $accountId, $orgId, 'payment_voided', $userId);

    return ['success' => true, 'rescore' => $rescoreResult];
}
