<?php
/**
 * Subscription state (formerly "pause").
 *
 * A company the platform owner switches off is NOT locked out. Its staff can
 * still sign in, see everything their company owns, and read the notice telling
 * them why nothing saves — the platform owner is not a support desk, and a
 * finance team that cannot see its own book cannot decide whether to renew.
 *
 * What they lose is the ability to WRITE: every state-changing request from a
 * company in this state is refused before it runs. That is enforced in one place
 * (requireLogin → coraEnforceReadOnly), so a new page cannot forget the rule.
 *
 * Super admins are never restricted: they are the ones who reactivate.
 */

/**
 * Where "contact CORA" points. Change these two to your real support channels.
 */
const CORA_SUPPORT_EMAIL = 'support@cora.app';
const CORA_SUPPORT_NAME  = 'CORA support';

/** Requests that must still work in read-only mode (sign in, sign out, password). */
const CORA_READONLY_EXEMPT = ['login.php', 'logout.php', 'profile.php', 'switch_org.php'];

/**
 * Is the company we are currently looking at active?
 *
 * Cached on the session and refreshed by the same 60-second check that used to
 * end sessions, so this costs at most one query a minute per user.
 */
function coraOrgIsActive(?string $orgId = null, bool $refresh = false): bool
{
    $orgId = $orgId ?? (string)($_SESSION['organization_id'] ?? '');
    if ($orgId === '') {
        return true;
    }

    if (!$refresh
        && array_key_exists('org_active', $_SESSION)
        && (string)($_SESSION['org_active_for'] ?? '') === $orgId) {
        return (bool)$_SESSION['org_active'];
    }

    global $config;
    if (!is_array($config ?? null) || !function_exists('getDbConnection')) {
        return true;
    }

    try {
        $pdo  = getDbConnection($config);
        $stmt = $pdo->prepare("SELECT Is_Active FROM ORGANIZATION WHERE Organization_ID = ?");
        $stmt->execute([$orgId]);
        $active = (int)$stmt->fetchColumn() === 1;
    } catch (Throwable $e) {
        // Never lock a company out because a lookup failed.
        return true;
    }

    coraRememberOrgActive($orgId, $active);

    return $active;
}

/** Store the answer on the session, keyed by the company it describes. */
function coraRememberOrgActive(string $orgId, bool $active): void
{
    $_SESSION['org_active']     = $active;
    $_SESSION['org_active_for'] = $orgId;
    $_SESSION['org_checked_at'] = time();
}

/**
 * Read-only mode: the company is switched off and this is not the platform owner.
 */
function coraReadOnlyMode(): bool
{
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    if (function_exists('currentRole') && currentRole() === 'super_admin') {
        return false;
    }

    return !coraOrgIsActive();
}

/**
 * Refuse writes from a company in read-only mode.
 *
 * Called from requireLogin(), i.e. before any page handles its POST, so a page
 * cannot bypass it. Returns 302 with a flash message, or does nothing.
 */
function coraEnforceReadOnly(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    if (!coraReadOnlyMode()) {
        return;
    }

    $current = basename($_SERVER['PHP_SELF'] ?? '');
    if (in_array($current, CORA_READONLY_EXEMPT, true)) {
        return;
    }

    // The banner is on every page, so it is the reliable place to say this —
    // most screens do not render a flash message.
    $_SESSION['readonly_blocked'] = time();
    $_SESSION['flash_error']      = 'This workspace is read-only while the company is inactive. Nothing was saved.';
    $target = $current !== '' ? $current : 'dashboard.php';
    header('Location: ' . $target);
    exit;
}

/**
 * The always-visible strip. Rendered once per page from the sidebar so every
 * company screen carries it.
 */
function renderSubscriptionBanner(): void
{
    static $rendered = false;
    if ($rendered || !coraReadOnlyMode()) {
        return;
    }
    $rendered = true;

    $company = (string)($_SESSION['organization_name'] ?? 'This company');

    // A refused write happened moments ago: say so where they will actually see it.
    $blockedRecently = (int)($_SESSION['readonly_blocked'] ?? 0) > time() - 15;
    unset($_SESSION['readonly_blocked']);
    ?>
    <div class="cora-readonly-bar" role="status">
        <?= coraIcon('lock', 'cora-icon cora-readonly-bar-icon') ?>
        <span>
            <?php if ($blockedRecently): ?>
                <strong>Your last change was not saved.</strong>
            <?php else: ?>
                <strong>Read-only mode.</strong>
            <?php endif; ?>
            <?= htmlspecialchars($company) ?> is not active on CORA — you can see your data, but nothing can be saved
            until it is reactivated. Contact
            <a href="mailto:<?= htmlspecialchars(CORA_SUPPORT_EMAIL) ?>"><?= htmlspecialchars(CORA_SUPPORT_NAME) ?></a>.
        </span>
    </div>
    <script>document.documentElement.classList.add('cora-readonly');</script>
    <?php
}

/**
 * The dashboard card: the one place with room to explain and to ask them to renew.
 */
function renderSubscriptionCard(): void
{
    if (!coraReadOnlyMode()) {
        return;
    }
    $company = (string)($_SESSION['organization_name'] ?? 'your company');
    ?>
    <div class="cora-readonly-card" role="note">
        <div class="cora-readonly-card-icon"><?= coraIcon('lock', 'cora-icon') ?></div>
        <div class="min-w-0">
            <h2>Your CORA workspace is read-only</h2>
            <p>
                <?= htmlspecialchars($company) ?> is currently inactive, so CORA has stopped accepting changes from your team.
                Your customers, accounts, payments and promises are all still here and visible — nothing has been deleted.
            </p>
            <p>
                To start recording payments and assigning work again, contact
                <a href="mailto:<?= htmlspecialchars(CORA_SUPPORT_EMAIL) ?>"><?= htmlspecialchars(CORA_SUPPORT_EMAIL) ?></a>
                and ask them to reactivate <?= htmlspecialchars($company) ?>.
            </p>
        </div>
    </div>
    <?php
}
