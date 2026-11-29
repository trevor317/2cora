<?php
/**
 * CLI test suite for the spreadsheet importer.
 *
 * Part A is pure: parsers, mapping, grid limits and CSV safety.
 * Part B runs against a real MySQL/MariaDB server but inside its own scratch
 * database (cora_import_test), created from cora_schema_mysql.sql and dropped
 * at the end. That keeps the live cora_db untouched — important because
 * activity_log is append-only, so deleting a test organization there would
 * fail on the cascade.
 *
 * Run:  php tests/import_test.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/import.php';
require_once __DIR__ . '/../includes/risk_engine.php';
require_once __DIR__ . '/../includes/risk_weights.php';
require_once __DIR__ . '/../includes/risk_inputs.php';

$autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$passed = 0;
$failed = 0;

function check(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $result = $fn();
        if ($result === true) {
            echo "PASS: $name\n";
            $passed++;
        } else {
            echo "FAIL: $name — " . (is_string($result) ? $result : 'returned ' . var_export($result, true)) . "\n";
            $failed++;
        }
    } catch (Throwable $e) {
        echo "FAIL: $name — " . get_class($e) . ': ' . $e->getMessage() . "\n";
        $failed++;
    }
}

function expectThrow(callable $fn, string $needle = ''): bool
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $needle === '' || stripos($e->getMessage(), $needle) !== false;
    }
    return false;
}

/* =========================================================================
 * Part A — pure helpers (no database)
 * ========================================================================= */

check('parseMoney accepts plain, grouped, prefixed and spaced amounts', function () {
    return parseMoney('1200000') === 1200000.0
        && parseMoney('UGX 1,200,000') === 1200000.0
        && parseMoney('1,200,000.50') === 1200000.5
        && parseMoney(' 1 200 000 ') === 1200000.0
        && parseMoney('') === null
        && parseMoney(null) === null;
});

check('parseMoney rejects negatives, garbage and European grouping', function () {
    return expectThrow(fn() => parseMoney('-5'))
        && expectThrow(fn() => parseMoney('12abc'))
        && expectThrow(fn() => parseMoney('1.200.000'));
});

check('parseDate accepts day-first text, month names, ISO and Excel serials', function () {
    return parseDate('12/10/2026') === '2026-10-12'
        && parseDate('12-Oct-2026') === '2026-10-12'
        && parseDate('2026-10-12') === '2026-10-12'
        && parseDate('46307') === '2026-10-12'
        && expectThrow(fn() => parseDate('31/02/2026'))
        && expectThrow(fn() => parseDate('abc'));
});

check('normalizeUgandaPhone normalises the accepted Ugandan forms', function () {
    return normalizeUgandaPhone('0771234567') === '+256771234567'
        && normalizeUgandaPhone('771234567') === '+256771234567'
        && normalizeUgandaPhone('256771234567') === '+256771234567'
        && normalizeUgandaPhone('+256 771 234 567') === '+256771234567'
        && normalizeUgandaPhone('abc') === null
        && normalizeUgandaPhone('') === null;
});

check('header detection maps the template columns', function () {
    $headers = ['Loan Reference', 'Borrower Name', 'Phone', 'Total Payable', 'Amount Paid',
        'Instalment Amount', 'Due Date', 'Missed Instalments', 'Customer ID',
        'Broken Promises', 'Failed Attempts', 'Outstanding Balance'];
    $m = importDetectMapping($headers);
    return ($m['loan_reference'] ?? null) === 0
        && ($m['customer_name'] ?? null) === 1
        && ($m['phone'] ?? null) === 2
        && ($m['total_payable'] ?? null) === 3
        && ($m['missed_instalments'] ?? null) === 7
        && ($m['outstanding_balance'] ?? null) === 11;
});

