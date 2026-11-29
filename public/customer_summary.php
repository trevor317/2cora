<?php
/**
 * Customer summary, as JSON, for the slide-over panel.
 *
 * Read-only and organisation-scoped: it returns exactly what a member of this
 * company may see about the customer, and nothing from other tenants.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id']) || empty($_SESSION['organization_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not signed in.']);
    exit;
}

$customerId = trim((string)($_GET['id'] ?? ''));
if ($customerId === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No customer given.']);
    exit;
}

$pdo   = getDbConnection($config);
$orgId = (string)$_SESSION['organization_id'];

try {
    $stmt = $pdo->prepare("
        SELECT Customer_ID, Full_Name, First_Name, Last_Name, Phone, Do_Not_Contact, Created_At
        FROM CUSTOMER
        WHERE Customer_ID = ? AND Organization_ID = ?
    ");
    $stmt->execute([$customerId, $orgId]);
    $customer = $stmt->fetch();

    if (!$customer) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Customer not found.']);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS accounts,
               COALESCE(SUM(a.Outstanding_Balance), 0) AS outstanding,
               COALESCE(SUM(CASE WHEN a.Outstanding_Balance > 0 AND a.Due_Date < CURDATE() THEN 1 ELSE 0 END), 0) AS overdue
        FROM ACCOUNT a
        WHERE a.Customer_ID = ?
    ");
    $stmt->execute([$customerId]);
    $totals = $stmt->fetch() ?: ['accounts' => 0, 'outstanding' => 0, 'overdue' => 0];

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(p.Amount), 0) AS paid, COUNT(*) AS payments
        FROM PAYMENT p
        JOIN ACCOUNT a ON p.Account_ID = a.Account_ID
        WHERE a.Customer_ID = ? AND p.Status = 'valid'
    ");
    $stmt->execute([$customerId]);
    $paid = $stmt->fetch() ?: ['paid' => 0, 'payments' => 0];

    $stmt = $pdo->prepare("
        SELECT a.Account_ID, a.Outstanding_Balance, a.Due_Date,
               GREATEST(0, DATEDIFF(CURRENT_DATE, a.Due_Date)) AS days_overdue,
               (SELECT rs.Score FROM RISK_SCORE rs
                 WHERE rs.Account_ID = a.Account_ID
                 ORDER BY rs.Calculation_Date DESC LIMIT 1) AS score,
               (SELECT rs.Priority_Level FROM RISK_SCORE rs
                 WHERE rs.Account_ID = a.Account_ID
                 ORDER BY rs.Calculation_Date DESC LIMIT 1) AS priority
        FROM ACCOUNT a
        WHERE a.Customer_ID = ?
        ORDER BY a.Outstanding_Balance DESC, a.Due_Date ASC
        LIMIT 5
    ");
    $stmt->execute([$customerId]);
    $accounts = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT p.Date, p.Amount, p.Method, p.Status, a.Account_ID
        FROM PAYMENT p
        JOIN ACCOUNT a ON p.Account_ID = a.Account_ID
        WHERE a.Customer_ID = ?
        ORDER BY p.Date DESC, p.Payment_ID DESC
        LIMIT 5
    ");
    $stmt->execute([$customerId]);
    $payments = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT pr.Promised_Date, pr.Status, pr.Notes, pr.Account_ID
        FROM PROMISE_TO_PAY pr
        JOIN ACCOUNT a ON pr.Account_ID = a.Account_ID
        WHERE a.Customer_ID = ?
        ORDER BY pr.Created_At DESC
        LIMIT 3
    ");
    $stmt->execute([$customerId]);
    $promises = $stmt->fetchAll();

    $outstanding = (float)$totals['outstanding'];
    $paidTotal   = (float)$paid['paid'];

    echo json_encode([
        'ok' => true,
        'customer' => [
            'id'             => $customer['Customer_ID'],
            'name'           => $customer['Full_Name'],
            'first_name'     => (string)($customer['First_Name'] ?? ''),
            'last_name'      => (string)($customer['Last_Name'] ?? ''),
            'phone'          => (string)($customer['Phone'] ?? ''),
            'do_not_contact' => (int)$customer['Do_Not_Contact'] === 1,
            'created_at'     => $customer['Created_At'],
        ],
        'totals' => [
            'accounts'    => (int)$totals['accounts'],
            'outstanding' => $outstanding,
            'overdue'     => (int)$totals['overdue'],
            'paid'        => $paidTotal,
            'payments'    => (int)$paid['payments'],
            'recovered'   => ($paidTotal + $outstanding) > 0
                ? round($paidTotal / ($paidTotal + $outstanding) * 100, 1)
                : 0.0,
        ],
        'accounts' => array_map(static fn(array $a): array => [
            'id'           => $a['Account_ID'],
            'reference'    => substr((string)$a['Account_ID'], 0, 8),
            'outstanding'  => (float)$a['Outstanding_Balance'],
            'due_date'     => $a['Due_Date'],
            'days_overdue' => (int)$a['days_overdue'],
            'score'        => $a['score'] !== null ? (int)$a['score'] : null,
            'priority'     => $a['priority'] !== null ? (string)$a['priority'] : null,
        ], $accounts),
        'payments' => array_map(static fn(array $p): array => [
            'date'   => (string)$p['Date'],
            'amount' => (float)$p['Amount'],
            'method' => ucwords(str_replace('_', ' ', (string)$p['Method'])),
            'status' => (string)$p['Status'],
        ], $payments),
        'promises' => array_map(static fn(array $p): array => [
            'date'   => (string)$p['Promised_Date'],
            'status' => (string)$p['Status'],
            'note'   => (string)($p['Notes'] ?? ''),
        ], $promises),
    ], JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load this customer.']);
}
