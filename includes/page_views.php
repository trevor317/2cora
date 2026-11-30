<?php
/**
 * Page-view tracking for the platform audit log.
 *
 * Every signed-in page that renders the navigation rail records that it was
 * opened, so the super admin can see which pages each company actually works
 * in — not only the discrete actions (payments, promises, imports) the app
 * already logs.
 *
 * Rules:
 *   - one row per user/page/60 seconds, so a refresh or a back button does not
 *     flood the log;
 *   - requests that are API-ish or redirect-only are skipped;
 *   - failures are swallowed: tracking never breaks a page.
 */

require_once __DIR__ . '/activity.php';

/** Pages that are endpoints or redirects rather than screens. */
const CORA_PAGE_VIEW_SKIP = [
    'switch_org.php',
    'logout.php',
    'seed_cases.php',
    'update_payment_created_at.php',
    'update_payment_table.php',
    'import_template.php',
    '_tmp_shot.php',
];

/** Human names for the screens, so the log reads like a sentence. */
function coraPageLabel(string $script): string
{
    $labels = [
        'dashboard.php'        => 'Dashboard',
        'accounts.php'         => 'Loan accounts',
        'account_add.php'      => 'New account',
        'account_view.php'     => 'Account detail',
        'customers.php'        => 'Customers',
        'customer_add.php'     => 'New customer',
        'customer_view.php'    => 'Customer detail',
        'payments.php'         => 'Payments',
        'promises.php'         => 'Promises to pay',
        'ranked_accounts.php'  => 'Ranked accounts',
        'my_tasks.php'         => 'My tasks',
        'tasks.php'            => 'Task board',
        'officers.php'         => 'Staff',
        'team.php'             => 'Team',
        'risk_settings.php'    => 'Risk settings',
        'activity_log.php'     => 'Activity log',
        'import.php'           => 'Import',
        'import_mapping.php'   => 'Import mapping',
        'import_preview.php'   => 'Import preview',
        'import_progress.php'  => 'Import progress',
        'profile.php'          => 'Profile',
        'organizations.php'    => 'Companies',
        'contact_account.php'  => 'Contact customer',
        'record_payment.php'   => 'Record payment',
        'payment_receipt.php'  => 'Payment receipt',
        'presentation.php'     => 'Presentation',
    ];

    return $labels[$script] ?? ucfirst(str_replace(['_', '.php'], [' ', ''], $script));
}

/**
 * Record that the current request opened a page. Safe to call on every request.
 */
function coraTrackPageView(): void
{
    try {
        if (session_status() === PHP_SESSION_NONE || empty($_SESSION['user_id'])) {
            return;
        }

        $script = basename((string)($_SERVER['PHP_SELF'] ?? ''));
        if ($script === '' || in_array($script, CORA_PAGE_VIEW_SKIP, true)) {
            return;
        }

        // Absorb refreshes and quick back-and-forth within a minute.
        $now = time();
        $seen = $_SESSION['cora_page_views'] ?? [];
        if (!is_array($seen)) {
            $seen = [];
        }
        if (isset($seen[$script]) && ($now - (int)$seen[$script]) < 60) {
            return;
        }
        $seen[$script] = $now;
        $_SESSION['cora_page_views'] = $seen;

        $orgId = (string)($_SESSION['organization_id'] ?? '');
        if ($orgId === '') {
            return;
        }

        global $config;
        if (!isset($config) || !is_array($config)) {
            return;
        }

        $pdo = getDbConnection($config);
        $label = coraPageLabel($script);

        logActivity(
            $pdo,
            $orgId,
            (string)$_SESSION['user_id'],
            null,
            'page_viewed',
            "Opened the {$label} page ({$script})."
        );
    } catch (Throwable $e) {
        // Tracking must never break the page it is tracking.
    }
}