check('header detection ignores currency suffixes like (UGX)', function () {
    $headers = ['Customer ID', 'Borrower Name', 'Phone', 'Loan ID', 'Loan Product',
        'Principal (UGX)', 'Total Payable (UGX)', 'Amount Paid (UGX)', 'Outstanding Balance (UGX)',
        'Instalment Amount (UGX)', 'Due Date', 'Days Overdue', 'Missed Instalments',
        'Failed Contacts', 'Promises Broken'];
    $m = importDetectMapping($headers);
    return ($m['loan_reference'] ?? null) === 3
        && ($m['total_payable'] ?? null) === 6
        && ($m['amount_paid'] ?? null) === 7
        && ($m['outstanding_balance'] ?? null) === 8
        && ($m['instalment_amount'] ?? null) === 9
        && ($m['days_overdue'] ?? null) === 11
        && ($m['failed_attempts'] ?? null) === 13
        && ($m['broken_promises'] ?? null) === 14;
});

check('mapping validation requires the three mandatory fields', function () {
    [$map, $errors] = importValidateMapping([
        'loan_reference' => 0, 'customer_name' => null, 'phone' => 2,
        'total_payable' => 3, 'due_date' => 4,
    ], 5);
    return $errors !== [] && ($map['customer_name'] ?? null) === null;
});

check('grid rejects files over 2000 data rows', function () {
    $grid = [['Loan Reference', 'Borrower Name', 'Phone']];
    for ($i = 0; $i < 2001; $i++) {
        $grid[] = ['REF-' . $i, 'Person ' . $i, '0700000' . str_pad((string)$i, 3, '0', STR_PAD_LEFT)];
    }
    return expectThrow(fn() => importExtractGrid($grid), 'batches');
});

check('grid rejects more than 40 columns and duplicate titles', function () {
    $wide = [array_merge(['Loan Reference'], array_map(fn($i) => 'Column ' . $i, range(1, 40)))];
    $wide[] = array_fill(0, 41, 'x');
    $dupe = [['Loan Reference', 'Borrower Name', 'Phone', 'Phone'], ['A', 'B', '0700000000', '0700000001']];
    return expectThrow(fn() => importExtractGrid($wide), 'columns')
        && expectThrow(fn() => importExtractGrid($dupe), 'unique');
});

check('header row must appear within the first ten rows', function () {
    $grid = array_fill(0, 11, ['']);
    $grid[11] = ['Loan Reference', 'Borrower Name', 'Phone'];
    return expectThrow(fn() => importExtractGrid($grid), 'header');
});

check('CSV cells starting with formula characters are neutralised', function () {
    return importCsvCell('=SUM(A1:A2)') === "'=SUM(A1:A2)"
        && importCsvCell('+256771234567') === "'+256771234567"
        && importCsvCell('-5') === "'-5"
        && importCsvCell('@cmd') === "'@cmd"
        && importCsvCell('Aisha Nabirye') === 'Aisha Nabirye';
});

check('non-xlsx extensions are rejected by the reader', function () {
    return expectThrow(fn() => importReadSpreadsheet(__FILE__, 'exe'), 'Only .xlsx and .csv');
});

/* =========================================================================
 * Part B — database behaviour in a scratch database
 * ========================================================================= */
$scratchName = 'cora_import_test';
$rootPdo = null;
$pdo = null;

