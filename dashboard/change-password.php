<?php
declare(strict_types=1);

require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

require_login();

$user = current_user();
$userId = (int) ($user['id'] ?? 0);

$error = '';
$success = '';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($userId <= 0) {
    http_response_code(403);
    exit('Invalid user session.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_die();

    $current = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if ($current === '' || $new === '' || $confirm === '') {
        $error = 'Please complete all password fields.';
    } elseif (strlen($new) < 8) {
        $error = 'New password must be at least 8 characters.';
    } elseif (strlen($new) > 72) {
        $error = 'New password must not exceed 72 bytes.';
    } elseif ($new !== $confirm) {
        $error = 'New password and confirmation do not match.';
    } elseif ($current === $new) {
        $error = 'Your new password must be different from your current password.';
    } else {
        $pdo = null;

        try {
            $pdo = db();

            $stmt = $pdo->prepare(
                'SELECT id, password_hash
                 FROM users
                 WHERE id = ?
                 LIMIT 1'
            );
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || !password_verify($current, (string) $row['password_hash'])) {
                $error = 'Current password is incorrect.';
            } else {
                $hash = password_hash($new, PASSWORD_BCRYPT);
                if ($hash === false) {
                    throw new RuntimeException('Password hashing failed.');
                }

                $pdo->beginTransaction();

                $upd = $pdo->prepare(
                    'UPDATE users
                     SET password_hash = ?,
                         failed_attempts = 0,
                         locked_until = NULL
                     WHERE id = ?'
                );
                $upd->execute([$hash, $userId]);

                if ($upd->rowCount() !== 1) {
                    throw new RuntimeException('Password update failed.');
                }

                audit_log($pdo, 'PASSWORD_CHANGE', 'users', (string) $userId);
                $pdo->commit();

                session_regenerate_id(true);
                unset($_SESSION['csrf_token']);

                $success = 'Your password has been updated successfully.';
            }
        } catch (Throwable $e) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Change password error: ' . $e->getMessage());
            $error = 'Unable to update your password. Please try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#071b35">

    <title>Change Password | Hospital Management</title>

    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://unpkg.com/lucide@latest"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
        rel="stylesheet">

    <style>
        * {
            font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', sans-serif);
        }

        body {
            background: var(--hpm-bg, #f3f6f9);
            color: var(--hpm-text, #1e293b);
            margin: 0;
        }

        .pwd-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            transition: margin-left .25s ease;
        }

        @media (max-width: 768px) {
            .pwd-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .password-input:focus {
            border-color: #0f766e;
            box-shadow: 0 0 0 3px rgba(15, 118, 110, 0.12);
            outline: none;
        }

        .strength-bar {
            transition: width 0.25s ease, background-color 0.25s ease;
        }

        .page-card {
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.045);
        }
    </style>
</head>

<body class="min-h-screen">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="pwd-main">

        <header class="bg-white border-b border-slate-200">
            <div class="max-w-6xl mx-auto px-5 sm:px-8 py-6">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div class="flex items-start gap-4">
                        <div
                            class="h-12 w-12 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center shrink-0">
                            <i data-lucide="shield-check" class="w-6 h-6"></i>
                        </div>

                        <div>
                            <div class="flex items-center gap-2 text-xs text-slate-500 mb-1">
                                <a href="index.php" class="hover:text-teal-700">Dashboard</a>
                                <i data-lucide="chevron-right" class="w-3 h-3"></i>
                                <span>Account Settings</span>
                            </div>

                            <h1 class="text-2xl font-bold tracking-tight text-slate-900">
                                Change Password
                            </h1>

                            <p class="text-sm text-slate-500 mt-1">
                                Update your account password and keep your account secure.
                            </p>
                        </div>
                    </div>

                    <a href="index.php"
                        class="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-lg border border-slate-200 bg-white text-sm font-medium text-slate-700 hover:bg-slate-50 transition">
                        <i data-lucide="arrow-left" class="w-4 h-4"></i>
                        Back to Dashboard
                    </a>
                </div>
            </div>
        </header>

        <div class="max-w-6xl mx-auto px-5 sm:px-8 py-8">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

                <section class="lg:col-span-2">
                    <div class="page-card bg-white border border-slate-200 rounded-2xl overflow-hidden">
                        <div class="px-6 py-5 border-b border-slate-100">
                            <div class="flex items-center gap-3">
                                <div
                                    class="h-10 w-10 rounded-lg bg-teal-50 text-teal-700 flex items-center justify-center">
                                    <i data-lucide="key-round" class="w-5 h-5"></i>
                                </div>

                                <div>
                                    <h2 class="font-semibold text-slate-900">Password Information</h2>
                                    <p class="text-xs text-slate-500 mt-0.5">
                                        Enter your current password and choose a new one.
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div class="p-6">
                            <?php if ($error !== ''): ?>
                                <div role="alert"
                                    class="mb-6 flex items-start gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                                    <i data-lucide="alert-circle" class="w-5 h-5 shrink-0 mt-0.5"></i>
                                    <span><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            <?php endif; ?>

                            <?php if ($success !== ''): ?>
                                <div role="status"
                                    class="mb-6 flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
                                    <i data-lucide="check-circle-2" class="w-5 h-5 shrink-0 mt-0.5"></i>
                                    <span><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            <?php endif; ?>

                            <form method="post" action="" class="space-y-6" autocomplete="off">
                                <input type="hidden" name="csrf_token"
                                    value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

                                <div>
                                    <label for="current_password"
                                        class="block text-sm font-semibold text-slate-700 mb-2">
                                        Current Password
                                    </label>
                                    <div class="relative">
                                        <input type="password" id="current_password" name="current_password" required
                                            autocomplete="current-password" placeholder="Enter your current password"
                                            class="password-input w-full rounded-xl border border-slate-300 bg-white px-4 py-3 pr-12 text-sm transition">
                                        <button type="button" onclick="togglePassword('current_password', this)"
                                            aria-label="Show current password"
                                            class="absolute inset-y-0 right-0 px-4 text-slate-400 hover:text-teal-700">
                                            <i data-lucide="eye" class="w-5 h-5"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="border-t border-slate-100"></div>

                                <div>
                                    <label for="new_password" class="block text-sm font-semibold text-slate-700 mb-2">
                                        New Password
                                    </label>
                                    <div class="relative">
                                        <input type="password" id="new_password" name="new_password" required
                                            minlength="8" maxlength="72" autocomplete="new-password"
                                            placeholder="Create a new password"
                                            oninput="checkPasswordStrength(this.value); checkPasswordMatch();"
                                            class="password-input w-full rounded-xl border border-slate-300 bg-white px-4 py-3 pr-12 text-sm transition">
                                        <button type="button" onclick="togglePassword('new_password', this)"
                                            aria-label="Show new password"
                                            class="absolute inset-y-0 right-0 px-4 text-slate-400 hover:text-teal-700">
                                            <i data-lucide="eye" class="w-5 h-5"></i>
                                        </button>
                                    </div>

                                    <div class="mt-3">
                                        <div class="flex justify-between items-center mb-2">
                                            <span class="text-xs font-medium text-slate-500">Password strength</span>
                                            <span id="strengthText" class="text-xs font-semibold text-slate-400">Not
                                                entered</span>
                                        </div>
                                        <div class="h-1.5 bg-slate-100 rounded-full overflow-hidden">
                                            <div id="strengthBar"
                                                class="strength-bar h-full w-0 rounded-full bg-slate-300"></div>
                                        </div>
                                        <p class="text-xs text-slate-500 mt-2">
                                            Use at least 8 characters. A longer password with mixed character types is
                                            recommended.
                                        </p>
                                    </div>
                                </div>

                                <div>
                                    <label for="confirm_password"
                                        class="block text-sm font-semibold text-slate-700 mb-2">
                                        Confirm New Password
                                    </label>
                                    <div class="relative">
                                        <input type="password" id="confirm_password" name="confirm_password" required
                                            minlength="8" maxlength="72" autocomplete="new-password"
                                            placeholder="Re-enter your new password" oninput="checkPasswordMatch()"
                                            class="password-input w-full rounded-xl border border-slate-300 bg-white px-4 py-3 pr-12 text-sm transition">
                                        <button type="button" onclick="togglePassword('confirm_password', this)"
                                            aria-label="Show password confirmation"
                                            class="absolute inset-y-0 right-0 px-4 text-slate-400 hover:text-teal-700">
                                            <i data-lucide="eye" class="w-5 h-5"></i>
                                        </button>
                                    </div>
                                    <p id="matchHint" class="text-xs text-slate-400 mt-2 hidden"></p>
                                </div>

                                <div
                                    class="pt-3 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                                    <p class="text-xs text-slate-500">
                                        <i data-lucide="lock" class="w-3.5 h-3.5 inline-block mr-1"></i>
                                        Your password is securely hashed.
                                    </p>

                                    <button type="submit"
                                        class="inline-flex items-center justify-center gap-2 rounded-xl bg-teal-700 hover:bg-teal-800 active:bg-teal-900 px-5 py-3 text-sm font-semibold text-white shadow-sm transition focus:outline-none focus:ring-4 focus:ring-teal-100">
                                        <i data-lucide="save" class="w-4 h-4"></i>
                                        Update Password
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </section>

                <aside class="space-y-5">
                    <div class="page-card bg-white border border-slate-200 rounded-2xl p-5">
                        <div class="flex items-center gap-3 mb-5">
                            <div
                                class="h-10 w-10 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center">
                                <i data-lucide="shield-check" class="w-5 h-5"></i>
                            </div>
                            <div>
                                <h3 class="font-semibold text-slate-900 text-sm">Security Tips</h3>
                                <p class="text-xs text-slate-500">Keep your account protected</p>
                            </div>
                        </div>

                        <div class="space-y-4">
                            <div class="flex items-start gap-3"><i data-lucide="check-circle"
                                class="w-4 h-4 text-emerald-500 mt-0.5 shrink-0"></i><p
                                    class="text-sm text-slate-600">Use at least 8 characters.</p></div>
                            <div class="flex items-start gap-3"><i data-lucide="check-circle"
                                class="w-4 h-4 text-emerald-500 mt-0.5 shrink-0"></i><p
                                    class="text-sm text-slate-600">Combine uppercase, lowercase, numbers, and
                                    symbols.</p></div>
                            <div class="flex items-start gap-3"><i data-lucide="check-circle"
                                class="w-4 h-4 text-emerald-500 mt-0.5 shrink-0"></i><p
                                    class="text-sm text-slate-600">Avoid using personal information.</p></div>
                            <div class="flex items-start gap-3"><i data-lucide="check-circle"
                                class="w-4 h-4 text-emerald-500 mt-0.5 shrink-0"></i><p
                                    class="text-sm text-slate-600">Never share your password with anyone.</p></div>
                        </div>
                    </div>

                    <div class="rounded-2xl border border-teal-100 bg-teal-50 p-5">
                        <div class="flex items-center gap-3 mb-3">
                            <div class="h-9 w-9 rounded-lg bg-white text-teal-700 flex items-center justify-center">
                                <i data-lucide="info" class="w-5 h-5"></i>
                            </div>
                            <h3 class="text-sm font-semibold text-teal-950">Important Notice</h3>
                        </div>
                        <p class="text-sm leading-relaxed text-teal-900">
                            Changing your password updates your account credentials and resets account lockouts. Always
                            keep your new password private and secure.
                        </p>
                    </div>

                    <div class="page-card bg-white border border-slate-200 rounded-2xl p-5">
                        <div class="flex items-center gap-3">
                            <div
                                class="h-10 w-10 rounded-lg bg-slate-100 text-slate-600 flex items-center justify-center">
                                <i data-lucide="user-round" class="w-5 h-5"></i>
                            </div>
                            <div class="min-w-0">
                                <p class="text-xs text-slate-500">Signed in as</p>
                                <p class="text-sm font-semibold text-slate-800 truncate">
                                    <?= htmlspecialchars((string) ($user['username'] ?? 'User'), ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>
                        </div>
                    </div>
                </aside>

            </div>

            <footer class="mt-8 text-center text-xs text-slate-400">
                Hospital Patient and Medical Record Management System
            </footer>
        </div>
    </main>

    <script>
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }

        function togglePassword(inputId, button) {
            const input = document.getElementById(inputId);
            const icon = button.querySelector('i');
            if (!input || !icon) return;

            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            button.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
            icon.setAttribute('data-lucide', isPassword ? 'eye-off' : 'eye');

            if (window.lucide && typeof window.lucide.createIcons === 'function') {
                window.lucide.createIcons();
            }
        }

        function checkPasswordStrength(password) {
            const bar = document.getElementById('strengthBar');
            const text = document.getElementById('strengthText');
            if (!bar || !text) return;

            let score = 0;
            if (password.length >= 8) score++;
            if (password.length >= 12) score++;
            if (/[a-z]/.test(password) && /[A-Z]/.test(password)) score++;
            if (/[0-9]/.test(password)) score++;
            if (/[^A-Za-z0-9]/.test(password)) score++;

            const levels = [
                { width: '0%', label: 'Not entered', color: 'bg-slate-300', textColor: 'text-slate-400' },
                { width: '20%', label: 'Very weak', color: 'bg-red-500', textColor: 'text-red-600' },
                { width: '40%', label: 'Weak', color: 'bg-orange-500', textColor: 'text-orange-600' },
                { width: '60%', label: 'Fair', color: 'bg-yellow-500', textColor: 'text-yellow-600' },
                { width: '80%', label: 'Good', color: 'bg-teal-600', textColor: 'text-teal-700' },
                { width: '100%', label: 'Strong', color: 'bg-emerald-500', textColor: 'text-emerald-600' }
            ];

            const level = password.length === 0 ? 0 : Math.min(score, 5);
            bar.style.width = levels[level].width;
            bar.className = 'strength-bar h-full rounded-full ' + levels[level].color;
            text.textContent = levels[level].label;
            text.className = 'text-xs font-semibold ' + levels[level].textColor;
        }

        function checkPasswordMatch() {
            const newPwd = document.getElementById('new_password')?.value ?? '';
            const confirmPwd = document.getElementById('confirm_password')?.value ?? '';
            const hint = document.getElementById('matchHint');
            if (!hint) return;

            if (confirmPwd === '') {
                hint.classList.add('hidden');
                return;
            }

            hint.classList.remove('hidden');
            if (newPwd === confirmPwd) {
                hint.textContent = 'Passwords match.';
                hint.className = 'text-xs text-emerald-600 font-medium mt-2';
            } else {
                hint.textContent = 'Passwords do not match.';
                hint.className = 'text-xs text-red-600 font-medium mt-2';
            }
        }
    </script>
</body>

</html>