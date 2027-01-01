<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

// Process logout only after explicit POST confirmation.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	if (function_exists('verify_csrf_or_die')) {
		verify_csrf_or_die();
	}

	if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
		@session_start();
	}

	if (function_exists('audit_log') && function_exists('db')) {
		try {
			$pdo = db();
			$userId = isset($_SESSION['user_id']) ? (string) $_SESSION['user_id'] : null;
			if ($pdo instanceof PDO) {
				audit_log($pdo, 'USER_LOGOUT', 'users', $userId, null, ['logged_out' => true]);
			}
		} catch (Throwable $e) {
			// Ignore audit log errors during logout.
		}
	}

	// Clear session data.
	$_SESSION = [];

	// Expire the session cookie.
	if (ini_get('session.use_cookies')) {
		$sessionName = session_name();
		$params = session_get_cookie_params();

		if ($sessionName !== '') {
			setcookie($sessionName, '', [
				'expires' => time() - 42000,
				'path' => $params['path'] ?: '/',
				'domain' => $params['domain'] ?: '',
				'secure' => (bool) ($params['secure'] ?? false),
				'httponly' => (bool) ($params['httponly'] ?? true),
				'samesite' => $params['samesite'] ?? 'Lax',
			]);
		}
	}

	// Destroy server-side session.
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_unset();
		session_destroy();
	}

	header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
	header('Pragma: no-cache');
	header('Location: /HPMRMS/auth/login.php?logged_out=1', true, 303);
	exit;
}

// Reject other HTTP methods.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
	http_response_code(405);
	header('Allow: GET, POST');
	exit('Method Not Allowed');
}

