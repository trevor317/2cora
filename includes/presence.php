<?php
/**
 * Presence, not availability.
 *
 * An officer used to declare themselves available / busy / paused. That invited
 * three problems: officers forgetting to set it, officers going "busy" or
 * "paused" to stay out of the assignment pool, and supervisors having to police
 * a setting that should never have been a decision.
 *
 * Presence is now derived from the session itself:
 *
 *   signed in and still talking to the server  -> available
 *   signed out, or gone quiet for the window   -> offline
 *
 * There is no third state and no control to change it. `USER.Status` is still
 * the stored column (and still drives the assignment pool), but only the sign-in
 * and the heartbeat sweep write to it. Legacy rows holding "busy" / "paused"
 * read as available until the next heartbeat rewrites them.
 */

/** Seconds a heartbeat stays fresh. Mirrors the sweep in includes/tasks.php. */
const CORA_PRESENCE_ONLINE_WINDOW = 300;

/** @return array<string, string> */
function coraPresenceLabels(): array
{
    return [
        'available' => 'Available',
        'offline'   => 'Offline',
        'logged_in' => 'Signed in',
    ];
}

function coraPresenceLabel(?string $status): string
{
    return coraPresenceLabels()[$status ?? ''] ?? 'Offline';
}

/**
 * True when a "last seen" stamp is recent enough to count as being here.
 */
function coraPresenceIsFresh(?string $lastSeenAt, ?int $now = null): bool
{
    if (empty($lastSeenAt)) {
        return false;
    }
    $seen = strtotime($lastSeenAt);
    if ($seen === false) {
        return false;
    }

    return (($now ?? time()) - $seen) <= CORA_PRESENCE_ONLINE_WINDOW;
}

/**
 * The single place presence is decided.
 *
 * A fresh heartbeat means the person is here, whatever the column happens to
 * say — that is what retires the manual busy/paused states without a data
 * migration that has to run first.
 */
function coraPresenceState(?string $status, ?string $lastSeenAt): string
{
    if (!coraPresenceIsFresh($lastSeenAt)) {
        return 'offline';
    }

    return in_array($status, ['available', 'busy', 'paused', 'logged_in'], true)
        ? 'available'
        : 'offline';
}

/**
 * Read-only presence pill for the sidebar rail. There is nothing to click:
 * signing in is what makes you available.
 */
function renderPresenceBadge(): void
{
    static $rendered = false;
    if ($rendered || empty($_SESSION['user_id'])) {
        return;
    }
    $rendered = true;

    // The platform owner is not a company officer, so they carry no presence.
    if (function_exists('currentRole') && currentRole() === ROLE_SUPER_ADMIN) {
        return;
    }

    $state = coraPresenceState((string)($_SESSION['status'] ?? 'available'), date('Y-m-d H:i:s'));
    ?>
    <span class="cora-availability" aria-live="polite">
        <span class="cora-availability-dot is-<?= $state === 'available' ? 'available' : 'offline' ?>" aria-hidden="true"></span>
        <span class="cora-availability-text" style="cursor:default;">
            <?= $state === 'available' ? 'Available — you are signed in' : 'Offline' ?>
        </span>
    </span>
    <?php
}
