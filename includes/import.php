<?php
/**
 * Spreadsheet import: staging, parsing, validation and commit.
 *
 * The file is never kept — the caller stages rows and deletes the upload
 * immediately. Nothing reaches customer/account before commitImportBatch().
 *
 * Parsing helpers are deliberately pure (no database) so tests can exercise
 * them directly; validateImportBatch() and commitImportBatch() are the only
 * database entry points.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/messaging.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/tasks.php';

const IMPORT_MAX_ROWS       = 2000;
const IMPORT_MAX_COLUMNS    = 40;
const IMPORT_MAX_BYTES      = 5 * 1024 * 1024;
const IMPORT_MAX_MONEY      = 10000000000.0;
const IMPORT_ALLOWED_STATUS = ['uploaded', 'mapped', 'previewed', 'committing', 'committed', 'discarded', 'failed'];

/** CORA fields the importer understands, in the order shown on the mapping page. */
const IMPORT_FIELD_DEFS = [
    'loan_reference'       => ['label' => 'Loan reference', 'required' => true],
    'customer_name'        => ['label' => 'Borrower name', 'required' => true],
    'phone'                => ['label' => 'Phone', 'required' => true],
    'total_payable'        => ['label' => 'Total payable', 'required' => true],
    'due_date'             => ['label' => 'Due date', 'required' => true],
    'amount_paid'          => ['label' => 'Amount paid', 'required' => false],
    'outstanding_balance'  => ['label' => 'Outstanding balance', 'required' => false],
    'instalment_amount'    => ['label' => 'Instalment amount', 'required' => false],
    'missed_instalments'   => ['label' => 'Missed instalments', 'required' => false],
    'external_customer_id' => ['label' => 'Customer ID', 'required' => false],
    'broken_promises'      => ['label' => 'Broken promises', 'required' => false],
    'failed_attempts'      => ['label' => 'Failed attempts', 'required' => false],
    'days_overdue'         => ['label' => 'Days overdue (check only)', 'required' => false],
];

/** Header aliases; compared after lower-casing and removing spaces, dots, underscores. */
const IMPORT_HEADER_ALIASES = [
    'loan_reference'       => ['loan no', 'loan number', 'loan id', 'loan reference', 'account no', 'account number', 'reference'],
    'customer_name'        => ['name', 'borrower', 'client', 'customer', 'full name', 'borrower name'],
    'phone'                => ['phone', 'mobile', 'telephone', 'contact', 'tel', 'msisdn'],
    'total_payable'        => ['total payable', 'amount payable', 'total due', 'total repayable', 'loan amount with interest'],
    'due_date'             => ['due date', 'next due', 'payment due', 'maturity'],
    'amount_paid'          => ['amount paid', 'paid', 'total paid', 'repaid'],
    'outstanding_balance'  => ['outstanding', 'balance', 'outstanding balance', 'arrears balance'],
    'instalment_amount'    => ['instalment', 'installment', 'instalment amount', 'installment amount', 'repayment amount', 'monthly payment'],
    'missed_instalments'   => ['missed', 'missed payments', 'missed instalments', 'instalments missed'],
    'external_customer_id' => ['customer id', 'client id', 'borrower id', 'member no'],
    'broken_promises'      => ['broken promises', 'promises broken'],
    'failed_attempts'      => ['failed attempts', 'failed contacts'],
    'days_overdue'         => ['days overdue', 'days late', 'overdue days'],
];

function importNormalizeHeader(string $header): string
{
    $header = strtolower(trim($header));
    return (string)preg_replace('/[\s._]+/u', '', $header);
}

/**
 * Header spellings to try when auto-detecting a mapping. Real exports often
 * append a currency or unit, e.g. "Total Payable (UGX)" or "Amount Paid - UGX".
 *
 * @return array<int,string>
 */
function importHeaderCandidates(string $header): array
{
    $full = importNormalizeHeader($header);

    $core = (string)preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $header);
    $core = (string)preg_replace('/\b(ugx|kes|usd|shs|shillings?|amounts?)\b/iu', ' ', $core);
    $core = importNormalizeHeader($core);

    return array_values(array_unique(array_filter([$full, $core], static fn($v) => $v !== '')));
}

/**
 * Auto-detect a mapping from the file's headers.
 *
 * @return array<string,int>  field => column index (0 based)
 */
function importDetectMapping(array $headers): array
{
    $candidates = [];
    foreach ($headers as $index => $header) {
        $candidates[$index] = importHeaderCandidates((string)$header);
    }

    $mapping = [];
    foreach (IMPORT_HEADER_ALIASES as $field => $aliases) {
        foreach ($aliases as $alias) {
            $needle = importNormalizeHeader($alias);
            $found = null;
            foreach ($candidates as $index => $names) {
                if (in_array($needle, $names, true)) {
                    $found = (int)$index;
                    break;
                }
            }
            if ($found !== null && !in_array($found, $mapping, true)) {
                $mapping[$field] = $found;
                break;
            }
        }
    }

    return $mapping;
}

/** Validate a submitted mapping; returns [mapping, errors[]]. */
function importValidateMapping(array $mapping, int $columnCount): array
{
    $errors  = [];
    $clean   = [];
    $used    = [];

    foreach (IMPORT_FIELD_DEFS as $field => $def) {
        $value = $mapping[$field] ?? null;
        if ($value === null || $value === '' || (int)$value < 0) {
            $clean[$field] = null;
            continue;
        }

        $index = (int)$value;
        if ($index >= $columnCount) {
            $errors[] = $def['label'] . ' points at a column that is not in the file.';
            continue;
        }
        if (isset($used[$index])) {
            $errors[] = $def['label'] . ' and ' . IMPORT_FIELD_DEFS[$used[$index]]['label']
                . ' both use column ' . ($index + 1) . '. One column per field.';
            continue;
        }
        $used[$index] = $field;
        $clean[$field] = $index;
    }

    foreach (IMPORT_FIELD_DEFS as $field => $def) {
        if ($def['required'] && ($clean[$field] ?? null) === null) {
            $errors[] = $def['label'] . ' must be mapped.';
        }
    }

    if (($clean['amount_paid'] ?? null) === null && ($clean['outstanding_balance'] ?? null) === null) {
        $errors[] = 'Map at least one of Amount paid or Outstanding balance.';
    }

    return [$clean, $errors];
}

/* -------------------------------------------------------------------------
 * Pure value parsing
 * ---------------------------------------------------------------------- */

/**
 * Parse a money cell. Empty returns null; anything invalid throws.
 */
