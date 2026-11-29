<?php
/**
 * Authentication, session and role helpers.
 *
 * Role model
 * ----------
 *   super_admin  Platform owner (you). Sees and can switch into every company,
 *                creates companies and their first admins. Never scoped to one
 *                organization.
 *   admin        Company administrator for exactly one organization. Full rights
 *                inside that company (staff, risk weights, payments, tasks).
 *   supervisor   Legacy alias kept for old rows; treated as an admin inside the
 *                organization. The migration converts existing supervisors to
 *                admin.
 *   officer      Collections officer. Sees their organization's portfolio and
 *                only their own tasks.
 *
 * The role is *never* chosen by the person logging in: it is read from the
 * USER row and stored in the session by loginUser().
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/subscription.php';

const ROLE_SUPER_ADMIN = 'super_admin';
const ROLE_ADMIN       = 'admin';
const ROLE_SUPERVISOR  = 'supervisor';
const ROLE_OFFICER     = 'officer';

const ALL_ROLES = [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_SUPERVISOR, ROLE_OFFICER];
const ADMIN_ROLES = [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_SUPERVISOR];
const STAFF_ROLES = [ROLE_ADMIN, ROLE_SUPERVISOR, ROLE_OFFICER];

/**
 * Regenerate session ID to prevent session fixation
 */
function regenerateSession(): void
{
    // Session fixation is an HTTP concern; CLI scripts have no headers to send.
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }
}

/**
 * Generate a CSRF token
 */
function csrfGenerateToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Replace the CSRF token (call after login/logout so a token issued to an
 * anonymous visitor can never be reused by an authenticated one).
 */
function csrfRotateToken(): string
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

/**
 * Validate CSRF token
 */
function csrfValidateToken(string $token): bool
{
    return isset($_SESSION['csrf_token'])
        && is_string($token)
        && $token !== ''
        && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Require user to be logged in, otherwise redirect to login
 */
function requireLogin(): void
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }

    // Staff flagged for a password change may only reach the change page.
    $current = basename($_SERVER['PHP_SELF'] ?? '');
    if (!empty($_SESSION['must_change_password'])
        && currentRole() !== ROLE_OFFICER
        && !in_array($current, ['profile.php', 'logout.php'], true)) {
        header('Location: profile.php?first=1');
        exit;
    }

    // If the platform owner switches this company off, the session stays alive —
    // staff keep reading their own data and lose only the ability to write. The
    // flag is refreshed at most once a minute so normal requests stay cheap.
    if (!empty($_SESSION['organization_id'])
        && (int)($_SESSION['org_checked_at'] ?? 0) < time() - 60) {
        coraOrgIsActive(null, true);
    }

    coraEnforceReadOnly();
}

/**
 * Company-scoped pages (accounts, customers, payments, promises, risk…).
 *
 * A super admin does not belong to a company: they must open one from the
 * platform portfolio first. Company staff are always inside their own company.
 */
function requireCompanyScope(): void
{
    if (currentRole() === ROLE_SUPER_ADMIN && empty($_SESSION['cora_company_view'])) {
        $_SESSION['flash_error'] = 'Open a company first to work on its accounts, payments and promises.';
        header('Location: dashboard.php?scope=companies');
        exit;
    }
}

/**
 * Get current logged-in user row, or null
 */
function getCurrentUser(PDO $pdo): ?array
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT * FROM `USER` WHERE User_ID = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();

    return $user ?: null;
}

/**
 * Role of the signed-in user, read from the session (set at login from the DB).
 */
function currentRole(): string
{
    return $_SESSION['role_id'] ?? ROLE_OFFICER;
}

/**
 * Is the signed-in user the platform owner?
 */
function isSuperAdmin(): bool
{
    return currentRole() === ROLE_SUPER_ADMIN;
}

/**
 * Company-level administrator (admin, legacy supervisor, or super admin).
 */
function isAdmin(): bool
{
    return in_array(currentRole(), ADMIN_ROLES, true);
}

/**
 * True when the signed-in user holds one of the requested roles.
 * A super admin satisfies every role requirement.
 */
function hasRole(string ...$roles): bool
{
    $role = currentRole();

    if ($role === ROLE_SUPER_ADMIN) {
        return true;
    }

    foreach ($roles as $wanted) {
        if ($role === $wanted) {
            return true;
        }
        // "admin" also means the legacy supervisor role.
        if ($wanted === ROLE_ADMIN && $role === ROLE_SUPERVISOR) {
            return true;
        }
    }

    return false;
}

