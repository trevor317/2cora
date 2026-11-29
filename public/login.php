<?php
/**
 * CORA sign-in.
 *
 * Credentials only — there is no role picker. After a successful password
 * check the role is read from the database and the user is sent to the page
 * that role owns:
 *   super_admin -> organizations.php
 *   admin       -> dashboard.php
 *   officer     -> my_tasks.php
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/theme.php';

$db    = getDbConnection($config);
$error = '';
$email = '';

// Already signed in? Go straight to the landing page for the stored role.
if (isset($_SESSION['user_id']) && empty($_SESSION['must_change_password'])) {
    header('Location: ' . landingPageForRole(currentRole()));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');

    if (!csrfValidateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif ($email === '' || ($_POST['password'] ?? '') === '') {
        $error = 'Enter your email and password.';
    } else {
        $user = loginUser($db, $email, $_POST['password'] ?? '');

        if (!$user) {
            // One message for every failure: no account enumeration.
            $error = 'Incorrect email or password.';
        } elseif (!empty($_SESSION['must_change_password'])) {
            header('Location: profile.php?first=1');
            exit;
        } else {
            header('Location: ' . landingPageForRole($user['Role_ID']));
            exit;
        }
    }
}

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en" class="cora-auth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CORA - Sign in</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(coraAuthPaletteCss()); ?>
</head>
<body class="min-h-screen flex items-center justify-center p-4 relative overflow-hidden">

    <!-- Full-bleed canvas: the brand photograph, drifting slowly. -->
    <div class="cora-auth-canvas absolute inset-0 z-0"></div>

    <!-- Cloud bands: two layers of soft cumulus moving at different speeds. -->
    <div class="cora-auth-clouds" aria-hidden="true">
        <span class="is-far"></span>
        <span class="is-near"></span>
    </div>

    <div class="relative w-[960px] max-w-[95vw] min-h-[520px] rounded-2xl cora-auth-card overflow-hidden flex flex-col md:flex-row z-10">

        <!-- Brand panel -->
        <div class="md:w-[42%] cora-auth-brand relative flex flex-col justify-between p-10 overflow-hidden text-white">
            <div>
                <div class="w-14 h-14 rounded-2xl bg-white/20 cora-auth-mark flex items-center justify-center shadow-lg">
                    <?= coraIcon('shield-check', 'cora-auth-mark-icon', 26, 1.6) ?>
                </div>
                <h1 class="text-3xl font-bold tracking-tight mt-6">CORA</h1>
                <p class="text-sm font-medium text-white/90 mt-2 leading-relaxed">
                    Collection Optimization and Risk Assessment for microfinance portfolios.
                </p>
            </div>
            <ul class="cora-auth-points mt-8">
                <li><?= coraIcon('ranking', 'cora-auth-point-icon', 18, 1.8) ?><span>Risk-ranked collection queue</span></li>
                <li><?= coraIcon('ledger', 'cora-auth-point-icon', 18, 1.8) ?><span>Payment ledger with audit trail</span></li>
                <li><?= coraIcon('team', 'cora-auth-point-icon', 18, 1.8) ?><span>Per-company staff and workload</span></li>
            </ul>
            <p class="text-[11px] text-white/85 mt-8">Sign in with the account your administrator created for you.</p>
        </div>

        <!-- Form panel -->
        <div class="md:w-[58%] cora-auth-form flex flex-col justify-center px-10 md:px-16 py-12">
            <h2 class="text-2xl font-bold text-slate-950 tracking-tight">Sign in</h2>
            <p class="text-xs text-slate-500 font-medium mt-1 mb-8">Your role and company are detected automatically from your account.</p>

            <?php if ($error !== ''): ?>
                <div class="mb-6 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-bold text-red-700" role="alert">
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" class="space-y-5" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                <div>
                    <label for="email" class="text-xs font-bold text-slate-700">Email</label>
                    <div class="relative mt-1">
                        <?= coraIcon('mail', 'cora-field-icon', 18) ?>
                        <input type="email" id="email" name="email" required autofocus
                               value="<?= htmlspecialchars($email) ?>"
                               class="glass-pill w-full text-sm rounded-xl pl-11 pr-4 py-3 outline-none focus:ring-2 focus:ring-orange-300"
                               placeholder="you@company.com">
                    </div>
                </div>

                <div>
                    <label for="password" class="text-xs font-bold text-slate-700">Password</label>
                    <div class="relative mt-1">
                        <?= coraIcon('lock', 'cora-field-icon', 18) ?>
                        <input type="password" id="password" name="password" required
                               class="glass-pill w-full text-sm rounded-xl pl-11 pr-12 py-3 outline-none focus:ring-2 focus:ring-orange-300"
                               placeholder="Your password">
                        <button type="button" id="pwToggle" onclick="togglePassword()" class="cora-field-toggle"
                                aria-label="Show password" aria-pressed="false" title="Show password">
                            <?= coraIcon('eye', 'cora-eye', 18) ?>
                            <?= coraIcon('eye-off', 'cora-eye-off', 18) ?>
                        </button>
                    </div>
                </div>

                <button type="submit" class="orange-gradient w-full text-white py-3.5 rounded-xl font-bold text-sm shadow-md hover:opacity-95 transition">
                    Sign in
                </button>
            </form>

            <p class="text-[11px] text-slate-400 font-medium mt-8">
                Lost access? Ask your company administrator to reset your password.
            </p>
        </div>
    </div>

<script>
function togglePassword() {
    const input = document.getElementById('password');
    const btn   = document.getElementById('pwToggle');
    const show  = input.type === 'password';

    input.type = show ? 'text' : 'password';
    btn.classList.toggle('is-visible', show);
    btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    btn.setAttribute('title',      show ? 'Hide password' : 'Show password');
    input.focus();
}
</script>
</body>
</html>