function parseMoney($value): ?float
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }

    if (is_int($value) || is_float($value)) {
        if ($value < 0) {
            throw new InvalidArgumentException('Amount cannot be negative.');
        }
        $number = (float)$value;
        return is_finite($number) ? round($number, 2) : throw new InvalidArgumentException('Amount is not a number.');
    }

    $text = trim((string)$value);

    // Currency labels and spaces (including non-breaking spaces).
    $text = preg_replace('/\b(UGX|USh|Shs)\b/iu', '', $text);
    $text = preg_replace('/[\s\x{00A0}]+/u', '', (string)$text);

    if ($text === '') {
        return null;
    }

    if ($text[0] === '-') {
        throw new InvalidArgumentException('Amount cannot be negative.');
    }

    // "1,200,000.50" or "1200000" or "1,200,000"
    if (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $text)) {
        $text = str_replace(',', '', $text);
    } elseif (str_contains($text, ',')) {
        throw new InvalidArgumentException('Amount has misplaced commas.');
    }

    if (!preg_match('/^\d+(\.\d{1,2})?$/', $text)) {
        throw new InvalidArgumentException('Amount is not a number.');
    }

    $number = (float)$text;
    if (!is_finite($number)) {
        throw new InvalidArgumentException('Amount is not a number.');
    }

    return round($number, 2);
}

/**
 * Parse a date cell as DAY-FIRST (Uganda). Excel serials and DateTime accepted.
 * Empty returns null; impossible or ambiguous values throw.
 */
function parseDate($value): ?string
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }

    if ($value instanceof DateTimeInterface) {
        return $value->format('Y-m-d');
    }

    if (is_int($value) || is_float($value)) {
        return parseDate((string)$value);
    }

    $text = trim((string)$value);

    // Excel serial number (no separators); keep a sane range (1970-2100).
    if (preg_match('/^\d+(\.\d+)?$/', $text)) {
        $serial = (float)$text;
        if ($serial >= 25569 && $serial <= 73415) {
            $base = new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC'));
            $days = (int)floor($serial);
            return $base->modify("+{$days} days")->format('Y-m-d');
        }
        throw new InvalidArgumentException('Date is not recognisable.');
    }

    $normalized = preg_replace('/\s+/', ' ', $text);

    // ISO first: never day-first ambiguity.
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $normalized, $m)) {
        return importMakeDate((int)$m[1], (int)$m[2], (int)$m[3]);
    }

    // dd/mm/yyyy, dd-mm-yyyy, dd/mm/yy
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2}|\d{4})$/', $normalized, $m)) {
        [$day, $month] = [(int)$m[1], (int)$m[2]];
        if ($day > 31 || $month > 12) {
            throw new InvalidArgumentException('Date must be day/month/year.');
        }
        return importMakeDate(importExpandYear((string)$m[3]), $month, $day);
    }

    // 12 Oct 2026 / 12-Oct-2026 / 12 October 26
    if (preg_match('/^(\d{1,2})[\s\-]*(jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*[\s\-,]*(\d{2}|\d{4})$/i', $normalized, $m)) {
        $month = importMonthNumber($m[2]);
        return importMakeDate(importExpandYear((string)$m[3]), $month, (int)$m[1]);
    }

    throw new InvalidArgumentException('Date is not recognisable.');
}

function importMonthNumber(string $name): int
{
    $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
               'jul' => 7, 'aug' => 8, 'sep' => 9, 'sept' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    return $months[strtolower($name)] ?? 0;
}

function importExpandYear(string $year): int
{
    $y = (int)$year;
    return strlen($year) === 2 ? 2000 + $y : $y;
}

function importMakeDate(int $year, int $month, int $day): string
{
    if (!checkdate($month, $day, $year)) {
        throw new InvalidArgumentException('Date does not exist.');
    }
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

/** Clean a person name: trim, collapse spaces, strip control chars. */
function importCleanName($value): ?string
{
    if ($value === null) {
        return null;
    }
    $text = (string)$value;
    $text = (string)preg_replace('/[\x00-\x1F\x7F]+/u', '', $text);
    $text = (string)preg_replace('/\s+/u', ' ', $text);
    $text = trim($text);
    return $text === '' ? null : $text;
}

/** Whole number 0..500, or throw. Empty returns null. */
function parseIntegerField($value, int $max = 500): ?int
{
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return null;
    }
    if (is_int($value)) {
        $n = $value;
    } elseif (is_float($value) && floor($value) === $value) {
        $n = (int)$value;
    } elseif (is_string($value) && preg_match('/^\d+$/', trim($value))) {
        $n = (int)trim($value);
    } else {
        throw new InvalidArgumentException('Must be a whole number.');
    }
    if ($n < 0 || $n > $max) {
        throw new InvalidArgumentException("Must be between 0 and {$max}.");
    }
    return $n;
}

/** Days between a due date and today, never negative. */
function importDaysOverdue(string $dueDate): int
{
    $due = new DateTimeImmutable($dueDate);
    $now = new DateTimeImmutable('today');
    if ($due >= $now) {
        return 0;
    }
    return (int)$due->diff($now)->days;
}

/* -------------------------------------------------------------------------
 * Spreadsheet readers
 * ---------------------------------------------------------------------- */

/**
 * Read a .xlsx or .csv upload into [headers[], rows[[cell,...]]].
 * Enforces row/column limits and header discovery. Throws RuntimeException
 * with a message the admin can act on.
 */
function importReadSpreadsheet(string $path, string $extension): array
{
    $extension = strtolower($extension);
    if ($extension === 'csv') {
        $grid = importReadCsvGrid($path);
    } elseif ($extension === 'xlsx') {
        $grid = importReadXlsxGrid($path);
    } else {
        throw new RuntimeException('Only .xlsx and .csv files can be imported.');
    }

    return importExtractGrid($grid);
}

/** @return array<int,array<int,mixed>> */
function importReadCsvGrid(string $path): array
{
    $bytes = file_get_contents($path);
    if ($bytes === false) {
        throw new RuntimeException('The upload could not be read.');
    }

    if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
        $bytes = substr($bytes, 3);
    }
    if (!mb_check_encoding($bytes, 'UTF-8')) {
        $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    $firstLine = '';
    foreach (preg_split('/\r\n|\n|\r/', $bytes) as $line) {
        if (trim($line) !== '') {
            $firstLine = $line;
            break;
        }
    }
    $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $bytes);
    rewind($stream);

    $grid = [];
    while (($row = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
        $grid[] = array_map(static function ($cell) {
            return $cell === null ? null : trim((string)$cell);
        }, $row);
        if (count($grid) > IMPORT_MAX_ROWS + 20) {
            break; // enough to produce a useful error
        }
    }
    fclose($stream);

    return $grid;
}

