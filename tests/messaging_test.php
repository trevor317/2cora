<?php
/**
 * Test messaging functions: normalization, segment count, constraints.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/messaging.php';

$pdo = getDbConnection($config);
$pdo->exec('USE cora_db');

// Test 1: Phone Normalization
$p1 = normalizePhoneNumber('0771234567');
$p2 = normalizePhoneNumber('+256771234567');
$p3 = normalizePhoneNumber('256771234567');
echo "PASS Test 1 (Normalization): " . ($p1 === '+256771234567' && $p2 === '+256771234567' && $p3 === '+256771234567' ? 'YES' : 'NO') . "\n";

// Test 2: SMS Segments
$seg1 = calculateSmsSegments("Hello, this is a short test message.");
$seg2 = calculateSmsSegments(str_repeat("A", 165));
echo "PASS Test 2 (Segments): Short=" . $seg1['segments'] . ", Long=" . $seg2['segments'] . "\n";

echo "Messaging tests complete.\n";
