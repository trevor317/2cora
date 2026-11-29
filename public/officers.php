<?php
/**
 * Staff management page for creating and managing officers and supervisors with CORA Aurex styling.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/theme.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/table_search.php';

requireRole('admin', 'supervisor');
requireCompanyScope();

$db    = getDbConnection($config);
$orgId = $_SESSION['organization_id'];
$userId = $_SESSION['user_id'];
$userRole = currentRole();
$userName = $_SESSION['full_name'] ?? 'Staff Member';
$isAdmin = isAdmin();
$isSuperAdmin = isSuperAdmin();

$error = '';
$success = '';
$tempPasswordShown = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $token  = $_POST['csrf_token'] ?? '';

    // Which roles may the signed-in user hand out?
    $assignable = isSuperAdmin()
        ? [ROLE_ADMIN, ROLE_SUPERVISOR, ROLE_OFFICER]
        : [ROLE_SUPERVISOR, ROLE_OFFICER];

    if (!csrfValidateToken($token)) {
        $error = 'Invalid CSRF token.';
    } elseif ($action === 'create_staff') {
        $fullName = trim($_POST['full_name'] ?? '');
        $email    = trim($_POST['email'] ?? '');
        $roleId   = $_POST['role_id'] ?? ROLE_OFFICER;

        if ($fullName === '' || $email === '') {
            $error = 'Full name and email are required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } elseif (!in_array($roleId, $assignable, true)) {
            // A company admin can never mint a super admin or another admin.
            $error = 'You are not allowed to create that role.';
        } else {
            // Check email unique
            $check = $db->prepare("SELECT COUNT(*) FROM `USER` WHERE Email = ?");
            $check->execute([$email]);
            if ($check->fetchColumn() > 0) {
                $error = 'Email is already registered.';
            } else {
                $tempPass = bin2hex(random_bytes(6)); // 12 chars

                try {
                    createUser($db, [
                        'organization_id' => $orgId,
                        'role_id'         => $roleId,
                        'full_name'       => $fullName,
                        'email'           => $email,
                        'password'        => $tempPass,
                    ]);

                    $success = 'Staff member successfully created.';
                    $tempPasswordShown = "Temporary password for {$fullName} ({$email}): <strong>" . htmlspecialchars($tempPass) . "</strong> (copy it now; it will not be shown again).";

                    $log = $db->prepare("INSERT INTO ACTIVITY_LOG (Log_ID, Organization_ID, User_ID, Action, Description) VALUES (?, ?, ?, 'officer_created', ?)");
                    $log->execute([generateUUID(), $orgId, $userId, json_encode(['email' => $email, 'role' => $roleId])]);
                } catch (Exception $e) {
                    $error = 'Could not create the account: ' . $e->getMessage();
                }
            }
        }
    } elseif ($action === 'toggle_active') {
        $targetId = $_POST['target_user_id'] ?? '';
        if ($targetId === $userId) {
            $error = 'You cannot deactivate your own account.';
        } else {
            $stmt = $db->prepare("SELECT Is_Active, Role_ID FROM `USER` WHERE User_ID = ? AND Organization_ID = ?");
            $stmt->execute([$targetId, $orgId]);
            $target = $stmt->fetch();
            if (!$target) {
                $error = 'Staff member not found.';
            } elseif ($target['Role_ID'] === ROLE_SUPER_ADMIN) {
                $error = 'A super admin cannot be deactivated from a company screen.';
            } elseif (!isSuperAdmin() && $target['Role_ID'] === ROLE_ADMIN) {
                $error = 'Only a super admin can deactivate a company administrator.';
            } else {
                $newActive = $target['Is_Active'] == 1 ? 0 : 1;
                $upd = $db->prepare("UPDATE `USER` SET Is_Active = ?, Status = 'offline' WHERE User_ID = ?");
                $upd->execute([$newActive, $targetId]);

                $success = $newActive ? 'Staff member reactivated.' : 'Staff member deactivated.';
            }
        }
    }
}

// Fetch all users in the active organization
$search = coraSearchTerm();
$sqlStaff    = "SELECT * FROM `USER` WHERE Organization_ID = ? AND Role_ID <> 'super_admin'";
$paramsStaff = [$orgId];
if ($search !== '') {
    $sqlStaff .= " AND (Full_Name LIKE ? OR Email LIKE ?)";
    $like = coraSearchLike($search);
    $paramsStaff[] = $like;
    $paramsStaff[] = $like;
}
$sqlStaff .= " ORDER BY Full_Name ASC";
$stmt = $db->prepare($sqlStaff);
$stmt->execute($paramsStaff);
$staffList = $stmt->fetchAll();

$csrfToken = csrfGenerateToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Management - CORA</title>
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
            <h1 class="text-2xl font-bold text-slate-950 tracking-tight">Staff Management</h1>
            <p class="text-xs text-orange-600 font-medium mt-1">Provision organization officers, supervisors, and administrative personnel</p>
        </div>

        <?php if ($error): ?><div class="glass-card p-4 rounded-2xl text-red-700 font-bold text-xs bg-red-50"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <?php if ($success): ?><div class="glass-card p-4 rounded-2xl text-emerald-700 font-bold text-xs bg-emerald-50"><?= htmlspecialchars($success) ?> <?= $tempPasswordShown ?></div><?php endif; ?>

        <!-- Add Staff Form Card -->
        <div class="glass-card p-6 rounded-3xl space-y-4">
            <h3 class="font-bold text-base text-slate-950">Add New Staff Member</h3>
            <form method="POST" class="grid grid-cols-4 gap-4 items-end">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                <input type="hidden" name="action" value="create_staff">
                <div>
                    <label class="text-xs font-bold text-slate-700">Full Name</label>
                    <input type="text" name="full_name" required class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner" placeholder="e.g. Jane Doe">
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Email Address</label>
                    <input type="email" name="email" required class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner" placeholder="jane@cora.local">
                </div>
                <div>
                    <label class="text-xs font-bold text-slate-700">Role</label>
                    <select name="role_id" class="glass-pill w-full text-xs rounded-xl px-3 py-2.5 mt-1 outline-none shadow-inner">
                        <option value="officer">Officer (collections)</option>
                        <option value="supervisor">Supervisor</option>
                        <?php if ($isSuperAdmin): ?><option value="admin">Admin (company administrator)</option><?php endif; ?>
                    </select>
                </div>
                <div>
                    <button type="submit" class="orange-gradient text-white w-full py-2.5 rounded-xl font-bold text-xs shadow-md hover:opacity-95 transition">Create Staff</button>
                </div>
            </form>
        </div>

        <!-- Existing Staff Table Card -->
        <div class="glass-card p-6 rounded-3xl space-y-5">
            <div class="flex items-center justify-between flex-wrap gap-3">
                <h3 class="font-bold text-base text-slate-950">Existing Staff Directory</h3>
                <?php renderTableSearch($search, [], 'Search staff name or email…'); ?>
            </div>
            <div class="overflow-x-auto pt-1">
                <table class="w-full text-left border-collapse cora-data-table">
                    <thead>
                        <tr class="text-xs text-orange-600 font-bold uppercase tracking-wider border-b border-orange-200/60 pb-3">
                            <th class="pb-3">Name</th>
                            <th class="pb-3">Email</th>
                            <th class="pb-3">Role</th>
                            <th class="pb-3">Status</th>
                            <th class="pb-3">Active</th>
                            <th class="pb-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-orange-100 text-xs font-semibold text-slate-800">
                        <?php foreach ($staffList as $st): ?>
                        <tr>
                            <td class="py-3.5 font-bold text-slate-950"><?= htmlspecialchars($st['Full_Name']) ?></td>
                            <td><?= htmlspecialchars($st['Email']) ?></td>
                            <td><span class="px-3 py-1 rounded-full bg-orange-100 text-orange-700 font-bold text-[10px]"><?= htmlspecialchars($st['Role_ID']) ?></span></td>
                            <td><span class="px-3 py-1 rounded-full bg-sky-100 text-sky-700 font-bold text-[10px]"><?= htmlspecialchars($st['Status']) ?></span></td>
                            <td><?= $st['Is_Active'] ? 'Yes' : 'No' ?></td>
                            <td class="text-right">
                                <?php if ($st['User_ID'] !== $userId): ?>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="target_user_id" value="<?= $st['User_ID'] ?>">
                                    <button type="submit" class="glass-pill px-3 py-1.5 rounded-xl text-<?= $st['Is_Active'] ? 'red' : 'emerald' ?>-600 hover:bg-white shadow-sm font-bold transition">
                                        <?= $st['Is_Active'] ? 'Deactivate' : 'Reactivate' ?>
                                    </button>
                                </form>
                                <?php else: ?>
                                <em class="text-slate-500 font-normal">(You)</em>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

</body>
</html>
