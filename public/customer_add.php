<?php
/**
 * Add customer page with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/phone.php';
require_once __DIR__ . '/../models/Customer.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';

requireLogin();
requireCompanyScope();

$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';

$error = '';
$firstName = '';
$lastName = '';
$phone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAjax = ($_POST['ajax'] ?? '') === '1';

    $fail = function (string $message) use ($isAjax, &$error): void {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => $message]);
            exit;
        }
        $error = $message;
    };

    $token = $_POST['csrf_token'] ?? '';
    if (!csrfValidateToken($token)) {
        $fail('Invalid request');
    } else {
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name'] ?? '');
        $fullName  = customerJoinName($firstName, $lastName);
        $phone     = trim($_POST['phone'] ?? '');
        $phoneE164 = normalizeUgandaPhoneStrict($phone);

        if ($firstName === '' || $lastName === '' || $phone === '') {
            $fail('First name, last name and phone are required');
        } elseif (mb_strlen($firstName) > 75 || mb_strlen($lastName) > 75) {
            $fail('Each name field must not exceed 75 characters');
        } elseif ($phoneE164 === null) {
            $fail(UGANDA_PHONE_HINT);
        } else {
            $pdo = getDbConnection($config);
            $orgId = currentOrganizationId();
            $newId = customerCreate($pdo, $orgId, $fullName, $phoneE164, $firstName, $lastName);

            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode([
                    'ok'   => true,
                    'id'   => $newId,
                    'name' => $fullName,
                    'url'  => 'customer_view.php?id=' . urlencode($newId),
                ]);
                exit;
            }

            header('Location: customer_view.php?id=' . urlencode($newId));
            exit;
        }
    }
}

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Customer - CORA</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-center justify-center relative overflow-x-hidden">

    <!-- Background Floating Rings & Gradient -->
    <div class="fixed inset-0 z-[-2] h-screen w-screen bg-gradient-to-br from-orange-50/70 via-white to-sky-50/30 pointer-events-none overflow-hidden">
        <div class="absolute -top-20 -left-20 w-96 h-96 rounded-full border-[35px] border-orange-500/15 pointer-events-none animate-float-1"></div>
        <div class="absolute top-1/3 -right-24 w-[450px] h-[450px] rounded-full border-[40px] border-orange-400/12 pointer-events-none animate-float-2"></div>
        <div class="absolute -bottom-32 left-1/4 w-80 h-80 rounded-full border-[30px] border-sky-400/10 pointer-events-none animate-float-1"></div>
    </div>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <!-- Top Navigation Header Component -->
        <?php renderCoraHeader($userRole, $userName); ?>

        <!-- Page Header -->
        <div class="glass-card p-6 rounded-3xl">
            <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Register New Customer</h1>
            <p class="text-xs text-orange-600 font-medium mt-1">Add a new client profile into the organization registry</p>
        </div>

        <?php if ($error): ?>
            <div class="glass-card p-4 rounded-2xl text-red-700 bg-red-50 font-bold text-xs"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <!-- Form Card -->
        <div class="glass-card p-8 rounded-3xl space-y-6 max-w-xl mx-auto">
            <form method="POST" class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="first_name" class="text-xs font-bold text-slate-700">First name</label>
                        <input type="text" id="first_name" name="first_name" value="<?= htmlspecialchars($firstName) ?>" required maxlength="75" autocomplete="given-name"
                               class="glass-pill w-full text-xs rounded-xl px-4 py-3 mt-1 outline-none shadow-inner font-bold text-slate-900" placeholder="e.g. John">
                    </div>
                    <div>
                        <label for="last_name" class="text-xs font-bold text-slate-700">Last name</label>
                        <input type="text" id="last_name" name="last_name" value="<?= htmlspecialchars($lastName) ?>" required maxlength="75" autocomplete="family-name"
                               class="glass-pill w-full text-xs rounded-xl px-4 py-3 mt-1 outline-none shadow-inner font-bold text-slate-900" placeholder="e.g. Doe">
                    </div>
                </div>

                <div>
                    <label for="phone" class="text-xs font-bold text-slate-700">Phone Number</label>
                    <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($phone) ?>" required
                           maxlength="<?= UGANDA_PHONE_MAX_CHARS ?>" inputmode="tel" autocomplete="tel"
                           pattern="[+0-9][0-9()\s.\-]{7,18}"
                           title="<?= htmlspecialchars(UGANDA_PHONE_HINT) ?>"
                           class="glass-pill w-full text-xs rounded-xl px-4 py-3 mt-1 outline-none shadow-inner font-bold text-slate-900"
                           placeholder="e.g. 0772 123 456">
                    <p class="text-[10px] font-semibold text-slate-500 mt-1.5"><?= htmlspecialchars(UGANDA_PHONE_HINT) ?></p>
                </div>

                <div class="flex space-x-3 pt-4">
                    <button type="submit" class="orange-gradient text-white flex-1 py-3 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Save Customer</button>
                    <a href="customers.php" class="glass-pill px-6 py-3 rounded-xl text-slate-700 font-bold text-xs hover:bg-white shadow-sm text-center">Cancel</a>
                </div>
            </form>
        </div>

    </div>

</body>
</html>
