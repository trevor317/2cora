<?php
/**
 * CLI only — create sample_import.csv and sample_import.xlsx.
 *
 * Every row is fictional. The phone numbers are fake (0700 000 1NN) and are
 * only for demonstrating the import preview. NEVER use these numbers with the
 * live SMS driver: they are not real subscribers.
 *
 * The data deliberately contains:
 *   - 28 clean rows (not due, 10 days overdue, 60+ days overdue, fully paid,
 *     partially paid)
 *   - a duplicate loan reference
 *   - amount paid greater than total payable
 *   - paid + outstanding that does not reconcile
 *   - a missing due date
 *   - an impossible date (31/02/2026)
 *   - an invalid phone ("abc")
 *   - a missing name
 *   - money written as "UGX 1,500,000"
 *   - dates written dd/mm/yyyy text
 *   - a name starting with "=" (formula injection probe)
 *   - the same phone as another row under a different name
 *   - a blank missed-instalments cell (warning)
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/../vendor/autoload.php';

$headers = [
    'Loan Reference', 'Borrower Name', 'Phone', 'Total Payable', 'Amount Paid',
    'Instalment Amount', 'Due Date', 'Missed Instalments', 'Customer ID',
    'Broken Promises', 'Failed Attempts',
];

$today = new DateTimeImmutable('today');

function due(int $offsetDays): string
{
    global $today;
    return $today->modify(($offsetDays >= 0 ? '+' : '') . $offsetDays . ' days')->format('d/m/Y');
}

$names = [
    'Aisha Nabirye', 'Brian Ssempa', 'Catherine Atim', 'Daniel Kato', 'Esther Namuli',
    'Francis Otim', 'Grace Akello', 'Henry Mugisha', 'Irene Nansubuga', 'James Okello',
    'Kevin Byaruhanga', 'Lydia Achieng', 'Moses Tumusiime', 'Nancy Kirabo', 'Oscar Wanyama',
    'Patience Amutuhaire', 'Quincy Auma', 'Robert Kalema', 'Sarah Nakato', 'Tom Mwesigwa',
    'Ursula Ayebare', 'Victor Sserwadda', 'Winnie Nankya', 'Xavier Ochieng', 'Yasmin Nabukeera',
    'Zachary Kigongo', 'Agnes Adong', 'Bernard Odongo',
];

$rows = [];

// 28 clean rows: mix of not-yet-due, 10 days overdue, 60+ days overdue,
// fully paid and partially paid. Phones are unique fakes.
$plan = [
    // [dueOffset, total, paid, instalment, missed, broken, failed]
    [45, 1200000, 200000, 50000, 0, 0, 0],
    [-10, 900000, 100000, 45000, 1, 0, 0],
    [-75, 1500000, 300000, 60000, 3, 2, 1],   // the imported broken-promises test row
    [-120, 2000000, 500000, 80000, 4, 1, 0],
    [30, 600000, 0, 30000, 0, 0, 0],
    [-10, 750000, 250000, 35000, 1, 0, 0],
    [-60, 1100000, 100000, 50000, 2, 0, 2],
    [-90, 1800000, 900000, 90000, 3, 1, 1],
    [0, 450000, 450000, 25000, 0, 0, 0],      // fully paid today
    [-30, 1300000, 650000, 60000, 0, 0, 0],
    [60, 2100000, 0, 70000, 0, 0, 0],
    [-15, 800000, 200000, 40000, 1, 0, 0],
    [-70, 950000, 150000, 45000, 2, 1, 0],
    [-200, 1600000, 1100000, 80000, 5, 2, 3],
    [20, 700000, 700000, 35000, 0, 0, 0],     // fully paid early
    [-45, 1000000, 400000, 50000, 1, 0, 0],
    [-100, 1400000, 300000, 70000, 3, 1, 1],
    [10, 550000, 0, 30000, 0, 0, 0],
    [-8, 1250000, 250000, 50000, 1, 0, 0],
    [-65, 1750000, 500000, 90000, 3, 2, 0],
    [90, 2400000, 400000, 100000, 0, 0, 0],
    [-20, 650000, 150000, 35000, 1, 0, 0],
    [-55, 1050000, 275000, 55000, 2, 0, 0],
    [-130, 1900000, 600000, 95000, 4, 1, 2],
    [15, 850000, 850000, 45000, 0, 0, 0],     // fully paid
    [-35, 1150000, 350000, 55000, 1, 0, 0],
    [-80, 1350000, 450000, 65000, 2, 1, 0],
    [-110, 2050000, 550000, 100000, 4, 2, 1],
];

foreach ($plan as $i => $p) {
    $rows[] = [
        'IMPORT-' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT),
        $names[$i],
        '0700 000 ' . str_pad((string)(100 + $i), 3, '0', STR_PAD_LEFT),
        $p[1],
        $p[2],
        $p[3],
        due($p[0]),
        $p[4],
        'CUST-' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT),
        $p[5],
        $p[6],
    ];
}

// Deliberate problems.
$rows[] = ['IMPORT-0001', 'Duplicate Reference Demo', '0700 000 201', 1200000, 100000, 50000, due(-5), 1, 'CUST-0201', 0, 0];
$rows[] = ['IMPORT-0029', 'Overpaid Example', '0700 000 202', 500000, 600000, 25000, due(-5), 1, 'CUST-0202', 0, 0];
$rows[] = ['IMPORT-0030', 'Non Reconcile Demo', '0700 000 203', 1000000, 400000, 50000, due(-5), 1, 'CUST-0203', 0, 0]; // outstanding is checked separately below
$rows[] = ['IMPORT-0031', 'Missing Due Date Demo', '0700 000 204', 700000, 100000, 35000, '', 1, 'CUST-0204', 0, 0];
$rows[] = ['IMPORT-0032', 'Impossible Date Demo', '0700 000 205', 650000, 50000, 30000, '31/02/2026', 1, 'CUST-0205', 0, 0];
$rows[] = ['IMPORT-0033', 'Bad Phone Demo', 'abc', 800000, 0, 40000, due(-5), 0, 'CUST-0206', 0, 0];
$rows[] = ['IMPORT-0034', '', '0700 000 207', 900000, 90000, 45000, due(-5), 1, 'CUST-0207', 0, 0];
$rows[] = ['IMPORT-0035', 'Currency Text Demo', '0700 000 208', 'UGX 1,500,000', 'UGX 250,000', 'UGX 75,000', '12/11/2026', '2', 'CUST-0208', '1', '0'];
$rows[] = ['IMPORT-0036', 'Day-First Text Demo', '0700 000 209', 750000, 150000, 37500, '12/11/2026', 2, 'CUST-0209', 0, 0];
$rows[] = ['IMPORT-0037', '=SUM(A1:A2) Injection Demo', '0700 000 210', 1200000, 120000, 60000, due(-5), 1, 'CUST-0210', 0, 0];
$rows[] = ['IMPORT-0038', 'Same Phone Other Name', '0700 000 101', 1000000, 300000, 50000, due(-5), 1, 'CUST-0211', 0, 0];
$rows[] = ['IMPORT-0039', 'Blank Missed Demo', '0700 000 212', 1400000, 400000, 70000, due(-5), '', 'CUST-0212', 0, 0];

// The non-reconciling row needs an outstanding value that disagrees with paid.
// Columns are re-purposed only for this one row by inserting an extra check
// column? The importer reconciles paid vs outstanding when both are mapped.
// The CSV template maps Amount Paid only, so add its disagreement through
// Customer ID? Instead we write this file with an extra Outstanding Balance
// column so the mismatch is real in both CSV and XLSX.
$headers[] = 'Outstanding Balance';
foreach ($rows as $index => &$row) {
    $row[] = '';
}
unset($row);
$rows[30][11] = '900000'; // paid 400000 + outstanding 900000 vs total 1000000

function csvCell($value): string
{
    $text = (string)$value;
    if ($text !== '' && in_array($text[0], ['=', '+', '-', '@'], true)) {
        return "'" . $text;
    }
    return $text;
}

$csvPath = __DIR__ . '/../sample_import.csv';
$out = fopen($csvPath, 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, array_map('csvCell', $headers));
foreach ($rows as $row) {
    fputcsv($out, array_map('csvCell', $row));
}
fclose($out);

// XLSX with the same data.
$book  = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$sheet = $book->getActiveSheet();
$sheet->fromArray($headers, null, 'A1');
$r = 2;
foreach ($rows as $row) {
    foreach ($row as $c => $value) {
        $sheet->setCellValueExplicit(
            \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1) . $r,
            (string)$value,
            \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
        );
    }
    $r++;
}
$sheet->getStyle('A1:K1')->getFont()->setBold(true);

$writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
$writer->save(__DIR__ . '/../sample_import.xlsx');

echo 'Wrote sample_import.csv (' . (count($rows)) . ' data rows) and sample_import.xlsx.' . PHP_EOL;
echo 'Phones are fictional (0700 000 1NN). Never use them with the live SMS driver.' . PHP_EOL;
