<?php
/**
 * Customer model.
 */

require_once __DIR__ . '/../config/database.php';

/**
 * Get customers for an organization, with optional search / scope / sort.
 *
 * $options:
 *   search => free text matched against name and phone
 *   scope  => all | with_balance | overdue | no_accounts
 *   sort   => newest | oldest | name_asc | name_desc
 */
function customerGetAll(PDO $pdo, string $orgId, array $options = []): array
{
    $search = trim((string)($options['search'] ?? ''));
    $scope  = (string)($options['scope'] ?? 'all');
    $sort   = (string)($options['sort'] ?? 'newest');

    $sql = "SELECT c.*,
                (SELECT COUNT(*) FROM ACCOUNT a WHERE a.Customer_ID = c.Customer_ID) AS Account_Count,
                (SELECT COALESCE(SUM(a.Outstanding_Balance), 0)
                   FROM ACCOUNT a WHERE a.Customer_ID = c.Customer_ID) AS Outstanding
            FROM CUSTOMER c
            WHERE c.Organization_ID = ?";
    $params = [$orgId];

    if ($search !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
        $sql .= " AND (c.Full_Name LIKE ? OR c.Phone LIKE ?)";
        $params[] = $like;
        $params[] = $like;
    }

    switch ($scope) {
        case 'with_balance':
            $sql .= " AND EXISTS (SELECT 1 FROM ACCOUNT a WHERE a.Customer_ID = c.Customer_ID AND a.Outstanding_Balance > 0)";
            break;
        case 'overdue':
            $sql .= " AND EXISTS (SELECT 1 FROM ACCOUNT a WHERE a.Customer_ID = c.Customer_ID
                        AND a.Outstanding_Balance > 0 AND a.Due_Date < CURDATE())";
            break;
        case 'no_accounts':
            $sql .= " AND NOT EXISTS (SELECT 1 FROM ACCOUNT a WHERE a.Customer_ID = c.Customer_ID)";
            break;
    }

    $orderBy = match ($sort) {
        'oldest'    => 'c.Created_At ASC',
        'name_asc'  => 'c.Full_Name ASC',
        'name_desc' => 'c.Full_Name DESC',
        default     => 'c.Created_At DESC',
    };
    $sql .= " ORDER BY " . $orderBy;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Get a single customer by ID.
 *
 * Pass $orgId to enforce tenant isolation (always do this from a web page).
 */
function customerGetById(PDO $pdo, string $customerId, ?string $orgId = null): ?array
{
    if ($orgId === null) {
        $stmt = $pdo->prepare("SELECT * FROM CUSTOMER WHERE Customer_ID = ?");
        $stmt->execute([$customerId]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM CUSTOMER WHERE Customer_ID = ? AND Organization_ID = ?");
        $stmt->execute([$customerId, $orgId]);
    }

    $customer = $stmt->fetch();
    return $customer ?: null;
}

/**
 * Split a single display name into its first and last parts.
 *
 * The first word becomes the first name and everything after it the last name,
 * so "Nanteza Mary Zulaika" keeps "Mary Zulaika" together rather than dropping
 * a middle name.
 */
function customerSplitName(string $fullName): array
{
    $fullName = trim(preg_replace('/\s+/u', ' ', $fullName) ?? '');
    if ($fullName === '') {
        return ['', ''];
    }

    $parts = explode(' ', $fullName, 2);
    return [$parts[0], $parts[1] ?? ''];
}

/**
 * Build the display name from the two fields, collapsing stray whitespace.
 */
function customerJoinName(string $firstName, string $lastName): string
{
    return trim(preg_replace('/\s+/u', ' ', trim($firstName) . ' ' . trim($lastName)) ?? '');
}

/**
 * Create a new customer and return its ID.
 *
 * Both name shapes are accepted: pass $firstName/$lastName from the split form,
 * or a single $fullName (imports, tests, scripts) and the parts are derived.
 */
function customerCreate(PDO $pdo, string $orgId, string $fullName, string $phone, ?string $firstName = null, ?string $lastName = null): string
{
    $customerId = generateUUID();

    if ($firstName === null && $lastName === null) {
        [$firstName, $lastName] = customerSplitName($fullName);
    }
    $firstName = trim((string)$firstName);
    $lastName  = trim((string)$lastName);
    $fullName  = $fullName !== '' ? $fullName : customerJoinName($firstName, $lastName);

    $stmt = $pdo->prepare("
        INSERT INTO CUSTOMER (Customer_ID, Organization_ID, Full_Name, First_Name, Last_Name, Phone)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$customerId, $orgId, $fullName, $firstName, $lastName, $phone]);

    return $customerId;
}

/**
 * Rename a customer, keeping Full_Name and its two parts in step.
 */
function customerUpdateName(PDO $pdo, string $customerId, string $orgId, string $firstName, string $lastName): void
{
    $fullName = customerJoinName($firstName, $lastName);
    $stmt = $pdo->prepare("
        UPDATE CUSTOMER
           SET Full_Name = ?, First_Name = ?, Last_Name = ?
         WHERE Customer_ID = ? AND Organization_ID = ?
    ");
    $stmt->execute([$fullName, trim($firstName), trim($lastName), $customerId, $orgId]);
}

/**
 * Count customers for an organization
 */
function customerCount(PDO $pdo, string $orgId): int
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM CUSTOMER WHERE Organization_ID = ?");
    $stmt->execute([$orgId]);
    return (int)$stmt->fetchColumn();
}