/** @return array<int,array<int,mixed>> */
function importReadXlsxGrid(string $path): array
{
    // The public pages do not load Composer globally; pull the autoloader in
    // only when an XLSX file is actually being read.
    if (!class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
        $autoload = __DIR__ . '/../vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
    }
    if (!class_exists(\PhpOffice\PhpSpreadsheet\IOFactory::class)) {
        throw new RuntimeException('XLSX support is not installed. Run "composer require phpoffice/phpspreadsheet" in the project root.');
    }

    $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
    $reader->setReadDataOnly(true);
    $book = $reader->load($path);
    $sheet = $book->getSheet(0);

    $highestRow = $sheet->getHighestDataRow();
    $highestColumnIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString(
        $sheet->getHighestDataColumn()
    );

    if ($highestColumnIndex > IMPORT_MAX_COLUMNS) {
        throw new RuntimeException('This file has more than ' . IMPORT_MAX_COLUMNS . ' columns. Remove unused columns and try again.');
    }

    $grid = [];
    $lastRow = min($highestRow, IMPORT_MAX_ROWS + 21);
    for ($row = 1; $row <= $lastRow; $row++) {
        $cells = [];
        for ($col = 1; $col <= min($highestColumnIndex, IMPORT_MAX_COLUMNS); $col++) {
            $cell = $sheet->getCell([$col, $row]);
            $value = $cell->getValue();

            if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
                $value = $value->getPlainText();
            }
            if ($cell->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA) {
                // Formula: use the cached result only, never evaluate it.
                $value = $cell->getOldCalculatedValue();
            }

            $cells[] = is_scalar($value) || $value === null ? $value : null;
        }
        $grid[] = $cells;
    }

    return $grid;
}

/**
 * Find the first header row in the first 10 rows (>= 3 non-empty cells), then
 * return headers and the non-blank data rows below it.
 */
function importExtractGrid(array $grid): array
{
    $headerIndex = null;
    foreach (array_slice($grid, 0, 10, true) as $index => $row) {
        $nonEmpty = array_filter($row, static fn($v) => $v !== null && trim((string)$v) !== '');
        if (count($nonEmpty) >= 3) {
            $headerIndex = $index;
            break;
        }
    }

    if ($headerIndex === null) {
        throw new RuntimeException('No header row found. The first 10 rows need at least 3 column titles.');
    }

    $headers = [];
    foreach ($grid[$headerIndex] as $cell) {
        $headers[] = trim((string)($cell ?? ''));
    }
    while ($headers !== [] && end($headers) === '') {
        array_pop($headers);
    }

    if (count($headers) > IMPORT_MAX_COLUMNS) {
        throw new RuntimeException('This file has more than ' . IMPORT_MAX_COLUMNS . ' columns. Remove unused columns and try again.');
    }

    $seen = [];
    foreach ($headers as $header) {
        if ($header === '') {
            continue;
        }
        $key = importNormalizeHeader($header);
        if (isset($seen[$key])) {
            throw new RuntimeException('Two columns are named "' . $header . '". Give each column a unique title.');
        }
        $seen[$key] = true;
    }

    $rows = [];
    foreach (array_slice($grid, $headerIndex + 1, null, true) as $index => $row) {
        $cells = array_pad(array_slice($row, 0, count($headers)), count($headers), null);
        $nonEmpty = array_filter($cells, static fn($v) => $v !== null && trim((string)$v) !== '');
        if ($nonEmpty === []) {
            continue;
        }
        $rows[] = ['row' => $index + 1, 'cells' => array_values($cells)];

        if (count($rows) > IMPORT_MAX_ROWS) {
            throw new RuntimeException('Please split the file into batches of ' . number_format(IMPORT_MAX_ROWS) . ' rows.');
        }
    }

    if ($rows === []) {
        throw new RuntimeException('The file has a header row but no data rows.');
    }

    return ['headers' => array_values($headers), 'rows' => $rows];
}
/* -------------------------------------------------------------------------
 * Batch housekeeping
 * ---------------------------------------------------------------------- */

/**
 * Staged rows hold personal data, so partial batches expire after 7 days.
 * Called lazily at the top of import.php; never logged.
 */
