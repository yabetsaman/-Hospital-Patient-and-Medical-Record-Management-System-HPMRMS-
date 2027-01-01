<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';

$user = function_exists('current_user') ? current_user() : null;
$isLoggedIn = function_exists('is_logged_in') ? is_logged_in() : ($user !== null);

$roleCheck = static function (string $roleConst): bool {
	return function_exists('has_role') && defined($roleConst) ? has_role((string) constant($roleConst)) : false;
};

$isAdmin = $roleCheck('ROLE_ADMIN');
$isDoctor = $roleCheck('ROLE_DOCTOR');
$isNurse = $roleCheck('ROLE_NURSE');
$isLab = $roleCheck('ROLE_LAB');
$isMro = $roleCheck('ROLE_MRO');
$isReceptionist = $roleCheck('ROLE_RECEPTIONIST');
$isLegacyStaff = $roleCheck('ROLE_STAFF');

$base = rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/\\');
if ($base === '/' || $base === '\\' || $base === '.') {
	$base = '';
}

function h(mixed $value): string
{
	return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$displayName = (string) (
	$user['full_name']
		?? $user['name']
		?? $user['username']
		?? 'User'
);

$avatarInitial = function_exists('mb_substr')
	? mb_strtoupper(mb_substr($displayName, 0, 1, 'UTF-8'), 'UTF-8')
	: strtoupper(substr($displayName, 0, 1));
if ($avatarInitial === '') {
	$avatarInitial = 'U';
}

$roleLabels = [];

if ($isAdmin) {
	$roleLabels[] = 'System Administrator';
}
if ($isDoctor) {
	$roleLabels[] = 'Doctor';
}
if ($isNurse) {
	$roleLabels[] = 'Nurse';
}
if ($isLab) {
	$roleLabels[] = 'Laboratory Personnel';
}
if ($isMro) {
	$roleLabels[] = 'Medical Records Officer';
}
if ($isReceptionist) {
	$roleLabels[] = 'Receptionist';
}
if ($isLegacyStaff) {
	$roleLabels[] = 'Staff';
}

$roleText = $roleLabels ? implode(' / ', $roleLabels) : 'Hospital User';

/*
|--------------------------------------------------------------------------
| Role-based navigation
|--------------------------------------------------------------------------
| These are links to existing project pages.
| UI visibility is not a replacement for backend authorization.
*/

$navItems = [];

if ($isAdmin || $isReceptionist || $isMro || $isNurse || $isLegacyStaff) {
	$navItems[] = [
		'title' => 'Patients',
		'description' => 'Patient registration and records',
		'icon' => 'users',
		'url' => '/dashboard/manage-patients.php',
	];
}

if ($isAdmin || $isDoctor || $isNurse || $isReceptionist || $isLegacyStaff) {
	$navItems[] = [
		'title' => 'Appointments',
		'description' => 'Manage patient appointments',
		'icon' => 'calendar',
		'url' => '/dashboard/manage-appointments.php',
	];
}

if ($isAdmin) {
	$navItems[] = [
		'title' => 'Doctors',
		'description' => 'Doctor profiles and departments',
		'icon' => 'stethoscope',
		'url' => '/dashboard/manage-doctors.php',
	];

	$navItems[] = [
		'title' => 'Departments',
		'description' => 'Hospital departments',
		'icon' => 'building',
		'url' => '/dashboard/manage-departments.php',
	];
}

if ($isAdmin || $isDoctor || $isNurse || $isLegacyStaff) {
	$navItems[] = [
		'title' => 'Treatments',
		'description' => 'Clinical treatment records',
		'icon' => 'clipboard',
		'url' => '/dashboard/manage-treatments.php',
	];
}

if ($isAdmin || $isDoctor || $isLegacyStaff) {
	$navItems[] = [
		'title' => 'Prescriptions',
		'description' => 'Medication prescriptions',
		'icon' => 'pill',
		'url' => '/dashboard/manage-prescriptions.php',
	];
}

if ($isAdmin || $isDoctor) {
	$navItems[] = [
		'title' => 'Medications',
		'description' => 'Medication inventory',
		'icon' => 'package',
		'url' => '/dashboard/manage-medications.php',
	];
}

if ($isAdmin || $isNurse || $isReceptionist || $isLegacyStaff) {
	$navItems[] = [
		'title' => 'Rooms & Admissions',
		'description' => 'Room and admission management',
		'icon' => 'bed',
		'url' => '/dashboard/manage-rooms.php',
	];
}

if ($isAdmin) {
	$navItems[] = [
		'title' => 'User Management',
		'description' => 'Accounts and access management',
		'icon' => 'shield',
		'url' => '/dashboard/manage-users.php',
	];
}

$navItems[] = [
	'title' => 'Dashboard',
	'description' => 'System overview',
	'icon' => 'layout',
	'url' => '/dashboard/index.php',
];

$heroImage = $base . '/assets/images/health.png';
$loginUrl = $base . '/auth/login.php';
$logoutUrl = $base . '/auth/logout.php';
$csrfToken = function_exists('csrf_token') ? (string) csrf_token() : '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">

	<title>HPMRMS | Hospital Management System</title>

	<meta name="description" content="Hospital Patient and Medical Record Management System">
	<meta name="theme-color" content="#071b35">

	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link
		href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@400;500;600;700;800&display=swap"
		rel="stylesheet">

	<script src="https://unpkg.com/lucide@latest"></script>

	<style>
		:root {
			--navy: #071b35;
			--navy-light: #102b4d;
			--teal: #13b8a6;
			--teal-dark: #0b9488;
			--blue: #2878d0;
			--ink: #14243a;
			--muted: #718096;
			--surface: #ffffff;
			--background: #f4f8fc;
			--border: #e6edf4;
			--shadow: 0 18px 55px rgba(12, 35, 64, .09);
			--radius: 22px;
		}

		* {
			box-sizing: border-box;
			margin: 0;
			padding: 0;
		}

		html {
			scroll-behavior: smooth;
		}

		body {
			font-family: 'DM Sans', sans-serif;
			color: var(--ink);
			background: var(--background);
			overflow-x: hidden;
		}

		button,
		a {
			font: inherit;
		}

		a {
			text-decoration: none;
			color: inherit;
		}

		button {
			cursor: pointer;
		}

		a:focus-visible,
		button:focus-visible {
			outline: 3px solid #43d9c6;
			outline-offset: 3px;
		}

		.container {
			width: min(1180px, calc(100% - 44px));
			margin: auto;
		}

		/* NAVIGATION */

		.topbar {
			position: absolute;
			top: 0;
			left: 0;
			width: 100%;
			z-index: 20;
			padding: 22px 0;
		}

		.nav-inner {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 20px;
		}

		.brand {
			display: flex;
			align-items: center;
			gap: 12px;
			color: white;
		}

		.brand-icon {
			width: 46px;
			height: 46px;
			display: grid;
			place-items: center;
			border-radius: 15px;
			background: linear-gradient(135deg, #18c6b3, #087e9d);
			box-shadow: 0 8px 25px rgba(19, 184, 166, .25);
		}

		.brand-icon i {
			width: 25px;
			height: 25px;
		}

		.brand-name {
			font-family: 'Manrope', sans-serif;
			font-size: 19px;
			font-weight: 800;
			letter-spacing: -.5px;
		}

		.brand-subtitle {
			display: block;
			color: rgba(255, 255, 255, .64);
			font-size: 10px;
			letter-spacing: 2px;
			margin-top: 2px;
		}

		.nav-links {
			display: flex;
			align-items: center;
			gap: 30px;
			color: rgba(255, 255, 255, .83);
			font-size: 13px;
			font-weight: 600;
		}

		.nav-links a:hover {
			color: #56e2d2;
		}

		.nav-actions {
			display: flex;
			align-items: center;
			gap: 12px;
		}

		.btn {
			display: inline-flex;
			align-items: center;
			justify-content: center;
			gap: 9px;
			padding: 13px 21px;
			border-radius: 12px;
			border: 1px solid transparent;
			font-size: 13px;
			font-weight: 700;
			transition: .25s ease;
		}

		.btn:active {
			transform: scale(0.98);
		}

		.btn-primary {
			color: white;
			background: linear-gradient(135deg, #16bca9, #078f99);
			box-shadow: 0 9px 25px rgba(19, 184, 166, .23);
		}

		.btn-primary:hover {
			transform: translateY(-3px);
			box-shadow: 0 13px 30px rgba(19, 184, 166, .32);
		}

		.btn-outline {
			color: white;
			border-color: rgba(255, 255, 255, .35);
			background: rgba(255, 255, 255, .07);
		}

		.btn-outline:hover {
			background: rgba(255, 255, 255, .15);
		}

		.btn-white {
			color: var(--navy);
			background: white;
		}

		.btn-white:hover {
			transform: translateY(-3px);
			box-shadow: 0 10px 25px rgba(0, 0, 0, .15);
		}

		/* HERO */

		.hero {
			min-height: 690px;
			position: relative;
			display: flex;
			align-items: center;
			color: white;
			background: radial-gradient(circle at 8% 15%, rgba(19, 184, 166, .22), transparent 30%),
				linear-gradient(115deg, #06172e 0%, #0b294b 55%, #07566a 100%);
			overflow: hidden;
		}

		.hero::before {
			content: "";
			position: absolute;
			width: 600px;
			height: 600px;
			right: -260px;
			top: -300px;
			border: 1px solid rgba(255, 255, 255, .09);
			border-radius: 50%;
			box-shadow: 0 0 0 55px rgba(255, 255, 255, .025),
				0 0 0 110px rgba(255, 255, 255, .02);
		}

		.hero-grid {
			position: relative;
			z-index: 2;
			display: grid;
			grid-template-columns: .88fr 1.12fr;
			align-items: center;
			gap: 25px;
			padding-top: 100px;
			padding-bottom: 70px;
		}

		.hero-copy {
			max-width: 520px;
			animation: slideUp .8s ease both;
		}

		.eyebrow {
			display: inline-flex;
			align-items: center;
			gap: 9px;
			color: #72e7d9;
			background: rgba(19, 184, 166, .12);
			border: 1px solid rgba(19, 184, 166, .24);
			border-radius: 30px;
			padding: 9px 14px;
			font-size: 11px;
			font-weight: 800;
			letter-spacing: 1.4px;
			text-transform: uppercase;
			margin-bottom: 25px;
		}

		.eyebrow span {
			width: 7px;
			height: 7px;
			background: #45e1cd;
			border-radius: 50%;
			box-shadow: 0 0 12px #45e1cd;
		}

		.hero h1 {
			font-family: 'Manrope', sans-serif;
			font-size: clamp(38px, 5vw, 61px);
			line-height: 1.1;
			letter-spacing: -2.5px;
			font-weight: 800;
			margin-bottom: 23px;
		}

		.hero h1 .accent {
			color: #43d9c6;
		}

		.hero-description {
			color: rgba(255, 255, 255, .72);
			font-size: 15px;
			line-height: 1.9;
			max-width: 475px;
			margin-bottom: 30px;
		}

		.hero-buttons {
			display: flex;
			flex-wrap: wrap;
			gap: 12px;
		}

		.hero-note {
			display: flex;
			align-items: center;
			gap: 10px;
			color: rgba(255, 255, 255, .6);
			font-size: 11px;
			margin-top: 30px;
		}

		.hero-note i {
			color: #54dfcf;
			width: 17px;
		}

		.hero-visual {
			position: relative;
			min-width: 0;
			animation: fadeIn 1.1s ease both;
		}

		.hero-image-wrap {
			position: relative;
			overflow: hidden;
			border-radius: 28px;
			border: 1px solid rgba(255, 255, 255, .22);
			box-shadow: 0 30px 90px rgba(0, 0, 0, .32);
			transform: perspective(1000px) rotateY(-4deg);
		}

		.hero-image-wrap img {
			display: block;
			width: 100%;
			height: 440px;
			object-fit: cover;
			object-position: center;
		}

		.image-overlay {
			position: absolute;
			inset: 45% 0 0;
			background: linear-gradient(transparent, rgba(4, 24, 44, .58));
			pointer-events: none;
		}

		.floating-card {
			position: absolute;
			display: flex;
			align-items: center;
			gap: 12px;
			padding: 15px 18px;
			background: rgba(255, 255, 255, .95);
			color: var(--ink);
			border: 1px solid rgba(255, 255, 255, .8);
			border-radius: 17px;
			box-shadow: 0 15px 45px rgba(0, 0, 0, .18);
			animation: float 5s ease-in-out infinite;
		}

		.floating-card.one {
			left: -32px;
			bottom: 42px;
		}

		.floating-card.two {
			right: -22px;
			top: 35px;
			animation-delay: -2s;
		}

		.floating-icon {
			width: 42px;
			height: 42px;
			display: grid;
			place-items: center;
			border-radius: 13px;
			color: #07998d;
			background: #e4faf6;
		}

		.floating-icon i {
			width: 21px;
		}

		.floating-card strong {
			display: block;
			font-size: 12px;
		}

		.floating-card small {
			display: block;
			color: var(--muted);
			font-size: 10px;
			margin-top: 4px;
		}

		/* TRUST STRIP */

		.trust-strip {
			background: white;
			border-bottom: 1px solid var(--border);
		}

		.trust-inner {
			display: grid;
			grid-template-columns: repeat(3, 1fr);
			padding: 27px 0;
		}

		.trust-item {
			display: flex;
			justify-content: center;
			align-items: center;
			gap: 13px;
			border-right: 1px solid var(--border);
		}

		.trust-item:last-child {
			border: 0;
		}

		.trust-item i {
			color: var(--teal-dark);
			width: 24px;
			height: 24px;
		}

		.trust-item strong {
			display: block;
			font-size: 12px;
		}

		.trust-item small {
			display: block;
			color: var(--muted);
			font-size: 10px;
			margin-top: 3px;
		}

		/* SECTIONS */

		.section {
			padding: 90px 0;
		}

		.section-heading {
			max-width: 650px;
			text-align: center;
			margin: 0 auto 43px;
		}

		.section-label {
			color: var(--teal-dark);
			font-size: 11px;
			font-weight: 800;
			letter-spacing: 2px;
			text-transform: uppercase;
			margin-bottom: 12px;
		}

		.section-heading h2 {
			font-family: 'Manrope', sans-serif;
			font-size: clamp(27px, 3vw, 38px);
			letter-spacing: -1.3px;
			color: var(--navy);
			margin-bottom: 13px;
		}

		.section-heading p {
			color: var(--muted);
			line-height: 1.8;
			font-size: 14px;
		}

		.feature-grid {
			display: grid;
			grid-template-columns: repeat(3, 1fr);
			gap: 20px;
		}

		.feature-card {
			background: white;
			border: 1px solid var(--border);
			border-radius: var(--radius);
			padding: 29px;
			transition: .3s ease;
		}

		.feature-card:hover,
		.feature-card:focus-within {
			transform: translateY(-7px);
			box-shadow: var(--shadow);
			border-color: rgba(19, 184, 166, .35);
		}

		.feature-icon {
			width: 53px;
			height: 53px;
			display: grid;
			place-items: center;
			border-radius: 16px;
			color: #07998d;
			background: #e7faf7;
			margin-bottom: 22px;
		}

		.feature-icon i {
			width: 24px;
			height: 24px;
		}

		.feature-card h3 {
			font-size: 16px;
			color: var(--navy);
			margin-bottom: 10px;
		}

		.feature-card p {
			color: var(--muted);
			font-size: 12px;
			line-height: 1.8;
		}

		/* CTA */

		.cta {
			padding: 0 0 90px;
		}

		.cta-panel {
			position: relative;
			overflow: hidden;
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 25px;
			padding: 48px;
			color: white;
			border-radius: 27px;
			background: linear-gradient(115deg, #092342, #087f83);
		}

		.cta-panel::after {
			content: "";
			position: absolute;
			width: 280px;
			height: 280px;
			border: 45px solid rgba(255, 255, 255, .06);
			border-radius: 50%;
			right: 150px;
			top: -170px;
		}

		.cta-copy {
			position: relative;
			z-index: 1;
		}

		.cta-copy h2 {
			font-family: 'Manrope', sans-serif;
			font-size: 28px;
			margin-bottom: 10px;
		}

		.cta-copy p {
			color: rgba(255, 255, 255, .72);
			font-size: 13px;
			line-height: 1.7;
		}

		.cta-panel .btn {
			position: relative;
			z-index: 2;
			flex-shrink: 0;
		}

		/* FOOTER */

		footer {
			color: rgba(255, 255, 255, .7);
			background: #06172c;
			padding: 35px 0;
		}

		.footer-inner {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 20px;
		}

		.footer-inner p {
			font-size: 11px;
			line-height: 1.7;
		}

		.footer-links {
			display: flex;
			gap: 20px;
			font-size: 11px;
		}

		.footer-links a:hover {
			color: #50dfcf;
		}

		/* DASHBOARD */

		.dashboard-body {
			min-height: 100vh;
			background: #f3f7fb;
		}

		.dashboard-top {
			background: linear-gradient(110deg, #071b35, #0b405d);
			color: white;
			padding: 20px 0;
		}

		.dashboard-top-inner {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 20px;
		}

		.user-area {
			display: flex;
			align-items: center;
			gap: 13px;
		}

		.avatar {
			width: 43px;
			height: 43px;
			display: grid;
			place-items: center;
			border-radius: 50%;
			background: linear-gradient(135deg, #1bc7b2, #087e9d);
			color: white;
			font-weight: 800;
		}

		.user-area strong {
			display: block;
			font-size: 13px;
		}

		.user-area small {
			display: block;
			color: rgba(255, 255, 255, .62);
			font-size: 10px;
			margin-top: 3px;
		}

		.dashboard-main {
			padding: 45px 0 80px;
		}

		.welcome {
			display: flex;
			align-items: flex-end;
			justify-content: space-between;
			gap: 20px;
			margin-bottom: 30px;
		}

		.welcome h1 {
			font-family: 'Manrope', sans-serif;
			color: var(--navy);
			font-size: 30px;
			letter-spacing: -1px;
			margin-bottom: 7px;
		}

		.welcome p {
			color: var(--muted);
			font-size: 13px;
		}

		.module-grid {
			display: grid;
			grid-template-columns: repeat(3, 1fr);
			gap: 19px;
		}

		.module-card {
			position: relative;
			display: block;
			min-height: 180px;
			padding: 25px;
			border-radius: 20px;
			background: white;
			border: 1px solid var(--border);
			transition: .3s ease;
		}

		.module-card:hover,
		.module-card:focus-visible {
			transform: translateY(-5px);
			border-color: rgba(19, 184, 166, .5);
			box-shadow: var(--shadow);
		}

		.module-card .feature-icon {
			margin-bottom: 18px;
		}

		.module-card h3 {
			font-size: 15px;
			margin-bottom: 7px;
			color: var(--navy);
		}

		.module-card p {
			font-size: 11px;
			line-height: 1.6;
			color: var(--muted);
		}

		.module-arrow {
			position: absolute;
			right: 22px;
			bottom: 22px;
			color: var(--teal-dark);
		}

		.empty-state {
			background: white;
			padding: 35px;
			border: 1px solid var(--border);
			border-radius: 20px;
			color: var(--muted);
			text-align: center;
		}

		.logout-form {
			display: inline;
		}

		.logout-button {
			color: white;
			border: 1px solid rgba(255, 255, 255, .3);
			border-radius: 10px;
			background: rgba(255, 255, 255, .08);
			padding: 11px 15px;
			font-size: 12px;
			font-weight: 700;
			transition: .2s ease;
		}

		.logout-button:hover {
			background: rgba(255, 255, 255, .17);
		}

		.logout-button:active {
			transform: scale(0.98);
		}

		/* ANIMATIONS */

		@keyframes slideUp {
			from {
				opacity: 0;
				transform: translateY(25px);
			}

			to {
				opacity: 1;
				transform: translateY(0);
			}
		}

		@keyframes fadeIn {
			from {
				opacity: 0;
			}

			to {
				opacity: 1;
			}
		}

		@keyframes float {
			0%,
			100% {
				transform: translateY(0);
			}

			50% {
				transform: translateY(-9px);
			}
		}

		/* RESPONSIVE */

		@media (max-width: 950px) {
			.hero-grid {
				grid-template-columns: 1fr;
				padding-top: 130px;
			}

			.hero-copy {
				max-width: 700px;
			}

			.hero-visual {
				max-width: 720px;
				margin: 25px auto 0;
				width: 100%;
			}

			.hero-image-wrap {
				transform: none;
			}

			.feature-grid,
			.module-grid {
				grid-template-columns: repeat(2, 1fr);
			}

			.nav-links {
				gap: 15px;
			}
		}

		@media (max-width: 650px) {
			.container {
				width: min(100% - 30px, 1180px);
			}

			.topbar {
				padding: 15px 0;
			}

			.nav-links {
				display: none;
			}

			.brand-name {
				font-size: 16px;
			}

			.brand-icon {
				width: 40px;
				height: 40px;
			}

			.nav-actions .btn {
				padding: 10px 13px;
				font-size: 11px;
			}

			.hero {
				min-height: auto;
			}

			.hero-grid {
				padding-top: 115px;
				padding-bottom: 55px;
			}

			.hero h1 {
				font-size: 40px;
				letter-spacing: -1.8px;
			}

			.hero-description {
				font-size: 13px;
			}

			.hero-image-wrap img {
				height: 280px;
			}

			.floating-card {
				padding: 10px;
				gap: 8px;
			}

			.floating-card.one {
				left: -5px;
				bottom: 15px;
			}

			.floating-card.two {
				right: -5px;
				top: 10px;
			}

			.floating-icon {
				width: 34px;
				height: 34px;
			}

			.floating-card strong {
				font-size: 10px;
			}

			.floating-card small {
				font-size: 8px;
			}

			.trust-inner {
				grid-template-columns: 1fr;
				gap: 20px;
				padding: 25px 0;
			}

			.trust-item {
				justify-content: flex-start;
				border: 0;
			}

			.section {
				padding: 65px 0;
			}

			.feature-grid,
			.module-grid {
				grid-template-columns: 1fr;
			}

			.feature-card {
				padding: 23px;
			}

			.cta-panel {
				padding: 30px 23px;
				align-items: flex-start;
				flex-direction: column;
			}

			.cta-copy h2 {
				font-size: 23px;
			}

			.footer-inner {
				align-items: flex-start;
				flex-direction: column;
			}

			.dashboard-top-inner {
				align-items: flex-start;
				flex-direction: column;
			}

			.welcome {
				align-items: flex-start;
				flex-direction: column;
			}

			.welcome h1 {
				font-size: 25px;
			}
		}

		@media (prefers-reduced-motion: reduce) {
			*,
			*::before,
			*::after {
				scroll-behavior: auto !important;
				animation-duration: .01ms !important;
				transition-duration: .01ms !important;
			}
		}
	</style>
</head>

<body>

	<?php if (!$isLoggedIn): ?>

		<!-- PUBLIC LANDING PAGE -->

		<header class="topbar">
			<div class="container nav-inner">

				<a href="<?= h($base) ?>/" class="brand">
					<div class="brand-icon" aria-hidden="true">
						<i data-lucide="heart-pulse"></i>
					</div>

					<div>
						<div class="brand-name">HPMRMS</div>
						<span class="brand-subtitle">HEALTHCARE MANAGEMENT</span>
					</div>
				</a>

				<nav class="nav-links" aria-label="Primary navigation">
					<a href="#home">Home</a>
					<a href="#features">Features</a>
					<a href="#about">About</a>
				</nav>

				<div class="nav-actions">
					<a href="<?= h($loginUrl) ?>" class="btn btn-primary">
						Sign In
						<i data-lucide="arrow-up-right" width="16" aria-hidden="true"></i>
					</a>
				</div>

			</div>
		</header>

		<main>

			<section class="hero" id="home">

				<div class="container hero-grid">

					<div class="hero-copy">

						<div class="eyebrow">
							<span aria-hidden="true"></span>
							SMARTER HEALTHCARE MANAGEMENT
						</div>

						<h1>
							Better Care.<br>
							Smarter <span class="accent">Healthcare.</span>
						</h1>

						<p class="hero-description">
							A modern Hospital Patient and Medical Record
							Management System designed to organize hospital
							operations, support healthcare professionals,
							and improve patient information management.
						</p>

						<div class="hero-buttons">

							<a href="<?= h($loginUrl) ?>" class="btn btn-primary">
								Access Your Workspace
								<i data-lucide="arrow-right" width="17" aria-hidden="true"></i>
							</a>

							<a href="#features" class="btn btn-outline">
								Explore Features
							</a>

						</div>

						<div class="hero-note">
							<i data-lucide="shield-check" aria-hidden="true"></i>
							Role-based access &middot; Organized records &middot; Unified workflow
						</div>

					</div>

					<div class="hero-visual">

						<div class="hero-image-wrap">

							<img src="<?= h($heroImage) ?>" alt="Healthcare professionals in a modern hospital"
								onerror="this.style.display='none';">

							<div class="image-overlay"></div>

						</div>

						<div class="floating-card one">
							<div class="floating-icon" aria-hidden="true">
								<i data-lucide="heart-pulse"></i>
							</div>
							<div>
								<strong>Patient-centered care</strong>
								<small>Organized healthcare workflows</small>
							</div>
						</div>

						<div class="floating-card two">
							<div class="floating-icon" aria-hidden="true">
								<i data-lucide="shield-check"></i>
							</div>
							<div>
								<strong>Secure access</strong>
								<small>Role-based system access</small>
							</div>
						</div>

					</div>

				</div>

			</section>

			<section class="trust-strip" aria-label="Core capabilities">
				<div class="container trust-inner">

					<div class="trust-item">
						<i data-lucide="users" aria-hidden="true"></i>
						<div>
							<strong>Patient Management</strong>
							<small>Organized patient information</small>
						</div>
					</div>

					<div class="trust-item">
						<i data-lucide="calendar-check" aria-hidden="true"></i>
						<div>
							<strong>Appointment Management</strong>
							<small>Coordinated hospital schedules</small>
						</div>
					</div>

					<div class="trust-item">
						<i data-lucide="lock-keyhole" aria-hidden="true"></i>
						<div>
							<strong>Role-based Access</strong>
							<small>Access based on user responsibilities</small>
						</div>
					</div>

				</div>
			</section>

			<section class="section" id="features">

				<div class="container">

					<div class="section-heading">
						<div class="section-label">SYSTEM CAPABILITIES</div>

						<h2>Everything organized in one place</h2>

						<p>
							A unified platform for managing essential hospital
							activities and supporting coordinated healthcare
							operations.
						</p>
					</div>

					<div class="feature-grid">

						<article class="feature-card">
							<div class="feature-icon" aria-hidden="true">
								<i data-lucide="users"></i>
							</div>
							<h3>Patient Records</h3>
							<p>
								Manage patient registration, demographic
								information, and organized patient records.
							</p>
						</article>

						<article class="feature-card">
							<div class="feature-icon" aria-hidden="true">
								<i data-lucide="calendar-days"></i>
							</div>
							<h3>Appointments</h3>
							<p>
								Organize appointments and support coordinated
								scheduling between patients and healthcare staff.
							</p>
						</article>

						<article class="feature-card">
							<div class="feature-icon" aria-hidden="true">
								<i data-lucide="stethoscope"></i>
							</div>
							<h3>Clinical Management</h3>
							<p>
								Support treatment documentation and clinical
								workflows for authorized healthcare professionals.
							</p>
						</article>

						<article class="feature-card">
							<div class="feature-icon" aria-hidden="true">
								<i data-lucide="pill"></i>
							</div>
							<h3>Prescription Management</h3>
							<p>
								Organize prescription information and medication
								records within the system.
							</p>
						</article>

						<article class="feature-card">
							<div class="feature-icon" aria-hidden="true">
								<i data-lucide="bed-double"></i>
							</div>
							<h3>Rooms &amp; Admissions</h3>
							<p>
								Manage room information and patient admission
								workflows.
							</p>
						</article>

						<article class="feature-card">
							<div class="feature-icon" aria-hidden="true">
								<i data-lucide="shield-check"></i>
							</div>
							<h3>Access Management</h3>
							<p>
								Organize system access according to assigned
								user roles and responsibilities.
							</p>
						</article>

					</div>

				</div>

			</section>

			<section class="cta" id="about">
				<div class="container">

					<div class="cta-panel">

						<div class="cta-copy">
							<h2>One system. Better coordination.</h2>
							<p>
								Access the HPMRMS workspace and manage your
								assigned hospital responsibilities.
							</p>
						</div>

						<a href="<?= h($loginUrl) ?>" class="btn btn-white">
							Sign In to HPMRMS
							<i data-lucide="arrow-right" width="17" aria-hidden="true"></i>
						</a>

					</div>

				</div>
			</section>

		</main>

		<footer>
			<div class="container footer-inner">

				<p>
					<strong>HPMRMS</strong><br>
					Hospital Patient and Medical Record Management System
					<br>
					&copy; <?= date('Y') ?> HPMRMS. All rights reserved.
				</p>

				<div class="footer-links">
					<a href="#home">Home</a>
					<a href="#features">Features</a>
					<a href="<?= h($loginUrl) ?>">Sign In</a>
				</div>

			</div>
		</footer>

	<?php else: ?>

		<!-- AUTHENTICATED DASHBOARD -->

		<div class="dashboard-body">

			<header class="dashboard-top">
				<div class="container dashboard-top-inner">

					<a href="<?= h($base) ?>/" class="brand">
						<div class="brand-icon" aria-hidden="true">
							<i data-lucide="heart-pulse"></i>
						</div>

						<div>
							<div class="brand-name">HPMRMS</div>
							<span class="brand-subtitle">MANAGEMENT WORKSPACE</span>
						</div>
					</a>

					<div class="user-area">

						<div class="avatar" aria-hidden="true">
		<?= h($avatarInitial) ?>
						</div>

						<div>
							<strong><?= h($displayName) ?></strong>
							<small><?= h($roleText) ?></small>
						</div>

						<form class="logout-form" method="POST" action="<?= h($logoutUrl) ?>">

							<input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

							<button class="logout-button" type="submit">
								<i data-lucide="log-out" width="14" style="vertical-align:middle" aria-hidden="true"></i>
								Sign Out
							</button>

						</form>

					</div>

				</div>
			</header>

			<main class="dashboard-main">

				<div class="container">

					<div class="welcome">

						<div>
							<div class="section-label">YOUR WORKSPACE</div>

							<h1>
								Welcome back, <?= h($displayName) ?>
							</h1>

							<p>
								Access the modules available for your assigned
								hospital responsibilities.
							</p>
						</div>

						<div>
							<span class="eyebrow" style="color:#078f83;background:#e5faf6;border-color:#c7eee8">
								<span style="background:#13b8a6" aria-hidden="true"></span>
								AUTHENTICATED SESSION
							</span>
						</div>

					</div>

		<?php if (function_exists('render_flash')): ?>
			<?php render_flash(); ?>
		<?php endif; ?>

		<?php if (!empty($navItems)): ?>

			<div class="module-grid">

			<?php foreach ($navItems as $item): ?>

				<a class="module-card" href="<?= h($base . $item['url']) ?>">

					<div class="feature-icon" aria-hidden="true">
						<i data-lucide="<?= h($item['icon']) ?>"></i>
					</div>

					<h3><?= h($item['title']) ?></h3>

					<p><?= h($item['description']) ?></p>

					<i class="module-arrow" data-lucide="arrow-up-right" width="18" aria-hidden="true"></i>

				</a>

			<?php endforeach; ?>

			</div>

		<?php else: ?>

			<div class="empty-state">
				<i data-lucide="lock" width="30" style="margin-bottom:15px" aria-hidden="true"></i>

				<h3 style="color:#14243a;margin-bottom:8px">
					No modules assigned
				</h3>

				<p>
					Your account currently has no visible modules.
					Contact the system administrator.
				</p>
			</div>

		<?php endif; ?>

				</div>

			</main>

			<footer>
				<div class="container footer-inner">
					<p>
						<strong>HPMRMS</strong><br>
						Hospital Patient and Medical Record Management System
						<br>
						&copy; <?= date('Y') ?> HPMRMS
					</p>

					<p>Secure &middot; Organized &middot; Role-based</p>
				</div>
			</footer>

		</div>

	<?php endif; ?>

	<script>
		if (window.lucide && typeof window.lucide.createIcons === 'function') {
			window.lucide.createIcons();
		}
	</script>

</body>

</html>