try {
    $base = $config;
    $base['database'] = 'mysql';
    $rootPdo = new PDO(
        "mysql:host={$base['host']};port={$base['port']};charset={$base['charset']}",
        $base['username'], $base['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]
    );
    $rootPdo->exec("DROP DATABASE IF EXISTS `$scratchName`");
    $rootPdo->exec("CREATE DATABASE `$scratchName` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

    $scratch = $config;
    $scratch['database'] = $scratchName;
    $pdo = getDbConnection($scratch);

    $schema = file_get_contents(__DIR__ . '/../cora_schema_mysql.sql');
    $schema = preg_replace('/^CREATE DATABASE[^\n]*\n|^USE [^\n]*\n/m', '', $schema);
    $pdo->exec($schema);

    $projectRoot = dirname(__DIR__);
    $sampleCsv = $projectRoot . '/sample_import.csv';
    if (!is_file($sampleCsv)) {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($projectRoot . '/scripts/make_sample_import.php'));
    }

    $makeOrg = function (string $label) use ($pdo): array {
        $org = generateUUID();
        $user = generateUUID();
        $pdo->prepare("INSERT INTO organization (Organization_ID, Organization_Name) VALUES (?, ?)")
            ->execute([$org, $label]);
        $pdo->prepare("INSERT INTO user (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status)
                       VALUES (?, ?, 'admin', ?, ?, 'x', 'available')")
            ->execute([$user, $org, $label . ' Admin', strtolower($org) . '@test.local']);
        return [$org, $user];
    };

    [$orgA, $adminA] = $makeOrg('IMPORT TEST A');
    [$orgB, $adminB] = $makeOrg('IMPORT TEST B');
    [$orgC, $adminC] = $makeOrg('IMPORT TEST C');
    $_SESSION['user_id'] = $adminA;

    $stage = function (string $path, string $ext, string $org, string $user, array $options = []) use ($pdo): string {
        $parsed = importReadSpreadsheet($path, $ext);
        $batch = importStageBatch(
            $pdo, $org, $user, basename($path), (string)hash_file('sha256', $path), $parsed,
            $options + ['mode' => 'create_update', 'update_phones' => false]
        );
        $mapping = importDetectMapping($parsed['headers']);
        $pdo->prepare("UPDATE import_batch SET Mapping = ?, Status = 'mapped' WHERE Batch_ID = ?")
            ->execute([json_encode($mapping), $batch]);
        validateImportBatch($pdo, $batch, $org);
        return $batch;
    };
    $getBatch = function (string $batchId) use ($pdo): array {
        $stmt = $pdo->prepare("SELECT * FROM import_batch WHERE Batch_ID = ?");
        $stmt->execute([$batchId]);
        return $stmt->fetch() ?: [];
    };

    $batch1 = $stage($sampleCsv, 'csv', $orgA, $adminA);
    $b1 = $getBatch($batch1);

    check('preview reports 40 rows: 34 create, 6 errors, 5 warnings', function () use ($b1) {
        return (int)$b1['Rows_Total'] === 40
            && (int)$b1['Rows_Create'] === 34
            && (int)$b1['Rows_Update'] === 0
            && (int)$b1['Rows_Error'] === 6
            && (int)$b1['Rows_Warning'] === 5
            && $b1['Status'] === 'previewed';
    });

    check('specific bad rows are caught before commit', function () use ($pdo, $batch1) {
        $stmt = $pdo->prepare("SELECT Source_Row, Messages FROM import_row WHERE Batch_ID = ? AND Row_Status = 'error' ORDER BY Source_Row");
        $stmt->execute([$batch1]);
        $text = '';
        foreach ($stmt->fetchAll() as $row) {
            $text .= strtolower(implode(' ', array_column(json_decode($row['Messages'], true) ?: [], 'text')));
        }
        return str_contains($text, 'duplicate')
            && str_contains($text, 'between 0 and total payable')
            && str_contains($text, 'do not reconcile')
            && str_contains($text, 'due date is missing')
            && str_contains($text, 'borrower name is missing');
    });

    check('nothing reaches customer/account before commit', function () use ($pdo, $orgA) {
        $c = $pdo->prepare("SELECT COUNT(*) FROM customer WHERE Organization_ID = ?");
        $c->execute([$orgA]);
        return (int)$c->fetchColumn() === 0;
    });

    $result1 = commitImportBatch($pdo, $batch1, $orgA, $adminA);
    $b1 = $getBatch($batch1);

    check('commit creates only the importable rows and keeps payment data untouched', function () use ($pdo, $orgA, $result1) {
        $customers = $pdo->prepare("SELECT COUNT(*) FROM customer WHERE Organization_ID = ?");
        $customers->execute([$orgA]);
        $accounts = $pdo->prepare("SELECT COUNT(*) FROM account a JOIN customer c ON a.Customer_ID = c.Customer_ID WHERE c.Organization_ID = ?");
        $accounts->execute([$orgA]);
        return $result1['created'] === 34 && $result1['updated'] === 0
            && (int)$customers->fetchColumn() === 34
            && (int)$accounts->fetchColumn() === 34
            && (int)$pdo->query("SELECT COUNT(*) FROM payment")->fetchColumn() === 0;
    });

    check('committed row details are stored and raw personal data is cleared', function () use ($pdo, $batch1, $orgA, $b1) {
        $stmt = $pdo->prepare("
            SELECT a.Total_Payable, a.Amount_Paid, a.Outstanding_Balance, a.Days_Overdue,
                   a.Loan_Reference, a.Imported_Broken_Promises, a.Imported_Failed_Attempts,
                   a.Import_Batch_ID, a.Last_Imported_At
            FROM account a JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = ? AND a.Loan_Reference = 'IMPORT-0003'
        ");
        $stmt->execute([$orgA]);
        $acc = $stmt->fetch();
        $raw = $pdo->prepare("SELECT COUNT(*) FROM import_row WHERE Batch_ID = ? AND Raw_Data IS NOT NULL");
        $raw->execute([$batch1]);
        return $b1['Status'] === 'committed'
            && (float)$acc['Total_Payable'] === 1500000.0
            && (float)$acc['Amount_Paid'] === 300000.0
            && (float)$acc['Outstanding_Balance'] === 1200000.0
            && (int)$acc['Days_Overdue'] > 60
            && (int)$acc['Imported_Broken_Promises'] === 2
            && (int)$acc['Imported_Failed_Attempts'] === 1
            && $acc['Import_Batch_ID'] === $batch1
            && !empty($acc['Last_Imported_At'])
            && (int)$raw->fetchColumn() === 0;
    });

    check('formula-like borrower name is stored as literal text', function () use ($pdo, $orgA) {
        $stmt = $pdo->prepare("SELECT Full_Name FROM customer WHERE Organization_ID = ? AND External_Customer_ID = 'CUST-0210'");
        $stmt->execute([$orgA]);
        return $stmt->fetchColumn() === "'=SUM(A1:A2) Injection Demo";
    });

    check('scoring chunks score every imported account with the Importer trigger', function () use ($pdo, $orgA, $adminA, $batch1) {
        $guard = 0;
        do {
            $chunk = importScoreChunk($pdo, $batch1, $orgA, $adminA, 10);
            $guard++;
        } while (!$chunk['finished'] && $guard < 20);

        $batch = $pdo->prepare("SELECT Scoring_Total, Scoring_Done FROM import_batch WHERE Batch_ID = ?");
        $batch->execute([$batch1]);
        $row = $batch->fetch();

        $scored = $pdo->prepare("
            SELECT COUNT(DISTINCT rs.account_id)
            FROM risk_score rs
            JOIN account a ON rs.account_id = a.Account_ID
            JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = ? AND rs.trigger_event = 'import_applied'
        ");
        $scored->execute([$orgA]);

        return $chunk['finished']
            && (int)$row['Scoring_Total'] === 34
            && (int)$row['Scoring_Done'] === 34
            && (int)$scored->fetchColumn() === 34;
    });

    $batch2 = $stage($sampleCsv, 'csv', $orgA, $adminA);
    $b2 = $getBatch($batch2);

    check('re-importing the same file changes nothing', function () use ($b2, $pdo, $batch2, $orgA, $adminA) {
        $result = commitImportBatch($pdo, $batch2, $orgA, $adminA);
        return (int)$b2['Rows_Create'] === 0
            && (int)$b2['Rows_Update'] === 0
            && (int)$b2['Rows_Unchanged'] === 40
            && $result['created'] === 0 && $result['updated'] === 0;
    });

    // Prepare a pending promise + open task on IMPORT-0002, then import a row
    // that pays it off. Updated paid amount also proves the diff path.
    $stmt = $pdo->prepare("
        SELECT a.Account_ID FROM account a JOIN customer c ON a.Customer_ID = c.Customer_ID
        WHERE c.Organization_ID = ? AND a.Loan_Reference = 'IMPORT-0002'");
    $stmt->execute([$orgA]);
    $acc2 = (string)$stmt->fetchColumn();
    $pdo->prepare("INSERT INTO promise_to_pay (Promise_ID, Account_ID, Promised_Date, Status, Recorded_By)
                   VALUES (?, ?, CURDATE(), 'pending', ?)")->execute([generateUUID(), $acc2, $adminA]);
    $pdo->prepare("INSERT INTO task_assignment (Task_ID, Organization_ID, Account_ID, Officer_ID, Status, Assigned_By)
                   VALUES (?, ?, ?, ?, 'open', ?)")->execute([generateUUID(), $orgA, $acc2, $adminA, $adminA]);

    $modifiedCsv = sys_get_temp_dir() . '/cora_import_modified.csv';
    $source = file_get_contents($sampleCsv);
    $source = preg_replace(
        '/^(IMPORT-0002,.*?,900000),100000,45000,/m',
        '$1,900000,45000,',
        $source,
        1,
        $replacements
    );
    file_put_contents($modifiedCsv, $source);

    check('a changed file updates exactly that row and shows the diff', function () use ($pdo, $modifiedCsv, $orgA, $adminA, $replacements) {
        if ($replacements !== 1) {
            return 'modification pattern did not match the sample CSV';
        }
        $batch = stagePublic($pdo, $modifiedCsv, $orgA, $adminA);
        $b = getBatchPublic($pdo, $batch);
        $diffOk = false;
        $stmt = $pdo->prepare("SELECT Parsed_Data FROM import_row WHERE Batch_ID = ? AND Row_Status <> 'error' AND Parsed_Data LIKE '%\"amount_paid\"%'");
        $stmt->execute([$batch]);
        foreach ($stmt->fetchAll() as $row) {
            $parsed = json_decode($row['Parsed_Data'], true) ?: [];
            if (($parsed['loan_reference'] ?? '') === 'IMPORT-0002' && isset($parsed['diff']['amount_paid'])) {
                $diffOk = (float)$parsed['diff']['amount_paid']['old'] === 100000.0
                    && (float)$parsed['diff']['amount_paid']['new'] === 900000.0;
            }
        }
        $result = commitImportBatch($pdo, $batch, $orgA, $adminA);
        return (int)$b['Rows_Create'] === 0 && (int)$b['Rows_Update'] === 1
            && $result['created'] === 0 && $result['updated'] === 1 && $diffOk;
    });

    check('a fully paid import closes the open task and pending promise', function () use ($pdo, $orgA, $acc2) {
        $promise = $pdo->prepare("SELECT Status FROM promise_to_pay WHERE Account_ID = ?");
        $promise->execute([$acc2]);
        $task = $pdo->prepare("SELECT Status, Completion_Note FROM task_assignment WHERE Account_ID = ?");
        $task->execute([$acc2]);
        $balance = $pdo->prepare("SELECT Outstanding_Balance, Amount_Paid FROM account WHERE Account_ID = ?");
        $balance->execute([$acc2]);
        $acc = $balance->fetch();
        $t = $task->fetch();
        return $promise->fetchColumn() === 'fulfilled'
            && $t['Status'] === 'completed'
            && str_contains((string)$t['Completion_Note'], 'fully paid')
            && (float)$acc['Outstanding_Balance'] === 0.0
            && (float)$acc['Amount_Paid'] === 900000.0;
    });

    unlink($modifiedCsv);

    check('imported broken promises and failed attempts feed the risk engine', function () use ($pdo, $orgA) {
        $stmt = $pdo->prepare("
            SELECT a.Account_ID FROM account a JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = ? AND a.Loan_Reference = 'IMPORT-0003'");
        $stmt->execute([$orgA]);
        $accId = (string)$stmt->fetchColumn();
        $inputs = getAccountRiskInputs($pdo, $accId, $orgA);
        return ($inputs['broken_promises'] ?? -1) === 2
            && ($inputs['failed_attempts'] ?? -1) === 1
            && ($inputs['missed_instalments'] ?? 0) === 3;
    });

    check('a loan reference only matches inside its own organization', function () use ($pdo, $orgA, $orgB, $adminB, $sampleCsv) {
        $cust = generateUUID();
        $pdo->prepare("INSERT INTO customer (Customer_ID, Organization_ID, Full_Name, Phone) VALUES (?, ?, 'Org B Borrower', '+256700999001')")
            ->execute([$cust, $orgB]);
        $acc = generateUUID();
        $pdo->prepare("INSERT INTO account (Account_ID, Customer_ID, Outstanding_Balance, Total_Payable, Amount_Paid, Due_Date, Loan_Reference)
                       VALUES (?, ?, 500000, 1000000, 500000, CURDATE(), 'IMPORT-0003')")
            ->execute([$acc, $cust]);

        $batch = stagePublic($pdo, $sampleCsv, $orgB, $adminB);
        $stmt = $pdo->prepare("SELECT Action, Parsed_Data FROM import_row WHERE Batch_ID = ? AND Source_Row = 4");
        $stmt->execute([$batch]);
        $row = $stmt->fetch();
        $parsed = json_decode((string)$row['Parsed_Data'], true) ?: [];

        $aAcc = $pdo->prepare("
            SELECT a.Total_Payable FROM account a JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = ? AND a.Loan_Reference = 'IMPORT-0003'");
        $aAcc->execute([$orgA]);

        return $row['Action'] === 'update'
            && ($parsed['account_id'] ?? '') === $acc
            && (float)$aAcc->fetchColumn() === 1500000.0;
    });

    check('a batch cannot be committed twice', function () use ($pdo, $batch1, $orgA, $adminA) {
        return expectThrow(fn() => commitImportBatch($pdo, $batch1, $orgA, $adminA), 'already been imported');
    });

    check('a failure mid-commit leaves no customers, accounts or half batch', function () use ($pdo, $orgC, $adminC, $sampleCsv) {
        $batch = stagePublic($pdo, $sampleCsv, $orgC, $adminC);
        $threw = expectThrow(fn() => commitImportBatch($pdo, $batch, $orgC, $adminC, false, '15'), 'Nothing was imported');
        $status = getBatchPublic($pdo, $batch)['Status'];
        $customers = $pdo->prepare("SELECT COUNT(*) FROM customer WHERE Organization_ID = ?");
        $customers->execute([$orgC]);
        $accounts = $pdo->prepare("SELECT COUNT(*) FROM account a JOIN customer c ON a.Customer_ID = c.Customer_ID WHERE c.Organization_ID = ?");
        $accounts->execute([$orgC]);
        return $threw && $status === 'failed'
            && (int)$customers->fetchColumn() === 0
            && (int)$accounts->fetchColumn() === 0;
    });

    check('XLSX sample reads the same grid as the CSV', function () use ($projectRoot) {
        $xlsx = $projectRoot . '/sample_import.xlsx';
        if (!is_file($xlsx)) {
            return 'sample_import.xlsx missing';
        }
        $csvParsed = importReadSpreadsheet($projectRoot . '/sample_import.csv', 'csv');
        $xlsxParsed = importReadSpreadsheet($xlsx, 'xlsx');
        $formulaRow = null;
        foreach ($xlsxParsed['rows'] as $row) {
            foreach ($row['cells'] as $cell) {
                if (is_string($cell) && str_contains($cell, '=SUM(A1:A2)')) {
                    $formulaRow = $cell;
                }
            }
        }
        return count($csvParsed['headers']) === count($xlsxParsed['headers'])
            && count($csvParsed['rows']) === count($xlsxParsed['rows'])
            && $xlsxParsed['headers'][0] === 'Loan Reference'
            && $formulaRow === '=SUM(A1:A2) Injection Demo';
    });

} finally {
    // Only the scratch database is dropped. Test organizations vanish with it.
    if ($rootPdo instanceof PDO) {
        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `$scratchName`");
        } catch (Throwable $ignore) {
        }
    }
}

/* Helpers kept below Part B so the closures above can call them. */
function stagePublic(PDO $pdo, string $path, string $org, string $user): string
{
    $parsed = importReadSpreadsheet($path, pathinfo($path, PATHINFO_EXTENSION));
    $batch = importStageBatch(
        $pdo, $org, $user, basename($path), (string)hash_file('sha256', $path), $parsed,
        ['mode' => 'create_update', 'update_phones' => false]
    );
    $mapping = importDetectMapping($parsed['headers']);
    $pdo->prepare("UPDATE import_batch SET Mapping = ?, Status = 'mapped' WHERE Batch_ID = ?")
        ->execute([json_encode($mapping), $batch]);
    validateImportBatch($pdo, $batch, $org);
    return $batch;
}

function getBatchPublic(PDO $pdo, string $batchId): array
{
    $stmt = $pdo->prepare("SELECT * FROM import_batch WHERE Batch_ID = ?");
    $stmt->execute([$batchId]);
    return $stmt->fetch() ?: [];
}

echo PHP_EOL . ($failed === 0 ? 'ALL TESTS PASSED' : "$failed TEST(S) FAILED") . " — $passed passed, $failed failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