function importCleanupStale(PDO $db): void
{
    try {
        $db->exec("
            DELETE FROM import_batch
            WHERE Status IN ('uploaded', 'mapped', 'previewed', 'failed')
              AND Created_At < (NOW() - INTERVAL 7 DAY)
        ");
    } catch (Throwable $e) {
        error_log('import cleanup: ' . $e->getMessage());
    }
}

function importGetBatch(PDO $db, string $batchId, string $orgId): ?array
{
    $stmt = $db->prepare("
        SELECT b.*, u.Full_Name AS Uploaded_By_Name
        FROM import_batch b
        LEFT JOIN `user` u ON u.User_ID = b.Uploaded_By
        WHERE b.Batch_ID = ? AND b.Organization_ID = ?
        LIMIT 1
    ");
    $stmt->execute([$batchId, $orgId]);
    return $stmt->fetch() ?: null;
}

function importRecentBatches(PDO $db, string $orgId, int $limit = 10): array
{
    $stmt = $db->prepare("
        SELECT b.*, u.Full_Name AS Uploaded_By_Name
        FROM import_batch b
        LEFT JOIN `user` u ON u.User_ID = b.Uploaded_By
        WHERE b.Organization_ID = ?
        ORDER BY b.Created_At DESC
        LIMIT " . max(1, min(50, $limit)) . "
    ");
    $stmt->execute([$orgId]);
    return $stmt->fetchAll();
}

/**
 * Store headers + rows and return the new batch id. The caller deletes the
 * uploaded file afterwards.
 */
function importStageBatch(
    PDO $db,
    string $orgId,
    string $userId,
    string $fileName,
    string $fileHash,
    array $parsed,
    array $options
): string {
    $batchId = generateUUID();
    $headers = json_encode(array_values($parsed['headers']), JSON_UNESCAPED_UNICODE);
    $opts    = json_encode($options, JSON_UNESCAPED_UNICODE);

    $db->beginTransaction();
    try {
        $stmt = $db->prepare("
            INSERT INTO import_batch
                (Batch_ID, Organization_ID, Uploaded_By, File_Name, File_Hash, Status, Headers, Options, Rows_Total)
            VALUES (?, ?, ?, ?, ?, 'uploaded', ?, ?, ?)
        ");
        $stmt->execute([$batchId, $orgId, $userId, $fileName, $fileHash, $headers, $opts, count($parsed['rows'])]);

        $ins = $db->prepare("
            INSERT INTO import_row (Batch_ID, Source_Row, Raw_Data)
            VALUES (?, ?, ?)
        ");
        foreach ($parsed['rows'] as $row) {
            $ins->execute([
                $batchId,
                (int)$row['row'],
                json_encode(array_values($row['cells']), JSON_UNESCAPED_UNICODE),
            ]);
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return $batchId;
}

/* -------------------------------------------------------------------------
 * Validation
 * ---------------------------------------------------------------------- */

function importMessagesJson(array $messages): string
{
    return json_encode(array_values($messages), JSON_UNESCAPED_UNICODE);
}

/**
 * Validate one staged row. Pure parsing + scoped lookups; returns the row
 * payload used by both the preview and the commit.
 */
function importValidateRow(
    array $cells,
    array $mapping,
    string $mode,
    PDO $db,
    string $orgId,
    array &$seenRefs
): array {
    $messages = [];
    $add = static function (string $level, string $field, string $text) use (&$messages): void {
        $messages[] = ['level' => $level, 'field' => $field, 'text' => $text];
    };

    $cell = static function (string $field) use ($cells, $mapping) {
        if (!isset($mapping[$field]) || $mapping[$field] === null) {
            return null;
        }
        $index = (int)$mapping[$field];
        return array_key_exists($index, $cells) ? $cells[$index] : null;
    };

    /* --- required text fields ------------------------------------------ */
    $loanRef = trim((string)($cell('loan_reference') ?? ''));
    if ($loanRef === '') {
        $add('error', 'loan_reference', 'Loan reference is missing.');
    } elseif (mb_strlen($loanRef) > 50) {
        $add('error', 'loan_reference', 'Loan reference is longer than 50 characters.');
    }

    $name = importCleanName($cell('customer_name'));
    if ($name === null) {
        $add('error', 'customer_name', 'Borrower name is missing.');
    } elseif (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
        $add('error', 'customer_name', 'Borrower name must be 2 to 150 characters.');
    }

    $phoneRaw = trim((string)($cell('phone') ?? ''));
    $phone    = null;
    if ($phoneRaw === '') {
        $add('error', 'phone', 'Phone number is missing.');
    } else {
        $phone = normalizeUgandaPhone($phoneRaw);
        if ($phone === null) {
            $add('warning', 'phone', 'Phone number is not a recognisable Ugandan number; it will be stored as text.');
            $phone = mb_substr($phoneRaw, 0, 30);
        }
    }

    /* --- money ---------------------------------------------------------- */
    $totalPayable = null;
    try {
        $totalPayable = parseMoney($cell('total_payable'));
        if ($totalPayable === null) {
            $add('error', 'total_payable', 'Total payable is missing.');
        } elseif ($totalPayable <= 0) {
            $add('error', 'total_payable', 'Total payable must be above 0.');
            $totalPayable = null;
        } elseif ($totalPayable > IMPORT_MAX_MONEY) {
            $add('error', 'total_payable', 'Total payable is above the maximum of 10,000,000,000.');
            $totalPayable = null;
        }
    } catch (InvalidArgumentException $e) {
        $add('error', 'total_payable', 'Total payable: ' . $e->getMessage());
    }

    $paidFile = null;
    $outstandingFile = null;
    foreach (['amount_paid' => 'Amount paid', 'outstanding_balance' => 'Outstanding balance'] as $field => $label) {
        try {
            $value = parseMoney($cell($field));
            if ($field === 'amount_paid') {
                $paidFile = $value;
            } else {
                $outstandingFile = $value;
            }
        } catch (InvalidArgumentException $e) {
            $add('error', $field, $label . ': ' . $e->getMessage());
        }
    }

    $computedPaid = null;
    $computedOutstanding = null;
    if ($totalPayable !== null) {
        if ($paidFile === null && $outstandingFile === null) {
            if (isset($mapping['amount_paid']) || isset($mapping['outstanding_balance'])) {
                $add('error', 'amount_paid', 'Enter either amount paid or outstanding balance.');
            }
        } elseif ($paidFile === null) {
            $computedPaid = round($totalPayable - (float)$outstandingFile, 2);
            $computedOutstanding = round((float)$outstandingFile, 2);
        } elseif ($outstandingFile === null) {
            $computedPaid = round((float)$paidFile, 2);
            $computedOutstanding = round($totalPayable - (float)$paidFile, 2);
        } else {
            if (abs(($totalPayable - (float)$paidFile) - (float)$outstandingFile) > 1) {
                $add('error', 'outstanding_balance', 'Amount paid and outstanding balance do not reconcile with total payable.');
            }
            $computedPaid = round((float)$paidFile, 2);
            $computedOutstanding = round($totalPayable - (float)$paidFile, 2);
        }

        if ($computedPaid !== null && ($computedPaid < 0 || $computedPaid > $totalPayable)) {
            $add('error', 'amount_paid', 'Amount paid must be between 0 and total payable.');
        }
        if ($computedOutstanding !== null && $computedOutstanding > $totalPayable) {
            $add('error', 'outstanding_balance', 'Outstanding balance cannot exceed total payable.');
        }
        if ($computedOutstanding !== null && $computedOutstanding < 0) {
            $add('error', 'outstanding_balance', 'Outstanding balance cannot be negative.');
        }
    }

    $instalment = null;
    try {
        $instalment = parseMoney($cell('instalment_amount'));
    } catch (InvalidArgumentException $e) {
        $add('error', 'instalment_amount', 'Instalment amount: ' . $e->getMessage());
    }

    /* --- due date ------------------------------------------------------- */
    $dueDate = null;
    try {
        $dueDate = parseDate($cell('due_date'));
        if ($dueDate === null) {
            $add('error', 'due_date', 'Due date is missing.');
        } else {
            $due = new DateTimeImmutable($dueDate);
            $today = new DateTimeImmutable('today');
            if ($due < $today && ($today->format('Y') - (int)$due->format('Y')) > 10) {
                $add('error', 'due_date', 'Due date is more than 10 years ago.');
            } elseif ($due > $today && $due > $today->modify('+2 years')) {
                $add('error', 'due_date', 'Due date is more than 2 years ahead.');
            } elseif ($due < $today && $due < $today->modify('-3 years')) {
                $add('warning', 'due_date', 'Due date is more than 3 years overdue.');
            }
        }
    } catch (InvalidArgumentException $e) {
        $add('error', 'due_date', 'Due date: ' . $e->getMessage());
    }

    /* --- integers ------------------------------------------------------- */
    $missed = null;
    if (!isset($mapping['missed_instalments']) || trim((string)($cell('missed_instalments') ?? '')) === '') {
        $add('warning', 'missed_instalments', 'Missed instalments not provided, scoring will undercount.');
        $missed = 0;
    } else {
        try {
            $missed = parseIntegerField($cell('missed_instalments')) ?? 0;
        } catch (InvalidArgumentException $e) {
            $add('error', 'missed_instalments', 'Missed instalments: ' . $e->getMessage());
        }
    }

    $broken = 0;
    if (isset($mapping['broken_promises'])) {
        try {
            $broken = parseIntegerField($cell('broken_promises')) ?? 0;
        } catch (InvalidArgumentException $e) {
            $add('error', 'broken_promises', 'Broken promises: ' . $e->getMessage());
        }
    }

    $failed = 0;
    if (isset($mapping['failed_attempts'])) {
        try {
            $failed = parseIntegerField($cell('failed_attempts')) ?? 0;
        } catch (InvalidArgumentException $e) {
            $add('error', 'failed_attempts', 'Failed attempts: ' . $e->getMessage());
        }
    }

    $externalId = trim((string)($cell('external_customer_id') ?? ''));
    if ($externalId !== '' && mb_strlen($externalId) > 50) {
        $add('error', 'external_customer_id', 'Customer ID is longer than 50 characters.');
    }

    $fileDays = null;
    if (isset($mapping['days_overdue'])) {
        try {
            $fileDays = parseIntegerField($cell('days_overdue'), 100000);
        } catch (InvalidArgumentException $e) {
            $add('warning', 'days_overdue', 'Days overdue in the file is not a number; ignored.');
        }
    }

    /* --- consistency checks -------------------------------------------- */
    $computedDays = $dueDate !== null ? importDaysOverdue($dueDate) : null;
    if ($fileDays !== null && $computedDays !== null && abs($fileDays - $computedDays) > 2) {
        $add('warning', 'days_overdue', "Days overdue in the file ({$fileDays}) differs from the date ({$computedDays}); the calculated value is used.");
    }
    if ($computedOutstanding !== null && $computedOutstanding <= 0.00001 && $computedPaid !== null) {
        $add('warning', 'outstanding_balance', 'Balance is 0; this will import as a fully paid account.');
    }

    /* --- duplicate loan reference in this file ------------------------- */
    $isDuplicate = false;
    if ($loanRef !== '') {
        $key = mb_strtolower($loanRef);
        if (isset($seenRefs[$key])) {
            $add('error', 'loan_reference', 'Duplicate of row ' . $seenRefs[$key] . '.');
            $isDuplicate = true;
        } else {
            $seenRefs[$key] = (int)($seenRefs['__row'] ?? 0);
        }
    }

    /* --- existing account / customer lookups --------------------------- */
    $existing = null;
    if ($loanRef !== '') {
        $stmt = $db->prepare("
            SELECT a.Account_ID, a.Customer_ID, a.Total_Payable, a.Amount_Paid,
                   a.Instalment_Amount, a.Due_Date, a.Missed_Instalments,
                   a.Imported_Broken_Promises, a.Imported_Failed_Attempts,
                   c.Full_Name, c.Phone, c.External_Customer_ID
            FROM account a
            JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE c.Organization_ID = ? AND a.Loan_Reference = ?
            LIMIT 1
        ");
        $stmt->execute([$orgId, $loanRef]);
        $existing = $stmt->fetch() ?: null;
    }

    // Same phone, different borrower (warn, never merge).
    if ($phone !== null && str_starts_with($phone, '+')) {
        $stmt = $db->prepare("
            SELECT Full_Name FROM customer
            WHERE Organization_ID = ? AND Phone = ? LIMIT 1
        ");
        $stmt->execute([$orgId, $phone]);
        $phoneOwner = $stmt->fetchColumn();
        if ($phoneOwner && $name !== null && mb_strtolower((string)$phoneOwner) !== mb_strtolower($name)) {
            $add('warning', 'phone', 'This phone already belongs to ' . (string)$phoneOwner . ', a different name; a separate borrower will be created.');
        }
    }

    $action = 'create';
    $status = 'valid';
    $diff   = [];
    $customerId = null;
    $customerIsNew = true;

    if ($existing) {
        if ($mode === 'create_only') {
            $action = 'none';
            $status = 'unchanged';
            $add('info', 'loan_reference', 'Already in CORA. Mode is "create new only", so it will be skipped.');
        } else {
            $action = 'update';
            $oldPaid = round((float)$existing['Amount_Paid'], 2);
            $oldDue = (string)$existing['Due_Date'];

            if ($totalPayable !== null && round((float)$existing['Total_Payable'], 2) !== round($totalPayable, 2)) {
                $diff['total_payable'] = ['label' => 'Total payable', 'old' => round((float)$existing['Total_Payable'], 2), 'new' => $totalPayable];
            }
            if ($computedPaid !== null && $oldPaid !== $computedPaid) {
                $diff['amount_paid'] = ['label' => 'Amount paid', 'old' => $oldPaid, 'new' => $computedPaid];
            }
            if ($instalment !== null && round((float)$existing['Instalment_Amount'], 2) !== round($instalment, 2)) {
                $diff['instalment_amount'] = ['label' => 'Instalment amount', 'old' => round((float)$existing['Instalment_Amount'], 2), 'new' => $instalment];
            }
            if ($dueDate !== null && $oldDue !== $dueDate) {
                $diff['due_date'] = ['label' => 'Due date', 'old' => $oldDue, 'new' => $dueDate];
            }
            if (isset($mapping['missed_instalments']) && $missed !== null
                && (int)$existing['Missed_Instalments'] !== (int)$missed) {
                $diff['missed_instalments'] = ['label' => 'Missed instalments', 'old' => (int)$existing['Missed_Instalments'], 'new' => (int)$missed];
            }
            if (isset($mapping['broken_promises'])
                && (int)$existing['Imported_Broken_Promises'] !== $broken) {
                $diff['broken_promises'] = ['label' => 'Broken promises (imported)', 'old' => (int)$existing['Imported_Broken_Promises'], 'new' => $broken];
            }
            if (isset($mapping['failed_attempts'])
                && (int)$existing['Imported_Failed_Attempts'] !== $failed) {
                $diff['failed_attempts'] = ['label' => 'Failed attempts (imported)', 'old' => (int)$existing['Imported_Failed_Attempts'], 'new' => $failed];
            }

            if ($computedPaid !== null && $computedPaid < $oldPaid) {
                $add('warning', 'amount_paid', 'Amount paid in the file is lower than the amount stored in CORA.');
            }

            if ($computedPaid !== null) {
                $sumStmt = $db->prepare("SELECT COALESCE(SUM(Amount),0) FROM payment WHERE Account_ID = ? AND Status = 'valid'");
                $sumStmt->execute([$existing['Account_ID']]);
                $paymentsTotal = (float)$sumStmt->fetchColumn();
                if ($paymentsTotal > 0 && $computedPaid < $paymentsTotal) {
                    $add('warning', 'amount_paid', 'Amount paid in the file is lower than payments already recorded in CORA.');
                }
            }

            if ($dueDate !== null && $dueDate < $oldDue) {
                $add('warning', 'due_date', 'Due date moves earlier than the stored date.');
            }

            if ($name !== null && mb_strtolower($name) !== mb_strtolower((string)$existing['Full_Name'])) {
                $add('warning', 'customer_name', 'The name in CORA differs and will not be overwritten.');
            }

            if ($diff === []) {
                $action = 'none';
                $status = 'unchanged';
                $add('info', 'loan_reference', 'No changes against the stored account.');
            }

            $customerId = $existing['Customer_ID'];
            $customerIsNew = false;
        }
    } elseif ($loanRef !== '' && !$isDuplicate) {
        // New account: reuse a customer when the IDs or phone+name agree.
        if ($externalId !== '') {
            $stmt = $db->prepare("SELECT Customer_ID FROM customer WHERE Organization_ID = ? AND External_Customer_ID = ? LIMIT 1");
            $stmt->execute([$orgId, $externalId]);
            $found = $stmt->fetchColumn();
            if ($found) {
                $customerId = $found;
                $customerIsNew = false;
            }
        }
        if ($customerId === null && $phone !== null && $name !== null && str_starts_with($phone, '+')) {
            $stmt = $db->prepare("
                SELECT Customer_ID FROM customer
                WHERE Organization_ID = ? AND Phone = ? AND LOWER(Full_Name) = LOWER(?)
                LIMIT 1
            ");
            $stmt->execute([$orgId, $phone, $name]);
            $found = $stmt->fetchColumn();
            if ($found) {
                $customerId = $found;
                $customerIsNew = false;
            }
        }
    }

    if ($messages !== []) {
        $hasError = false;
        $hasWarning = false;
        foreach ($messages as $m) {
            $hasError = $hasError || $m['level'] === 'error';
            $hasWarning = $hasWarning || $m['level'] === 'warning';
        }
        if ($hasError) {
            $status = 'error';
            $action = 'none';
        } elseif ($hasWarning) {
            $status = 'warning';
        }
    }

    if ($status === 'unchanged') {
        $action = 'none';
    }

    $parsed = [
        'loan_reference'      => $loanRef,
        'customer_name'       => $name,
        'phone'               => $phone,
        'phone_raw'           => $phoneRaw,
        'total_payable'       => $totalPayable,
        'amount_paid'         => $computedPaid,
        'outstanding_balance' => $computedOutstanding,
        'instalment_amount'   => $instalment,
        'due_date'            => $dueDate,
        'days_overdue'        => $computedDays,
        'missed_instalments'  => $missed,
        'broken_promises'     => $broken,
        'failed_attempts'     => $failed,
        'external_customer_id'=> $externalId !== '' ? $externalId : null,
        'action'              => $action,
        'diff'                => $diff,
        'customer_is_new'     => $customerIsNew,
        'account_id'          => $existing['Account_ID'] ?? null,
        'customer_id'         => $customerId,
        'existing'            => $existing ? [
            'account_id'    => $existing['Account_ID'],
            'customer_id'   => $existing['Customer_ID'],
            'customer_name' => $existing['Full_Name'],
            'phone'         => $existing['Phone'],
        ] : null,
    ];

    return [
        'status'      => $status,
        'action'      => $action,
        'messages'    => $messages,
        'parsed'      => $parsed,
        'account_id'  => $existing['Account_ID'] ?? null,
        'customer_id' => $customerId,
    ];
}

/**
 * Validate every staged row and move the batch to 'previewed'.
 *
 * @return array counters
 */
function validateImportBatch(PDO $db, string $batchId, string $orgId): array
{
    $batch = importGetBatch($db, $batchId, $orgId);
    if (!$batch) {
        throw new RuntimeException('That import batch does not exist.');
    }
    if ($batch['Status'] !== 'mapped') {
        throw new RuntimeException('This batch has already been validated.');
    }

    $headers = json_decode((string)$batch['Headers'], true) ?: [];
    $mapping = json_decode((string)$batch['Mapping'], true) ?: [];
    $options = json_decode((string)$batch['Options'], true) ?: [];
    $mode    = ($options['mode'] ?? 'create_update') === 'create_only' ? 'create_only' : 'create_update';

    $counters = ['total' => 0, 'create' => 0, 'update' => 0, 'unchanged' => 0, 'warning' => 0, 'error' => 0];
    $seenRefs = [];
    $cursor   = 0;

    $select = $db->prepare("
        SELECT Row_ID, Source_Row, Raw_Data FROM import_row
        WHERE Batch_ID = ? AND Row_ID > ?
        ORDER BY Row_ID ASC LIMIT 200
    ");
    $update = $db->prepare("
        UPDATE import_row
        SET Parsed_Data = ?, Row_Status = ?, Action = ?, Messages = ?, Account_ID = ?, Customer_ID = ?
        WHERE Row_ID = ? AND Batch_ID = ?
    ");

    while (true) {
        $select->execute([$batchId, $cursor]);
        $rows = $select->fetchAll();
        if ($rows === []) {
            break;
        }

        foreach ($rows as $row) {
            $cursor = (int)$row['Row_ID'];
            $seenRefs['__row'] = (int)$row['Source_Row'];

            $cells = json_decode((string)$row['Raw_Data'], true) ?: [];
            $result = importValidateRow($cells, $mapping, $mode, $db, $orgId, $seenRefs);

            $update->execute([
                json_encode($result['parsed'], JSON_UNESCAPED_UNICODE),
                $result['status'],
                $result['action'],
                importMessagesJson($result['messages']),
                $result['account_id'],
                $result['customer_id'],
                $row['Row_ID'],
                $batchId,
            ]);

            $counters['total']++;
            $counters[$result['action'] === 'create' ? 'create' : ($result['action'] === 'update' ? 'update' : 'unchanged')]++;
            if ($result['status'] === 'warning') {
                $counters['warning']++;
            } elseif ($result['status'] === 'error') {
                $counters['error']++;
            }
        }
    }

    $stmt = $db->prepare("
        UPDATE import_batch
        SET Status = 'previewed', Rows_Total = ?, Rows_Create = ?, Rows_Update = ?,
            Rows_Unchanged = ?, Rows_Warning = ?, Rows_Error = ?
        WHERE Batch_ID = ? AND Organization_ID = ?
    ");
    $stmt->execute([
        $counters['total'], $counters['create'], $counters['update'],
        $counters['unchanged'], $counters['warning'], $counters['error'],
        $batchId, $orgId,
    ]);

    return $counters;
}
/* -------------------------------------------------------------------------
 * Commit
 * ---------------------------------------------------------------------- */

/**
 * Apply a previewed batch.
 *
 * Everything happens in one transaction: the organization row is locked, the
 * batch is claimed from 'previewed' to 'committing' (so a double click cannot
 * import twice), and every row is re-checked against the current database.
 *
 * @return array{created:int,updated:int,skipped:int}
 */
function commitImportBatch(PDO $db, string $batchId, string $orgId, string $userId, bool $skipWarnings = false, ?string $forceErrorOnSourceRow = null): array
{
    $batch = importGetBatch($db, $batchId, $orgId);
    if (!$batch) {
        throw new RuntimeException('That import batch does not exist.');
    }
    if ($batch['Status'] === 'committing' || $batch['Status'] === 'committed') {
        throw new RuntimeException('This batch has already been imported.');
    }
    if ($batch['Status'] !== 'previewed') {
        throw new RuntimeException('Only a previewed batch can be imported.');
    }

    $options = json_decode((string)$batch['Options'], true) ?: [];
    $updatePhones = !empty($options['update_phones']);

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $paidAccounts = [];

    $db->beginTransaction();

    try {
        $lock = $db->prepare("SELECT Organization_ID FROM organization WHERE Organization_ID = ? FOR UPDATE");
        $lock->execute([$orgId]);

        $claim = $db->prepare("
            UPDATE import_batch SET Status = 'committing'
            WHERE Batch_ID = ? AND Organization_ID = ? AND Status = 'previewed'
        ");
        $claim->execute([$batchId, $orgId]);
        if ($claim->rowCount() === 0) {
            throw new RuntimeException('This batch is already being imported.');
        }

        $statuses = $skipWarnings ? ['valid'] : ['valid', 'warning'];
        $inList   = implode(',', array_fill(0, count($statuses), '?'));

        $select = $db->prepare("
            SELECT Row_ID, Source_Row, Parsed_Data, Row_Status, Action
            FROM import_row
            WHERE Batch_ID = ? AND Action IN ('create','update') AND Row_Status IN ($inList)
            ORDER BY Row_ID ASC
        ");
        $select->execute(array_merge([$batchId], $statuses));
        $rows = $select->fetchAll();

        $markRow = $db->prepare("
            UPDATE import_row SET Row_Status = 'error', Action = 'none', Messages = ?
            WHERE Row_ID = ? AND Batch_ID = ?
        ");

        foreach ($rows as $row) {
            if ($forceErrorOnSourceRow !== null && (int)$row['Source_Row'] === (int)$forceErrorOnSourceRow) {
                throw new RuntimeException('Forced failure on row ' . $row['Source_Row']);
            }

            $parsed = json_decode((string)$row['Parsed_Data'], true);
            if (!$parsed) {
                $skipped++;
                $markRow->execute(importMessagesJson([[
                    'level' => 'error', 'field' => '', 'text' => 'Row data was missing at commit time.',
                ]]), $row['Row_ID'], $batchId);
                continue;
            }

            $loanRef = (string)($parsed['loan_reference'] ?? '');

            /* --- re-check against the current database ------------------ */
            $currentStmt = $db->prepare("
                SELECT a.Account_ID, a.Customer_ID, a.Total_Payable, a.Amount_Paid,
                       a.Instalment_Amount, a.Due_Date, a.Missed_Instalments,
                       a.Imported_Broken_Promises, a.Imported_Failed_Attempts,
                       c.Full_Name, c.Phone
                FROM account a
                JOIN customer c ON a.Customer_ID = c.Customer_ID
                WHERE c.Organization_ID = ? AND a.Loan_Reference = ?
                LIMIT 1
            ");
            $currentStmt->execute([$orgId, $loanRef]);
            $current = $currentStmt->fetch() ?: null;

            if ($row['Action'] === 'create' && $current) {
                $skipped++;
                $markRow->execute(importMessagesJson([[
                    'level' => 'error', 'field' => 'loan_reference',
                    'text' => 'Loan reference now exists in CORA (added after this preview). Nothing was imported for this row.',
                ]]), $row['Row_ID'], $batchId);
                continue;
            }
            if ($row['Action'] === 'update' && !$current) {
                $skipped++;
                $markRow->execute(importMessagesJson([[
                    'level' => 'error', 'field' => 'loan_reference',
                    'text' => 'The account disappeared after the preview, so nothing was updated for this row.',
                ]]), $row['Row_ID'], $batchId);
                continue;
            }

            $totalPayable = round((float)($parsed['total_payable'] ?? 0), 2);
            $amountPaid   = round((float)($parsed['amount_paid'] ?? 0), 2);
            $outstanding  = round($totalPayable - $amountPaid, 2);
            $dueDate      = (string)($parsed['due_date'] ?? '');
            $daysOverdue  = importDaysOverdue($dueDate);
            $missed       = (int)($parsed['missed_instalments'] ?? 0);
            $broken       = (int)($parsed['broken_promises'] ?? 0);
            $failed       = (int)($parsed['failed_attempts'] ?? 0);
            $instalment   = round((float)($parsed['instalment_amount'] ?? 0), 2);
            $phone        = $parsed['phone'] ?? null;
            $name         = $parsed['customer_name'] ?? '';

            if ($row['Action'] === 'create') {
                $customerId = $parsed['customer_id'] ?? null;
                if (!$customerId || !empty($parsed['customer_is_new'])) {
                    $customerId = generateUUID();
                    $custIns = $db->prepare("
                        INSERT INTO customer (Customer_ID, Organization_ID, Full_Name, Phone, External_Customer_ID, Created_At)
                        VALUES (?, ?, ?, ?, ?, NOW())
                    ");
                    $custIns->execute([
                        $customerId, $orgId, $name,
                        $phone ?? '',
                        $parsed['external_customer_id'] ?? null,
                    ]);
                }

                $accountId = generateUUID();
                $accIns = $db->prepare("
                    INSERT INTO account (
                        Account_ID, Customer_ID, Outstanding_Balance, Principal_Amount,
                        Total_Payable, Amount_Paid, Instalment_Amount, Loan_Reference,
                        Due_Date, Days_Overdue, Missed_Instalments,
                        Imported_Broken_Promises, Imported_Failed_Attempts,
                        Import_Batch_ID, Last_Imported_At, Created_At
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                ");
                $accIns->execute([
                    $accountId, $customerId, $outstanding, $totalPayable,
                    $totalPayable, $amountPaid, $instalment, $loanRef,
                    $dueDate, $daysOverdue, $missed,
                    $broken, $failed, $batchId,
                ]);

                $setIds = $db->prepare("UPDATE import_row SET Account_ID = ?, Customer_ID = ? WHERE Row_ID = ?");
                $setIds->execute([$accountId, $customerId, $row['Row_ID']]);

                $created++;
                if ($outstanding <= 0.00001) {
                    $paidAccounts[$accountId] = true;
                }
            } else {
                // Update only what the stored diff says changed.
                $diff = $parsed['diff'] ?? [];
                $accountId = (string)$current['Account_ID'];
                $sets = [];
                $params = [];

                foreach ($diff as $field => $change) {
                    $column = match ($field) {
                        'total_payable'      => 'Total_Payable',
                        'amount_paid'        => 'Amount_Paid',
                        'instalment_amount'  => 'Instalment_Amount',
                        'due_date'           => 'Due_Date',
                        'missed_instalments' => 'Missed_Instalments',
                        'broken_promises'    => 'Imported_Broken_Promises',
                        'failed_attempts'    => 'Imported_Failed_Attempts',
                        default              => null,
                    };
                    if ($column === null) {
                        continue;
                    }
                    $sets[] = "$column = ?";
                    $params[] = $change['new'];
                }

                $sets[] = 'Outstanding_Balance = ?';
                $params[] = $outstanding;
                $sets[] = 'Days_Overdue = ?';
                $params[] = $daysOverdue;
                $sets[] = 'Import_Batch_ID = ?';
                $params[] = $batchId;
                $sets[] = 'Last_Imported_At = NOW()';

                if ($outstanding <= 0.00001) {
                    $sets[] = 'Missed_Instalments = 0';
                    $paidAccounts[$accountId] = true;
                }

                $params[] = $accountId;
                $upd = $db->prepare("UPDATE account SET " . implode(', ', $sets) . " WHERE Account_ID = ?");
                $upd->execute($params);

                if ($updatePhones && is_string($phone) && str_starts_with($phone, '+')) {
                    $phoneUpd = $db->prepare("UPDATE customer SET Phone = ? WHERE Customer_ID = ? AND Organization_ID = ?");
                    $phoneUpd->execute([$phone, $current['Customer_ID'], $orgId]);
                }

                $updated++;
            }

            if (isset($paidAccounts[$accountId])) {
                $promise = $db->prepare("
                    UPDATE promise_to_pay
                    SET Status = 'fulfilled', Resolved_At = NOW(), Notes = 'Closed: account fully paid (import)'
                    WHERE Account_ID = ? AND Status = 'pending'
                ");
                $promise->execute([$accountId]);
            }
        }

        $committedRowCount = $created + $updated;
        $finish = $db->prepare("
            UPDATE import_batch
            SET Status = 'committed', Committed_At = NOW(), Rows_Committed = ?,
                Scoring_Total = ?, Scoring_Done = 0
            WHERE Batch_ID = ? AND Organization_ID = ?
        ");
        $finish->execute([$committedRowCount, $committedRowCount, $batchId, $orgId]);

        // Personal data must not linger once the batch is applied.
        $clear = $db->prepare("UPDATE import_row SET Raw_Data = NULL, Parsed_Data = NULL WHERE Batch_ID = ?");
        $clear->execute([$batchId]);

        logActivity($db, $orgId, $userId, null, 'import_committed', json_encode([
            'batch_id' => $batchId,
            'file'     => $batch['File_Name'],
            'created'  => $created,
            'updated'  => $updated,
            'skipped'  => $skipped,
        ]));

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        try {
            $opts = json_decode((string)$batch['Options'], true) ?: [];
            $opts['error'] = mb_substr($e->getMessage(), 0, 500);
            $fail = $db->prepare("UPDATE import_batch SET Status = 'failed', Options = ? WHERE Batch_ID = ? AND Organization_ID = ?");
            $fail->execute([json_encode($opts), $batchId, $orgId]);
        } catch (Throwable $ignore) {
        }

        throw new RuntimeException('Nothing was imported. ' . $e->getMessage());
    }

    // Task cleanup runs outside the transaction, as it writes its own log.
    if (function_exists('completeTasksForPaidAccount')) {
        foreach (array_keys($paidAccounts) as $accountId) {
            completeTasksForPaidAccount($db, $accountId, $orgId);
        }
    }

    return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
}

/* -------------------------------------------------------------------------
 * Scoring / discard
 * ---------------------------------------------------------------------- */

/**
 * Score up to $limit accounts that this batch created or updated.
 * Safe to call repeatedly; progress lives in Scoring_Done.
 */
function importScoreChunk(PDO $db, string $batchId, string $orgId, string $userId, int $limit = 100): array
{
    require_once __DIR__ . '/risk_events.php';

    $batch = importGetBatch($db, $batchId, $orgId);
    if (!$batch) {
        throw new RuntimeException('That import batch does not exist.');
    }
    if ($batch['Status'] !== 'committed') {
        throw new RuntimeException('Scoring runs after the import is committed.');
    }

    $total = (int)$batch['Scoring_Total'];
    $done  = (int)$batch['Scoring_Done'];
    if ($total <= 0 || $done >= $total) {
        return ['done' => min($done, $total), 'total' => $total, 'finished' => true, 'failed' => 0];
    }

    $limit = max(1, min(200, $limit));
    $stmt = $db->prepare("
        SELECT a.Account_ID
        FROM account a
        JOIN customer c ON a.Customer_ID = c.Customer_ID
        WHERE a.Import_Batch_ID = ? AND c.Organization_ID = ?
        ORDER BY a.Account_ID ASC
        LIMIT $limit OFFSET $done
    ");
    $stmt->execute([$batchId, $orgId]);
    $accountIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $scored = 0;
    $failed = 0;
    foreach ($accountIds as $accountId) {
        $res = handleAccountEvent($db, (string)$accountId, $orgId, 'import_applied', $userId);
        if (empty($res['rescored'])) {
            $failed++;
        }
        $scored++;
    }

    $newDone = min($total, $done + $scored);
    $upd = $db->prepare("UPDATE import_batch SET Scoring_Done = ? WHERE Batch_ID = ? AND Organization_ID = ?");
    $upd->execute([$newDone, $batchId, $orgId]);

    if ($newDone >= $total && $total > 0) {
        logActivity($db, $orgId, $userId, null, 'import_rescored', json_encode([
            'batch_id' => $batchId,
            'scored'   => $newDone,
            'failed'   => $failed,
        ]));
    }

    return [
        'done'     => $newDone,
        'total'    => $total,
        'finished' => $newDone >= $total,
        'failed'   => $failed,
    ];
}

/** Delete a staged batch (and its rows). Only unfinished batches. */
function discardImportBatch(PDO $db, string $batchId, string $orgId, string $userId): void
{
    $batch = importGetBatch($db, $batchId, $orgId);
    if (!$batch) {
        throw new RuntimeException('That import batch does not exist.');
    }
    if (in_array($batch['Status'], ['committing', 'committed'], true)) {
        throw new RuntimeException('An imported batch cannot be discarded.');
    }

    $del = $db->prepare("DELETE FROM import_batch WHERE Batch_ID = ? AND Organization_ID = ?");
    $del->execute([$batchId, $orgId]);

    logActivity($db, $orgId, $userId, null, 'import_discarded', json_encode([
        'batch_id' => $batchId,
        'file'     => $batch['File_Name'],
        'rows'     => (int)$batch['Rows_Total'],
    ]));
}

/* -------------------------------------------------------------------------
 * CSV output helpers
 * ---------------------------------------------------------------------- */

/** Neutralise spreadsheet formulas in any cell we write. */
function importCsvCell($value): string
{
    $text = (string)($value ?? '');
    if ($text !== '' && in_array($text[0], ['=', '+', '-', '@'], true)) {
        return "'" . $text;
    }
    return $text;
}

/** Parse stored row messages into an array. */
function importMessages(array $row): array
{
    $messages = json_decode((string)($row['Messages'] ?? '[]'), true);
    return is_array($messages) ? $messages : [];
}

/** Highest-level message for a badge (error beats warning). */
function importRowLevel(array $row): string
{
    $levels = array_column(importMessages($row), 'level');
    if (in_array('error', $levels, true)) {
        return 'error';
    }
    if (in_array('warning', $levels, true)) {
        return 'warning';
    }
    return $row['Row_Status'] ?? 'valid';
}
