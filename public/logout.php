<?php
/**
 * Logout handler
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

$db = getDbConnection($config);
logoutUser($db);
