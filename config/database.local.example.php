<?php
/**
 * Copy this file to config/database.local.php and fill in the values your host
 * gave you. config/database.local.php is gitignored, so it stays out of the
 * repository and off GitHub.
 *
 * Only needed on hosts without environment variables (shared hosting). Inside
 * Docker or on Railway/Render, use the DB_* environment variables instead and
 * leave this file out entirely.
 *
 * On most free hosts the host is 'localhost' and the database name is prefixed
 * with your account name, e.g. 'if0_12345678_cora_db'.
 */

return [
    'host'     => 'localhost',
    'port'     => '3306',
    'database' => 'your_database_name',
    'username' => 'your_database_user',
    'password' => 'your_database_password',
];
