<?php
/**
 * The app's own icon set.
 *
 * Every icon is drawn on the same 24x24 grid with round caps and a 1.75 stroke,
 * so they read as one family at any size and inherit `currentColor` (no icon
 * font, no second colour pass, nothing to license or attribute).
 *
 * Usage:  <?= coraIcon('shield-check', 'cora-auth-mark-icon', 26) ?>
 */

function coraIconPaths(): array
{
    return [
        // A shield with a tick — platform trust.
        'shield-check' => '
            <path d="M12 3.2 4.8 6v5.5c0 4.3 3 7.6 7.2 9.3 4.2-1.7 7.2-5 7.2-9.3V6L12 3.2Z"/>
            <path d="m8.9 11.9 2.2 2.2 4-4.2"/>',

        // Risk-ranked queue: a trend line over a baseline.
        'ranking' => '
            <path d="M4 4.5v15h16"/>
            <path d="M5.6 15.4 9 11.6l2.6 2.3 4.4-5.4"/>
            <circle cx="9" cy="11.6" r="1.1"/>
            <circle cx="11.6" cy="13.9" r="1.1"/>',

        // Payment ledger: a receipt with two ruled lines.
        'ledger' => '
            <path d="M6.8 3.6h10.4a1.6 1.6 0 0 1 1.6 1.6v14.4l-2.8-1.8-2.4 1.8-2.4-1.8-2.4 1.8-2-1.3V5.2a1.6 1.6 0 0 1 1.6-1.6Z"/>
            <path d="M8.2 8.6h7.6"/>
            <path d="M8.2 12.4h5.2"/>',

        // Per-company staff: two people.
        'team' => '
            <circle cx="9.2" cy="8.4" r="3.1"/>
            <path d="M3.6 19.5c0-3.1 2.5-5.4 5.6-5.4s5.6 2.3 5.6 5.4"/>
            <path d="M16.1 5.7a3 3 0 0 1 0 5.7"/>
            <path d="M17.4 14.4c1.9.5 3.2 2.3 3.2 4.6"/>',

        // Mail
        'mail' => '
            <rect x="2.75" y="4.75" width="18.5" height="14.5" rx="2.75"/>
            <path d="M3.6 7.4 12 13l8.4-5.6"/>',

        // Padlock
        'lock' => '
            <rect x="4" y="10.4" width="16" height="10.6" rx="2.75"/>
            <path d="M8 10.4V7.4a4 4 0 0 1 8 0v3"/>',

        // Password visibility
        'eye' => '
            <path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Z"/>
            <circle cx="12" cy="12" r="3.2"/>',
        'eye-off' => '
            <path d="M3.2 3.2 20.8 20.8"/>
            <path d="M10.7 6.15A10.4 10.4 0 0 1 12 6.05c6 0 9.5 5.95 9.5 5.95a15.2 15.2 0 0 1-2.7 3.3"/>
            <path d="M6.6 7.9A15.4 15.4 0 0 0 2.5 12s3.5 5.95 9.5 5.95a9.7 9.7 0 0 0 3.3-.56"/>
            <path d="M9.85 9.85a3.2 3.2 0 0 0 4.3 4.3"/>',

        // Submit arrow
        'arrow-right' => '
            <path d="M4.5 12h15"/>
            <path d="m13.5 6 6 6-6 6"/>',
        'arrow-left' => '
            <path d="M19.5 12h-15"/>
            <path d="m10.5 6-6 6 6 6"/>',

        // External link: box with an escaping arrow.
        'external-link' => '
            <path d="M13.5 5.5h5v5"/>
            <path d="m18.4 5.6-7.7 7.7"/>
            <path d="M9.4 5.9H7a1.8 1.8 0 0 0-1.8 1.8v9.6A1.8 1.8 0 0 0 7 19.1h9.6a1.8 1.8 0 0 0 1.8-1.8v-2.4"/>',

        // Chrome
        'menu' => '
            <path d="M4 7.2h16"/>
            <path d="M4 12h16"/>
            <path d="M4 16.8h16"/>',
        'chevron-down' => '<path d="m6 9.6 6 6 6-6"/>',
        'chevron-up' => '<path d="m6 14.4 6-6 6 6"/>',
        'close' => '
            <path d="m6.6 6.6 10.8 10.8"/>
            <path d="M17.4 6.6 6.6 17.4"/>',

        // A company: two towers with lit windows.
        'building' => '
            <path d="M4.6 20.4V6.3a1.7 1.7 0 0 1 1.7-1.7h6.9a1.7 1.7 0 0 1 1.7 1.7v14.1"/>
            <path d="M14.9 10.1h2.9a1.6 1.6 0 0 1 1.6 1.6v8.7"/>
            <path d="M3 20.4h18"/>
            <path d="M7.6 8.3h2.1M7.6 11.7h2.1M7.6 15.1h2.1M12.1 8.3h1.5M12.1 11.7h1.5M12.1 15.1h1.5"/>',

        // Audit / log
        'clipboard-list' => '
            <path d="M15.2 5.6h1.6a1.8 1.8 0 0 1 1.8 1.8v11.2a1.8 1.8 0 0 1-1.8 1.8H7.2a1.8 1.8 0 0 1-1.8-1.8V7.4a1.8 1.8 0 0 1 1.8-1.8h1.6"/>
            <path d="M9.4 4.1h5.2a1 1 0 0 1 1 1v1.6a1 1 0 0 1-1 1H9.4a1 1 0 0 1-1-1V5.1a1 1 0 0 1 1-1Z"/>
            <path d="M8.8 11.6h6.4M8.8 15.4h4.4"/>',
        'clock-history' => '
            <path d="M12 20.4a8.4 8.4 0 1 0-8.1-10.7"/>
            <path d="M3.3 4.3v4.2h4.2"/>
            <path d="M12 8.1v4.3l3 1.8"/>',

        // Task graph / board
        'diagram-project' => '
            <rect x="9.1" y="3.4" width="5.8" height="4.4" rx="1.5"/>
            <rect x="3.2" y="16.2" width="5.8" height="4.4" rx="1.5"/>
            <rect x="15" y="16.2" width="5.8" height="4.4" rx="1.5"/>
            <path d="M12 7.8v3.1"/>
            <path d="M6.1 16.2v-2.6a1.5 1.5 0 0 1 1.5-1.5h8.8a1.5 1.5 0 0 1 1.5 1.5v2.6"/>',

        // Files
        'download' => '
            <path d="M12 3.9v10.4"/>
            <path d="m7.8 10.4 4.2 4.2 4.2-4.2"/>
            <path d="M4.8 16.6v2.1a1.8 1.8 0 0 0 1.8 1.8h10.8a1.8 1.8 0 0 0 1.8-1.8v-2.1"/>',
        'file-plus' => '
            <path d="M13.4 3.8H7.6a1.8 1.8 0 0 0-1.8 1.8v12.8a1.8 1.8 0 0 0 1.8 1.8h8.8a1.8 1.8 0 0 0 1.8-1.8V8.3Z"/>
            <path d="M13.4 3.8v4.5h4.5"/>
            <path d="M12 12.2v4.1"/>
            <path d="M10 14.3h4"/>',
        'file-import' => '
            <path d="M13.4 3.8H7.6a1.8 1.8 0 0 0-1.8 1.8v12.8a1.8 1.8 0 0 0 1.8 1.8h8.8a1.8 1.8 0 0 0 1.8-1.8V8.3Z"/>
            <path d="M13.4 3.8v4.5h4.5"/>
            <path d="M9 14.4h5.4"/>
            <path d="m12.4 12.2 2.2 2.2-2.2 2.2"/>',
        'invoice' => '
            <path d="M13.4 3.8H7.6a1.8 1.8 0 0 0-1.8 1.8v12.8a1.8 1.8 0 0 0 1.8 1.8h8.8a1.8 1.8 0 0 0 1.8-1.8V8.3Z"/>
            <path d="M13.4 3.8v4.5h4.5"/>
            <path d="M12 10.6v6"/>
            <path d="M9.6 12.4h4.8M9.6 15.2h4.8"/>',
        'expand' => '
            <path d="M9 4.4H4.4V9"/>
            <path d="M15 4.4h4.6V9"/>
            <path d="M9 19.6H4.4V15"/>
            <path d="M15 19.6h4.6V15"/>',

        // Numbers and measures
        'gauge' => '
            <path d="M4.2 17.6a9 9 0 1 1 15.6 0"/>
            <path d="M12 13.1 16 9"/>
            <circle cx="12" cy="17.6" r="1.4"/>
            <path d="M4.9 12.1h2.2M6.7 7.4l1.6 1.6M12 4.6v2.2M17.3 7.4l-1.6 1.6M19.1 12.1h-2.2"/>',
        'ranking-star' => '
            <path d="m12 4.1 2.3 4.7 5.2.8-3.8 3.6.9 5.1-4.6-2.4-4.6 2.4.9-5.1L4.5 9.6l5.2-.8Z"/>',
        'list-check' => '
            <path d="m4.4 7 1.5 1.5L8.8 5.4"/>
            <path d="m4.4 14.6 1.5 1.5 2.9-3.1"/>
            <path d="M11.6 6.7h8"/>
            <path d="M11.6 14.3h8"/>
            <path d="M11.6 19.2h8"/>',
        'sliders' => '
            <path d="M4.4 7.6h15.2"/>
            <path d="M4.4 16.4h15.2"/>
            <circle cx="9.2" cy="7.6" r="2.2"/>
            <circle cx="15.4" cy="16.4" r="2.2"/>',

        // Money
        'transfer' => '
            <path d="M4.2 8.6h13.4"/>
            <path d="m14.4 5.4 3.2 3.2-3.2 3.2"/>
            <path d="M19.8 15.4H6.4"/>
            <path d="m9.6 12.2-3.2 3.2 3.2 3.2"/>',
        // A screen on a stand: "run the presentation".
        'presentation' => '
            <rect x="3.4" y="4.3" width="17.2" height="11.4" rx="2"/>
            <path d="M12 15.7v3.4"/>
            <path d="M8.4 20.1h7.2"/>
            <path d="m10.6 8.2 3.4 1.9-3.4 1.9Z"/>',
        'plus' => '
            <path d="M12 5.2v13.6"/>
            <path d="M5.2 12h13.6"/>',
        // A banknote reads as money at 16px; crossed arrows read as "swap".
        'banknote' => '
            <rect x="3.4" y="6.5" width="17.2" height="11" rx="2"/>
            <circle cx="12" cy="12" r="2.7"/>
            <path d="M6.6 9.7v0M17.4 14.3v0"/>',
        // Four tiles: unmistakable as a dashboard even at rail size.
        'grid' => '
            <rect x="4.1" y="4.1" width="6.4" height="6.4" rx="1.6"/>
            <rect x="13.5" y="4.1" width="6.4" height="6.4" rx="1.6"/>
            <rect x="4.1" y="13.5" width="6.4" height="6.4" rx="1.6"/>
            <rect x="13.5" y="13.5" width="6.4" height="6.4" rx="1.6"/>',
        'calendar-check' => '
            <rect x="3.9" y="5.4" width="16.2" height="14.5" rx="2"/>
            <path d="M3.9 10.2h16.2"/>
            <path d="M8.2 3.6v3.2M15.8 3.6v3.2"/>
            <path d="m9.2 14.6 1.7 1.7 3.5-3.6"/>',
        'handshake' => '
            <path d="M9.4 15 6.6 12.2a1.9 1.9 0 0 1 0-2.7l2.7-2.7 2.7 2.7 2.7-2.7 2.7 2.7a1.9 1.9 0 0 1 0 2.7l-2.8 2.8"/>
            <path d="m9.4 15 1.5 1.5a1.5 1.5 0 0 0 2.2 0l.8-.8"/>',

        // Account / power
        'user' => '
            <circle cx="12" cy="8.4" r="3.5"/>
            <path d="M5.2 19.9c0-3.6 3-6.3 6.8-6.3s6.8 2.7 6.8 6.3"/>',
        'user-plus' => '
            <circle cx="9.9" cy="8.2" r="3.3"/>
            <path d="M3.6 19.9c0-3.4 2.8-6 6.3-6 1.1 0 2.1.3 3 .7"/>
            <path d="M18.4 9.6v5"/>
            <path d="M15.9 12.1h5"/>',
        'user-clock' => '
            <circle cx="9.6" cy="8.1" r="3.2"/>
            <path d="M3.6 19.9c0-3.3 2.7-5.9 6.2-5.9"/>
            <circle cx="16.9" cy="16.4" r="3.5"/>
            <path d="M16.9 14.6v2l1.4.9"/>',
        'user-tie' => '
            <circle cx="12" cy="7.8" r="3.2"/>
            <path d="M5.6 19.9c0-3.3 2.9-5.8 6.4-5.8s6.4 2.5 6.4 5.8"/>
            <path d="m11.1 14.4.9 1.5.9-1.5"/>
            <path d="M12 15.9v4"/>',
        'user-shield' => '
            <circle cx="10.2" cy="7.9" r="3.2"/>
            <path d="M3.9 19.9c0-3.3 2.8-5.9 6.3-5.9h.7"/>
            <path d="M17.6 12.4 21 14v3.5c0 2.3-1.6 4.1-3.4 5-1.8-.9-3.4-2.7-3.4-5V14l3.4-1.6Z"/>',
        'power' => '
            <path d="M12 3.9v7.2"/>
            <path d="M7 6.7a7.6 7.6 0 1 0 10 0"/>',
    ];
}

/**
 * Render one icon. Returns an empty string for an unknown name so a typo shows
 * as a gap rather than a broken page.
 */
function coraIcon(string $name, string $class = '', int $size = 20, float $stroke = 1.75): string
{
    $paths = coraIconPaths()[$name] ?? null;
    if ($paths === null) {
        return '';
    }

    // size 0 leaves the box to CSS, so `.cora-icon` can size it in `em` exactly
    // like the icon font it replaced (text-xs, text-2xl ... keep working).
    $box = $size > 0 ? sprintf(' width="%1$d" height="%1$d"', $size) : '';

    return sprintf(
        '<svg class="%s"%s viewBox="0 0 24 24" fill="none" stroke="currentColor"'
        . ' stroke-width="%s" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%s</svg>',
        htmlspecialchars($class, ENT_QUOTES, 'UTF-8'),
        $box,
        rtrim(rtrim((string)$stroke, '0'), '.'),
        $paths
    );
}
