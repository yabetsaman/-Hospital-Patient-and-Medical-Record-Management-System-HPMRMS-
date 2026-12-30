<?php
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

require_login();

$user = current_user();
$userId = (int) ($user['id'] ?? 0);
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_die();

    $current = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if (strlen($new) < 8) {
        $error = 'New password must be at least 8 characters.';
    } elseif ($new !== $confirm) {
        $error = 'New password and confirmation do not match.';
    } else {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT id, password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($current, (string) $row['password_hash'])) {
            $error = 'Current password is incorrect.';
        } else {
            $hash = password_hash($new, PASSWORD_BCRYPT);
            $upd = $pdo->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?');
            $upd->execute([$hash, $userId]);

            session_regenerate_id(true);
            unset($_SESSION['csrf_token']);
            audit_log($pdo, 'PASSWORD_CHANGE', 'users', (string) $userId);
            $success = 'Password updated successfully.';
        }
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="md:ml-64 max-w-xl mx-auto p-6">
        <div class="mb-4">
            <a class="text-blue-600 hover:underline text-sm" href="index.php">&larr; Back to Dashboard</a>
        </div>
        <h2 class="text-xl font-semibold text-slate-800 mb-4">Change Password</h2>

        <?php if ($error !== ''): ?>
            <div class="mb-4 rounded border border-red-200 bg-red-50 text-red-800 px-3 py-2 text-sm">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="mb-4 rounded border border-emerald-200 bg-emerald-50 text-emerald-800 px-3 py-2 text-sm">
                <?= htmlspecialchars($success) ?>
            </div>
        <?php endif; ?>

        <form method="post" class="bg-white border rounded p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <div>
                <label class="block text-sm text-slate-700 mb-1">Current Password</label>
                <input type="password" name="current_password" required class="w-full border rounded px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-sm text-slate-700 mb-1">New Password (min 8 chars)</label>
                <input type="password" name="new_password" required minlength="8"
                    class="w-full border rounded px-3 py-2 text-sm">
            </div>
            <div>
                <label class="block text-sm text-slate-700 mb-1">Confirm New Password</label>
                <input type="password" name="confirm_password" required minlength="8"
                    class="w-full border rounded px-3 py-2 text-sm">
            </div>
            <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                Update Password
            </button>
        </form>
    </main>
</body>

</html>