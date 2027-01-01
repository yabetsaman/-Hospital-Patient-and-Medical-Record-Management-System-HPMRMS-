<?php

define('DB_HOST', getenv('HMS_DB_HOST') ?: '127.0.0.1');
define('DB_NAME', getenv('HMS_DB_NAME') ?: 'hospital_management');
define('DB_USER', getenv('HMS_DB_USER') ?: 'root');
define('DB_PASS', getenv('HMS_DB_PASS') ?: '');

define('BASE_PATH', __DIR__);
define('BASE_URL', getenv('HMS_BASE_URL') ?: '/HPMRMS');

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
	$isHttps = (
		(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
			|| (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
	);

	@ini_set('session.use_strict_mode', '1');
	@ini_set('session.cookie_httponly', '1');

	session_set_cookie_params([
		'lifetime' => 0,
		'path' => '/',
		'domain' => '',
		'secure' => $isHttps,
		'httponly' => true,
		'samesite' => 'Lax',
	]);

	session_start();
}

// Define ROLE_* constants only if not already defined by config/rbac.php
if (!defined('ROLE_ADMIN')) {
	define('ROLE_ADMIN', 'ADMIN');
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
if (!defined('ROLE_LAB')) {
	define('ROLE_LAB', ROLE_LAB_TECH);
}
if (!defined('ROLE_MRO')) {
	define('ROLE_MRO', 'MRO');
}
if (!defined('ROLE_RECEPTIONIST')) {
	define('ROLE_RECEPTIONIST', 'RECEPTIONIST');
}
if (!defined('ROLE_STAFF')) {
	define('ROLE_STAFF', 'RECEPTIONIST');
}

if (!defined('ALL_ROLES')) {
	define('ALL_ROLES', [
		ROLE_ADMIN,
		ROLE_DOCTOR,
		ROLE_NURSE,
		ROLE_LAB_TECH,
		ROLE_MRO,
		ROLE_RECEPTIONIST,
		ROLE_STAFF,
	]);
}

// Load central RBAC helper from config/rbac.php
if (is_file(__DIR__ . '/config/rbac.php')) {
	require_once __DIR__ . '/config/rbac.php';
} elseif (is_file(__DIR__ . '/rbac.php')) {
	require_once __DIR__ . '/rbac.php';
}

if (!function_exists('is_logged_in')) {
	function is_logged_in(): bool
	{
		return function_exists('current_user_id')
			? current_user_id() !== null
			: (isset($_SESSION['user']) && $_SESSION['user'] !== null);
	}
}

if (!function_exists('current_user')) {
	function current_user(): ?array
	{
		return isset($_SESSION['user']) && is_array($_SESSION['user'])
			? $_SESSION['user']
			: null;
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
		if (function_exists('normalize_role_code')) {
			return normalize_role_code((string) $role);
		}
		return strtoupper(trim((string) $role));
	}
}

if (!function_exists('require_login')) {
	function require_login(): void
	{
		if (!is_logged_in()) {
			$base = rtrim((string) BASE_URL, '/');
			$loginUrl = ($base !== '' ? $base : '') . '/auth/login.php?error=login_required';
			redirect($loginUrl);
		}
	}
}

if (!function_exists('has_role')) {
	function has_role(string $role): bool
	{
		$cur = function_exists('normalize_role_code')
			? normalize_role_code(current_role())
			: strtoupper(trim(current_role()));
		$target = function_exists('normalize_role_code')
			? normalize_role_code($role)
			: strtoupper(trim($role));
		return $cur !== '' && $cur === $target;
	}
}

if (!function_exists('has_any_role')) {
	function has_any_role(array $roles): bool
	{
		$cur = function_exists('normalize_role_code')
			? normalize_role_code(current_role())
			: strtoupper(trim(current_role()));
		if ($cur === '') {
			return false;
		}
		$allowed = array_map(
			static fn($r) => function_exists('normalize_role_code')
				? normalize_role_code((string) $r)
				: strtoupper(trim((string) $r)),
			$roles
		);
		return in_array($cur, $allowed, true);
	}
}

if (!function_exists('require_role')) {
	function require_role(string $role): void
	{
		if (function_exists('require_roles')) {
			require_roles([$role], false);
			return;
		}
		require_login();
		if (!has_role($role)) {
			http_response_code(403);
			echo 'Forbidden';
			exit;
		}
	}
}

if (!function_exists('require_any_role')) {
	function require_any_role(array $roles): void
	{
		if (function_exists('require_roles')) {
			require_roles($roles, false);
			return;
		}
		require_login();
		if (!has_any_role($roles)) {
			http_response_code(403);
			echo 'Forbidden';
			exit;
		}
	}
}

if (!function_exists('redirect')) {
	function redirect(string $path): void
	{
		$cleanPath = str_replace(["\r", "\n"], '', trim($path));
		if ($cleanPath === '') {
			$cleanPath = '/';
		}

		$isAbsoluteUrl = (stripos($cleanPath, 'http://') === 0) || (stripos($cleanPath, 'https://') === 0);
		if ($isAbsoluteUrl || (substr($cleanPath, 0, 1) === '/')) {
			if (!headers_sent()) {
				header('Location: ' . $cleanPath, true, 302);
			}
			exit;
		}
		if (strpos($cleanPath, './') === 0 || strpos($cleanPath, '../') === 0) {
			if (!headers_sent()) {
				header('Location: ' . $cleanPath, true, 302);
			}
			exit;
		}
		$base = defined('BASE_URL') ? (string) BASE_URL : '';
		if ($base !== '' && $base !== '/') {
			$base = rtrim($base, '/') . '/';
			$url = $base . ltrim($cleanPath, '/');
		} else {
			$dir = rtrim(dirname((string) ($_SERVER['PHP_SELF'] ?? '/')), '/\\') . '/';
			$url = $dir . ltrim($cleanPath, '/');
		}
		if (!headers_sent()) {
			header('Location: ' . $url, true, 302);
		}
		exit;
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
		$token = $_POST['csrf_token'] ?? '';
		$sessionToken = $_SESSION['csrf_token'] ?? '';
		if (
			!is_string($token)
			|| !is_string($sessionToken)
			|| $token === ''
			|| $sessionToken === ''
			|| !hash_equals($sessionToken, $token)
		) {
			http_response_code(400);
			echo 'Invalid CSRF token';
			exit;
		}
	}
}

if (!function_exists('flash_add')) {
	function flash_add(string $type, string $message): void
	{
		if (!isset($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
			$_SESSION['flash'] = [];
		}
		$_SESSION['flash'][] = ['type' => $type, 'message' => $message];
	}
}

if (!function_exists('flash_consume')) {
	function flash_consume(): array
	{
		$msgs = isset($_SESSION['flash']) && is_array($_SESSION['flash']) ? $_SESSION['flash'] : [];
		unset($_SESSION['flash']);
		return $msgs;
	}
}

if (!function_exists('render_flash')) {
	function render_flash(): void
	{
		$msgs = flash_consume();
		if (!$msgs) {
			return;
		}
		echo '<div class="space-y-2 my-3">';
		foreach ($msgs as $m) {
			$type = (string) ($m['type'] ?? 'success');
			if ($type === 'error') {
				$cls = 'border border-red-200 bg-red-50 text-red-800';
			} elseif ($type === 'warning') {
				$cls = 'border border-amber-200 bg-amber-50 text-amber-800';
			} else {
				$cls = 'border border-emerald-200 bg-emerald-50 text-emerald-800';
			}
			$msg = htmlspecialchars((string) ($m['message'] ?? ''), ENT_QUOTES, 'UTF-8');
			echo '<p class="' . $cls . ' px-3 py-2 rounded text-sm">' . $msg . '</p>';
		}
		echo '</div>';
	}
}

if (!function_exists('get_pagination_params')) {
	function get_pagination_params(int $defaultPerPage = 10): array
	{
		$page = max(1, (int) ($_GET['page'] ?? 1));
		$per = (int) ($_GET['per'] ?? $defaultPerPage);
		if ($per <= 0) {
			$per = $defaultPerPage;
		}
		if ($per > 100) {
			$per = 100;
		}
		$offset = ($page - 1) * $per;
		$q = trim((string) ($_GET['q'] ?? ''));
		return ['page' => $page, 'per' => $per, 'offset' => $offset, 'limit' => $per, 'q' => $q];
	}
}
