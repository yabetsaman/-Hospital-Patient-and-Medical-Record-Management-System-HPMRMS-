<?php
require_once __DIR__ . '/database.php';

$user = current_user();
$isLoggedIn = is_logged_in();

$isAdmin = has_role(ROLE_ADMIN);
$isDoctor = has_role(ROLE_DOCTOR);
$isNurse = has_role(ROLE_NURSE);
$isLab = has_role(ROLE_LAB);
$isMro = has_role(ROLE_MRO);
$isReceptionist = has_role(ROLE_RECEPTIONIST);
$isLegacyStaff = has_role(ROLE_STAFF);

$canManageAppointments = has_any_role([ROLE_ADMIN, ROLE_DOCTOR, ROLE_NURSE, ROLE_RECEPTIONIST, ROLE_STAFF]);
$canManageTreatments = has_any_role([ROLE_ADMIN, ROLE_DOCTOR, ROLE_NURSE, ROLE_STAFF]);
$canManagePrescriptions = has_any_role([ROLE_ADMIN, ROLE_DOCTOR, ROLE_STAFF]);
$canManagePatients = has_any_role([ROLE_ADMIN, ROLE_RECEPTIONIST, ROLE_MRO, ROLE_NURSE, ROLE_STAFF]);
$canManageRooms = has_any_role([ROLE_ADMIN, ROLE_NURSE, ROLE_RECEPTIONIST, ROLE_STAFF]);
$canViewLab = has_any_role([ROLE_ADMIN, ROLE_DOCTOR, ROLE_LAB]);
$canMergePatients = has_any_role([ROLE_ADMIN, ROLE_MRO]);
$canViewAuditAndReports = has_any_role([ROLE_ADMIN, ROLE_MRO]);

$stats = $isLoggedIn ? simple_stats() : [];
?>
<!doctype html>
<html lang="en">

