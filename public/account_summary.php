<?php
/**
 * Account summary, as JSON, for the slide-over panel.
 *
 * Read-only and organisation-scoped: the panel must show exactly what the
 * full account page would show for this tenant, nothing more.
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

$accountId = trim((string)($_GET['id'] ?? ''));
if ($accountId === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'No account given.']);
    exit;
}

$pdo   = getDbConnection($config);
$orgId = (string)$_SESSION['organization_id'];

try {
    $stmt = $pdo->prepare("
        SELECT a.Account_ID, a.Outstanding_Balance, a.Principal_Amount, a.Due_Date, a.Created_At,
               c.Customer_ID, c.Full_Name, c.Phone, c.Do_Not_Contact,
               GREATEST(0, DATEDIFF(CURRENT_DATE, a.Due_Date)) AS days_overdue
        FROM ACCOUNT a
        JOIN CUSTOMER c ON a.Customer_ID = c.Customer_ID
        WHERE a.Account_ID = ? AND c.Organization_ID = ?
    ");
    $stmt->execute([$accountId, $orgId]);
    $account = $stmt->fetch();

    if (!$account) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Account not found.']);
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS instalments, COALESCE(SUM(Amount), 0) AS paid
        FROM PAYMENT
        WHERE Account_ID = ? AND Status = 'valid'
    ");
    $stmt->execute([$accountId]);
    $totals = $stmt->fetch() ?: ['instalments' => 0, 'paid' => 0];

    $stmt = $pdo->prepare("
        SELECT Score, Priority_Level, Calculation_Date
        FROM RISK_SCORE
        WHERE Account_ID = ?
        ORDER BY Calculation_Date DESC, riskscore_id DESC
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    $risk = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare("
        SELECT Date, Amount, Method, Status
        FROM PAYMENT
        WHERE Account_ID = ?
        ORDER BY Date DESC, Payment_ID DESC
        LIMIT 5
    ");
    $stmt->execute([$accountId]);
    $payments = $stmt->fetchAll();

    $stmt = $pdo->prepare("
        SELECT Promised_Date, Status, Notes
        FROM PROMISE_TO_PAY
        WHERE Account_ID = ?
        ORDER BY Created_At DESC
        LIMIT 3
    ");
    $stmt->execute([$accountId]);
    $promises = $stmt->fetchAll();

    $outstanding = (float)$account['Outstanding_Balance'];
    $paid        = (float)$totals['paid'];

    echo json_encode([
        'ok' => true,
        'account' => [
            'id'             => $account['Account_ID'],
            'reference'      => substr((string)$account['Account_ID'], 0, 8),
            'outstanding'    => $outstanding,
            'principal'      => (float)($account['Principal_Amount'] ?? 0),
            'due_date'       => $account['Due_Date'],
            'created_at'     => $account['Created_At'],
            'days_overdue'   => (int)$account['days_overdue'],
            'is_paid'        => $outstanding <= 0,
        ],
        'customer' => [
            'id'             => $account['Customer_ID'],
            'name'           => $account['Full_Name'],
            'phone'          => (string)($account['Phone'] ?? ''),
            'do_not_contact' => (int)$account['Do_Not_Contact'] === 1,
        ],
        'risk' => $risk ? [
            'score'      => (int)$risk['Score'],
            'priority'   => (string)$risk['Priority_Level'],
            'calculated' => $risk['Calculation_Date'],
        ] : null,
        'totals' => [
            'instalments' => (int)$totals['instalments'],
            'paid'        => $paid,
            'recovered'   => ($paid + $outstanding) > 0
                ? round($paid / ($paid + $outstanding) * 100, 1)
                : 0.0,
        ],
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
    echo json_encode(['ok' => false, 'error' => 'Could not load this account.']);
}
