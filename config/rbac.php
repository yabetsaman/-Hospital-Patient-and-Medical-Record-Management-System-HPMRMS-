<?php
if (php_sapi_name() !== 'cli' && session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

// Role constants aligned with SRS v2.3 & existing API endpoints
if (!defined('ROLE_ADMIN')) {
    define('ROLE_ADMIN', 'ADMIN');
}
if (!defined('ROLE_RECEPTIONIST')) {
    define('ROLE_RECEPTIONIST', 'RECEPTIONIST');
}
if (!defined('ROLE_DOCTOR')) {
    define('ROLE_DOCTOR', 'DOCTOR');
}
if (!defined('ROLE_NURSE')) {
    define('ROLE_NURSE', 'NURSE');
}
if (!defined('ROLE_LAB_TECH')) {
    define('ROLE_LAB_TECH', 'LAB_TECH');
}
if (!defined('ROLE_MRO')) {
    define('ROLE_MRO', 'MRO');
}
if (!defined('ROLE_STAFF')) {
    define('ROLE_STAFF', 'RECEPTIONIST');
}

if (!function_exists('rbac_is_json_request')) {
    function rbac_is_json_request(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $requestedWith = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));

        return str_contains($uri, '/api/')
            || str_contains($accept, 'application/json')
            || $requestedWith === 'xmlhttprequest';
    }
}

if (!function_exists('rbac_json_error')) {
    function rbac_json_error(int $status, string $error, string $message): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'error' => $error,
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!function_exists('normalize_role_code')) {
    function normalize_role_code(?string $role): string
    {
        $r = strtoupper(trim((string) $role));
        if ($r === '') {
            return '';
        }
        $aliases = [
            'ADMINISTRATOR' => 'ADMIN',
            'SYSTEM_ADMIN' => 'ADMIN',
            'REGISTRAR' => 'RECEPTIONIST',
            'FRONTDESK' => 'RECEPTIONIST',
            'RECEPTION' => 'RECEPTIONIST',
            'LAB' => 'LAB_TECH',
            'LAB_TECH' => 'LAB_TECH',
            'LABORATORY' => 'LAB_TECH',
            'RECORDS' => 'MRO',
            'MEDICAL_RECORDS' => 'MRO',
            'STAFF' => 'RECEPTIONIST',
            'STAFF_MEMBER' => 'RECEPTIONIST',
        ];
        return $aliases[$r] ?? $r;
    }
}

if (!function_exists('current_user')) {
    function current_user(): ?array
    {
        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            return $_SESSION['user'];
        }
        return null;
    }
}

if (!function_exists('current_role')) {
    function current_role(): string
    {
        $role = $_SESSION['user']['role_code']
            ?? $_SESSION['user']['role']
            ?? $_SESSION['role_code']
            ?? $_SESSION['role']
            ?? '';
        return normalize_role_code((string) $role);
    }
}

if (!function_exists('current_user_id')) {
    function current_user_id(): ?int
    {
        $id = $_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? null;
        return ($id !== null && $id !== '') ? (int) $id : null;
    }
}

if (!function_exists('has_role')) {
    function has_role(string $role): bool
    {
        return current_role() === normalize_role_code($role);
    }
}

if (!function_exists('rbac_redirect_login')) {
    function rbac_redirect_login(string $query = ''): void
    {
        if (rbac_is_json_request()) {
            $reason = str_contains($query, 'timeout=1') ? 'session_timeout' : 'unauthorized';
            $msg = $reason === 'session_timeout'
                ? 'Session expired due to inactivity.'
                : 'Authentication is required.';
            rbac_json_error(401, $reason, $msg);
        }

        $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '/HPMRMS';
        $url = ($base !== '' ? $base : '') . '/auth/login.php' . ($query !== '' ? '?' . ltrim($query, '?') : '');
        if (!headers_sent()) {
            header('Location: ' . $url);
        }
        exit;
    }
}

