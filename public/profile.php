<?php
/**
 * My account — change password and see presence.
 *
 * Also the page new staff are forced to on their first sign-in when
 * Must_Change_Password is set.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/presence.php';

requireLogin();

$pdo      = getDbConnection($config);
$userId   = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';
$forced   = !empty($_SESSION['must_change_password']);
// Officers' credentials are managed by their administrator: no self-service change.
$canChangePassword = currentRole() !== ROLE_OFFICER;
$company  = (string)($_SESSION['organization_name'] ?? '');

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid request token. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'change_password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new     = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');

        if (!$canChangePassword) {
            $error = 'Officers cannot change their own password. Ask your company administrator to reset it.';
        } elseif ($new !== $confirm) {
            $error = 'The new password and confirmation do not match.';
        } else {
            $res = changeOwnPassword($pdo, $userId, $current, $new);
            if ($res['ok']) {
                $success = 'Password updated.';
                $forced  = false;

                $log = $pdo->prepare("
                    INSERT INTO ACTIVITY_LOG (Log_ID, Organization_ID, User_ID, Action, Description)
                    VALUES (?, ?, ?, 'password_changed', 'Password changed by user')
                ");
                $log->execute([generateUUID(), currentOrganizationId(), $userId]);
            } else {
                $error = $res['error'];
            }
        }
    }
}

$user = getCurrentUser($pdo);
$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Account - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-center justify-center relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="glass-card p-6 rounded-3xl">
            <h1 class="text-2xl font-bold text-slate-950 tracking-tight">My account</h1>
            <p class="text-xs text-orange-600 font-medium mt-1">
                <?= htmlspecialchars($user['Full_Name'] ?? $userName) ?>
                · <?= htmlspecialchars(str_replace('_', ' ', $userRole)) ?>
                <?php if ($company !== ''): ?> · <?= htmlspecialchars($company) ?><?php endif; ?>
            </p>
        </div>

        <?php if ($forced): ?>
            <div class="glass-card p-4 rounded-2xl text-amber-700 bg-amber-50 font-bold text-xs">
                You are using a temporary password. Choose a new password to continue.
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="glass-card p-4 rounded-2xl text-emerald-700 bg-emerald-50 font-bold text-xs"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-12 gap-6">
            <?php if ($canChangePassword): ?>
                <div class="col-span-12 <?= currentRole() === ROLE_SUPER_ADMIN ? '' : 'md:col-span-7' ?> glass-card p-6 rounded-3xl space-y-4">
                    <h2 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Change password</h2>
                    <form method="POST" class="space-y-4">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="change_password">
                        <div>
                            <label class="text-xs font-bold text-slate-700">Current password</label>
                            <input type="password" name="current_password" required autocomplete="current-password"
                                   class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label class="text-xs font-bold text-slate-700">New password (min 8)</label>
                                <input type="password" name="new_password" required minlength="8" autocomplete="new-password"
                                       class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                            </div>
                            <div>
                                <label class="text-xs font-bold text-slate-700">Confirm new password</label>
                                <input type="password" name="confirm_password" required minlength="8" autocomplete="new-password"
                                       class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                            </div>
                        </div>
                        <button type="submit" class="orange-gradient text-white px-6 py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Update password</button>
                    </form>
                </div>
            <?php else: ?>
                <div class="col-span-12 md:col-span-7 glass-card p-6 rounded-3xl space-y-3">
                    <h2 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Password</h2>
                    <p class="text-xs text-slate-600 font-medium">
                        Your password is managed by your company administrator. Ask them to reset it if you cannot sign in.
                    </p>
                    <span class="inline-flex items-center gap-2 text-[11px] font-bold text-amber-700 bg-amber-50 px-3 py-1.5 rounded-full">
                        <?= coraIcon('lock', 'cora-icon') ?> Self-service change disabled
                    </span>
                </div>
            <?php endif; ?>

            <?php if (currentRole() !== ROLE_SUPER_ADMIN): ?>
            <div class="col-span-12 md:col-span-5 glass-card p-6 rounded-3xl space-y-3">
                <h2 class="font-bold text-base text-slate-950 border-b border-orange-200/60 pb-3">Availability</h2>
                <p class="text-xs text-slate-600 font-medium">
                    There is nothing to set. While you are signed in you are available and can be assigned accounts;
                    when you sign out you are offline.
                </p>
                <span class="inline-flex items-center gap-2 text-[11px] font-bold text-emerald-700 bg-emerald-50 px-3 py-1.5 rounded-full">
                    <span class="cora-availability-dot is-available" aria-hidden="true"></span>
                    Available now
                </span>
            </div>
            <?php endif; ?>
        </div>


    </div>

</body>
</html>
