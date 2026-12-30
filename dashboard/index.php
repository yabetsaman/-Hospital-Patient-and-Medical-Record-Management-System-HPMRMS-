<?php
require_once __DIR__ . '/../database.php';

require_login();

$user = current_user();

$rawRole = (string) ($user['role_code'] ?? $user['role'] ?? '');

$roleCode = function_exists('normalize_role_code')
	? normalize_role_code($rawRole)
	: strtoupper(trim($rawRole));

$isAdmin = $roleCode === normalize_role_code(ROLE_ADMIN);
$isStaff = $roleCode === normalize_role_code(ROLE_STAFF);
$isDoctor = $roleCode === normalize_role_code(ROLE_DOCTOR);

$doctorId = $isDoctor ? (int) ($user['linked_doctor_id'] ?? 0) : 0;
$doctorUnlinked = $isDoctor && !$doctorId;

/*
 * A doctor without a linked profile must not receive global
 * appointment information. -1 ensures an empty doctor-specific result.
 */
$doctorScope = $isDoctor ? ($doctorId ?: -1) : null;

$stats = simple_stats();

$todayApptCounts = dashboard_appointments_today_status_counts($doctorScope);
$todayAppts = dashboard_appointments_today($doctorScope, 10);
$upcoming7 = dashboard_appointments_upcoming_count($doctorScope, 7);

$roomOcc = ($isAdmin || $isStaff) ? rooms_occupancy_counts() : null;
$openAdmissions = ($isAdmin || $isStaff) ? admissions_open_list(8) : [];

$docTreatments = ($isDoctor && $doctorId)
	? doctor_recent_treatments($doctorId, 8)
	: [];