if (!function_exists('require_login')) {
    function require_login(): void
    {
        if (current_user_id() === null) {
            rbac_redirect_login('error=login_required');
        }

        $idleLimit = 1800; // 30 minutes (FR-074)
        if (isset($_SESSION['last_activity']) && (time() - (int) $_SESSION['last_activity']) > $idleLimit) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params['path'] ?? '/',
                    $params['domain'] ?? '',
                    (bool) ($params['secure'] ?? false),
                    (bool) ($params['httponly'] ?? true)
                );
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            rbac_redirect_login('timeout=1');
        }

        $_SESSION['last_activity'] = time();
    }
}

if (!function_exists('require_roles')) {
    function require_roles(array $allowedRoles, bool $blockAdminFromClinical = true): void
    {
        require_login();
        $role = normalize_role_code(current_role());
        $allowed = array_values(array_filter(array_map('normalize_role_code', $allowedRoles)));

        if ($blockAdminFromClinical && $role === 'ADMIN' && !in_array('ADMIN', $allowed, true)) {
            if (rbac_is_json_request()) {
                rbac_json_error(403, 'forbidden_clinical_access', 'System Administrators are restricted from clinical records.');
            }
            if (!headers_sent()) {
                http_response_code(403);
            }
            exit('403 Forbidden: System Administrators are restricted from clinical records.');
        }

        if ($role === '' || !in_array($role, $allowed, true)) {
            if (rbac_is_json_request()) {
                rbac_json_error(403, 'forbidden', 'Insufficient role permissions.');
            }
            if (!headers_sent()) {
                http_response_code(403);
            }
            exit('403 Forbidden: Insufficient role permissions.');
        }
    }
}

if (!function_exists('require_any_role')) {
    function require_any_role(array $allowedRoles, bool $blockAdminFromClinical = true): void
    {
        require_roles($allowedRoles, $blockAdminFromClinical);
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('verify_csrf_or_die')) {
    function verify_csrf_or_die(): void
    {
        $token = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');

        if ($sessionToken === '' || $token === '' || !hash_equals($sessionToken, $token)) {
            if (rbac_is_json_request()) {
                rbac_json_error(400, 'bad_csrf', 'Invalid or missing CSRF token.');
            }
            if (!headers_sent()) {
                http_response_code(400);
            }
            exit('400 Bad Request: Invalid CSRF token.');
        }
    }
}

if (!function_exists('validate_password_policy')) {
    /**
     * Enforces SRS FR-070: >= 10 chars, upper, lower, digit, and special character.
     * @return string[] List of validation error messages (empty when valid).
     */
    function validate_password_policy(string $password): array
    {
        $errors = [];
        if (strlen($password) < 10) {
            $errors[] = 'Password must be at least 10 characters long.';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Password must include at least one uppercase letter.';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'Password must include at least one lowercase letter.';
        }
        if (!preg_match('/\d/', $password)) {
            $errors[] = 'Password must include at least one number.';
        }
        if (!preg_match('/[^A-Za-z0-9]/', $password)) {
            $errors[] = 'Password must include at least one special character.';
        }
        return $errors;
    }
}

if (!function_exists('audit_log')) {
    function audit_log(PDO $pdo, string $actionType, string $tableName, ?string $recordId = null, $oldVal = null, $newVal = null): void
    {
        try {
            $oldJson = null;
            $newJson = null;
            if ($oldVal !== null) {
                $encoded = json_encode($oldVal, JSON_UNESCAPED_UNICODE);
                $oldJson = $encoded !== false ? $encoded : null;
            }
            if ($newVal !== null) {
                $encoded = json_encode($newVal, JSON_UNESCAPED_UNICODE);
                $newJson = $encoded !== false ? $encoded : null;
            }

            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action_type, table_name, record_id, old_values_json, new_values_json, ip_address)
                 VALUES (:uid, :act, :tbl, :rid, :oldv, :newv, :ip)'
            );
            $stmt->execute([
                ':uid' => current_user_id(),
                ':act' => $actionType,
                ':tbl' => $tableName,
                ':rid' => $recordId,
                ':oldv' => $oldJson,
                ':newv' => $newJson,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            ]);
        } catch (Throwable $e) {
            error_log('audit_log failed: ' . $e->getMessage());
        }
    }
}