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
 * An unlinked doctor must never receive global appointment data.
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

$scheduledPercent = $todayTotal > 0 ? round(($scheduledCount / $todayTotal) * 100) : 0;
$completedPercent = $todayTotal > 0 ? round(($completedCount / $todayTotal) * 100) : 0;
$cancelledPercent = $todayTotal > 0 ? round(($cancelledCount / $todayTotal) * 100) : 0;

$todayDate = date('l, d F Y');
?>
<!DOCTYPE html>
<html lang="en">

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta name="theme-color" content="#071b35">

	<title>Dashboard | HPMRMS</title>

	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link
		href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
		rel="stylesheet">

	<script src="https://unpkg.com/lucide@latest"></script>

	<style>
		:root {
			--navy: #09213d;
			--navy-light: #123b5a;
			--teal: #12b8a6;
			--teal-dark: #078f83;
			--teal-soft: #e8faf7;
			--blue: #2878d0;
			--purple: #7954c8;
			--orange: #d58b28;
			--red: #bd3e4c;
			--green: #07835b;
			--ink: #172b43;
			--muted: #64748b;
			--bg: var(--hpm-bg, #f3f6f9);
			--surface: var(--hpm-surface, #ffffff);
			--border: var(--hpm-border, #dce4ec);
			--shadow: 0 8px 28px rgba(15, 38, 65, .055);
			--shadow-hover: 0 16px 38px rgba(15, 38, 65, .10);
			--radius: var(--hpm-radius-lg, 18px);
		}

		* {
			box-sizing: border-box;
		}

		html {
			scroll-behavior: smooth;
		}

		body {
			margin: 0;
			color: var(--ink);
			background: var(--bg);
			font-family: var(--hpm-font, 'DM Sans', 'Noto Sans Ethiopic', sans-serif);
		}

		a,
		button,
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
			outline: 3px solid rgba(18, 184, 166, .35);
			outline-offset: 3px;
		}

		.dashboard-content {
			min-height: 100vh;
			margin-left: var(--hpm-sidebar-width, 270px);
			padding: 30px;
			transition: .25s ease;
		}

		.content-inner {
			width: 100%;
			max-width: 1500px;
			margin: 0 auto;
		}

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
			gap: 8px;
			margin-bottom: 8px;
			color: var(--teal-dark);
			font-size: 10px;
			font-weight: 800;
			letter-spacing: 1.8px;
			text-transform: uppercase;
		}

		.header-label::before {
			width: 7px;
			height: 7px;
			border-radius: 50%;
			background: var(--teal);
			box-shadow: 0 0 0 4px rgba(18, 184, 166, .12);
			content: "";
		}

		.page-header h1 {
			margin: 0;
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 29px;
			font-weight: 800;
			letter-spacing: -1.2px;
		}

		.page-header p {
			margin: 8px 0 0;
			color: var(--muted);
			font-size: 12px;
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
			font-size: 11.5px;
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
			color: #fff;
			background: linear-gradient(135deg, #13b8a6, #078f83);
			box-shadow: 0 6px 16px rgba(19, 184, 166, .18);
		}

		.action-secondary {
			color: var(--navy);
			border-color: var(--border);
			background: #fff;
		}

		.action-secondary:hover {
			border-color: #b9e9e2;
			background: #f8fdfc;
		}

		.welcome-card {
			position: relative;
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 20px;
			min-height: 175px;
			overflow: hidden;
			padding: 30px 33px;
			margin-bottom: 27px;
			border-radius: 22px;
			color: #fff;
			background: radial-gradient(circle at 82% 15%, rgba(33, 208, 187, .22), transparent 25%),
				radial-gradient(circle at 65% 120%, rgba(38, 116, 159, .32), transparent 35%),
				linear-gradient(110deg, #071b35 0%, #104563 100%);
			box-shadow: 0 15px 38px rgba(7, 27, 53, .13);
		}

		.welcome-text {
			position: relative;
			z-index: 1;
		}

		.welcome-text > span {
			display: inline-flex;
			align-items: center;
			gap: 7px;
			margin-bottom: 10px;
			color: #62e4d5;
			font-size: 10px;
			font-weight: 800;
			letter-spacing: 1.7px;
			text-transform: uppercase;
		}

		.welcome-text h2 {
			margin: 0 0 8px;
			font-family: 'Manrope', sans-serif;
			font-size: 26px;
			letter-spacing: -.8px;
		}

		.welcome-text p {
			margin: 0;
			color: rgba(255, 255, 255, .75);
			font-size: 12px;
			line-height: 1.7;
		}

		.welcome-date {
			display: inline-flex;
			align-items: center;
			gap: 7px;
			margin-top: 16px;
			color: rgba(255, 255, 255, .85);
			font-size: 10.5px;
			font-weight: 600;
		}

		.welcome-date i {
			width: 14px;
			height: 14px;
			color: #62e4d5;
		}

		.welcome-symbol {
			position: relative;
			z-index: 1;
			display: grid;
			width: 78px;
			height: 78px;
			flex-shrink: 0;
			place-items: center;
			border: 1px solid rgba(255, 255, 255, .2);
			border-radius: 23px;
			background: rgba(255, 255, 255, .09);
			backdrop-filter: blur(10px);
		}

		.welcome-symbol i {
			width: 39px;
			height: 39px;
			color: #6be5d6;
		}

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

		.section-title {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			margin-bottom: 15px;
		}

		.section-title h2 {
			margin: 0;
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 16px;
			font-weight: 800;
		}

		.section-title span {
			color: var(--muted);
			font-size: 10.5px;
		}

		.stats-grid {
			display: grid;
			grid-template-columns: repeat(4, minmax(0, 1fr));
			gap: 15px;
			margin-bottom: 27px;
		}

		.stat-card {
			position: relative;
			min-width: 0;
			overflow: hidden;
			padding: 20px;
			border: 1px solid var(--border);
			border-radius: var(--radius);
			background: var(--surface);
			box-shadow: var(--shadow);
			transition: .25s ease;
		}

		.stat-card:hover {
			transform: translateY(-4px);
			box-shadow: var(--shadow-hover);
		}

		.stat-top {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 10px;
			margin-bottom: 16px;
		}

		.stat-icon {
			display: grid;
			width: 43px;
			height: 43px;
			flex-shrink: 0;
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
			font-size: 30px;
			font-weight: 800;
			letter-spacing: -1px;
		}

		.stat-foot {
			margin-top: 5px;
			color: var(--muted);
			font-size: 10.5px;
		}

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
			font-size: 9.5px;
			font-weight: 600;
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

		.analytics-grid {
			display: grid;
			grid-template-columns: minmax(0, 1.35fr) minmax(240px, .65fr);
			gap: 17px;
			margin-bottom: 27px;
		}

		.analytics-card {
			min-width: 0;
			padding: 21px;
			border: 1px solid var(--border);
			border-radius: var(--radius);
			background: #fff;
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
			margin: 0;
			color: var(--navy);
			font-family: 'Manrope', sans-serif;
			font-size: 13px;
			font-weight: 800;
		}

		.analytics-heading p {
			margin: 5px 0 0;
			color: var(--muted);
			font-size: 10.5px;
		}

		.analytics-tag {
			padding: 6px 9px;
			border-radius: 8px;
			color: var(--teal-dark);
			background: var(--teal-soft);
			font-size: 9.5px;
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
			font-size: 28px;
			font-weight: 800;
		}

		.chart-total span {
			color: var(--muted);
			font-size: 10.5px;
		}

		.chart-bar {
			display: flex;
			width: 100%;
			height: 13px;
			overflow: hidden;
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

		.legend-label {
			display: flex;
			align-items: center;
			gap: 6px;
			margin-bottom: 6px;
			color: var(--muted);
			font-size: 10px;
		}

		.legend-dot {
			width: 7px;
			height: 7px;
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
			border-color: transparent;
			color: #fff;
			background: linear-gradient(135deg, #102d4c, #0c6b73);
		}

		.upcoming-card .analytics-heading h3,
		.upcoming-card .analytics-heading p {
			color: #fff;
		}

		.upcoming-card .analytics-heading p {
			opacity: .75;
		}

		.upcoming-number {
			position: relative;
			z-index: 1;
			font-family: 'Manrope', sans-serif;
			font-size: 45px;
			font-weight: 800;
			letter-spacing: -2px;
			line-height: 1.2;
		}

		.upcoming-description {
			position: relative;
			z-index: 1;
			margin-top: 5px;
			color: rgba(255, 255, 255, .8);
			font-size: 10.5px;
		}

		.upcoming-icon {
			position: absolute;
			right: 20px;
			bottom: 18px;
			display: grid;
			width: 48px;
			height: 48px;
			place-items: center;
			border: 1px solid rgba(255, 255, 255, .17);
			border-radius: 14px;
			color: #8cf0df;
			background: rgba(255, 255, 255, .08);
		}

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
			background: #fff;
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
			display: grid;
			width: 38px;
			height: 38px;
			flex-shrink: 0;
			place-items: center;
			border-radius: 11px;
			color: var(--teal-dark);
			background: #e8faf7;
		}

		.panel-header h3 {
			margin: 0;
			color: var(--navy);
			font-size: 12.5px;
			font-weight: 800;
		}

		.panel-header p {
			margin: 4px 0 0;
			color: var(--muted);
			font-size: 10.5px;
		}

		.view-link {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			color: var(--teal-dark);
			font-size: 10.5px;
			font-weight: 800;
		}

		.table-wrap {
			width: 100%;
			overflow-x: auto;
		}

		table {
			width: 100%;
			border-collapse: collapse;
			white-space: nowrap;
			font-size: 11px;
		}

		thead {
			background: #f7f9fc;
		}

		th {
			padding: 13px 14px;
			color: #64748b;
			text-align: left;
			font-size: 9.5px;
			font-weight: 800;
			letter-spacing: .65px;
			text-transform: uppercase;
		}

		td {
			padding: 13px 14px;
			border-top: 1px solid #edf1f5;
			color: #334155;
		}

		tbody tr:hover {
			background: #f8fbfd;
		}

		.patient-name,
		.time-cell {
			color: var(--navy);
			font-weight: 700;
		}

		.status-badge {
			display: inline-flex;
			align-items: center;
			gap: 5px;
			padding: 6px 9px;
			border: 1px solid;
			border-radius: 20px;
			font-size: 9.5px;
			font-weight: 800;
		}

		.status-badge::before {
			width: 6px;
			height: 6px;
			border-radius: 50%;
			background: currentColor;
			content: "";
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
			font-size: 9.5px;
			font-weight: 700;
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

		.empty-state {
			padding: 34px 18px;
			color: var(--muted);
			text-align: center;
		}

		.empty-state i {
			display: block;
			width: 30px;
			height: 30px;
			margin: 0 auto 11px;
			color: #94a3b8;
		}

		.empty-state strong {
			display: block;
			margin-bottom: 5px;
			color: var(--navy);
			font-size: 11.5px;
		}

		.modal-overlay {
			position: fixed;
			z-index: 10000;
			inset: 0;
			display: flex;
			align-items: center;
			justify-content: center;
			padding: 20px;
			background: rgba(5, 19, 37, .58);
			backdrop-filter: blur(4px);
		}

		.modal-overlay.hidden,
		.hidden {
			display: none !important;
		}

		.cancel-modal {
			width: 100%;
			max-width: 430px;
			padding: 26px;
			border-radius: 19px;
			background: #fff;
			box-shadow: 0 25px 70px rgba(0, 0, 0, .2);
		}

		.modal-icon {
			display: grid;
			width: 45px;
			height: 45px;
			place-items: center;
			margin-bottom: 15px;
			border-radius: 13px;
			color: #bd3e4c;
			background: #fff0f1;
		}

		.cancel-modal textarea {
			width: 100%;
			min-height: 95px;
			resize: vertical;
			padding: 12px;
			border: 1px solid var(--border);
			border-radius: 10px;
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
			font-size: 11px;
			font-weight: 800;
		}

		.modal-btn-secondary {
			color: var(--ink);
			background: #fff;
		}

		.modal-btn-danger {
			color: #fff;
			border-color: #bd3e4c;
			background: #bd3e4c;
		}

		#toast {
			position: fixed;
			z-index: 11000;
			right: 25px;
			bottom: 25px;
			max-width: calc(100% - 40px);
		}

		#toast-content {
			display: flex;
			align-items: center;
			gap: 10px;
			padding: 13px 17px;
			border: 1px solid;
			border-radius: 12px;
			background: #fff;
			font-size: 11.5px;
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

		.dashboard-footer {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			flex-wrap: wrap;
			padding: 18px 2px 8px;
			color: #64748b;
			font-size: 10.5px;
		}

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
		}

		@media print {
			.header-actions,
			.quick-actions,
			.modal-overlay,
			#toast {
				display: none !important;
			}

			.dashboard-content {
				margin-left: 0 !important;
				padding: 0 !important;
			}

			.panel,
			.stat-card,
			.analytics-card {
				box-shadow: none !important;
			}
		}
	</style>
</head>

<body>
	<?php include __DIR__ . '/sidebar.php'; ?>

	<main class="dashboard-content">
		<div class="content-inner">
			<header class="page-header">
				<div>
					<div class="header-label">Hospital Management Workspace</div>
					<h1>Dashboard Overview</h1>
					<p>Monitor hospital activities and manage your daily workflow.</p>
				</div>

				<div class="header-actions">
					<?php if ($isAdmin || $isStaff): ?>
						<a href="manage-appointments.php" class="action-btn action-primary">
							<i data-lucide="calendar-plus"></i> New Appointment
						</a>
						<a href="manage-patients.php" class="action-btn action-secondary">
							<i data-lucide="user-plus"></i> New Patient
						</a>
					<?php endif; ?>
					<?php if ($isAdmin): ?>
						<a href="manage-doctors.php" class="action-btn action-secondary">
							<i data-lucide="stethoscope"></i> New Doctor
						</a>
					<?php endif; ?>
				</div>
			</header>

			<section class="welcome-card">
				<div class="welcome-text">
					<span>Welcome to HPMRMS</span>
					<h2>Hello, <?= dashboard_h($displayName) ?></h2>
					<p>You are signed in as <?= dashboard_h($roleName) ?>. Here is your hospital workspace overview.</p>
					<div class="welcome-date">
						<i data-lucide="calendar-days"></i> <?= dashboard_h($todayDate) ?>
					</div>
				</div>
				<div class="welcome-symbol"><i data-lucide="heart-pulse"></i></div>
			</section>

			<?php if ($doctorUnlinked): ?>
				<div class="warning-box">
					<i data-lucide="alert-triangle"></i>
					<div>
						<strong>Doctor profile not linked.</strong><br>
						Your account is not connected to a doctor profile. Please contact the system administrator to
						resolve this.
					</div>
				</div>
			<?php endif; ?>

			<div class="section-title">
				<h2>Hospital Statistics</h2>
				<span>Current system overview</span>
			</div>

			<section class="stats-grid">
				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-blue"><i data-lucide="users"></i></div>
						<span class="stat-caption">Patient Records</span>
					</div>
					<div class="stat-number"><?= (int) ($stats['patients'] ?? 0) ?></div>
					<div class="stat-foot">Registered patients</div>
				</article>

				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-teal"><i data-lucide="stethoscope"></i></div>
						<span class="stat-caption">Medical Team</span>
					</div>
					<div class="stat-number"><?= (int) ($stats['doctors'] ?? 0) ?></div>
					<div class="stat-foot">Registered doctors</div>
				</article>

				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-purple"><i data-lucide="calendar-check"></i></div>
						<span class="stat-caption">Today's Appointments</span>
					</div>
					<div class="status-summary">
						<span class="status-pill scheduled">Scheduled <strong
							id="count-scheduled"><?= $scheduledCount ?></strong></span>
						<span class="status-pill completed">Completed <strong
							id="count-completed"><?= $completedCount ?></strong></span>
						<span class="status-pill cancelled">Cancelled <strong
							id="count-cancelled"><?= $cancelledCount ?></strong></span>
					</div>
				</article>

				<article class="stat-card">
					<div class="stat-top">
						<div class="stat-icon icon-orange"><i data-lucide="calendar-clock"></i></div>
						<span class="stat-caption">Upcoming Schedule</span>
					</div>
					<div class="stat-number"><?= (int) $upcoming7 ?></div>
					<div class="stat-foot">Appointments in the next 7 days</div>
				</article>

				<?php if ($roomOcc): ?>
					<article class="stat-card">
						<div class="stat-top">
							<div class="stat-icon icon-teal"><i data-lucide="bed-double"></i></div>
							<span class="stat-caption">Room Availability</span>
						</div>
						<div class="status-summary">
							<span class="status-pill available">Available
								<strong><?= (int) ($roomOcc['available'] ?? 0) ?></strong></span>
							<span class="status-pill occupied">Occupied
								<strong><?= (int) ($roomOcc['occupied'] ?? 0) ?></strong></span>
							<span class="status-pill scheduled">Maintenance
								<strong><?= (int) ($roomOcc['maintenance'] ?? 0) ?></strong></span>
						</div>
					</article>
				<?php endif; ?>
			</section>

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
						<strong id="analytics-total"><?= $todayTotal ?></strong>
						<span>Total tracked appointments</span>
					</div>

					<div class="chart-bar" role="img" aria-label="Appointment status distribution">
						<div id="bar-scheduled" class="chart-segment scheduled"
							style="width: <?= $scheduledPercent ?>%"></div>
						<div id="bar-completed" class="chart-segment completed"
							style="width: <?= $completedPercent ?>%"></div>
						<div id="bar-cancelled" class="chart-segment cancelled"
							style="width: <?= $cancelledPercent ?>%"></div>
					</div>

					<div class="chart-legend">
						<div class="legend-item">
							<div class="legend-label"><span class="legend-dot scheduled"></span>Scheduled</div>
							<strong id="legend-scheduled"><?= $scheduledCount ?></strong>
						</div>
						<div class="legend-item">
							<div class="legend-label"><span class="legend-dot completed"></span>Completed</div>
							<strong id="legend-completed"><?= $completedCount ?></strong>
						</div>
						<div class="legend-item">
							<div class="legend-label"><span class="legend-dot cancelled"></span>Cancelled</div>
							<strong id="legend-cancelled"><?= $cancelledCount ?></strong>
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
					<div class="upcoming-description">Appointments scheduled within the next 7 days</div>
					<div class="upcoming-icon"><i data-lucide="calendar-range"></i></div>
				</article>
			</section>

			<div class="panels-grid">
				<section class="panel">
					<div class="panel-header">
						<div class="panel-heading">
							<div class="panel-icon"><i data-lucide="calendar-days"></i></div>
							<div>
								<h3>Today's Appointments</h3>
								<p>Daily appointment activity</p>
							</div>
						</div>
						<a class="view-link" href="manage-appointments.php">View all <i
							data-lucide="arrow-up-right"></i></a>
					</div>

					<div class="table-wrap">
						<table>
							<thead>
								<tr>
									<th>Time</th>
									<th>Patient</th>
									<?php if (!$isDoctor): ?><th>Doctor</th><?php endif; ?>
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
										<td
											class="time-cell"><?= dashboard_h(substr((string) $a['appointment_date'], 11, 5)) ?></td>
										<td><span
											class="patient-name"><?= dashboard_h(($a['patient_first'] ?? '') . ' ' . ($a['patient_last'] ?? '')) ?></span></td>
									<?php if (!$isDoctor): ?>
										<td><?= dashboard_h(($a['doctor_first'] ?? '') . ' ' . ($a['doctor_last'] ?? '')) ?></td>
									<?php endif; ?>
										<td>
											<span data-role="status-badge" data-status="<?= dashboard_h($st) ?>"
												class="status-badge <?= dashboard_status_class($st) ?>">
									<?= dashboard_h(ucwords(str_replace('_', ' ', $st))) ?>
											</span>
										</td>
										<td>
											<div class="quick-actions">
												<button type="button" class="quick-btn quick-complete" data-action="status"
													data-id="<?= $aid ?>" data-status="completed">Complete</button>
									<?php if (!$isDoctor): ?>
										<button type="button" class="quick-btn quick-schedule" data-action="status"
											data-id="<?= $aid ?>" data-status="scheduled">Schedule</button>
									<?php endif; ?>
												<button type="button" class="quick-btn quick-cancel" data-action="status"
													data-id="<?= $aid ?>" data-status="cancelled">Cancel</button>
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

				<?php if ($isAdmin || $isStaff): ?>
					<section class="panel">
						<div class="panel-header">
							<div class="panel-heading">
								<div class="panel-icon"><i data-lucide="bed-double"></i></div>
								<div>
									<h3>Open Admissions</h3>
									<p>Currently admitted patients</p>
								</div>
							</div>
							<a class="view-link" href="manage-rooms.php">Manage <i data-lucide="arrow-up-right"></i></a>
						</div>
						<div class="table-wrap">
							<table>
								<thead>
									<tr><th>Admitted</th><th>Patient</th><th>Room</th></tr>
								</thead>
								<tbody>
					<?php foreach ($openAdmissions as $a): ?>
						<tr>
							<td><?= dashboard_h($a['admitted_on']) ?></td>
							<td><span
								class="patient-name"><?= dashboard_h($a['pf'] . ' ' . $a['pl']) ?></span></td>
							<td><?= dashboard_h($a['room_number']) ?></td>
						</tr>
					<?php endforeach; ?>
					<?php if (!$openAdmissions): ?>
						<tr><td colspan="3"><div class="empty-state"><i data-lucide="bed"></i><strong>No open
							admissions</strong><p>There are no currently open admissions.</p></div></td></tr>
					<?php endif; ?>
								</tbody>
							</table>
						</div>
					</section>
				<?php endif; ?>

				<?php if ($isDoctor && $doctorId): ?>
					<section class="panel" style="grid-column: 1 / -1;">
						<div class="panel-header">
							<div class="panel-heading">
								<div class="panel-icon"><i data-lucide="clipboard-list"></i></div>
								<div>
									<h3>Recent Treatments</h3>
									<p>Your latest treatment records</p>
								</div>
							</div>
							<a class="view-link" href="manage-treatments.php">Manage <i
								data-lucide="arrow-up-right"></i></a>
						</div>
						<div class="table-wrap">
							<table>
								<thead>
									<tr><th>Treatment Date</th><th>Patient</th><th>Diagnosis</th></tr>
								</thead>
								<tbody>
					<?php foreach ($docTreatments as $t): ?>
						<tr>
							<td class="time-cell"><?= dashboard_h($t['treatment_date']) ?></td>
							<td><span
								class="patient-name"><?= dashboard_h($t['pf'] . ' ' . $t['pl']) ?></span></td>
							<td><?= dashboard_h($t['diagnosis'] ?? '') ?></td>
						</tr>
					<?php endforeach; ?>
					<?php if (!$docTreatments): ?>
						<tr><td colspan="3"><div class="empty-state"><i data-lucide="clipboard-x"></i><strong>No
							recent treatments</strong><p>Your recent treatment records will appear
								here.</p></div></td></tr>
					<?php endif; ?>
								</tbody>
							</table>
						</div>
					</section>
				<?php endif; ?>
			</div>

			<footer class="dashboard-footer">
				<span>HPMRMS · Hospital Patient and Medical Record Management System</span>
				<span>Healthcare Management Workspace</span>
			</footer>
		</div>
	</main>

	<input type="hidden" id="csrf_token" value="<?= dashboard_h(csrf_token()) ?>">

	<div id="cancel-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="cancel-title">
		<div class="cancel-modal">
			<div class="modal-icon"><i data-lucide="calendar-x"></i></div>
			<h3 id="cancel-title">Cancel Appointment</h3>
			<p>Please provide a reason for cancelling this appointment. This information will be saved with the
				appointment record.</p>
			<label for="cancellation-reason">Cancellation Reason</label>
			<textarea id="cancellation-reason" maxlength="500" placeholder="Enter the reason for cancellation..."
				required></textarea>
			<div class="modal-actions">
				<button type="button" id="cancel-modal-close" class="modal-btn modal-btn-secondary">Go Back</button>
				<button type="button" id="cancel-modal-confirm" class="modal-btn modal-btn-danger">Confirm
					Cancellation</button>
			</div>
		</div>
	</div>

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
				toastContent.className = type === 'error' ? 'toast-error' : 'toast-success';
				toastEl.classList.remove('hidden');
				clearTimeout(toastTimer);
				toastTimer = setTimeout(function () { toastEl.classList.add('hidden'); }, 3000);
			}

			function syncAnalyticsBar() {
				const s = parseInt(document.getElementById('count-scheduled')?.textContent || '0', 10);
				const c = parseInt(document.getElementById('count-completed')?.textContent || '0', 10);
				const x = parseInt(document.getElementById('count-cancelled')?.textContent || '0', 10);
				const total = s + c + x;

				const totalEl = document.getElementById('analytics-total');
				if (totalEl) totalEl.textContent = String(total);

				const ls = document.getElementById('legend-scheduled');
				const lc = document.getElementById('legend-completed');
				const lx = document.getElementById('legend-cancelled');
				if (ls) ls.textContent = String(s);
				if (lc) lc.textContent = String(c);
				if (lx) lx.textContent = String(x);

				const bs = document.getElementById('bar-scheduled');
				const bc = document.getElementById('bar-completed');
				const bx = document.getElementById('bar-cancelled');
				if (bs) bs.style.width = (total > 0 ? Math.round((s / total) * 100) : 0) + '%';
				if (bc) bc.style.width = (total > 0 ? Math.round((c / total) * 100) : 0) + '%';
				if (bx) bx.style.width = (total > 0 ? Math.round((x / total) * 100) : 0) + '%';
			}

			function updateCounts(oldStatus, newStatus) {
				if (oldStatus === newStatus) return;
				const ids = { scheduled: 'count-scheduled', completed: 'count-completed', cancelled: 'count-cancelled' };
				if (ids[oldStatus]) {
					const el = document.getElementById(ids[oldStatus]);
					if (el) el.textContent = String(Math.max(0, parseInt(el.textContent || '0', 10) - 1));
				}
				if (ids[newStatus]) {
					const el = document.getElementById(ids[newStatus]);
					if (el) el.textContent = String(parseInt(el.textContent || '0', 10) + 1);
				}
				syncAnalyticsBar();
			}

			function applyStatusBadge(badge, status) {
				if (!badge) return;
				badge.dataset.status = status;
				badge.textContent = status.replaceAll('_', ' ').replace(/\b\w/g, function (l) { return l.toUpperCase(); });
				const classMap = {
					completed: 'status-completed',
					cancelled: 'status-cancelled',
					no_show: 'status-no-show',
					checked_in: 'status-checked-in',
					in_consultation: 'status-consultation'
				};
				badge.className = 'status-badge ' + (classMap[status] || 'status-scheduled');
			}

			function closeCancelModal() {
				cancelModal?.classList.add('hidden');
				pendingCancelButton = null;
				if (cancelReason) cancelReason.value = '';
			}

			function openCancelModal(button) {
				pendingCancelButton = button;
				if (!cancelModal) return;
				cancelModal.classList.remove('hidden');
				setTimeout(function () { cancelReason?.focus(); }, 50);
			}

			async function updateAppointment(button, reason) {
				const id = button.dataset.id;
				const status = button.dataset.status;
				if (!id || !status || button.disabled) return;

				button.disabled = true;
				const row = button.closest('tr');
				const badge = row ? row.querySelector('[data-role="status-badge"]') : null;
				const oldStatus = badge ? (badge.dataset.status || '') : '';

				try {
					const response = await fetch('api/appointment_status.php', {
						method: 'POST',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
						body: new URLSearchParams({
							id: id,
							status: status,
							cancellation_reason: reason || '',
							csrf_token: token
						}).toString(),
						credentials: 'same-origin'
					});

					let result = {};
					try { result = await response.json(); } catch (e) { throw new Error('Invalid server response.'); }

					if (!response.ok || !result.ok) {
						const messages = {
							cancellation_reason_required: 'Please enter a cancellation reason.',
							invalid_transition: 'This status change is not allowed.',
							forbidden: 'You are not allowed to update this appointment.',
							not_found: 'The appointment could not be found.',
							bad_csrf: 'Your session token is invalid. Refresh the page and try again.'
						};
						throw new Error(messages[result.error] || result.message || 'Could not update appointment status.');
					}

					const newStatus = String(result.status || status).toLowerCase();
					applyStatusBadge(badge, newStatus);
					if (oldStatus) updateCounts(oldStatus, newStatus);

					if (row) {
						row.style.backgroundColor = '#e9faf5';
						setTimeout(function () { row.style.backgroundColor = ''; }, 700);
					}
					showToast('Appointment status updated successfully.', 'success');
				} catch (error) {
					showToast(error.message || 'Could not update appointment status.', 'error');
				} finally {
					button.disabled = false;
				}
			}

			document.addEventListener('click', function (event) {
				const button = event.target.closest('button[data-action="status"]');
				if (!button || button.disabled) return;
				event.preventDefault();
				if (button.dataset.status === 'cancelled') {
					openCancelModal(button);
					return;
				}
				updateAppointment(button, '');
			});

			cancelConfirm?.addEventListener('click', async function () {
				const reason = cancelReason?.value.trim() || '';
				if (!reason) {
					showToast('Please enter a cancellation reason.', 'error');
					cancelReason?.focus();
					return;
				}
				if (!pendingCancelButton) { closeCancelModal(); return; }
				cancelConfirm.disabled = true;
				cancelClose.disabled = true;
				await updateAppointment(pendingCancelButton, reason);
				cancelConfirm.disabled = false;
				cancelClose.disabled = false;
				closeCancelModal();
			});

			cancelClose?.addEventListener('click', closeCancelModal);
			cancelModal?.addEventListener('click', function (e) { if (e.target === cancelModal) closeCancelModal(); });
			document.addEventListener('keydown', function (e) {
				if (e.key === 'Escape' && cancelModal && !cancelModal.classList.contains('hidden')) closeCancelModal();
			});
		})();
	</script>
</body>
</html>