// Generate CSRF token for the confirmation form.
$csrfToken = function_exists('csrf_token') ? (string) csrf_token() : '';
?>
<!DOCTYPE html>
<html lang="en" data-theme="ocean">

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="theme-color" content="#0f766e">
	<meta name="description" content="Securely sign out of the Hospital Patient and Medical Record Management System.">

	<title>Logout | HPMRMS</title>

	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap"
		rel="stylesheet">

	<style>
		:root {
			--primary: #0f766e;
			--primary-dark: #115e59;
			--primary-light: #ccfbf1;
			--page-bg: #f0fdfa;
			--surface: #ffffff;
			--ink: #172b3a;
			--muted: #64748b;
			--border: #e2e8f0;
			--danger: #e11d48;
			--danger-bg: #fff1f2;
			--shadow: 0 24px 70px rgba(15, 23, 42, .10);
		}

		html[data-theme="emerald"] {
			--primary: #059669;
			--primary-dark: #047857;
			--primary-light: #d1fae5;
			--page-bg: #ecfdf5;
		}

		html[data-theme="violet"] {
			--primary: #7c3aed;
			--primary-dark: #6d28d9;
			--primary-light: #ede9fe;
			--page-bg: #f5f3ff;
		}

		html[data-theme="rose"] {
			--primary: #e11d48;
			--primary-dark: #be123c;
			--primary-light: #ffe4e6;
			--page-bg: #fff1f2;
		}

		* {
			box-sizing: border-box;
			margin: 0;
			padding: 0;
		}

		.visually-hidden {
			position: absolute;
			width: 1px;
			height: 1px;
			padding: 0;
			margin: -1px;
			overflow: hidden;
			clip: rect(0, 0, 0, 0);
			white-space: nowrap;
			border: 0;
		}

		body {
			min-height: 100vh;
			font-family: 'DM Sans', sans-serif;
			color: var(--ink);
			background: radial-gradient(circle at 10% 10%, var(--primary-light), transparent 35%),
				radial-gradient(circle at 90% 90%, var(--primary-light), transparent 35%),
				var(--page-bg);
			display: flex;
			flex-direction: column;
		}

		a {
			color: inherit;
			text-decoration: none;
		}

		.navbar {
			width: 100%;
			min-height: 76px;
			padding: 14px clamp(18px, 5vw, 75px);
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 20px;
			background: rgba(255, 255, 255, .88);
			border-bottom: 1px solid var(--border);
			backdrop-filter: blur(14px);
		}

		.brand {
			display: flex;
			align-items: center;
			gap: 12px;
			min-width: 0;
		}

		.brand img {
			width: 45px;
			height: 45px;
			object-fit: contain;
			border-radius: 10px;
		}

		.brand-name {
			font-size: 17px;
			font-weight: 800;
			color: var(--primary-dark);
		}

		.brand-subtitle {
			display: block;
			margin-top: 2px;
			font-size: 11px;
			color: var(--muted);
			font-weight: 500;
		}

		.nav-right {
			display: flex;
			align-items: center;
			gap: 12px;
		}

		.theme-select {
			min-height: 42px;
			padding: 8px 12px;
			border: 1px solid var(--border);
			border-radius: 9px;
			background: white;
			color: var(--ink);
			font: inherit;
			font-size: 13px;
			cursor: pointer;
			transition: border-color .2s ease, box-shadow .2s ease;
		}

		.theme-select:hover {
			border-color: var(--primary);
		}

		.nav-link {
			color: var(--primary-dark);
			font-size: 14px;
			font-weight: 700;
			padding: 10px 15px;
			border-radius: 9px;
			transition: .2s ease;
		}

		.nav-link:hover {
			background: var(--primary-light);
			transform: translateY(-1px);
		}

		main {
			width: 100%;
			flex: 1;
			display: grid;
			place-items: center;
			padding: 55px 20px;
		}

		.logout-card {
			width: min(100%, 510px);
			padding: clamp(28px, 5vw, 48px);
			background: var(--surface);
			border: 1px solid rgba(226, 232, 240, .9);
			border-radius: 24px;
			box-shadow: var(--shadow);
			text-align: center;
			animation: appear .5s ease both;
			transition: transform .25s cubic-bezier(.22, 1, .36, 1), box-shadow .25s cubic-bezier(.22, 1, .36, 1);
		}

		.logout-card:hover,
		.logout-card:focus-within {
			transform: translate3d(0, -4px, 0);
			box-shadow: 0 30px 80px rgba(15, 23, 42, .14);
		}

		@keyframes appear {
			from {
				opacity: 0;
				transform: translateY(15px);
			}

			to {
				opacity: 1;
				transform: translateY(0);
			}
		}

		.icon-wrap {
			width: 88px;
			height: 88px;
			display: grid;
			place-items: center;
			margin: 0 auto 25px;
			border-radius: 26px;
			color: var(--danger);
			background: var(--danger-bg);
			transition: transform .22s ease;
		}

		.logout-card:hover .icon-wrap {
			transform: scale(1.04);
		}

		.icon-wrap svg {
			width: 43px;
			height: 43px;
		}

		.eyebrow {
			margin-bottom: 10px;
			color: var(--primary);
			font-size: 12px;
			font-weight: 800;
			letter-spacing: 2px;
			text-transform: uppercase;
		}

		h1 {
			margin-bottom: 13px;
			font-size: clamp(27px, 5vw, 36px);
			line-height: 1.2;
			font-weight: 800;
			letter-spacing: -1px;
		}

		.description {
			max-width: 380px;
			margin: 0 auto 28px;
			color: var(--muted);
			font-size: 15px;
			line-height: 1.8;
		}

		.security-note {
			display: flex;
			align-items: flex-start;
			gap: 11px;
			margin-bottom: 28px;
			padding: 15px;
			border: 1px solid var(--border);
			border-radius: 13px;
			background: #f8fafc;
			text-align: left;
		}

		.security-note svg {
			flex: 0 0 21px;
			width: 21px;
			height: 21px;
			color: var(--primary);
		}

		.security-note p {
			color: var(--muted);
			font-size: 12px;
			line-height: 1.7;
		}

		.security-note strong {
			color: var(--ink);
		}

		.actions {
			display: grid;
			grid-template-columns: 1fr 1fr;
			gap: 12px;
		}

		.actions form {
			display: flex;
		}

		.btn {
			width: 100%;
			min-height: 49px;
			padding: 13px 16px;
			display: inline-flex;
			justify-content: center;
			align-items: center;
			gap: 9px;
			border: 1px solid transparent;
			border-radius: 11px;
			font-family: inherit;
			font-size: 14px;
			font-weight: 700;
			cursor: pointer;
			transition: transform .2s ease, background .2s ease, box-shadow .2s ease;
		}

		.btn:hover {
			transform: translateY(-2px);
		}

		.btn:active {
			transform: translateY(0) scale(0.98);
		}

		.btn-primary {
			color: white;
			background: var(--primary);
			box-shadow: 0 6px 15px color-mix(in srgb, var(--primary) 25%, transparent);
		}

		.btn-primary:hover {
			background: var(--primary-dark);
		}

		.btn-secondary {
			color: var(--ink);
			background: white;
			border-color: var(--border);
		}

		.btn-secondary:hover {
			background: #f8fafc;
		}

		.btn svg {
			width: 18px;
			height: 18px;
		}

		button:focus-visible,
		a:focus-visible,
		select:focus-visible {
			outline: 3px solid var(--primary);
			outline-offset: 3px;
		}

		footer {
			padding: 22px 15px;
			text-align: center;
			color: var(--muted);
			font-size: 12px;
		}

		footer strong {
			color: var(--primary-dark);
		}

		@media (max-width: 520px) {
			.navbar {
				min-height: 68px;
				padding: 12px 16px;
			}

			.brand img {
				width: 38px;
				height: 38px;
			}

			.brand-name {
				font-size: 14px;
			}

			.brand-subtitle {
				font-size: 10px;
			}

			.theme-select {
				max-width: 105px;
				font-size: 11px;
				padding: 7px;
			}

			.nav-link {
				display: none;
			}

			main {
				padding: 35px 15px;
			}

			.logout-card {
				border-radius: 19px;
			}

			.actions {
				grid-template-columns: 1fr;
			}

			.btn {
				width: 100%;
			}
		}

		@media (prefers-reduced-motion: reduce) {
			*,
			*::before,
			*::after {
				animation-duration: .01ms !important;
				animation-iteration-count: 1 !important;
				scroll-behavior: auto !important;
				transition-duration: .01ms !important;
			}
		}
	</style>