function dashboard_h($value): string
{
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function dashboard_status_class($status): string
{
	switch (strtolower((string) $status)) {
		case 'completed':
			return 'status-completed';
		case 'cancelled':
			return 'status-cancelled';
		case 'no_show':
			return 'status-no-show';
		case 'checked_in':
			return 'status-checked-in';
		case 'in_consultation':
			return 'status-consultation';
		default:
			return 'status-scheduled';
	}
}

$displayName = $user['full_name']
	?? $user['name']
	?? $user['username']
	?? 'User';

$roleName = ucwords(str_replace('_', ' ', strtolower($roleCode)));

$scheduledCount = (int) ($todayApptCounts['scheduled'] ?? 0);
$completedCount = (int) ($todayApptCounts['completed'] ?? 0);
$cancelledCount = (int) ($todayApptCounts['cancelled'] ?? 0);

$todayTotal = $scheduledCount + $completedCount + $cancelledCount;

$scheduledPercent = $todayTotal > 0
	? round(($scheduledCount / $todayTotal) * 100)
	: 0;

$completedPercent = $todayTotal > 0
	? round(($completedCount / $todayTotal) * 100)
	: 0;

$cancelledPercent = $todayTotal > 0
	? round(($cancelledCount / $todayTotal) * 100)
	: 0;

$todayDate = date('l, d F Y');

?>
<!DOCTYPE html>
<html lang="en">

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">

	<title>Dashboard | HPMRMS</title>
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
			--navy-2: #102d4c;
			--navy-3: #183e5e;
			--teal: #13b8a6;
			--teal-dark: #078f83;
			--teal-light: #e8faf7;
			--ink: #172b43;
			--muted: #7b8ba0;
			--background: #f3f7fb;
			--surface: #ffffff;
			--border: #e7edf4;
			--blue: #2878d0;
			--purple: #7954c8;
			--orange: #d58b28;
			--red: #bd3e4c;
			--green: #07835b;
			--shadow: 0 8px 28px rgba(15, 38, 65, .055);
			--shadow-hover: 0 16px 38px rgba(15, 38, 65, .10);
			--radius: 18px;
		}

		* {
			box-sizing: border-box;
		}

		html {
			scroll-behavior: smooth;
		}

		body {
			margin: 0;
			font-family: 'DM Sans', sans-serif;
			color: var(--ink);
			background: var(--background);
		}

		button,
		a,
		input,
		textarea {
			font: inherit;
		}

		a {
			text-decoration: none;
		}

		button {
			cursor: pointer;
		}

		button:focus-visible,
		a:focus-visible,
		textarea:focus-visible {
			outline: 3px solid rgba(19, 184, 166, .35);
			outline-offset: 3px;
		}

		/* Main layout */

		.dashboard-content {
			margin-left: 256px;
			min-height: 100vh;
			padding: 30px;
			transition: .25s ease;
		}

		.content-inner {
			width: 100%;
			max-width: 1500px;
			margin: 0 auto;
		}

		/* Page header */

		.page-header {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 20px;
			margin-bottom: 25px;
		}

		.header-label {
			display: flex;
			align-items: center;
			gap: 7px;
			color: var(--teal-dark);
			font-size: 10px;
			font-weight: 800;
			text-transform: uppercase;
			letter-spacing: 1.8px;
			margin-bottom: 8px;
		}

		.header-label::before {
			content: "";
			width: 7px;
			height: 7px;
			border-radius: 50%;
			background: var(--teal);
			box-shadow: 0 0 0 4px rgba(19, 184, 166, .12);
		}

		.page-header h1 {
			margin: 0;
			font-family: 'Manrope', sans-serif;
			color: var(--navy);
			font-size: 29px;
			font-weight: 800;
			letter-spacing: -1.2px;
		}

		.page-header p {
			color: var(--muted);
			font-size: 12px;
			margin: 8px 0 0;
		}

		.header-actions {
			display: flex;
			flex-wrap: wrap;
			gap: 9px;
		}

		.action-btn {
			display: inline-flex;
			align-items: center;
			justify-content: center;
			gap: 8px;
			padding: 11px 15px;
			border: 1px solid transparent;
			border-radius: 11px;
			font-size: 11px;
			font-weight: 700;
			transition: .2s ease;
		}

		.action-btn:hover {
			transform: translateY(-2px);
		}

		.action-btn i {
			width: 15px;
			height: 15px;
		}

		.action-primary {
			color: white;
			background: linear-gradient(135deg, #13b8a6, #078f83);
			box-shadow: 0 6px 16px rgba(19, 184, 166, .18);
		}

		.action-primary:hover {
			box-shadow: 0 9px 20px rgba(19, 184, 166, .25);
		}

		.action-secondary {
			color: var(--navy);
			background: white;
			border-color: var(--border);
		}

		.action-secondary:hover {
			border-color: #b9e9e2;
			background: #f8fdfc;
		}

		/* Welcome banner */

		.welcome-card {
			position: relative;
			overflow: hidden;
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 20px;
			min-height: 170px;
			padding: 29px 32px;
			margin-bottom: 27px;
			border-radius: 21px;
			color: white;
			background:
				radial-gradient(circle at 82% 15%, rgba(33, 208, 187, .22), transparent 25%),
				radial-gradient(circle at 65% 120%, rgba(38, 116, 159, .32), transparent 35%),
				linear-gradient(110deg, #071b35 0%, #104563 100%);
			box-shadow: 0 15px 38px rgba(7, 27, 53, .13);
		}

		.welcome-card::before,
		.welcome-card::after {
			content: "";
			position: absolute;
			border: 1px solid rgba(255, 255, 255, .09);
			border-radius: 50%;
			pointer-events: none;
		}

		.welcome-card::before {
			width: 260px;
			height: 260px;
			right: 90px;
			top: -160px;
		}

		.welcome-card::after {
			width: 190px;
			height: 190px;
			right: -35px;
			bottom: -130px;
		}

		.welcome-text {
			position: relative;
			z-index: 1;
		}

		.welcome-text span {
			display: inline-flex;
			align-items: center;
			gap: 7px;
			color: #62e4d5;
			font-size: 10px;
			font-weight: 800;
			letter-spacing: 1.7px;
			text-transform: uppercase;
			margin-bottom: 10px;
		}

		.welcome-text h2 {
			font-family: 'Manrope', sans-serif;
			font-size: 25px;
			margin: 0 0 8px;
			letter-spacing: -.8px;
		}

		.welcome-text p {
			color: rgba(255, 255, 255, .72);
			font-size: 12px;
			margin: 0;
			line-height: 1.7;
		}

		.welcome-date {
			display: inline-flex;
			align-items: center;
			gap: 7px;
			margin-top: 15px;
			color: rgba(255, 255, 255, .8);
			font-size: 10px;
			font-weight: 600;
		}

		.welcome-date i {
			width: 13px;
			height: 13px;
			color: #62e4d5;
		}

		.welcome-symbol {
			position: relative;
			z-index: 1;
			width: 75px;
			height: 75px;
			flex-shrink: 0;
			display: grid;
			place-items: center;
			border: 1px solid rgba(255, 255, 255, .2);
			border-radius: 22px;
			background: rgba(255, 255, 255, .09);
			backdrop-filter: blur(10px);
		}

		.welcome-symbol i {
			width: 37px;
			height: 37px;
			color: #6be5d6;
		}

		/* Warning */

		.warning-box {
			display: flex;
			align-items: flex-start;
			gap: 12px;
			padding: 15px 17px;
			margin-bottom: 22px;
			border: 1px solid #f3d58a;
			border-radius: 13px;
			color: #805b0b;
			background: #fff9e9;
			font-size: 12px;
			line-height: 1.7;
		}

		.warning-box i {
			width: 19px;
			flex-shrink: 0;
		}

		/* Section headings */

		.section-title {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			margin-bottom: 15px;
		}

		.section-title h2 {
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 16px;
			font-weight: 800;
			margin: 0;
		}

		.section-title span {
			color: var(--muted);
			font-size: 10px;
		}

		/* Statistics cards */

		.stats-grid {
			display: grid;
			grid-template-columns: repeat(4, minmax(0, 1fr));
			gap: 15px;
			margin-bottom: 27px;
		}

		.stat-card {
			position: relative;
			overflow: hidden;
			min-width: 0;
			padding: 19px;
			border: 1px solid var(--border);
			border-radius: var(--radius);
			background: white;
			box-shadow: var(--shadow);
			transition: .25s ease;
		}

		.stat-card:hover {
			transform: translateY(-4px);
			box-shadow: var(--shadow-hover);
		}

		.stat-card::after {
			content: "";
			position: absolute;
			width: 90px;
			height: 90px;
			right: -40px;
			bottom: -50px;
			border-radius: 50%;
			background: rgba(19, 184, 166, .035);
		}

		.stat-top {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 10px;
			margin-bottom: 16px;
		}

		.stat-icon {
			width: 42px;
			height: 42px;
			display: grid;
			place-items: center;
			border-radius: 13px;
		}

		.stat-icon i {
			width: 20px;
			height: 20px;
		}

		.icon-blue {
			color: #2878d0;
			background: #eaf3ff;
		}

		.icon-teal {
			color: #078f83;
			background: #e5faf6;
		}

		.icon-purple {
			color: #7954c8;
			background: #f1ebff;
		}

		.icon-orange {
			color: #d58b28;
			background: #fff4e5;
		}

		.stat-caption {
			color: var(--muted);
			font-size: 10px;
			font-weight: 700;
			text-align: right;
		}

		.stat-number {
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 29px;
			font-weight: 800;
			letter-spacing: -1px;
		}

		.stat-foot {
			color: var(--muted);
			font-size: 10px;
			margin-top: 5px;
		}

		/* Status pills */

		.status-summary {
			display: flex;
			flex-wrap: wrap;
			gap: 6px;
			margin-top: 12px;
		}

		.status-pill {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			padding: 6px 8px;
			border: 1px solid var(--border);
			border-radius: 8px;
			font-size: 9px;
			font-weight: 600;
		}

		.status-pill strong {
			font-size: 10px;
		}

		.status-pill.scheduled {
			color: #52657c;
			background: #f4f7fa;
		}

		.status-pill.completed,
		.status-pill.available {
			color: #087d57;
			border-color: #c5eddd;
			background: #eafaf3;
		}

		.status-pill.cancelled {
			color: #bd3e4c;
			border-color: #f5d2d6;
			background: #fff0f1;
		}

		.status-pill.occupied {
			color: #a36a0c;
			border-color: #f3dfb6;
			background: #fff8e9;
		}

		/* Analytics section */

		.analytics-grid {
			display: grid;
			grid-template-columns: minmax(0, 1.35fr) minmax(240px, .65fr);
			gap: 17px;
			margin-bottom: 27px;
		}

		.analytics-card {
			min-width: 0;
			padding: 20px;
			border: 1px solid var(--border);
			border-radius: var(--radius);
			background: white;
			box-shadow: var(--shadow);
		}

		.analytics-heading {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			margin-bottom: 20px;
		}

		.analytics-heading h3 {
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 13px;
			font-weight: 800;
			margin: 0;
		}

		.analytics-heading p {
			color: var(--muted);
			font-size: 10px;
			margin: 5px 0 0;
		}

		.analytics-tag {
			padding: 6px 9px;
			border-radius: 8px;
			color: var(--teal-dark);
			background: var(--teal-light);
			font-size: 9px;
			font-weight: 800;
		}

		.chart-total {
			display: flex;
			align-items: baseline;
			gap: 7px;
			margin-bottom: 17px;
		}

		.chart-total strong {
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 27px;
			font-weight: 800;
		}

		.chart-total span {
			color: var(--muted);
			font-size: 10px;
		}

		.chart-bar {
			display: flex;
			overflow: hidden;
			width: 100%;
			height: 13px;
			border-radius: 20px;
			background: #edf1f5;
		}

		.chart-segment {
			height: 100%;
			transition: width .35s ease;
		}

		.chart-segment.scheduled {
			background: #8b9bad;
		}

		.chart-segment.completed {
			background: #13b88f;
		}

		.chart-segment.cancelled {
			background: #e46d7a;
		}

		.chart-legend {
			display: grid;
			grid-template-columns: repeat(3, minmax(0, 1fr));
			gap: 12px;
			margin-top: 19px;
		}

		.legend-item {
			min-width: 0;
		}

		.legend-label {
			display: flex;
			align-items: center;
			gap: 6px;
			color: var(--muted);
			font-size: 9px;
			margin-bottom: 6px;
		}

		.legend-dot {
			width: 7px;
			height: 7px;
			flex-shrink: 0;
			border-radius: 50%;
		}

		.legend-dot.scheduled {
			background: #8b9bad;
		}

		.legend-dot.completed {
			background: #13b88f;
		}

		.legend-dot.cancelled {
			background: #e46d7a;
		}

		.legend-item strong {
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 17px;
			font-weight: 800;
		}

		.upcoming-card {
			position: relative;
			overflow: hidden;
			color: white;
			background: linear-gradient(135deg, #102d4c, #0c6b73);
			border-color: transparent;
		}

		.upcoming-card::after {
			content: "";
			position: absolute;
			width: 150px;
			height: 150px;
			right: -55px;
			bottom: -85px;
			border: 22px solid rgba(255, 255, 255, .07);
			border-radius: 50%;
		}

		.upcoming-card .analytics-heading h3,
		.upcoming-card .analytics-heading p {
			color: white;
		}

		.upcoming-card .analytics-heading p {
			opacity: .7;
		}

		.upcoming-number {
			position: relative;
			z-index: 1;
			font-family: 'Manrope', sans-serif;
			font-size: 43px;
			font-weight: 800;
			letter-spacing: -2px;
			line-height: 1.2;
		}

		.upcoming-description {
			position: relative;
			z-index: 1;
			color: rgba(255, 255, 255, .75);
			font-size: 10px;
			margin-top: 5px;
		}

		.upcoming-icon {
			position: absolute;
			right: 20px;
			bottom: 18px;
			width: 48px;
			height: 48px;
			display: grid;
			place-items: center;
			border: 1px solid rgba(255, 255, 255, .17);
			border-radius: 14px;
			color: #8cf0df;
			background: rgba(255, 255, 255, .08);
		}

		.upcoming-icon i {
			width: 23px;
			height: 23px;
		}

		/* Main panels */

		.panels-grid {
			display: grid;
			grid-template-columns: minmax(0, 1.35fr) minmax(290px, .85fr);
			gap: 19px;
			align-items: start;
		}

		.panel {
			min-width: 0;
			overflow: hidden;
			margin-bottom: 19px;
			border: 1px solid var(--border);
			border-radius: var(--radius);
			background: white;
			box-shadow: var(--shadow);
		}

		.panel-header {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			padding: 18px 19px;
			border-bottom: 1px solid var(--border);
		}

		.panel-heading {
			display: flex;
			align-items: center;
			gap: 10px;
		}

		.panel-icon {
			width: 37px;
			height: 37px;
			flex-shrink: 0;
			display: grid;
			place-items: center;
			border-radius: 11px;
			color: var(--teal-dark);
			background: #e8faf7;
		}

		.panel-icon i {
			width: 18px;
			height: 18px;
		}

		.panel-header h3 {
			color: var(--navy);
			font-size: 12px;
			font-weight: 800;
			margin: 0;
		}

		.panel-header p {
			color: var(--muted);
			font-size: 10px;
			margin: 4px 0 0;
		}

		.view-link {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			flex-shrink: 0;
			color: var(--teal-dark);
			font-size: 10px;
			font-weight: 800;
		}

		.view-link:hover {
			color: var(--navy);
		}

		.view-link i {
			width: 13px;
			height: 13px;
		}

		/* Tables */

		.table-wrap {
			width: 100%;
			overflow-x: auto;
		}

		table {
			width: 100%;
			border-collapse: collapse;
			white-space: nowrap;
			font-size: 10px;
		}

		thead {
			background: #f7f9fc;
		}

		th {
			padding: 12px 14px;
			color: #718096;
			text-align: left;
			font-size: 9px;
			text-transform: uppercase;
			letter-spacing: .65px;
			font-weight: 800;
		}

		td {
			padding: 13px 14px;
			color: #40536b;
			border-top: 1px solid #edf1f5;
		}

		tbody tr {
			transition: background .2s ease;
		}

		tbody tr:hover {
			background: #f8fbfd;
		}

		.patient-name {
			color: var(--navy);
			font-weight: 700;
		}

		.time-cell {
			color: var(--navy);
			font-weight: 800;
		}

		.status-badge {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			padding: 6px 9px;
			border: 1px solid;
			border-radius: 20px;
			font-size: 9px;
			font-weight: 800;
		}

		.status-badge::before {
			content: "";
			width: 6px;
			height: 6px;
			flex-shrink: 0;
			border-radius: 50%;
			background: currentColor;
		}

		.status-scheduled {
			color: #64748b;
			border-color: #dce4ec;
			background: #f5f7fa;
		}

		.status-completed {
			color: #07835b;
			border-color: #c5eddd;
			background: #eafaf3;
		}

		.status-cancelled {
			color: #c13e4d;
			border-color: #f4d1d5;
			background: #fff0f1;
		}

		.status-no-show {
			color: #a36a0c;
			border-color: #f3dfb6;
			background: #fff8e9;
		}

		.status-checked-in {
			color: #2878d0;
			border-color: #cce0f8;
			background: #edf5ff;
		}

		.status-consultation {
			color: #7954c8;
			border-color: #ded3f6;
			background: #f5f0ff;
		}

		/* Quick actions */

		.quick-actions {
			display: flex;
			flex-wrap: wrap;
			gap: 5px;
		}

		.quick-btn {
			display: inline-flex;
			align-items: center;
			gap: 4px;
			padding: 7px 8px;
			border: 1px solid;
			border-radius: 7px;
			font-size: 9px;
			font-weight: 700;
			transition: .2s ease;
		}

		.quick-btn:hover {
			transform: translateY(-1px);
			filter: brightness(.97);
		}

		.quick-btn:disabled {
			opacity: .5;
			cursor: wait;
		}

		.quick-complete {
			color: #087d57;
			border-color: #c5eddd;
			background: #eafaf3;
		}

		.quick-schedule {
			color: #a36a0c;
			border-color: #f3dfb6;
			background: #fff8e9;
		}

		.quick-cancel {
			color: #bd3e4c;
			border-color: #f5d2d6;
			background: #fff0f1;
		}

		/* Empty state */

		.empty-state {
			padding: 32px 18px;
			text-align: center;
			color: var(--muted);
		}

		.empty-state i {
			width: 29px;
			height: 29px;
			color: #a7b6c8;
			margin-bottom: 11px;
		}

		.empty-state strong {
			display: block;
			color: var(--navy);
			font-size: 11px;
			margin-bottom: 5px;
		}

		.empty-state p {
			margin: 0;
			font-size: 10px;
		}

		/* Cancel modal */

		.modal-overlay {
			position: fixed;
			inset: 0;
			z-index: 10000;
			display: flex;
			align-items: center;
			justify-content: center;
			padding: 20px;
			background: rgba(5, 19, 37, .58);
			backdrop-filter: blur(4px);
		}

		.modal-overlay.hidden {
			display: none !important;
		}

		.cancel-modal {
			width: 100%;
			max-width: 430px;
			padding: 25px;
			border: 1px solid rgba(255, 255, 255, .5);
			border-radius: 19px;
			background: white;
			box-shadow: 0 25px 70px rgba(0, 0, 0, .2);
			animation: modalIn .2s ease;
		}

		@keyframes modalIn {
			from {
				opacity: 0;
				transform: translateY(10px) scale(.98);
			}

			to {
				opacity: 1;
				transform: translateY(0) scale(1);
			}
		}

		.modal-icon {
			width: 44px;
			height: 44px;
			display: grid;
			place-items: center;
			margin-bottom: 15px;
			border-radius: 13px;
			color: #bd3e4c;
			background: #fff0f1;
		}

		.modal-icon i {
			width: 22px;
			height: 22px;
		}

		.cancel-modal h3 {
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 17px;
			margin: 0 0 7px;
		}

		.cancel-modal p {
			color: var(--muted);
			font-size: 11px;
			line-height: 1.7;
			margin: 0 0 16px;
		}

		.cancel-modal label {
			display: block;
			color: var(--ink);
			font-size: 10px;
			font-weight: 800;
			margin-bottom: 7px;
		}

		.cancel-modal textarea {
			width: 100%;
			min-height: 95px;
			resize: vertical;
			padding: 12px;
			border: 1px solid var(--border);
			border-radius: 10px;
			outline: none;
			color: var(--ink);
			background: #fbfcfe;
			font-size: 11px;
			line-height: 1.6;
		}

		.cancel-modal textarea:focus {
			border-color: var(--teal);
			box-shadow: 0 0 0 3px rgba(19, 184, 166, .10);
		}

		.modal-actions {
			display: flex;
			justify-content: flex-end;
			gap: 9px;
			margin-top: 17px;
		}

		.modal-btn {
			padding: 10px 15px;
			border: 1px solid var(--border);
			border-radius: 9px;
			font-size: 10px;
			font-weight: 800;
		}

		.modal-btn-secondary {
			color: var(--ink);
			background: white;
		}

		.modal-btn-danger {
			color: white;
			border-color: #bd3e4c;
			background: #bd3e4c;
		}

		.modal-btn:disabled {
			opacity: .6;
			cursor: wait;
		}

		/* Toast */

		#toast {
			position: fixed;
			right: 25px;
			bottom: 25px;
			z-index: 11000;
			max-width: calc(100% - 40px);
			transition: .25s ease;
		}

		#toast-content {
			display: flex;
			align-items: center;
			gap: 10px;
			padding: 13px 17px;
			border: 1px solid;
			border-radius: 12px;
			background: white;
			box-shadow: 0 12px 35px rgba(0, 0, 0, .13);
			font-size: 11px;
			font-weight: 700;
		}

		.toast-success {
			color: #087d57;
			border-color: #c5eddd;
			background: #edfbf5 !important;
		}

		.toast-error {
			color: #bd3e4c;
			border-color: #f5d2d6;
			background: #fff2f3 !important;
		}

		.hidden {
			display: none !important;
		}

		/* Footer */

		.dashboard-footer {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			flex-wrap: wrap;
			padding: 18px 2px 8px;
			color: #91a0b2;
			font-size: 10px;
		}

		/* Responsive */

		@media (max-width: 1200px) {
			.stats-grid {
				grid-template-columns: repeat(2, minmax(0, 1fr));
			}

			.panels-grid {
				grid-template-columns: 1fr;
			}
		}

		@media (max-width: 900px) {
			.analytics-grid {
				grid-template-columns: 1fr;
			}
		}

		@media (max-width: 768px) {
			.dashboard-content {
				margin-left: 0;
				padding: 22px 16px;
			}

			.page-header {
				align-items: flex-start;
				flex-direction: column;
			}

			.header-actions {
				width: 100%;
			}

			.action-btn {
				flex: 1;
			}

			.welcome-card {
				min-height: 150px;
				padding: 23px;
			}

			.welcome-text h2 {
				font-size: 20px;
			}

			.welcome-symbol {
				width: 58px;
				height: 58px;
			}

			.welcome-symbol i {
				width: 29px;
				height: 29px;
			}
		}

		@media (max-width: 480px) {
			.dashboard-content {
				padding: 17px 12px;
			}

			.page-header h1 {
				font-size: 23px;
			}

			.header-actions {
				display: grid;
				grid-template-columns: 1fr 1fr;
			}

			.action-btn {
				padding: 10px 8px;
				font-size: 10px;
			}

			.welcome-card {
				padding: 20px;
			}

			.welcome-text h2 {
				font-size: 18px;
			}

			.welcome-text p {
				font-size: 10px;
			}

			.welcome-symbol {
				width: 45px;
				height: 45px;
				border-radius: 13px;
			}

			.welcome-symbol i {
				width: 23px;
				height: 23px;
			}

			.stats-grid {
				gap: 9px;
			}

			.stat-card {
				padding: 13px;
			}

			.stat-number {
				font-size: 24px;
			}

			.stat-icon {
				width: 35px;
				height: 35px;
			}

			.stat-icon i {
				width: 17px;
				height: 17px;
			}

			.stat-caption {
				font-size: 9px;
			}

			.status-summary {
				gap: 5px;
			}

			.status-pill {
				padding: 5px 6px;
				font-size: 8px;
			}

			.analytics-card {
				padding: 15px;
			}

			.chart-legend {
				gap: 7px;
			}

			.panel-header {
				padding: 14px;
			}

			.panel-header h3 {
				font-size: 11px;
			}

			.view-link {
				font-size: 9px;
			}

			th,
			td {
				padding: 11px 10px;
			}

			.dashboard-footer {
				font-size: 9px;
			}

			#toast {
				right: 12px;
				bottom: 12px;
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

	<?php include __DIR__ . '/sidebar.php'; ?>

	<main class="dashboard-content">
		<div class="content-inner">

			<!-- PAGE HEADER -->

			<header class="page-header">
				<div>
					<div class="header-label">Hospital Management Workspace</div>
					<h1>Dashboard Overview</h1>
					<p>Monitor hospital activities and manage your daily workflow.</p>
				</div>

				<div class="header-actions">

					<?php if ($isAdmin || $isStaff): ?>

						<a href="manage-appointments.php" class="action-btn action-primary">
							<i data-lucide="calendar-plus"></i>
							New Appointment
						</a>

						<a href="manage-patients.php" class="action-btn action-secondary">
							<i data-lucide="user-plus"></i>
							New Patient
						</a>

					<?php endif; ?>

					<?php if ($isAdmin): ?>

						<a href="manage-doctors.php" class="action-btn action-secondary">
							<i data-lucide="stethoscope"></i>
							New Doctor
						</a>

					<?php endif; ?>

				</div>
			</header>

			<!-- WELCOME BANNER -->

			<section class="welcome-card">
				<div class="welcome-text">

					<span>Welcome to HPMRMS</span>

					<h2>Hello, <?= dashboard_h($displayName) ?> </h2>

					<p>
						You are signed in as <?= dashboard_h($roleName) ?>.
						Here is your hospital workspace overview.
					</p>

					<div class="welcome-date">
						<i data-lucide="calendar-days"></i>
						<?= dashboard_h($todayDate) ?>
					</div>

				</div>

				<div class="welcome-symbol">
					<i data-lucide="heart-pulse"></i>
				</div>
			</section>

			<!-- DOCTOR WARNING -->

			<?php if ($doctorUnlinked): ?>

				<div class="warning-box">
					<i data-lucide="alert-triangle"></i>

					<div>
						<strong>Doctor profile not linked.</strong><br>
						Your account is not connected to a doctor profile.
						Please contact the system administrator to resolve this.
					</div>
				</div>

			<?php endif; ?>

			<!-- STATISTICS -->

			<div class="section-title">
				<h2>Hospital Statistics</h2>
				<span>Current system overview</span>
			</div>

			<section class="stats-grid">

				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-blue">
							<i data-lucide="users"></i>
						</div>
						<span class="stat-caption">Patient Records</span>
					</div>

					<div class="stat-number">
						<?= (int) ($stats['patients'] ?? 0) ?>
					</div>

					<div class="stat-foot">Registered patients</div>
				</article>

				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-teal">
							<i data-lucide="stethoscope"></i>
						</div>
						<span class="stat-caption">Medical Team</span>
					</div>

					<div class="stat-number">
						<?= (int) ($stats['doctors'] ?? 0) ?>
					</div>

					<div class="stat-foot">Registered doctors</div>
				</article>

				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-purple">
							<i data-lucide="calendar-check"></i>
						</div>
						<span class="stat-caption">Today's Appointments</span>
					</div>

					<div class="status-summary">

						<span class="status-pill scheduled">
							Scheduled
							<strong id="count-scheduled"><?= $scheduledCount ?></strong>
						</span>

						<span class="status-pill completed">
							Completed
							<strong id="count-completed"><?= $completedCount ?></strong>
						</span>

						<span class="status-pill cancelled">
							Cancelled
							<strong id="count-cancelled"><?= $cancelledCount ?></strong>
						</span>

					</div>
				</article>

				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-orange">
							<i data-lucide="calendar-clock"></i>
						</div>
						<span class="stat-caption">Upcoming Schedule</span>
					</div>

					<div class="stat-number"><?= (int) $upcoming7 ?></div>
					<div class="stat-foot">Appointments in the next 7 days</div>
				</article>

				<?php if ($roomOcc): ?>

					<article class="stat-card">
						<div class="stat-top">
							<div class="stat-icon icon-teal">
								<i data-lucide="bed-double"></i>
							</div>
							<span class="stat-caption">Room Availability</span>
						</div>

						<div class="status-summary">

							<span class="status-pill available">
								Available
								<strong><?= (int) ($roomOcc['available'] ?? 0) ?></strong>
							</span>

							<span class="status-pill occupied">
								Occupied
								<strong><?= (int) ($roomOcc['occupied'] ?? 0) ?></strong>
							</span>

							<span class="status-pill scheduled">
								Maintenance
								<strong><?= (int) ($roomOcc['maintenance'] ?? 0) ?></strong>
							</span>

						</div>
					</article>

				<?php endif; ?>

			</section>

			<!-- APPOINTMENT ANALYTICS -->

			<div class="section-title">
				<h2>Appointment Analytics</h2>
				<span>Today's activity at a glance</span>
			</div>

			<section class="analytics-grid">

				<article class="analytics-card">

					<div class="analytics-heading">
						<div>
							<h3>Appointment Status Overview</h3>
							<p>Distribution of today's appointments</p>
						</div>

						<span class="analytics-tag">Today</span>
					</div>

					<div class="chart-total">
						<strong><?= $todayTotal ?></strong>
						<span>Total tracked appointments</span>
					</div>

					<div class="chart-bar" role="img" aria-label="Appointment status distribution">

						<div class="chart-segment scheduled" style="width: <?= $scheduledPercent ?>%"></div>

						<div class="chart-segment completed" style="width: <?= $completedPercent ?>%"></div>

						<div class="chart-segment cancelled" style="width: <?= $cancelledPercent ?>%"></div>

					</div>

					<div class="chart-legend">

						<div class="legend-item">
							<div class="legend-label">
								<span class="legend-dot scheduled"></span>
								Scheduled
							</div>
							<strong><?= $scheduledCount ?></strong>
						</div>

						<div class="legend-item">
							<div class="legend-label">
								<span class="legend-dot completed"></span>
								Completed
							</div>
							<strong><?= $completedCount ?></strong>
						</div>

						<div class="legend-item">
							<div class="legend-label">
								<span class="legend-dot cancelled"></span>
								Cancelled
							</div>
							<strong><?= $cancelledCount ?></strong>
						</div>

					</div>

				</article>

				<article class="analytics-card upcoming-card">

					<div class="analytics-heading">
						<div>
							<h3>Upcoming Appointments</h3>
							<p>Your next seven-day schedule</p>
						</div>
					</div>

					<div class="upcoming-number"><?= (int) $upcoming7 ?></div>

					<div class="upcoming-description">
						Appointments scheduled within the next 7 days
					</div>

					<div class="upcoming-icon">
						<i data-lucide="calendar-range"></i>
					</div>

				</article>

			</section>

			<!-- MAIN DASHBOARD PANELS -->

			<div class="panels-grid">

				<!-- TODAY'S APPOINTMENTS -->

				<section class="panel">

					<div class="panel-header">

						<div class="panel-heading">
							<div class="panel-icon">
								<i data-lucide="calendar-days"></i>
							</div>

							<div>
								<h3>Today's Appointments</h3>
								<p>Daily appointment activity</p>
							</div>
						</div>

						<a class="view-link" href="manage-appointments.php">
							View all
							<i data-lucide="arrow-up-right"></i>
						</a>

					</div>

					<div class="table-wrap">

						<table>
							<thead>
								<tr>
									<th>Time</th>
									<th>Patient</th>

									<?php if (!$isDoctor): ?>
										<th>Doctor</th>
									<?php endif; ?>

									<th>Status</th>
									<th>Quick Actions</th>
								</tr>
							</thead>

							<tbody>

								<?php foreach ($todayAppts as $a): ?>

									<?php
									$st = strtolower((string) ($a['status'] ?? 'scheduled'));
									$aid = (int) $a['id'];
									?>

									<tr data-appointment-row="<?= $aid ?>">

										<td class="time-cell">
											<?= dashboard_h(substr((string) $a['appointment_date'], 11, 5)) ?>
										</td>

										<td>
											<span class="patient-name">
												<?= dashboard_h(($a['patient_first'] ?? '') . ' ' . ($a['patient_last'] ?? '')) ?>
											</span>
										</td>

										<?php if (!$isDoctor): ?>

											<td>
												<?= dashboard_h(($a['doctor_first'] ?? '') . ' ' . ($a['doctor_last'] ?? '')) ?>
											</td>

										<?php endif; ?>

										<td>
											<span data-role="status-badge" data-status="<?= dashboard_h($st) ?>"
												class="status-badge <?= dashboard_status_class($st) ?>">
												<?= dashboard_h(ucwords(str_replace('_', ' ', $st))) ?>
											</span>
										</td>

										<td>
											<div class="quick-actions">

												<?php if ($isDoctor): ?>

													<button type="button" class="quick-btn quick-complete" data-action="status"
														data-id="<?= $aid ?>" data-status="completed">
														Complete
													</button>

													<button type="button" class="quick-btn quick-cancel" data-action="status"
														data-id="<?= $aid ?>" data-status="cancelled">
														Cancel
													</button>

												<?php else: ?>

													<button type="button" class="quick-btn quick-complete" data-action="status"
														data-id="<?= $aid ?>" data-status="completed">
														Complete
													</button>

													<button type="button" class="quick-btn quick-schedule" data-action="status"
														data-id="<?= $aid ?>" data-status="scheduled">
														Schedule
													</button>

													<button type="button" class="quick-btn quick-cancel" data-action="status"
														data-id="<?= $aid ?>" data-status="cancelled">
														Cancel
													</button>

												<?php endif; ?>

											</div>
										</td>

									</tr>

								<?php endforeach; ?>

								<?php if (!$todayAppts): ?>

									<tr>
										<td colspan="<?= $isDoctor ? 4 : 5 ?>">
											<div class="empty-state">
												<i data-lucide="calendar-x"></i>
												<strong>No appointments today</strong>
												<p>There are no appointments scheduled for today.</p>
											</div>
										</td>
									</tr>

								<?php endif; ?>

							</tbody>
						</table>

					</div>
				</section>

				<!-- OPEN ADMISSIONS -->

				<?php if ($isAdmin || $isStaff): ?>

					<section class="panel">

						<div class="panel-header">

							<div class="panel-heading">
								<div class="panel-icon">
									<i data-lucide="bed-double"></i>
								</div>

								<div>
									<h3>Open Admissions</h3>
									<p>Currently admitted patients</p>
								</div>
							</div>

							<a class="view-link" href="manage-rooms.php">
								Manage
								<i data-lucide="arrow-up-right"></i>
							</a>

						</div>

						<div class="table-wrap">

							<table>
								<thead>
									<tr>
										<th>Admitted</th>
										<th>Patient</th>
										<th>Room</th>
									</tr>
								</thead>

								<tbody>

									<?php foreach ($openAdmissions as $a): ?>

										<tr>
											<td><?= dashboard_h($a['admitted_on']) ?></td>

											<td>
												<span class="patient-name">
													<?= dashboard_h($a['pf'] . ' ' . $a['pl']) ?>
												</span>
											</td>

											<td><?= dashboard_h($a['room_number']) ?></td>
										</tr>

									<?php endforeach; ?>

									<?php if (!$openAdmissions): ?>

										<tr>
											<td colspan="3">
												<div class="empty-state">
													<i data-lucide="bed"></i>
													<strong>No open admissions</strong>
													<p>There are no currently open admissions.</p>
												</div>
											</td>
										</tr>

									<?php endif; ?>

								</tbody>
							</table>

						</div>
					</section>

				<?php endif; ?>

				<!-- DOCTOR RECENT TREATMENTS -->

				<?php if ($isDoctor && $doctorId): ?>

					<section class="panel" style="grid-column: 1 / -1;">

						<div class="panel-header">

							<div class="panel-heading">
								<div class="panel-icon">
									<i data-lucide="clipboard-list"></i>
								</div>

								<div>
									<h3>Recent Treatments</h3>
									<p>Your latest treatment records</p>
								</div>
							</div>

							<a class="view-link" href="manage-treatments.php">
								Manage
								<i data-lucide="arrow-up-right"></i>
							</a>

						</div>

						<div class="table-wrap">

							<table>
								<thead>
									<tr>
										<th>Treatment Date</th>
										<th>Patient</th>
										<th>Diagnosis</th>
									</tr>
								</thead>

								<tbody>

									<?php foreach ($docTreatments as $t): ?>

										<tr>
											<td class="time-cell">
												<?= dashboard_h($t['treatment_date']) ?>
											</td>

											<td>
												<span class="patient-name">
													<?= dashboard_h($t['pf'] . ' ' . $t['pl']) ?>
												</span>
											</td>

											<td>
												<?= dashboard_h($t['diagnosis'] ?? '') ?>
											</td>
										</tr>

									<?php endforeach; ?>

									<?php if (!$docTreatments): ?>

										<tr>
											<td colspan="3">
												<div class="empty-state">
													<i data-lucide="clipboard-x"></i>
													<strong>No recent treatments</strong>
													<p>Your recent treatment records will appear here.</p>
												</div>
											</td>
										</tr>

									<?php endif; ?>

								</tbody>
							</table>

						</div>
					</section>

				<?php endif; ?>

			</div>

			<!-- FOOTER -->

			<footer class="dashboard-footer">
				<span>HPMRMS · Hospital Patient and Medical Record Management System</span>
				<span>Healthcare Management Workspace</span>
			</footer>

		</div>
	</main>

	<!-- CSRF TOKEN -->

	<input type="hidden" id="csrf_token" value="<?= dashboard_h(csrf_token()) ?>">

	<!-- CANCELLATION REASON MODAL -->

	<div id="cancel-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="cancel-title">

		<div class="cancel-modal">

			<div class="modal-icon">
				<i data-lucide="calendar-x"></i>
			</div>

			<h3 id="cancel-title">Cancel Appointment</h3>

			<p>
				Please provide a reason for cancelling this appointment.
				This information will be saved with the appointment record.
			</p>

			<label for="cancellation-reason">Cancellation Reason</label>

			<textarea id="cancellation-reason" maxlength="500" placeholder="Enter the reason for cancellation..."
				required></textarea>

			<div class="modal-actions">

				<button type="button" id="cancel-modal-close" class="modal-btn modal-btn-secondary">
					Go Back
				</button>

				<button type="button" id="cancel-modal-confirm" class="modal-btn modal-btn-danger">
					Confirm Cancellation
				</button>

			</div>

		</div>
	</div>

	<!-- TOAST -->

	<div id="toast" class="hidden" role="status" aria-live="polite">
		<div id="toast-content"></div>
	</div>

	<script>
		(function () {
			'use strict';

			if (window.lucide) {
				lucide.createIcons();
			}

			const token = document.getElementById('csrf_token')?.value || '';

			const toastEl = document.getElementById('toast');
			const toastContent = document.getElementById('toast-content');

			const cancelModal = document.getElementById('cancel-modal');
			const cancelReason = document.getElementById('cancellation-reason');
			const cancelConfirm = document.getElementById('cancel-modal-confirm');
			const cancelClose = document.getElementById('cancel-modal-close');

			let toastTimer = null;
			let pendingCancelButton = null;

			function showToast(message, type) {
				if (!toastEl || !toastContent) return;

				toastContent.textContent = message;
				toastContent.className = type === 'error'
					? 'toast-error'
					: 'toast-success';

				toastEl.classList.remove('hidden');

				if (toastTimer) {
					clearTimeout(toastTimer);
				}

				toastTimer = setTimeout(function () {
					toastEl.classList.add('hidden');
				}, 3000);
			}

			function updateCounts(oldStatus, newStatus) {
				const ids = {
					scheduled: 'count-scheduled',
					completed: 'count-completed',
					cancelled: 'count-cancelled'
				};

				if (oldStatus === newStatus) return;

				if (ids[oldStatus]) {
					const oldElement = document.getElementById(ids[oldStatus]);

					if (oldElement) {
						const value = parseInt(oldElement.textContent || '0', 10);
						oldElement.textContent = Math.max(0, value - 1);
					}
				}

				if (ids[newStatus]) {
					const newElement = document.getElementById(ids[newStatus]);

					if (newElement) {
						const value = parseInt(newElement.textContent || '0', 10);
						newElement.textContent = value + 1;
					}
				}
			}

			function applyStatusBadge(badge, status) {
				if (!badge) return;

				badge.dataset.status = status;

				badge.textContent = status
					.replaceAll('_', ' ')
					.replace(/\b\w/g, function (letter) {
						return letter.toUpperCase();
					});

				const classMap = {
					completed: 'status-completed',
					cancelled: 'status-cancelled',
					no_show: 'status-no-show',
					checked_in: 'status-checked-in',
					in_consultation: 'status-consultation'
				};

				badge.className = 'status-badge ' +
					(classMap[status] || 'status-scheduled');
			}

			function closeCancelModal() {
				cancelModal?.classList.add('hidden');
				pendingCancelButton = null;

				if (cancelReason) {
					cancelReason.value = '';
				}
			}

			function openCancelModal(button) {
				pendingCancelButton = button;

				if (!cancelModal) return;

				cancelModal.classList.remove('hidden');

				setTimeout(function () {
					cancelReason?.focus();
				}, 50);
			}

			async function updateAppointment(button, reason) {
				const id = button.dataset.id;
				const status = button.dataset.status;

				if (!id || !status || button.disabled) return;

				button.disabled = true;

				const row = button.closest('tr');

				const badge = row
					? row.querySelector('[data-role="status-badge"]')
					: null;

				const oldStatus = badge
					? (badge.dataset.status || '')
					: '';

				try {
					const response = await fetch('api/appointment_status.php', {
						method: 'POST',
						headers: {
							'Content-Type': 'application/x-www-form-urlencoded'
						},
						body: new URLSearchParams({
							id: id,
							status: status,
							cancellation_reason: reason || '',
							csrf_token: token
						}).toString(),
						credentials: 'same-origin'
					});

					let result = {};

					try {
						result = await response.json();
					} catch (parseError) {
						throw new Error('Invalid server response.');
					}

					if (!response.ok || !result.ok) {
						const messages = {
							cancellation_reason_required:
								'Please enter a cancellation reason.',
							invalid_transition:
								'This status change is not allowed.',
							forbidden:
								'You are not allowed to update this appointment.',
							not_found:
								'The appointment could not be found.',
							bad_csrf:
								'Your session token is invalid. Refresh the page and try again.'
						};

						throw new Error(
							messages[result.error] ||
							result.message ||
							'Could not update appointment status.'
						);
					}

					applyStatusBadge(badge, result.status.toLowerCase());

					if (oldStatus) {
						updateCounts(oldStatus, result.status.toLowerCase());
					}

					if (row) {
						row.style.backgroundColor = '#e9faf5';

						setTimeout(function () {
							row.style.backgroundColor = '';
						}, 700);
					}

					showToast(
						'Appointment status updated successfully.',
						'success'
					);

				} catch (error) {
					showToast(
						error.message || 'Could not update appointment status.',
						'error'
					);

				} finally {
					button.disabled = false;
				}
			}

			document.addEventListener('click', function (event) {
				const button = event.target.closest(
					'button[data-action="status"]'
				);

				if (!button) return;

				event.preventDefault();

				if (button.disabled) return;

				if (button.dataset.status === 'cancelled') {
					openCancelModal(button);
					return;
				}

				updateAppointment(button, '');
			});

			cancelConfirm?.addEventListener('click', async function () {
				const reason = cancelReason?.value.trim() || '';

				if (!reason) {
					showToast(
						'Please enter a cancellation reason.',
						'error'
					);

					cancelReason?.focus();
					return;
				}

				if (!pendingCancelButton) {
					closeCancelModal();
					return;
				}

				cancelConfirm.disabled = true;
				cancelClose.disabled = true;

				const button = pendingCancelButton;

				await updateAppointment(button, reason);

				cancelConfirm.disabled = false;
				cancelClose.disabled = false;

				closeCancelModal();
			});

			cancelClose?.addEventListener('click', closeCancelModal);

			cancelModal?.addEventListener('click', function (event) {
				if (event.target === cancelModal) {
					closeCancelModal();
				}
			});

			document.addEventListener('keydown', function (event) {
				if (event.key === 'Escape' && cancelModal &&
					!cancelModal.classList.contains('hidden')) {
					closeCancelModal();
				}
			});

		})();
	</script>

</body>

</html>