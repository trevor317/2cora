<?php
/**
 * Ugandan phone number rules.
 *
 * Uganda mobile numbers are 9-digit national significant numbers that begin
 * with 7 — dialled locally as 07XXXXXXXX or internationally as +2567XXXXXXXX.
 * Numbers are stored in E.164 form (+256XXXXXXXXX) so SMS sending and
 * duplicate detection both work off one canonical string.
 *
 * Length ceilings:
 *   - E.164 caps an international number at 15 digits, so anything longer is
 *     rejected outright on the server.
 *   - The form field itself allows 19 characters, which is enough for
 *     "+256 772 123 456" or "0772 123 456" with separators to spare.
 */

const UGANDA_PHONE_HINT      = 'Enter a Ugandan mobile number, e.g. 0772 123 456 or +256 772 123 456.';
const UGANDA_PHONE_MAX_DIGITS = 15; // E.164 ceiling (whole number, country code included)
const UGANDA_PHONE_MAX_CHARS  = 19; // what the text field accepts, separators included

/**
 * Normalise to E.164 (+2567XXXXXXXX) or return null when the input is not a
 * Ugandan mobile number.
 */
function normalizeUgandaPhoneStrict(string $raw): ?string
{
    $value = trim($raw);
    if ($value === '') {
        return null;
    }

    // Digits plus the usual human separators only — no letters, no junk.
    if (!preg_match('/^\+?[0-9()\s.\-]+$/', $value)) {
        return null;
    }

    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if ($digits === '') {
        return null;
    }
    if (strlen($digits) > UGANDA_PHONE_MAX_DIGITS) {
        return null; // too long to be a real number
    }

    // Fold the accepted country-code spellings down to the 9-digit NSN.
    if (str_starts_with($digits, '00256')) {
        $digits = substr($digits, 2); // 00256… -> 256…
    }

    if (str_starts_with($digits, '256')) {
        $nsn = substr($digits, 3);
    } elseif (str_starts_with($digits, '0')) {
        $nsn = substr($digits, 1);
    } else {
        $nsn = $digits;
    }

    // Exactly 9 digits, starting with 7 (Ugandan mobile ranges 070–079).
    if (!preg_match('/^7\d{8}$/', $nsn)) {
        return null;
    }

    return '+256' . $nsn;
}

/** True when the value is an acceptable Ugandan mobile number. */
function isUgandaPhone(string $raw): bool
{
    return normalizeUgandaPhoneStrict($raw) !== null;
}

/** User-facing error message, or null when the number is fine. */
function ugandaPhoneError(string $raw): ?string
{
    return normalizeUgandaPhoneStrict($raw) === null ? UGANDA_PHONE_HINT : null;
}
