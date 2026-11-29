<?php
/**
 * Account model.
 */

require_once __DIR__ . '/../config/database.php';

/**
 * Get accounts for a customer.
 *
 * $orgId is optional but should be supplied by web pages so a forged customer
 * id cannot leak another tenant's accounts.
 */
function accountGetByCustomer(PDO $pdo, string $customerId, ?string $orgId = null): array
{
    if ($orgId === null) {
        $stmt = $pdo->prepare("SELECT * FROM ACCOUNT WHERE Customer_ID = ? ORDER BY Created_At DESC");
        $stmt->execute([$customerId]);
    } else {
        $stmt = $pdo->prepare("
            SELECT a.*
            FROM ACCOUNT a
            JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
            WHERE a.Customer_ID = ? AND c.Organization_ID = ?
            ORDER BY a.Created_At DESC
        ");
        $stmt->execute([$customerId, $orgId]);
    }

    return $stmt->fetchAll();
}

/**
 * Get an account by ID (optionally scoped to an organization).
 */
function accountGetById(PDO $pdo, string $accountId, ?string $orgId = null): ?array
{
    if ($orgId === null) {
        $stmt = $pdo->prepare("SELECT * FROM ACCOUNT WHERE Account_ID = ?");
        $stmt->execute([$accountId]);
    } else {
        $stmt = $pdo->prepare("
            SELECT a.*
            FROM ACCOUNT a
            JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
            WHERE a.Account_ID = ? AND c.Organization_ID = ?
        ");
        $stmt->execute([$accountId, $orgId]);
    }

    $account = $stmt->fetch();
    return $account ?: null;
}

/**
 * Create an account (loan) and return its ID.
 */
function accountCreate(PDO $pdo, string $customerId, float $balance, string $dueDate): string
{
    if ($balance < 0) {
        throw new InvalidArgumentException('Outstanding balance cannot be negative.');
    }

    $dateObj = DateTime::createFromFormat('Y-m-d', $dueDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $dueDate) {
        throw new InvalidArgumentException('Please enter a valid due date.');
    }

    // A UUID default exists but we need the value in PHP, so generate it here.
    $accId = generateUUID();
    $stmt = $pdo->prepare("
        INSERT INTO ACCOUNT (Account_ID, Customer_ID, Outstanding_Balance, Principal_Amount, Due_Date, Missed_Instalments)
        VALUES (?, ?, ?, ?, ?, 0)
    ");
    $stmt->execute([$accId, $customerId, $balance, $balance, $dueDate]);
    return $accId;
}

/**
 * Update overdue days for an account
 */
function accountUpdateOverdue(PDO $pdo, string $accountId): void
{
    $stmt = $pdo->prepare("
        UPDATE ACCOUNT
        SET Days_Overdue = GREATEST(0, DATEDIFF(CURRENT_DATE, Due_Date))
        WHERE Account_ID = ?
    ");
    $stmt->execute([$accountId]);
}
