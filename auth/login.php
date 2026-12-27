<?php
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

if (isset($_SESSION['user']) && $_SESSION['user'] !== null) {
    redirect('../dashboard/index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Require a valid CSRF token for every login POST request.
    verify_csrf_or_die();

    $identifier = trim($_POST['identifier'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if ($identifier === '' || $password === '') {
        flash_add('error', 'Please provide username/email and password.');
        redirect('/HPMRMS/auth/login.php?error=missing');
        exit;
    }

    $user = find_user_by_username_or_email($identifier);
    $pdo = function_exists('get_db_pdo') ? get_db_pdo() : (
        $GLOBALS['pdo'] ?? new PDO('mysql:host=127.0.0.1;dbname=hospital_management;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ])
    );

    if ($user && isset($user['is_active']) && (int)$user['is_active'] === 0) {
        flash_add('error', 'Account is deactivated. Contact System Administrator.');
        redirect('/HPMRMS/auth/login.php?error=inactive');
        exit;
    }

    if ($user && !empty($user['locked_until']) && strtotime((string)$user['locked_until']) > time()) {
        flash_add('error', 'Account temporarily locked due to failed login attempts.');
        redirect('/HPMRMS/auth/login.php?error=locked');
        exit;
    }

    if (!$user || !password_verify($password, $user['password_hash'])) {
        if ($user) {
            $attempts = (int)($user['failed_attempts'] ?? 0) + 1;
            $lockExpr = $attempts >= 5 ? 'DATE_ADD(NOW(), INTERVAL 15 MINUTE)' : 'NULL';
            $stmt = $pdo->prepare("UPDATE users SET failed_attempts = :att, locked_until = {$lockExpr} WHERE id = :id");
            $stmt->execute([':att' => $attempts, ':id' => (int)$user['id']]);
        }
        flash_add('error', 'Invalid credentials.');
        redirect('/HPMRMS/auth/login.php?error=invalid');
        exit;
    }

    // Reset lockout counters on successful login.
    $resetStmt = $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = :id');
    $resetStmt->execute([':id' => (int)$user['id']]);

    // Regenerate session ID after successful authentication.
    session_regenerate_id(true);

    $roleCode = strtoupper((string)($user['role_code'] ?? $user['role'] ?? 'RECEPTIONIST'));

    // Store only the required user information in the session.
    $_SESSION['user'] = [
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'email' => $user['email'],
        'role' => $user['role'],
        'role_code' => $roleCode,
        'linked_doctor_id' => $user['linked_doctor_id'] !== null
            ? (int)$user['linked_doctor_id']
            : null,
    ];
    $_SESSION['last_activity'] = time();

    audit_log($pdo, 'LOGIN', 'users', (string)$user['id'], null, ['role_code' => $roleCode]);

    // Rotate CSRF token after authentication.
    unset($_SESSION['csrf_token']);

    redirect('../dashboard/index.php');
    exit;
}

include_once __DIR__ . '/../config.php';
?>
<html>
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Login</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50 text-slate-800">
    <main class="max-w-md mx-auto p-6">
        <h1 class="text-2xl font-semibold mb-4">Login</h1>

        <?php render_flash(); ?>

        <form method="post" action="/HPMRMS/auth/login.php"
              class="space-y-4 bg-white p-5 rounded border shadow-sm">

            <div>
                <label class="block text-sm font-medium mb-1">
                    Username or Email
                </label>
                <input
                    name="identifier"
                    class="w-full rounded border px-3 py-2"
                    placeholder="username or email"
                    required
                />
            </div>

            <div>
                <label class="block text-sm font-medium mb-1">
                    Password
                </label>
                <input
                    name="password"
                    type="password"
                    class="w-full rounded border px-3 py-2"
                    required
                />
            </div>

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"
            />

            <button type="submit"
                    class="w-full rounded bg-blue-600 text-white py-2 hover:bg-blue-700">
                Sign in
            </button>
        </form>

        <p class="mt-4 text-sm">
            <a href="../" class="text-blue-600 hover:underline">Home</a>
            
            <a class="text-blue-600 hover:underline" href="signup.php">
                Create account
            </a>
        </p>
    </main>
</body>
</html>
<?php
exit;

