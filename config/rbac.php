<?php
if (php_sapi_name() !== 'cli' && session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

if (!function_exists('normalize_role_code')) {
    function normalize_role_code(?string $role): string
    {
        $r = strtoupper(trim((string) $role));
        $aliases = [
            'ADMINISTRATOR' => 'ADMIN',
            'SYSTEM_ADMIN' => 'ADMIN',
            'REGISTRAR' => 'RECEPTIONIST',
            'FRONTDESK' => 'RECEPTIONIST',
            'LAB_TECH' => 'LAB',
            'LABORATORY' => 'LAB',
            'RECORDS' => 'MRO',
            'MEDICAL_RECORDS' => 'MRO',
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
        return $id !== null ? (int) $id : null;
    }
}

if (!function_exists('require_login')) {
    function require_login(): void
    {
        if (current_user_id() === null) {
            header('Location: /HPMRMS/auth/login.php');
            exit;
        }
        $idleLimit = 1800; // 30 minutes
        if (isset($_SESSION['last_activity']) && (time() - (int) $_SESSION['last_activity']) > $idleLimit) {
            session_unset();
            session_destroy();
            header('Location: /HPMRMS/auth/login.php?timeout=1');
            exit;
        }
        $_SESSION['last_activity'] = time();
    }
}

if (!function_exists('require_roles')) {
    function require_roles(array $allowedRoles, bool $blockAdminFromClinical = true): void
    {
        require_login();
        $role = current_role();
        $allowed = array_map('normalize_role_code', $allowedRoles);

        if ($blockAdminFromClinical && $role === 'ADMIN' && !in_array('ADMIN', $allowed, true)) {
            http_response_code(403);
            exit('403 Forbidden: System Administrators are restricted from clinical records.');
        }

        if (!in_array($role, $allowed, true)) {
            http_response_code(403);
            exit('403 Forbidden: Insufficient role permissions.');
        }
    }
}

if (!function_exists('audit_log')) {
    function audit_log(PDO $pdo, string $actionType, string $tableName, ?string $recordId = null, $oldVal = null, $newVal = null): void
    {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action_type, table_name, record_id, old_values_json, new_values_json, ip_address)
                 VALUES (:uid, :act, :tbl, :rid, :oldv, :newv, :ip)'
            );
            $stmt->execute([
                ':uid' => current_user_id(),
                ':act' => $actionType,
                ':tbl' => $tableName,
                ':rid' => $recordId,
                ':oldv' => $oldVal !== null ? json_encode($oldVal, JSON_UNESCAPED_UNICODE) : null,
                ':newv' => $newVal !== null ? json_encode($newVal, JSON_UNESCAPED_UNICODE) : null,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            ]);
        } catch (Throwable $e) {
            error_log('audit_log failed: ' . $e->getMessage());
        }
    }
}