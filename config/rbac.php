<?php
if (php_sapi_name() !== 'cli' && session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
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
            'LAB_TECH' => 'LAB',
            'LABORATORY' => 'LAB',
            'RECORDS' => 'MRO',
            'MEDICAL_RECORDS' => 'MRO',
            'STAFF_MEMBER' => 'STAFF',
        ];
        return $aliases[$r] ?? $r;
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

if (!function_exists('rbac_redirect_login')) {
    function rbac_redirect_login(string $query = ''): void
    {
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
        $idleLimit = 1800; // 30 minutes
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
            if (!headers_sent()) {
                http_response_code(403);
            }
            exit('403 Forbidden: System Administrators are restricted from clinical records.');
        }

        if ($role === '' || !in_array($role, $allowed, true)) {
            if (!headers_sent()) {
                http_response_code(403);
            }
            exit('403 Forbidden: Insufficient role permissions.');
        }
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