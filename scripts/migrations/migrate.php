<?php
/**
 * CORA database migration — idempotent.
 *
 * Brings an existing cora_db in line with the code and with
 * cora_schema_mysql.sql. Safe to run repeatedly:
 *
 *   php scripts/migrations/migrate.php
 *
 * It performs two kinds of work:
 *   1. Structural fixes — columns, indexes, constraints the code already uses
 *      but that were only ever added by ad-hoc one-off scripts.
 *   2. The role migration — the single existing admin becomes the platform
 *      super admin; existing supervisors become company admins. This runs at
 *      most once (guarded on "no super_admin exists yet"), so future company
 *      admins are never promoted by a re-run.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("This migration must be run from the command line.\n");
}

require_once __DIR__ . '/../../config/database.php';

$pdo = getDbConnection($config);

$changes = [];
$errors  = [];

/**
 * Does a column exist?
 */
function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?) AND LOWER(COLUMN_NAME) = LOWER(?)
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Does an index exist?
 */
function indexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?) AND LOWER(INDEX_NAME) = LOWER(?)
    ");
    $stmt->execute([$table, $index]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Does a foreign key exist?
 */
function fkExists(PDO $pdo, string $table, string $constraint): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = LOWER(?)
          AND LOWER(CONSTRAINT_NAME) = LOWER(?) AND CONSTRAINT_TYPE = 'FOREIGN KEY'
    ");
    $stmt->execute([$table, $constraint]);
    return (int)$stmt->fetchColumn() > 0;
}

function addColumn(PDO $pdo, string $table, string $column, string $definition, array &$changes, array &$errors): void
{
    if (columnExists($pdo, $table, $column)) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        $changes[] = "$table.$column added";
    } catch (PDOException $e) {
        $errors[] = "$table.$column: " . $e->getMessage();
    }
}

function addIndex(PDO $pdo, string $table, string $index, string $columns, array &$changes, array &$errors): void
{
    if (indexExists($pdo, $table, $index)) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE `$table` ADD INDEX `$index` ($columns)");
        $changes[] = "$table index $index added";
    } catch (PDOException $e) {
        $errors[] = "$table index $index: " . $e->getMessage();
    }
}

function addForeignKey(PDO $pdo, string $table, string $constraint, string $definition, array &$changes, array &$errors): void
{
    if (fkExists($pdo, $table, $constraint)) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE `$table` ADD CONSTRAINT `$constraint` $definition");
        $changes[] = "$table FK $constraint added";
    } catch (PDOException $e) {
        $errors[] = "$table FK $constraint: " . $e->getMessage();
    }
}

// ---------------------------------------------------------------------------
// 1. Structure
// ---------------------------------------------------------------------------

addColumn($pdo, 'organization', 'Is_Active', "TINYINT(1) NOT NULL DEFAULT 1", $changes, $errors);
addColumn($pdo, 'customer', 'Do_Not_Contact', "TINYINT(1) NOT NULL DEFAULT 0", $changes, $errors);
addColumn($pdo, 'account', 'Missed_Instalments', "INT NOT NULL DEFAULT 0", $changes, $errors);

// Import needs the loan's contractual figures and reference.
addColumn($pdo, 'account', 'Total_Payable', "DECIMAL(14,2) NOT NULL DEFAULT 0", $changes, $errors);
addColumn($pdo, 'account', 'Amount_Paid', "DECIMAL(14,2) NOT NULL DEFAULT 0", $changes, $errors);
addColumn($pdo, 'account', 'Instalment_Amount', "DECIMAL(14,2) NOT NULL DEFAULT 0", $changes, $errors);
addColumn($pdo, 'account', 'Loan_Reference', "VARCHAR(50) NULL", $changes, $errors);
addColumn($pdo, 'account', 'Imported_Broken_Promises', "INT NOT NULL DEFAULT 0", $changes, $errors);
addColumn($pdo, 'account', 'Imported_Failed_Attempts', "INT NOT NULL DEFAULT 0", $changes, $errors);
addColumn($pdo, 'account', 'Import_Batch_ID', "CHAR(36) NULL", $changes, $errors);
addColumn($pdo, 'account', 'Last_Imported_At', "DATETIME NULL", $changes, $errors);
addColumn($pdo, 'customer', 'External_Customer_ID', "VARCHAR(50) NULL", $changes, $errors);
addIndex($pdo, 'account', 'idx_account_loan_reference', '`Loan_Reference`', $changes, $errors);
addIndex($pdo, 'customer', 'idx_customer_org_external', '`Organization_ID`, `External_Customer_ID`', $changes, $errors);
addIndex($pdo, 'customer', 'idx_customer_org_phone', '`Organization_ID`, `Phone`', $changes, $errors);

