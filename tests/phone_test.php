<?php
/**
 * Uganda phone-number validation tests.
 *
 * Run: php tests/phone_test.php
 */

require_once __DIR__ . '/../includes/phone.php';
require_once __DIR__ . '/../includes/messaging.php';

$passed = 0;
$failed = 0;

function check(string $label, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "PASS: {$label}\n";
    } else {
        $failed++;
        echo "FAIL: {$label}\n";
    }
}

/* ---------- accepted forms, all normalising to +2567XXXXXXXX ---------- */

$valid = [
    '0772123456'        => '+256772123456',
    '0772 123 456'      => '+256772123456',
    '0772-123-456'      => '+256772123456',
    '(0772) 123456'     => '+256772123456',
    '+256772123456'     => '+256772123456',
    '+256 772 123 456'  => '+256772123456',
    '256772123456'      => '+256772123456',
    '00256772123456'    => '+256772123456',
    '772123456'         => '+256772123456',
    '+256 700 000 000'  => '+256700000000',
    '0700000000'        => '+256700000000',
    '0791234567'        => '+256791234567',
];

foreach ($valid as $input => $expected) {
    $got = normalizeUgandaPhoneStrict((string)$input);
    check("accepts '{$input}' -> {$expected}", $got === $expected);
}

/* ---------- rejected forms ---------- */

$invalid = [
    'too short (9 digits local with leading 0)' => '077212345',
    'too long (11 digits local)'                => '07721234567',
    'one digit too many after country code'     => '2567721234567',
    'landline / wrong mobile prefix'            => '0414123456',
    'starts 08 (not a Ugandan mobile range)'    => '0872123456',
    'letters mixed in'                          => '0772ABC456',
    'contains an email-ish @'                   => '0772@123456',
    'foreign number (UK mobile)'                => '+447700900123',
    'empty string'                              => '',
    'only separators'                           => '   - () ',
    'country code alone'                        => '+256',
    '19 digits (over the E.164 ceiling)'        => '2567721234567890123',
    'huge paste of digits'                      => str_repeat('7', 40),
];

foreach ($invalid as $label => $input) {
    $got = normalizeUgandaPhoneStrict($input);
    check("rejects {$label}", $got === null);
}

/* ---------- helper behaviour ---------- */

check('isUgandaPhone agrees with the normaliser', isUgandaPhone('0772123456') && !isUgandaPhone('12345'));
check('ugandaPhoneError returns null for valid input', ugandaPhoneError('+256772123456') === null);
check('ugandaPhoneError returns the hint for invalid input', ugandaPhoneError('12345') === UGANDA_PHONE_HINT);
check('E.164 ceiling is 15 digits', UGANDA_PHONE_MAX_DIGITS === 15);
check('field allows 19 characters', UGANDA_PHONE_MAX_CHARS === 19);
check('normalising is idempotent', normalizeUgandaPhoneStrict(normalizeUgandaPhoneStrict('0772123456')) === '+256772123456');

/* ---------- the legacy wrapper still routes through the same rules ---------- */

check('messaging normaliser matches (valid)', normalizeUgandaPhone('0772 123 456') === '+256772123456');
check('messaging normaliser matches (invalid)', normalizeUgandaPhone('0772ABC') === null);

echo "\nPhone tests: Passed: {$passed}, Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
