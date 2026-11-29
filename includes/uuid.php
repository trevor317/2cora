<?php
/**
 * UUID v4 generator.
 *
 * Single definition shared by the whole application (models, includes, seeds,
 * migrations). Loaded from config/database.php so every entry point has it.
 */

if (!function_exists('generateUUID')) {
    function generateUUID(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // version 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // variant RFC 4122
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
