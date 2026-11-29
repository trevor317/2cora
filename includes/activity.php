<?php
/**
 * Activity log writer with redaction, truncation, and error-swallowing resilience.
 */

require_once __DIR__ . '/../config/database.php';

function logActivity(PDO $db, string $orgId, ?string $userId, ?string $accountId, string $action, string $description = ''): void
{
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        // Truncate description
        if (mb_strlen($description) > 4000) {
            $description = mb_substr($description, 0, 4000);
        }

        // Redact secrets if JSON or plain text
        $secretKeys = ['password', 'passwd', 'api_key', 'apikey', 'token', 'secret', 'csrf'];
        $decoded = json_decode($description, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            array_walk_recursive($decoded, function(&$val, $key) use ($secretKeys) {
                if (in_array(strtolower($key), $secretKeys, true)) {
                    $val = '[redacted]';
                }
            });
            $description = json_encode($decoded);
        } else {
            foreach ($secretKeys as $sk) {
                if (stripos($description, $sk) !== false) {
                    $description = preg_replace('/(' . $sk . '[\s:=]+)[^\s,]+/i', '$1[redacted]', $description);
                }
            }
        }

        $stmt = $db->prepare("
            INSERT INTO activity_log (Log_ID, Organization_ID, User_ID, Account_ID, Action, Description, IP_Address, Timestamp)
            VALUES (UUID(), ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$orgId, $userId, $accountId, $action, $description, $ip]);
    } catch (Exception $e) {
        error_log("Failed to log activity: " . $e->getMessage());
    }
}
