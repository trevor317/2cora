<?php
/**
 * Deployment check — "are my files actually connected to the database?"
 *
 *   php scripts/doctor.php
 *
 * Run it on the server (SSH / Terminal in the panel) or locally. It prints the
 * facts you need to tell a hosting problem from an application problem, and it
 * never prints the password.
 *
 * Exit code 0 = everything it can check is fine, 1 = something is broken.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';

$fail = 0;

function ok(string $m): void   { echo "  [ok]   $m\n"; }
function warn(string $m): void { echo "  [warn] $m\n"; }
function bad(string $m): void  { global $fail; $fail++; echo "  [FAIL] $m\n"; }
function head(string $m): void { echo "\n$m\n"; }

head('PHP');
echo '  version: ' . PHP_VERSION . "\n";
PHP_VERSION_ID >= 80100 ? ok('PHP 8.1 or newer') : bad('CORA needs PHP 8.1 or newer');

foreach (['pdo_mysql', 'mbstring', 'json'] as $ext) {
    extension_loaded($ext) ? ok("extension $ext") : bad("extension $ext is missing");
}

$upload = (string)ini_get('upload_max_filesize');
ok("upload_max_filesize = {$upload} (CSV imports need a few MB)");
ok('session save path writable: ' . (is_writable((string)session_save_path() ?: sys_get_temp_dir()) ? 'yes' : 'no'));

head('Configuration');
$localFile = __DIR__ . '/../config/database.local.php';
file_exists($localFile) ? ok('config/database.local.php found') : warn('no config/database.local.php — relying on environment variables or defaults');

printf("  host: %s:%s\n", $config['host'], $config['port']);
printf("  database: %s\n", $config['database']);
printf("  user: %s\n", $config['username']);
printf("  password: %s\n", $config['password'] === '' ? '(empty)' : '(set, not shown)');

head('Database');
$pdo = null;
try {
    $pdo = getDbConnection($config);
    ok('connected');
} catch (Throwable $e) {
    $msg = $e->getMessage();
    bad('connection failed: ' . $msg);

    if (strpos($msg, '1045') !== false || stripos($msg, 'Access denied') !== false) {
        echo "\n  Access denied usually means one of two things:\n";
        echo "   · the password for that database user is different, or\n";
        echo "   · this machine's IP is not allowed to reach the database.\n";
        echo "     On Hostinger: hPanel → Databases → Remote MySQL → add this\n";
        echo "     machine's public IP. PHP on the same server must NOT use this\n";
        echo "     hostname at all — use 'localhost' there.\n";
    }
    if (strpos($msg, '2002') !== false || strpos($msg, '2003') !== false || stripos($msg, 'refused') !== false) {
        echo "\n  Cannot open the port at all. From a PC you must whitelist your IP;\n";
        echo "  on the server the host is 'localhost', not srv….hstgr.io.\n";
    }
    if (strpos($msg, '1049') !== false) {
        echo "\n  The database name does not exist on that server. Copy it exactly\n";
        echo "  from hPanel → Databases, including the u… account prefix.\n";
    }

    echo "\nStopped — the checks below need a connection.\n";
    exit(1);
}

$version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
ok("server version: $version");

$tables = $pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
$tables = (int)$tables;
$tables >= 14 ? ok("$tables tables present") : bad("only $tables tables — the schema has not been imported (import deploy/cora-hosting-import.sql)");

foreach (['USER', 'ORGANIZATION', 'CUSTOMER', 'ACCOUNT', 'ACTIVITY_LOG'] as $t) {
    try {
        $pdo->query("SELECT 1 FROM `$t` LIMIT 1");
        ok("table $t readable");
    } catch (Throwable $e) {
        bad("table $t missing or unreadable");
    }
}

head('Data');
try {
    $users = (int)$pdo->query('SELECT COUNT(*) FROM `USER`')->fetchColumn();
    $orgs  = (int)$pdo->query('SELECT COUNT(*) FROM ORGANIZATION')->fetchColumn();
    $custs = (int)$pdo->query('SELECT COUNT(*) FROM CUSTOMER')->fetchColumn();
    printf("  users: %d · companies: %d · customers: %d\n", $users, $orgs, $custs);

    $users === 0
        ? bad('no users — nobody can sign in. Run: php scripts/create_super_admin.php you@company.com \'password\'')
        : ok('at least one account exists');

    $demo = $pdo->query("SELECT COUNT(*) FROM `USER` WHERE Email LIKE '%@cora.local'")->fetchColumn();
    if ((int)$demo > 0) {
        warn((int)$demo . ' demo account(s) ending in @cora.local — remove them before real data');
    }

    // columns added later; a stale database is the classic "it worked locally"
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'CUSTOMER'")->fetchAll(PDO::FETCH_COLUMN);
    in_array('First_Name', $cols, true)
        ? ok('CUSTOMER has First_Name / Last_Name')
        : bad('CUSTOMER is missing First_Name — this database predates the name split; run scripts/migrations/migrate.php');
} catch (Throwable $e) {
    warn('could not read counts: ' . $e->getMessage());
}

head('Files');
$public = realpath(__DIR__ . '/../public');
ok('public folder: ' . ($public ?: 'MISSING'));
$slideCount = count(glob(__DIR__ . '/../public/assets/presentation/slide-*') ?: []);
ok("presentation slides: $slideCount");
$covers = count(glob(__DIR__ . '/../public/assets/companies/*.jpg') ?: []);
ok("company covers: $covers");

echo "\n" . ($fail === 0 ? "All checks passed.\n" : "$fail check(s) failed.\n");
exit($fail === 0 ? 0 : 1);
