<?php
/**
 * Messaging functions: normalization, templating, segment counting, and provider integration.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/messaging.php';
require_once __DIR__ . '/phone.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/risk_save.php';

/**
 * Normalise a phone number to E.164 (Uganda default: +256...)
 */
function normalizePhoneNumber(string $phone): string
{
    // Remove all spaces, dashes, parentheses
    $phone = preg_replace('/[^\d+]/', '', $phone);

    // If starts with 07..., convert to +2567...
    if (preg_match('/^0(7\d{8})$/', $phone, $matches)) {
        return '+256' . $matches[1];
    }

    // If starts with 256..., add +
    if (preg_match('/^(256\d{9})$/', $phone)) {
        return '+' . $phone;
    }

    // If already has +, return as is if valid
    if (str_starts_with($phone, '+')) {
        return $phone;
    }

    // Fallback: return cleaned
    return $phone;
}

/**
 * Strict Ugandan mobile normaliser used by imports.
 *
 * Accepts 0771234567, 771234567, 256771234567 and +256771234567 (spaces,
 * dashes and brackets allowed) and returns +256771234567. Returns null when
 * the value is not a recognisable Ugandan number, so callers can keep the raw
 * text instead of inventing one.
 */
function normalizeUgandaPhone(string $raw): ?string
{
    // Single source of truth: includes/phone.php holds the Uganda rules.
    return normalizeUgandaPhoneStrict($raw);
}

/**
 * Calculate SMS segments and character counts
 */
function calculateSmsSegments(string $message): array
{
    $length = mb_strlen($message, 'UTF-8');

    // Check for GSM 7-bit vs UCS-2 (simplified: check for non-ASCII)
    $isGsm = mb_check_encoding($message, 'ASCII');

    if ($isGsm) {
        $singleLimit = 160;
        $multiLimit  = 153;
    } else {
        $singleLimit = 70;
        $multiLimit  = 67;
    }

    if ($length <= $singleLimit) {
        $segments = 1;
    } else {
        $segments = (int)ceil($length / $multiLimit);
    }

    return [
        'length'   => $length,
        'segments' => $segments,
        'encoding' => $isGsm ? 'GSM-7' : 'UCS-2'
    ];
}

/**
 * Check messaging constraints (frequency cap & quiet hours)
 */
function checkMessagingConstraints(PDO $db, string $accountId): array
{
    global $config;
    $constraints = $config['messaging']['constraints'] ?? [];

    // 1. Quiet hours check
    $currentHour = (int)date('G');
    $start = $constraints['quiet_hours_start'] ?? 22;
    $end   = $constraints['quiet_hours_end'] ?? 7;

    if ($currentHour >= $start || $currentHour < $end) {
        return ['allowed' => false, 'reason' => 'Quiet hours active (' . $start . ':00 - ' . $end . ':00)'];
    }

    // 2. Frequency cap (Max messages in past 7 days)
    $maxMsg = $constraints['max_messages_per_7_days'] ?? 5;
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM message
        WHERE account_id = ? AND sent_date >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND delivery_status = 'sent'
    ");
    $stmt->execute([$accountId]);
    $count = $stmt->fetchColumn();

    if ($count >= $maxMsg) {
        return ['allowed' => false, 'reason' => 'Frequency cap reached (' . $maxMsg . ' messages in past 7 days)'];
    }

    return ['allowed' => true];
}

/**
 * Send SMS via configured provider (Africa's Talking mock/live)
 */
function sendSms(PDO $db, string $accountId, string $phone, string $message, ?string $userId = null): array
{
    $normalizedPhone = normalizePhoneNumber($phone);
    $check = checkMessagingConstraints($db, $accountId);

    if (!$check['allowed']) {
        // Log blocked attempt, then report it.
        logMessage($db, $accountId, $normalizedPhone, $message, 'blocked', $userId, $check['reason']);
        return ['success' => false, 'error' => $check['reason']];
    }

    $segmentInfo = calculateSmsSegments($message);

    // Provider integration point: replace with the Africa's Talking call.
    // The mock reports success so the workflow can be exercised end to end.
    $success = true;
    $error = null;

    $status = $success ? 'sent' : 'failed';
    logMessage($db, $accountId, $normalizedPhone, $message, $status, $userId, $error, $segmentInfo['segments']);

    if ($success) {
        // A contact attempt changes the risk inputs, so rescore the account.
        require_once __DIR__ . '/risk_events.php';
        handleAccountEvent($db, $accountId, currentOrganizationId(), 'attempt_logged', $userId);
    }

    return [
        'success'  => $success,
        'segments' => $segmentInfo['segments'],
        'error'    => $error
    ];
}

function logMessage(PDO $db, string $accountId, string $phone, string $body, string $status, ?string $userId, ?string $error = null, int $segments = 1): void
{
    $msgId = generateUUID();
    $orgId = currentOrganizationId();

    // Fall back to the account's organization (cron / CLI contexts have no session).
    if ($orgId === '') {
        $orgStmt = $db->prepare("
            SELECT c.Organization_ID FROM account a
            JOIN customer c ON a.Customer_ID = c.Customer_ID
            WHERE a.Account_ID = ?
        ");
        $orgStmt->execute([$accountId]);
        $orgId = (string)($orgStmt->fetchColumn() ?: '');
    }

    if ($orgId === '') {
        throw new RuntimeException('Cannot log a message without an organization.');
    }

    $stmt = $db->prepare("
        INSERT INTO message (
            Message_ID, Organization_ID, Account_ID, User_ID,
            Customer_Phone, Channel, Direction, Body,
            Delivery_Status, Segments, Provider, Error_Message, Sent_Date
        ) VALUES (?, ?, ?, ?, ?, 'sms', 'outbound', ?, ?, ?, 'africas_talking', ?, NOW())
    ");
    $stmt->execute([
        $msgId, $orgId, $accountId, $userId,
        $phone, $body, $status, $segments, $error
    ]);
}