// Backfill contractual figures for loans that pre-date the import feature so
// "paid before CORA" starts at zero instead of showing a negative.
try {
    $pdo->exec("
        UPDATE account a
        LEFT JOIN (
            SELECT Account_ID, SUM(Amount) AS paid
            FROM payment
            WHERE Status = 'valid'
            GROUP BY Account_ID
        ) pay ON pay.Account_ID = a.Account_ID
        SET a.Amount_Paid = COALESCE(pay.paid, 0),
            a.Total_Payable = COALESCE(pay.paid, 0) + a.Outstanding_Balance
        WHERE a.Total_Payable = 0
    ");
    $changes[] = 'account.Total_Payable/Amount_Paid backfilled';
} catch (PDOException $e) {
    $errors[] = 'account import-column backfill: ' . $e->getMessage();
}

// Lifetime principal: the dashboard uses it for portfolio recovery bars.
addColumn($pdo, 'account', 'Principal_Amount', "DECIMAL(14,2) NOT NULL DEFAULT 0", $changes, $errors);
addColumn($pdo, 'activity_log', 'IP_Address', "VARCHAR(45) NULL", $changes, $errors);

// Backfill the principal for accounts created before the column existed:
// at least the balance still owed, and at least everything already paid.
try {
    $pdo->exec("
        UPDATE ACCOUNT a
        LEFT JOIN (
            SELECT p.Account_ID, SUM(p.Amount) AS paid
            FROM payment p
            WHERE p.Status = 'valid'
            GROUP BY p.Account_ID
        ) pay ON pay.Account_ID = a.Account_ID
        SET a.Principal_Amount = GREATEST(a.Outstanding_Balance, COALESCE(pay.paid, 0))
        WHERE a.Principal_Amount = 0
    ");
    $changes[] = 'account.Principal_Amount backfilled';
} catch (PDOException $e) {
    $errors[] = 'account.Principal_Amount backfill: ' . $e->getMessage();
}

// payment: everything recordPayment()/voidPayment() write.
addColumn($pdo, 'payment', 'Status', "VARCHAR(20) NOT NULL DEFAULT 'valid'", $changes, $errors);
addColumn($pdo, 'payment', 'Method', "VARCHAR(50) NOT NULL DEFAULT 'cash'", $changes, $errors);
addColumn($pdo, 'payment', 'Reference', "VARCHAR(100) NULL", $changes, $errors);
addColumn($pdo, 'payment', 'Recorded_By', "CHAR(36) NULL", $changes, $errors);
addColumn($pdo, 'payment', 'Notes', "TEXT NULL", $changes, $errors);
addColumn($pdo, 'payment', 'Void_Reason', "VARCHAR(255) NULL", $changes, $errors);
addColumn($pdo, 'payment', 'Voided_By', "CHAR(36) NULL", $changes, $errors);
addColumn($pdo, 'payment', 'Voided_At', "DATETIME NULL", $changes, $errors);
addColumn($pdo, 'payment', 'Created_At', "DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP", $changes, $errors);
addIndex($pdo, 'payment', 'idx_payment_date_status', '`Date`, `Status`', $changes, $errors);

// message: the columns includes/messaging.php inserts.
addColumn($pdo, 'message', 'Organization_ID', "CHAR(36) NULL", $changes, $errors);
addColumn($pdo, 'message', 'User_ID', "CHAR(36) NULL", $changes, $errors);
addColumn($pdo, 'message', 'Customer_Phone', "VARCHAR(30) NULL", $changes, $errors);
addColumn($pdo, 'message', 'Direction', "VARCHAR(10) NOT NULL DEFAULT 'outbound'", $changes, $errors);
addColumn($pdo, 'message', 'Body', "TEXT NULL", $changes, $errors);
addColumn($pdo, 'message', 'Segments', "INT NOT NULL DEFAULT 1", $changes, $errors);
addColumn($pdo, 'message', 'Provider', "VARCHAR(50) NULL", $changes, $errors);
addColumn($pdo, 'message', 'Error_Message', "VARCHAR(255) NULL", $changes, $errors);
addIndex($pdo, 'message', 'idx_message_org_date', '`Organization_ID`, `Sent_Date`', $changes, $errors);

// Backfill the new NOT NULL-ish message columns from existing relationships.
try {
    $pdo->exec("
        UPDATE message m
        JOIN account a ON m.Account_ID = a.Account_ID
        JOIN customer c ON a.Customer_ID = c.Customer_ID
        SET m.Organization_ID = COALESCE(m.Organization_ID, c.Organization_ID),
            m.Customer_Phone  = COALESCE(m.Customer_Phone, c.Phone),
            m.Body            = COALESCE(m.Body, m.Content)
        WHERE m.Organization_ID IS NULL OR m.Customer_Phone IS NULL OR m.Body IS NULL
    ");
    $pdo->exec("ALTER TABLE message MODIFY COLUMN Organization_ID CHAR(36) NOT NULL");
    $pdo->exec("ALTER TABLE message MODIFY COLUMN Customer_Phone VARCHAR(30) NOT NULL");
} catch (PDOException $e) {
    $errors[] = 'message backfill: ' . $e->getMessage();
}

// The code records blocked sends; the original inline CHECK rejected them.
// MariaDB cannot DROP an inline column CHECK by name, but re-declaring the
// column removes it. Then we add a named, droppable constraint instead.
$legacyCheck = $pdo->query("
    SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'message'
      AND LOWER(CONSTRAINT_NAME) = 'delivery_status'
")->fetchColumn();

if ($legacyCheck) {
    try {
        $pdo->exec("ALTER TABLE message MODIFY COLUMN Delivery_Status VARCHAR(20) NOT NULL DEFAULT 'pending'");
        $changes[] = 'message.Delivery_Status old CHECK removed';
    } catch (PDOException $e) {
        $errors[] = 'message check constraint (drop): ' . $e->getMessage();
    }
}

$newCheck = $pdo->query("
    SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = 'message'
      AND LOWER(CONSTRAINT_NAME) = 'chk_message_delivery_status'
")->fetchColumn();

if ((int)$newCheck === 0) {
    try {
        $pdo->exec("ALTER TABLE message ADD CONSTRAINT chk_message_delivery_status
            CHECK (Delivery_Status IN ('pending','sent','delivered','read','failed','blocked'))");
        $changes[] = 'message.Delivery_Status now allows blocked';
    } catch (PDOException $e) {
        $errors[] = 'message check constraint (add): ' . $e->getMessage();
    }
}

// Constraints that make the new audit columns meaningful.
addForeignKey($pdo, 'payment', 'fk_payment_recorded_by',
    'FOREIGN KEY (`Recorded_By`) REFERENCES `USER`(`User_ID`) ON DELETE SET NULL', $changes, $errors);
addForeignKey($pdo, 'payment', 'fk_payment_voided_by',
    'FOREIGN KEY (`Voided_By`) REFERENCES `USER`(`User_ID`) ON DELETE SET NULL', $changes, $errors);
addForeignKey($pdo, 'message', 'fk_message_org',
    'FOREIGN KEY (`Organization_ID`) REFERENCES `ORGANIZATION`(`Organization_ID`) ON DELETE CASCADE', $changes, $errors);
addForeignKey($pdo, 'message', 'fk_message_user',
    'FOREIGN KEY (`User_ID`) REFERENCES `USER`(`User_ID`) ON DELETE SET NULL', $changes, $errors);

// Officers never change their own password, so clear any forced-change flags
// left on them (their administrator sets and resets credentials).
try {
    $stmt = $pdo->prepare("UPDATE `USER` SET Must_Change_Password = 0 WHERE Role_ID = ? AND Must_Change_Password = 1");
    $stmt->execute(['officer']);
    if ($stmt->rowCount() > 0) {
        $changes[] = 'officer Must_Change_Password flags cleared (' . $stmt->rowCount() . ')';
    }
} catch (PDOException $e) {
    $errors[] = 'officer Must_Change_Password: ' . $e->getMessage();
}

// ---------------------------------------------------------------------------
// 2. Roles — admin -> super_admin, supervisor -> admin (once only)
// ---------------------------------------------------------------------------

$superAdmins = (int)$pdo->query("SELECT COUNT(*) FROM `USER` WHERE Role_ID = 'super_admin'")->fetchColumn();

if ($superAdmins === 0) {
    $promotedAdmins = $pdo->exec("UPDATE `USER` SET Role_ID = 'super_admin' WHERE Role_ID = 'admin'");
    $promotedSupers = $pdo->exec("UPDATE `USER` SET Role_ID = 'admin' WHERE Role_ID = 'supervisor'");

    if ($promotedAdmins) {
        $changes[] = "role migration: $promotedAdmins admin(s) -> super_admin";
    }
    if ($promotedSupers) {
        $changes[] = "role migration: $promotedSupers supervisor(s) -> admin";
    }
} else {
    $changes[] = 'role migration skipped (super_admin already exists)';
}

// ---------------------------------------------------------------------------
// Report
// ---------------------------------------------------------------------------

echo "CORA migration complete.\n";
foreach ($changes as $c) {
    echo "  + $c\n";
}
if ($errors) {
    echo "\n" . count($errors) . " problem(s):\n";
    foreach ($errors as $e) {
        echo "  ! $e\n";
    }
    exit(1);
}
if (!$changes) {
    echo "  nothing to do — schema already current\n";
}

// Show the resulting role split so it is obvious who can sign in as what.
echo "\nStaff roles now:\n";
foreach ($pdo->query("SELECT Role_ID, COUNT(*) AS n FROM `USER` GROUP BY Role_ID ORDER BY Role_ID") as $row) {
    echo "  {$row['Role_ID']}: {$row['n']}\n";
}