/**
 * Require one of the given roles, otherwise render 403.
 */
function requireRole(string ...$roles): void
{
    requireLogin();

    if (!hasRole(...$roles)) {
        http_response_code(403);
        include __DIR__ . '/403.php';
        exit;
    }
}

/**
 * Active organization for the current session.
 *
 * Normal staff are locked to their own organization. A super admin starts on
 * their home organization and may switch (switch_org.php validates the target).
 */
function currentOrganizationId(): string
{
    return (string)($_SESSION['organization_id'] ?? '');
}

/**
 * Refresh the "last seen" marker used by the stale-officer sweep.
 */
function touchLastSeen(PDO $pdo, string $userId): void
{
    try {
        // The heartbeat is also what makes someone available: a signed-in user
        // who was swept to 'offline' (or is holding a legacy busy/paused value)
        // becomes available again on their next page. The platform owner keeps
        // 'logged_in' — they are not part of any company's assignment pool.
        $stmt = $pdo->prepare("
            UPDATE `USER`
               SET Last_Seen_At = NOW(),
                   Status = CASE
                       WHEN Status IN ('offline', 'busy', 'paused') AND Role_ID <> 'super_admin' THEN 'available'
                       ELSE Status
                   END
             WHERE User_ID = ?
        ");
        $stmt->execute([$userId]);
    } catch (PDOException $e) {
        // Non-critical: never block a page render on this.
        error_log('touchLastSeen failed: ' . $e->getMessage());
    }
}

/**
 * Log in a user with email + password only.
 *
 * The role is taken from the database row, so the login page cannot be used to
 * choose a role. Returns the user row on success, null on any failure.
 */
function loginUser(PDO $pdo, string $email, string $password): ?array
{
    $email = trim($email);
    if ($email === '' || $password === '') {
        return null;
    }

    $stmt = $pdo->prepare("SELECT * FROM `USER` WHERE Email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Always run a hash comparison so a missing account is not faster to probe.
    $hash = $user['Password_Hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    if (!password_verify($password, $hash) || !$user) {
        logLoginAttempt($pdo, $user['Organization_ID'] ?? null, $user['User_ID'] ?? null, $email, false);
        return null;
    }

    if ((int)$user['Is_Active'] !== 1) {
        logLoginAttempt($pdo, $user['Organization_ID'], $user['User_ID'], $email, false);
        return null;
    }

    // An inactive company does not lock its staff out: they sign in normally and
    // land in read-only mode, with the notice asking them to contact CORA.
    $orgStmt = $pdo->prepare("SELECT Is_Active FROM ORGANIZATION WHERE Organization_ID = ?");
    $orgStmt->execute([$user['Organization_ID']]);
    $homeOrgActive = (int)$orgStmt->fetchColumn() === 1;

    // Prevent session fixation before writing anything to the session.
    regenerateSession();
    csrfRotateToken();

    $_SESSION['user_id']           = $user['User_ID'];
    $_SESSION['role_id']           = $user['Role_ID'];
    $_SESSION['full_name']         = $user['Full_Name'];
    $_SESSION['email']             = $user['Email'];
    $_SESSION['home_organization_id'] = $user['Organization_ID'];
    $_SESSION['organization_id']   = $user['Organization_ID'];
    coraRememberOrgActive($user['Organization_ID'], $homeOrgActive);
    $_SESSION['status']            = 'logged_in';
    $_SESSION['must_change_password'] = (int)$user['Must_Change_Password'] === 1;
    $_SESSION['ip']                = $_SERVER['REMOTE_ADDR'] ?? '';
    $_SESSION['login_at']          = time();

    // Super admins start on their home organization but may switch. If that
    // company is paused, start them in the first active one instead so their
    // session is never pointed at a paused company.
    $workingOrgId = $user['Organization_ID'];
    if ($user['Role_ID'] === ROLE_SUPER_ADMIN && !$homeOrgActive) {
        $fb = $pdo->prepare("SELECT Organization_ID FROM ORGANIZATION
            WHERE Is_Active = 1 ORDER BY Created_At ASC LIMIT 1");
        $fb->execute();
        $fallbackId = $fb->fetchColumn();
        if ($fallbackId) {
            $workingOrgId = $fallbackId;
            $_SESSION['organization_id'] = $fallbackId;
        }
    }

    $stmt = $pdo->prepare("SELECT Organization_Name FROM ORGANIZATION WHERE Organization_ID = ?");
    $stmt->execute([$workingOrgId]);
    $_SESSION['organization_name'] = (string)($stmt->fetchColumn() ?: '');

    // Officers/supervisors go straight to work; admins to the dashboard.
    // Signing in is the whole of availability: officers, supervisors and company
    // admins are all available from the moment they authenticate.
    $initialStatus = $user['Role_ID'] === ROLE_SUPER_ADMIN ? 'logged_in' : 'available';
    updateUserStatus($pdo, $user['User_ID'], $initialStatus);
    touchLastSeen($pdo, $user['User_ID']);

    logLoginAttempt($pdo, $user['Organization_ID'], $user['User_ID'], $email, true);

    // Re-read so the caller sees the updated Status column.
    $user['Status'] = $initialStatus;
    return $user;
}

/**
 * Landing page for a role after login / org switch.
 */
function landingPageForRole(string $role): string
{
    return match ($role) {
        ROLE_SUPER_ADMIN => 'organizations.php',
        ROLE_OFFICER     => 'my_tasks.php',
        default          => 'dashboard.php',
    };
}

/**
 * Write a login_success / login_failed audit row.
 */
function logLoginAttempt(PDO $pdo, ?string $orgId, ?string $userId, string $email, bool $success): void
{
    if (!$orgId) {
        return; // Activity log requires an organization.
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO ACTIVITY_LOG (Log_ID, Organization_ID, User_ID, Action, Description, IP_Address)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            generateUUID(),
            $orgId,
            $userId,
            $success ? 'login_success' : 'login_failed',
            $success ? "Signed in as {$email}" : "Failed sign-in for {$email}",
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (PDOException $e) {
        error_log('login audit failed: ' . $e->getMessage());
    }
}

/**
 * Log out current user
 */
function logoutUser(PDO $pdo, string $redirect = 'login.php'): void
{
    if (isset($_SESSION['user_id'])) {
        $stmt = $pdo->prepare("UPDATE `USER` SET Status = 'offline' WHERE User_ID = ?");
        $stmt->execute([$_SESSION['user_id']]);
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();

    header('Location: ' . $redirect);
    exit;
}

/**
 * Update user availability status
 */
function updateUserStatus(PDO $pdo, string $userId, string $status): void
{
    // busy/paused are retired: presence is signed-in or not.
    $validStatuses = ['offline', 'logged_in', 'available'];
    if (!in_array($status, $validStatuses, true)) {
        return;
    }

    $stmt = $pdo->prepare("UPDATE `USER` SET Status = ?, Status_Changed_At = NOW() WHERE User_ID = ?");
    $stmt->execute([$status, $userId]);

    if (isset($_SESSION['user_id']) && $_SESSION['user_id'] === $userId) {
        $_SESSION['status'] = $status;
    }
}

/**
 * Create a new staff user (returns the new User_ID).
 *
 * The caller is responsible for authorization and for the temporary password
 * handling shown on screen.
 */
function createUser(PDO $pdo, array $data): string
{
    $role = $data['role_id'] ?? ROLE_OFFICER;
    if (!in_array($role, ALL_ROLES, true)) {
        throw new InvalidArgumentException('Invalid role.');
    }

    $userId = generateUUID();
    $passwordHash = password_hash($data['password'], PASSWORD_DEFAULT);

    $stmt = $pdo->prepare("
        INSERT INTO `USER` (User_ID, Organization_ID, Role_ID, Full_Name, Email, Password_Hash, Status, Is_Active, Must_Change_Password)
        VALUES (?, ?, ?, ?, ?, ?, 'offline', 1, 1)
    ");
    $stmt->execute([
        $userId,
        $data['organization_id'],
        $role,
        $data['full_name'],
        $data['email'],
        $passwordHash,
    ]);

    return $userId;
}

/**
 * Change the password of the signed-in user.
 *
 * @return array{ok: bool, error?: string}
 */
function changeOwnPassword(PDO $pdo, string $userId, string $current, string $new): array
{
    $stmt = $pdo->prepare("SELECT Password_Hash FROM `USER` WHERE User_ID = ?");
    $stmt->execute([$userId]);
    $hash = $stmt->fetchColumn();

    if (!$hash || !password_verify($current, $hash)) {
        return ['ok' => false, 'error' => 'Your current password is incorrect.'];
    }

    if (strlen($new) < 8) {
        return ['ok' => false, 'error' => 'The new password must be at least 8 characters.'];
    }

    $stmt = $pdo->prepare("UPDATE `USER` SET Password_Hash = ?, Must_Change_Password = 0 WHERE User_ID = ?");
    $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);

    $_SESSION['must_change_password'] = false;

    return ['ok' => true];
}
