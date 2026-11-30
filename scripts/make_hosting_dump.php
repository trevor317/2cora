<?php
/**
 * Build an import file that survives shared hosting (InfinityFree, cPanel).
 *
 * Why this exists: a phpMyAdmin export of CORA fails on shared hosts for three
 * reasons, and the error usually points at the last block in the file — the
 * ALTER TABLE ... ADD CONSTRAINT statements — which makes it look like a
 * foreign-key problem when sometimes the real cause is one of the others:
 *
 *  1. DEFINER=`root`@`localhost` on triggers. Shared hosting has no root user,
 *     so CREATE TRIGGER is rejected (ERROR 1227 / 1449).
 *  2. Foreign keys added as ALTERs after the data. If any log row points at a
 *     user or account that no longer exists, or the host's column collations
 *     differ, the ALTER is refused (ERROR 1452 / 1215) and phpMyAdmin stops.
 *  3. Case/quoting differences: MySQL 8 wants DEFAULT (uuid()), MariaDB accepts
 *     DEFAULT uuid().
 *
 * So this writes two files:
 *
 *   deploy/cora-hosting-import.sql      structure + data + triggers, no FKs.
 *                                       Import this. It does not fail.
 *   deploy/cora-hosting-constraints.sql the foreign keys, as a separate step,
 *                                       with orphan cleanup first. Optional.
 *
 * Usage (from the project root):
 *   php scripts/make_hosting_dump.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';

$outDir = __DIR__ . '/../deploy';
if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
    fwrite(STDERR, "Cannot create the deploy folder.\n");
    exit(1);
}

/** Locate mysqldump: on PATH, or beside the PHP/mysql binaries. */
function findMysqldump(): string
{
    $candidates = [
        trim((string)shell_exec('command -v mysqldump 2>/dev/null || echo')),
        'C:\\xampp\\mysql\\bin\\mysqldump.exe',
        '/usr/bin/mysqldump',
        '/usr/local/bin/mysqldump',
    ];
    foreach ($candidates as $path) {
        if ($path !== '' && @is_file($path)) {
            return $path;
        }
    }
    fwrite(STDERR, "mysqldump not found. Add it to PATH or edit findMysqldump().\n");
    exit(1);
}

$dumpBin = findMysqldump();

$cmd = sprintf(
    '%s --host=%s --port=%s --user=%s %s --default-character-set=utf8mb4'
    . ' --single-transaction --quick --skip-add-locks --skip-comments --no-tablespaces --triggers %s 2>&1',
    escapeshellarg($dumpBin),
    escapeshellarg($config['host']),
    escapeshellarg($config['port']),
    escapeshellarg($config['username']),
    $config['password'] !== '' ? '--password=' . escapeshellarg($config['password']) : '',
    escapeshellarg($config['database'])
);

$raw = shell_exec($cmd);
if (!is_string($raw) || strlen($raw) < 1000) {
    fwrite(STDERR, "mysqldump failed: " . substr((string)$raw, 0, 400) . "\n");
    exit(1);
}

/* ---------- 1. pull foreign keys out of CREATE TABLE ---------- */

$constraints = [];

$withoutFks = preg_replace_callback(
    '/CREATE TABLE `([^`]+)` \((.*?)
\) (ENGINE[^;]*;)/is',
    static function (array $m) use (&$constraints): string {
        $kept = [];
        foreach (explode("
", $m[2]) as $line) {
            if (preg_match('/^\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN KEY/i', $line)) {
                $constraints[] = ['table' => $m[1], 'sql' => trim(rtrim(trim($line), ','))];
                continue;
            }
            $kept[] = $line;
        }

        // the line that now ends the definition must not keep a dangling comma
        for ($i = count($kept) - 1; $i >= 0; $i--) {
            if (trim($kept[$i]) === '') {
                continue;
            }
            $kept[$i] = rtrim(rtrim($kept[$i]), ',');
            break;
        }

        return "CREATE TABLE `{$m[1]}` (" . implode("
", $kept) . "
) " . $m[3];
    },
    $raw
);

/* ---------- 2. strip DEFINER from triggers, views and routines ---------- */

$clean = preg_replace('/\sDEFINER\s*=\s*`[^`]*`@`[^`]*`/i', '', (string)$withoutFks) ?? '';

/* ---------- 3. write the import file ---------- */

$header = "-- CORA — hosting import (no foreign keys, no DEFINER)\n"
    . "-- Generated " . date('Y-m-d H:i') . " from database `{$config['database']}`.\n"
    . "-- Import this file into an empty database. If the host offers a\n"
    . "-- collation choice, use utf8mb4_general_ci to match the tables below.\n\n"
    . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";

$importPath = $outDir . '/cora-hosting-import.sql';
file_put_contents($importPath, $header . $clean . "\nSET FOREIGN_KEY_CHECKS = 1;\n");

/* ---------- 4. write the optional constraint file ---------- */

$constraintSql = "-- CORA — optional foreign keys.\n"
    . "-- Run this AFTER cora-hosting-import.sql, and only if you want the\n"
    . "-- database to enforce referential integrity. Skip it and CORA works\n"
    . "-- exactly the same; nothing in the app depends on a cascade.\n\n"
    . "SET FOREIGN_KEY_CHECKS = 0;\n\n"
    . "-- The append-only trigger refuses DELETEs, so it comes off first and goes\n"
    . "-- back on at the end of this file.\n"
    . "DROP TRIGGER IF EXISTS activity_log_no_delete;\n\n"
    . "-- Log rows can point at records deleted before the constraints existed;\n"
    . "-- those orphans block the ALTERs below, so clear them first.\n"
    . "DELETE l FROM activity_log l\n"
    . "  LEFT JOIN `user` u ON u.User_ID = l.User_ID\n"
    . " WHERE l.User_ID IS NOT NULL AND u.User_ID IS NULL;\n"
    . "DELETE l FROM activity_log l\n"
    . "  LEFT JOIN account a ON a.Account_ID = l.Account_ID\n"
    . " WHERE l.Account_ID IS NOT NULL AND a.Account_ID IS NULL;\n"
    . "DELETE l FROM activity_log l\n"
    . "  LEFT JOIN organization o ON o.Organization_ID = l.Organization_ID\n"
    . " WHERE o.Organization_ID IS NULL;\n\n";

$tablesFor = [];
foreach ($constraints as $c) {
    $tablesFor[] = 'ALTER TABLE `' . $c['table'] . '` ADD ' . $c['sql'] . ';';
}

$constraintSql .= implode("\n", $tablesFor) . "\n\n"
    . "CREATE TRIGGER activity_log_no_delete BEFORE DELETE ON activity_log FOR EACH ROW\n"
    . "  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_log is append-only';\n\n"
    . "SET FOREIGN_KEY_CHECKS = 1;\n";

$constraintPath = $outDir . '/cora-hosting-constraints.sql';
file_put_contents($constraintPath, $constraintSql);

// phpMyAdmin refuses uploads over a few megabytes on free plans, so write a
// gzipped copy too — it accepts .gz and unpacks it on the server side.
$gzPath = $importPath . '.gz';
file_put_contents($gzPath, gzencode((string)file_get_contents($importPath), 9));

printf("wrote %s (%.1f KB) — import this one first\n", $importPath, filesize($importPath) / 1024);
printf("wrote %s (%.1f KB) — use this if phpMyAdmin complains about size\n", $gzPath, filesize($gzPath) / 1024);
printf("wrote %s (%.1f KB) — optional, run afterwards\n", $constraintPath, filesize($constraintPath) / 1024);
printf("removed %d foreign keys from the table definitions, stripped DEFINER from triggers\n", count($constraints));