<head>
	<meta charset="utf-8" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<title>Hospital Patient & Medical Record Management System (HPMRMS)</title>
	<script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50 text-slate-800">
	<header class="bg-white border-b">
		<div class="max-w-6xl mx-auto px-6 py-4 flex items-center justify-between">
			<a href="./" class="flex items-center gap-2 text-slate-800">
				<span class="text-2xl">🏥</span>
				<span class="font-semibold text-lg">HPMRMS</span>
			</a>
			<nav class="flex items-center gap-4 text-sm">
				<?php if ($isLoggedIn): ?>
					<span class="hidden sm:inline text-slate-600">
						Hi, <?= htmlspecialchars((string) ($user['username'] ?? ($user['email'] ?? 'User'))) ?>
						(<?= htmlspecialchars(strtoupper((string) ($user['role'] ?? ''))) ?>)
					</span>
					<a class="inline-flex items-center rounded border border-slate-200 px-3 py-1.5 hover:bg-slate-50"
						href="dashboard/index.php">Dashboard</a>
					<a class="inline-flex items-center rounded bg-slate-800 text-white px-3 py-1.5 hover:bg-slate-900"
						href="auth/logout.php">Logout</a>
				<?php else: ?>
					<a class="text-blue-700 hover:underline" href="auth/login.php">Login</a>
					<a class="inline-flex items-center rounded bg-blue-600 text-white px-3 py-1.5 hover:bg-blue-700"
						href="auth/signup.php">Sign up</a>
				<?php endif; ?>
			</nav>
		</div>
	</header>
	<main class="max-w-6xl mx-auto p-6">
		<?php render_flash(); ?>

		<?php if (!$isLoggedIn): ?>
			<section class="grid lg:grid-cols-2 gap-8 items-center">
				<div>
					<h1 class="text-3xl font-semibold leading-tight">Streamlined Hospital Operations</h1>
					<p class="mt-3 text-slate-600">Manage patients, appointments, treatments, prescriptions, lab orders,
						merges, and room admissions in one role-based platform.</p>
					<div class="mt-6 flex flex-wrap gap-3">
						<a class="inline-flex items-center rounded bg-blue-600 text-white px-4 py-2 hover:bg-blue-700"
							href="auth/login.php">Sign in</a>
						<a class="inline-flex items-center rounded border border-blue-200 text-blue-700 px-4 py-2 hover:bg-blue-50"
							href="auth/signup.php">Create account</a>
						<a class="inline-flex items-center rounded border border-slate-200 px-4 py-2 hover:bg-slate-50"
							href="dashboard/index.php">View dashboard</a>
					</div>
					<ul class="mt-8 space-y-2 text-sm text-slate-700">
						<li>• Appointments, patient registries, and safe duplicate merging</li>
						<li>• Clinical treatments, nursing vitals, and prescriptions</li>
						<li>• Lab order workflows with two-person verification</li>
						<li>• Audit logs, CSV reports, and 6-role RBAC (Admin, Doctor, Nurse, Lab, MRO, Receptionist)</li>
					</ul>
				</div>
				<div class="bg-white border rounded-lg p-5 shadow-sm">
					<h2 class="font-medium mb-3">Modules</h2>
					<div class="grid sm:grid-cols-2 gap-3 text-sm">
						<div class="rounded border p-3">Patients & Merging</div>
						<div class="rounded border p-3">Appointments</div>
						<div class="rounded border p-3">Treatments & Vitals</div>
						<div class="rounded border p-3">Prescriptions & Lab Orders</div>
						<div class="rounded border p-3">Rooms & Admissions</div>
						<div class="rounded border p-3">Audit Logs & Reports</div>
					</div>
				</div>
			</section>
		<?php else: ?>
			<section class="mb-8">
				<div class="flex items-center justify-between">
					<div>
						<h1 class="text-2xl font-semibold">Welcome
							back<?= isset($user['username']) ? ', ' . htmlspecialchars((string) $user['username']) : '' ?>
						</h1>
						<p class="text-slate-600 text-sm">Quick overview of your hospital data</p>
					</div>
					<div class="flex items-center gap-3">
						<a class="inline-flex items-center rounded bg-blue-600 text-white px-3 py-2 hover:bg-blue-700"
							href="dashboard/index.php">Open Dashboard</a>
					</div>
				</div>
			</section>
			<section class="grid md:grid-cols-3 lg:grid-cols-6 gap-4">
				<div class="rounded border bg-white p-4">
					<div class="text-xs text-slate-500">Patients</div>
					<div class="text-2xl font-semibold mt-1"><?= (int) ($stats['patients'] ?? 0) ?></div>
				</div>
				<div class="rounded border bg-white p-4">
					<div class="text-xs text-slate-500">Doctors</div>
					<div class="text-2xl font-semibold mt-1"><?= (int) ($stats['doctors'] ?? 0) ?></div>
				</div>
				<div class="rounded border bg-white p-4">
					<div class="text-xs text-slate-500">Appointments</div>
					<div class="text-2xl font-semibold mt-1"><?= (int) ($stats['appointments'] ?? 0) ?></div>
				</div>
				<div class="rounded border bg-white p-4">
					<div class="text-xs text-slate-500">Treatments</div>
					<div class="text-2xl font-semibold mt-1"><?= (int) ($stats['treatments'] ?? 0) ?></div>
				</div>
				<div class="rounded border bg-white p-4">
					<div class="text-xs text-slate-500">Rooms</div>
					<div class="text-2xl font-semibold mt-1"><?= (int) ($stats['rooms'] ?? 0) ?></div>
				</div>
				<div class="rounded border bg-white p-4">
					<div class="text-xs text-slate-500">Admissions</div>
					<div class="text-2xl font-semibold mt-1"><?= (int) ($stats['admissions'] ?? 0) ?></div>
				</div>
			</section>
			<section class="mt-8">
				<h2 class="text-lg font-medium mb-3">Quick actions</h2>
				<div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3 text-sm">
					<?php if ($canManageAppointments): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/manage-appointments.php">Manage
							Appointments</a>
					<?php endif; ?>
					<?php if ($canManageTreatments): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/manage-treatments.php">Manage
							Treatments</a>
					<?php endif; ?>
					<?php if ($canManagePrescriptions): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50"
							href="dashboard/manage-prescriptions.php">Manage Prescriptions</a>
					<?php endif; ?>
					<?php if ($canManagePatients): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/manage-patients.php">Manage
							Patients</a>
					<?php endif; ?>
					<?php if ($canManageRooms): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/manage-rooms.php">Rooms &
							Admissions</a>
					<?php endif; ?>
					<?php if ($isNurse || $isAdmin || $isDoctor): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/nursing-vitals.php">Nursing
							Vitals</a>
					<?php endif; ?>
					<?php if ($canViewLab): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/lab-orders.php">Lab Orders</a>
					<?php endif; ?>
					<?php if ($canMergePatients): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/merge-patients.php">Merge
							Patients</a>
					<?php endif; ?>
					<?php if ($canViewAuditAndReports): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/audit-logs.php">Audit Logs</a>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/reports.php">Reports (CSV)</a>
					<?php endif; ?>
					<?php if ($isAdmin): ?>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/manage-doctors.php">Manage
							Doctors</a>
						<a class="rounded border bg-white p-3 hover:bg-slate-50"
							href="dashboard/manage-departments.php">Departments</a>
						<a class="rounded border bg-white p-3 hover:bg-slate-50"
							href="dashboard/manage-medications.php">Medications</a>
						<a class="rounded border bg-white p-3 hover:bg-slate-50" href="dashboard/manage-users.php">Users</a>
					<?php endif; ?>
				</div>
			</section>
		<?php endif; ?>
	</main>
</body>

</html>