</head>

<body>

	<header class="navbar">
		<a class="brand" href="/HPMRMS/">
			<img src="/HPMRMS/assets/images/bhu-logo.jpg" alt="Bule Hora University logo"
				onerror="this.style.display='none'">

			<span>
				<span class="brand-name">HPMRMS</span>
				<span class="brand-subtitle">Hospital Patient &amp; Medical Record Management</span>
			</span>
		</a>

		<div class="nav-right">
			<label for="themeSelect" class="visually-hidden">Choose color theme</label>
			<select id="themeSelect" class="theme-select" aria-label="Choose color theme">
				<option value="ocean">Ocean Blue</option>
				<option value="emerald">Emerald</option>
				<option value="violet">Violet</option>
				<option value="rose">Rose</option>
			</select>

			<a class="nav-link" href="/HPMRMS/auth/login.php">
				Sign in
			</a>
		</div>
	</header>

	<main>
		<section class="logout-card" aria-labelledby="logoutTitle">

			<div class="icon-wrap" aria-hidden="true">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"
					stroke-linejoin="round">
					<path d="M10 17l5-5-5-5" />
					<path d="M15 12H3" />
					<path d="M12 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5" />
				</svg>
			</div>

			<p class="eyebrow">Secure session</p>

			<h1 id="logoutTitle">Ready to log out?</h1>

			<p class="description">
				Are you sure you want to end your HPMRMS session?
				You will need to sign in again to access your account.
			</p>

			<div class="security-note">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"
					stroke-linejoin="round" aria-hidden="true">
					<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11z" />
					<path d="m9 12 2 2 4-4" />
				</svg>

				<p>
					<strong>Security reminder</strong><br>
					Always sign out when using a shared or public computer
					to help protect confidential hospital information.
				</p>
			</div>

			<div class="actions">
				<form method="POST" action="/HPMRMS/auth/logout.php" onsubmit="return confirmLogout();">
					<input type="hidden" name="csrf_token"
						value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

					<button type="submit" class="btn btn-primary">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
							stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
							<path d="M10 17l5-5-5-5" />
							<path d="M15 12H3" />
							<path d="M12 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5" />
						</svg>
						Yes, log out
					</button>
				</form>

				<a href="/HPMRMS/dashboard/index.php" class="btn btn-secondary">
					Cancel
				</a>
			</div>

		</section>
	</main>

	<footer>
		<p>
			<strong>HPMRMS</strong> &copy; <?= date('Y') ?>.
			Hospital Patient and Medical Record Management System.
		</p>
		<p style="margin-top:5px;">Secure access &bull; Responsible information management</p>
	</footer>

	<script>
		// Restore saved color theme.
		const themeSelect = document.getElementById('themeSelect');
		const allowedThemes = ['ocean', 'emerald', 'violet', 'rose'];

		function applyTheme(theme) {
			if (!allowedThemes.includes(theme)) {
				theme = 'ocean';
			}

			document.documentElement.dataset.theme = theme;
			if (themeSelect) {
				themeSelect.value = theme;
			}

			try {
				localStorage.setItem('hpmrms-theme', theme);
			} catch (error) {
				// Theme preference storage may be unavailable.
			}
		}

		let savedTheme = 'ocean';

		try {
			savedTheme = localStorage.getItem('hpmrms-theme') || 'ocean';
		} catch (error) {
			// Use default theme.
		}

		applyTheme(savedTheme);

		if (themeSelect) {
			themeSelect.addEventListener('change', function () {
				applyTheme(this.value);
			});
		}

		// Confirm before submitting logout.
		function confirmLogout() {
			return window.confirm(
				'Are you sure you want to log out of HPMRMS?'
			);
		}
	</script>

</body>

</html>