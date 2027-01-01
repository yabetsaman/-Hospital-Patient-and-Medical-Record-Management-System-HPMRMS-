<?php

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

require_any_role([ROLE_ADMIN, ROLE_STAFF, ROLE_DOCTOR, 'RECEPTIONIST', 'NURSE']);

$isDoctor = has_role(ROLE_DOCTOR);
$user = current_user();
$roleName = strtoupper((string) ($user['role'] ?? (function_exists('current_role') ? current_role() : 'STAFF')));
$doctorId = null;

if ($isDoctor) {
  $doctorId = (int) ($user['linked_doctor_id'] ?? 0) ?: null;
}

$doctorUnlinked = $isDoctor && !$doctorId;

$patients = patients_options();
$doctors = doctors_options();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
  if ($isDoctor) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
  }

  verify_csrf_or_die();
  appointments_create($_POST);
  flash_add('success', 'Appointment created.');
  redirect('./manage-appointments.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id > 0) {
    if ($isDoctor) {
      if ($doctorUnlinked) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
      }

      $row = appointments_get($id);

      if (!$row || !$doctorId || (int) $row['doctor_id'] !== $doctorId) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
      }

      appointments_update($id, [
        'patient_id' => $row['patient_id'],
        'doctor_id' => $row['doctor_id'],
        'appointment_date' => $row['appointment_date'],
        'status' => $_POST['status'] ?? $row['status'],
        'notes' => $_POST['notes'] ?? $row['notes'],
      ]);
    } else {
      appointments_update($id, $_POST);
    }

    flash_add('success', 'Appointment updated.');
  }

  redirect('./manage-appointments.php');
  exit;
}

/* Secure appointment deletion: POST + CSRF */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
  if ($isDoctor) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
  }

  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id > 0) {
    appointments_delete($id);
    flash_add('success', 'Appointment deleted.');
  }

  redirect('./manage-appointments.php');
  exit;
}

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId ? appointments_get($editId) : null;

$p = get_pagination_params(10);
$perPage = (int) ($p['per'] ?? $p['limit'] ?? 10);
if ($perPage <= 0) {
  $perPage = 10;
}

if ($doctorUnlinked) {
  flash_add('error', 'Your account is not linked to a doctor profile. Please contact an administrator.');
  $data = ['rows' => [], 'total' => 0];
  $rows = [];
  $pages = 1;
} elseif ($isDoctor && $doctorId !== null) {
  $data = appointments_list_for_doctor($doctorId, $p['q'], $p['limit'], $p['offset']);
  $rows = $data['rows'] ?? [];
  $pages = (int) ceil(max(1, (int) ($data['total'] ?? 0)) / $perPage);
} else {
  $data = appointments_list($p['q'], $p['limit'], $p['offset']);
  $rows = $data['rows'] ?? [];
  $pages = (int) ceil(max(1, (int) ($data['total'] ?? 0)) / $perPage);
}

$scheduledCount = 0;
$completedCount = 0;
$cancelledCount = 0;

foreach ($rows as $appointment) {
  $status = strtolower((string) ($appointment['status'] ?? 'scheduled'));

  if ($status === 'scheduled') {
    $scheduledCount++;
  } elseif ($status === 'completed') {
    $completedCount++;
  } elseif ($status === 'cancelled') {
    $cancelledCount++;
  }
}

$dtVal = '';
if ($editRow) {
  $dt = (string) ($editRow['appointment_date'] ?? '');
  if ($dt !== '' && strpos($dt, ' ') !== false) {
    $dtVal = str_replace(' ', 'T', substr($dt, 0, 16));
  } else {
    $dtVal = $dt;
  }
}

$csrf = htmlspecialchars((string) csrf_token(), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#062835">
  <title>Appointment Management | HPMRMS</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
    rel="stylesheet">

  <style>
    * {
      box-sizing: border-box;
      font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', sans-serif);
    }

    body {
      background: var(--hpm-bg, #f4f7fb);
      color: #172033;
      margin: 0;
    }

    .appt-main {
      min-height: 100vh;
      margin-left: var(--hpm-sidebar-width, 270px);
      padding: 24px 16px;
      transition: margin-left .25s ease;
    }

    @media (min-width: 768px) {
      .appt-main {
        padding: 30px 28px;
      }
    }

    @media (max-width: 768px) {
      .appt-main {
        margin-left: 0 !important;
        padding-top: 86px !important;
      }
    }

    .page-shell {
      max-width: 1480px;
      margin: 0 auto;
    }

    /* Audit & Activity Center inspired Hero Banner */
    .hero-banner {
      position: relative;
      overflow: hidden;
      border-radius: 20px;
      padding: 28px 30px;
      color: #f8fafc;
      background: radial-gradient(circle at 92% 28%, rgba(45, 212, 191, .22), transparent 42%),
        linear-gradient(125deg, #052633 0%, #093d4d 54%, #0d5d6b 100%);
      box-shadow: 0 16px 36px rgba(5, 38, 51, .16);
    }

    .hero-banner::after {
      content: "";
      position: absolute;
      width: 320px;
      height: 320px;
      right: -95px;
      bottom: -140px;
      border-radius: 50%;
      border: 1px solid rgba(255, 255, 255, .11);
      pointer-events: none;
    }

    .hero-content {
      position: relative;
      z-index: 1;
    }

    .hero-crumb {
      font-size: 12px;
      color: rgba(226, 232, 240, .72);
      margin-bottom: 12px;
      font-weight: 500;
    }

    .hero-pill {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 5px 11px;
      border-radius: 999px;
      background: rgba(15, 118, 110, .42);
      border: 1px solid rgba(94, 234, 212, .28);
      color: #99f6e4;
      font-size: 10.5px;
      font-weight: 800;
      letter-spacing: .08em;
      text-transform: uppercase;
      margin-bottom: 12px;
    }

    .hero-pill-dot {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: #2dd4bf;
    }

    .hero-btn-ghost {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 10px 15px;
      border-radius: 10px;
      font-size: 12.5px;
      font-weight: 700;
      color: #e2e8f0;
      background: rgba(255, 255, 255, .08);
      border: 1px solid rgba(255, 255, 255, .18);
      text-decoration: none;
      transition: background .2s ease;
    }

    .hero-btn-ghost:hover {
      background: rgba(255, 255, 255, .16);
    }

    .hero-btn-teal {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 10px 16px;
      border-radius: 10px;
      font-size: 12.5px;
      font-weight: 700;
      color: #042f2e;
      background: #5eead4;
      border: 1px solid rgba(255, 255, 255, .25);
      text-decoration: none;
      transition: background .2s ease, transform .15s ease;
    }

    .hero-btn-teal:hover {
      background: #99f6e4;
      transform: translateY(-1px);
    }

    .hero-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 18px;
      margin-top: 20px;
      padding-top: 14px;
      border-top: 1px solid rgba(255, 255, 255, .12);
      font-size: 12px;
      color: rgba(226, 232, 240, .82);
    }

    .hero-meta strong {
      color: #ffffff;
      font-weight: 700;
    }

    .panel {
      background: var(--hpm-surface, #fff);
      border: 1px solid var(--hpm-border, #e2e8f0);
      border-radius: 15px;
      box-shadow: 0 2px 8px rgba(15, 23, 42, .035);
    }

    .stat-card {
      transition: transform .2s ease, box-shadow .2s ease;
    }

    .stat-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 10px 22px rgba(15, 23, 42, .06);
    }

    .stat-icon {
      width: 44px;
      height: 44px;
      display: flex;
      align-items: center;
      justify-content: center;
      border-radius: 12px;
      flex-shrink: 0;
    }

    .form-control {
      width: 100%;
      min-height: 42px;
      padding: 10px 12px;
      border: 1px solid #cbd5e1;
      border-radius: 9px;
      background: #fff;
      color: #1e293b;
      font-size: 13px;
      outline: none;
    }

    .form-control:focus {
      border-color: #0d9488;
      box-shadow: 0 0 0 3px rgba(13, 148, 136, .14);
    }

    .form-control:disabled {
      background: #f1f5f9;
      color: #64748b;
      cursor: not-allowed;
    }

    .field-label {
      display: block;
      font-size: 13px;
      font-weight: 600;
      color: #334155;
      margin-bottom: 7px;
    }

    .table-row:hover {
      background: #f8fafc;
    }

    .action-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
      padding: 7px 11px;
      border-radius: 8px;
      font-size: 12px;
      font-weight: 600;
      transition: all .15s ease;
      white-space: nowrap;
    }

    .btn-primary {
      background: #0f766e;
      color: #fff;
    }

    .btn-primary:hover {
      background: #115e59;
    }

    .btn-secondary {
      background: #fff;
      border: 1px solid #cbd5e1;
      color: #475569;
    }

    .btn-secondary:hover {
      background: #f8fafc;
    }

    .btn-danger {
      background: #fff;
      border: 1px solid #fecaca;
      color: #dc2626;
    }

    .btn-danger:hover {
      background: #fef2f2;
    }

    .status-badge {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 5px 10px;
      border-radius: 20px;
      font-size: 11px;
      font-weight: 700;
      border: 1px solid transparent;
      white-space: nowrap;
    }

    .status-dot {
      width: 6px;
      height: 6px;
      border-radius: 50%;
      background: currentColor;
    }

    .status-scheduled {
      background: #fffbeb;
      color: #b45309;
      border-color: #fde68a;
    }

    .status-completed {
      background: #ecfdf5;
      color: #047857;
      border-color: #a7f3d0;
    }

    .status-cancelled {
      background: #fef2f2;
      color: #b91c1c;
      border-color: #fecaca;
    }

    .status-default {
      background: #f1f5f9;
      color: #475569;
      border-color: #e2e8f0;
    }

    .section-heading {
      font-size: 15px;
      font-weight: 700;
      color: #1e293b;
    }

    .section-description {
      font-size: 12px;
      color: #64748b;
      margin-top: 4px;
    }
  </style>
</head>

<body>
  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="appt-main">
    <div class="page-shell">

      <!-- Hero Header (Audit & Activity Center style) -->
      <section class="hero-banner mb-7">
        <div class="hero-content">
          <div class="hero-crumb">Dashboard / Clinical Operations</div>
          <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
            <div>
              <div class="hero-pill">
                <span class="hero-pill-dot"></span>
                <span>Appointment Workflow</span>
              </div>
              <h1 class="text-2xl md:text-3xl font-extrabold tracking-tight text-white">
                <?= $editRow ? 'Edit Appointment' : 'Appointment Management' ?>
              </h1>
              <p class="text-sm text-slate-200/90 mt-2 max-w-2xl leading-relaxed">
                Schedule patient visits, coordinate doctors and review appointment statuses across hospital records.
              </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
              <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
              <?php if (!$isDoctor): ?>
                <a href="./manage-appointments.php" class="hero-btn-teal">+ New Appointment</a>
              <?php endif; ?>
            </div>
          </div>

          <div class="hero-meta">
            <span>Records: <strong><?= number_format((int) ($data['total'] ?? 0)) ?></strong></span>
            <span>Page: <strong><?= (int) $p['page'] ?> / <?= (int) $pages ?></strong></span>
            <span>Role: <strong><?= htmlspecialchars($roleName, ENT_QUOTES, 'UTF-8') ?></strong></span>
          </div>
        </div>
      </section>

      <?php render_flash(); ?>

      <?php if ($doctorUnlinked): ?>
        <div class="panel border-amber-200 bg-amber-50 p-4 mb-6">
          <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-lg bg-amber-100 flex items-center justify-center text-amber-700">&#9888;</div>
            <div>
              <h3 class="font-bold text-amber-900 text-sm">Doctor Profile Not Linked</h3>
              <p class="text-xs text-amber-800 mt-1">
                Your account is not linked to a doctor profile. Please contact your system administrator to resolve this
                issue.
              </p>
            </div>
          </div>
        </div>
      <?php endif; ?>

      <!-- Overview Statistics -->
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-7">
        <div class="panel stat-card p-5">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-slate-500">Total Appointments</p>
              <h3
                class="text-3xl font-bold text-slate-900 mt-2 tabular-nums"><?= number_format((int) ($data['total'] ?? 0)) ?></h3>
            </div>
            <div class="stat-icon bg-teal-50 text-teal-700 text-xl">&#9638;</div>
          </div>
          <div class="flex items-center gap-2 mt-4 pt-3 border-t border-slate-100">
            <span class="text-xs text-teal-700 font-semibold">Appointment records</span>
            <span class="text-xs text-slate-400">Matching current search</span>
          </div>
        </div>

        <div class="panel stat-card p-5">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-slate-500">Scheduled</p>
              <h3 class="text-3xl font-bold text-amber-600 mt-2 tabular-nums"><?= number_format($scheduledCount) ?></h3>
            </div>
            <div class="stat-icon bg-amber-50 text-amber-600 text-xl">&#9719;</div>
          </div>
          <div class="flex items-center gap-2 mt-4 pt-3 border-t border-slate-100">
            <span class="w-2 h-2 rounded-full bg-amber-500"></span>
            <span class="text-xs text-slate-500">On this page</span>
          </div>
        </div>

        <div class="panel stat-card p-5">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-slate-500">Completed</p>
              <h3
                class="text-3xl font-bold text-emerald-600 mt-2 tabular-nums"><?= number_format($completedCount) ?></h3>
            </div>
            <div class="stat-icon bg-emerald-50 text-emerald-600 text-xl">&#10003;</div>
          </div>
          <div class="flex items-center gap-2 mt-4 pt-3 border-t border-slate-100">
            <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
            <span class="text-xs text-slate-500">On this page</span>
          </div>
        </div>

        <div class="panel stat-card p-5">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-slate-500">Cancelled</p>
              <h3 class="text-3xl font-bold text-red-600 mt-2 tabular-nums"><?= number_format($cancelledCount) ?></h3>
            </div>
            <div class="stat-icon bg-red-50 text-red-600 text-xl">&#10005;</div>
          </div>
          <div class="flex items-center gap-2 mt-4 pt-3 border-t border-slate-100">
            <span class="w-2 h-2 rounded-full bg-red-500"></span>
            <span class="text-xs text-slate-500">On this page</span>
          </div>
        </div>
      </div>

      <!-- Appointment Form -->
      <?php if (!($isDoctor && !$editRow)): ?>
        <div class="panel overflow-hidden mb-8">
          <div class="flex items-center justify-between gap-4 px-5 md:px-6 py-5 border-b border-slate-100 bg-slate-50/70">
            <div class="flex items-center gap-3">
              <div class="w-10 h-10 rounded-xl bg-teal-100 text-teal-800 flex items-center justify-center text-lg">
        <?= $editRow ? '&#9998;' : '+' ?>
              </div>
              <div>
                <h2 class="section-heading"><?= $editRow ? 'Appointment Information' : 'Create New Appointment' ?></h2>
                <p class="section-description">
        <?= $editRow ? 'Review and update appointment details.' : 'Complete the information below to register a new appointment.' ?>
                </p>
              </div>
            </div>
            <span
              class="hidden sm:inline-flex items-center rounded-full bg-teal-50 text-teal-800 border border-teal-200 px-3 py-1 text-xs font-semibold">
        <?= $editRow ? 'EDIT MODE' : 'NEW RECORD' ?>
            </span>
          </div>

          <form method="post" class="p-5 md:p-6 space-y-6">
            <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>">
        <?php if ($editRow): ?>
          <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
        <?php endif; ?>

            <div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-5">
              <label>
                <span class="field-label">Patient <span class="text-red-500">*</span></span>
                <select name="patient_id" required class="form-control" <?= $isDoctor ? 'disabled' : '' ?>>
        <?php foreach ($patients as $pt): ?>
          <option value="<?= (int) $pt['id'] ?>"
          <?= $editRow && (int) $editRow['patient_id'] === (int) $pt['id'] ? 'selected' : '' ?>>
          <?= htmlspecialchars((string) $pt['first_name'] . ' ' . (string) $pt['last_name'], ENT_QUOTES, 'UTF-8') ?>
          </option>
        <?php endforeach; ?>
                </select>
              </label>

              <label>
                <span class="field-label">Assigned Doctor <span class="text-red-500">*</span></span>
                <select name="doctor_id" required class="form-control" <?= $isDoctor ? 'disabled' : '' ?>>
        <?php foreach ($doctors as $d): ?>
          <option value="<?= (int) $d['id'] ?>"
          <?= $editRow && (int) $editRow['doctor_id'] === (int) $d['id'] ? 'selected' : '' ?>>
          <?= htmlspecialchars((string) $d['first_name'] . ' ' . (string) $d['last_name'], ENT_QUOTES, 'UTF-8') ?>
          </option>
        <?php endforeach; ?>
                </select>
              </label>

              <label>
                <span class="field-label">Appointment Date &amp; Time <span class="text-red-500">*</span></span>
                <input class="form-control" name="appointment_date" type="datetime-local"
                  value="<?= htmlspecialchars($dtVal, ENT_QUOTES, 'UTF-8') ?>" required
        <?= $isDoctor ? 'disabled' : '' ?>>
              </label>

              <label>
                <span class="field-label">Appointment Status</span>
                <select name="status" class="form-control">
        <?php foreach (['scheduled', 'completed', 'cancelled'] as $st): ?>
          <option value="<?= $st ?>" <?= ($editRow['status'] ?? 'scheduled') === $st ? 'selected' : '' ?>>
          <?= ucfirst($st) ?>
          </option>
        <?php endforeach; ?>
                </select>
              </label>
            </div>

            <label>
              <span class="field-label">Appointment Notes</span>
              <textarea class="form-control resize-y" name="notes" rows="3"
                placeholder="Enter relevant appointment notes..."><?= htmlspecialchars((string) ($editRow['notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
            </label>

        <?php if ($isDoctor): ?>
          <div class="rounded-lg border border-teal-100 bg-teal-50 p-4 text-xs text-teal-900">
            You can update the appointment status and notes. Patient, assigned doctor, and appointment date cannot be
            changed.
          </div>
        <?php endif; ?>

            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

            <div class="flex flex-wrap items-center justify-between gap-3 pt-4 border-t border-slate-100">
              <p class="text-xs text-slate-400"><span class="text-red-500">*</span> Required fields</p>
              <div class="flex items-center gap-3">
        <?php if ($editRow): ?>
          <a href="./manage-appointments.php" class="action-btn btn-secondary px-5 py-2.5">Cancel</a>
        <?php endif; ?>
                <button type="submit" class="action-btn btn-primary px-5 py-2.5">
        <?= $editRow ? '&#10003; Save Changes' : '+ Create Appointment' ?>
                </button>
              </div>
            </div>
          </form>
        </div>
      <?php endif; ?>

      <!-- Search Panel -->
      <div class="panel p-4 mb-5">
        <form method="get" class="flex flex-col sm:flex-row gap-3">
          <div class="flex-1 relative">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">&#8981;</span>
            <input type="search" name="q" placeholder="Search patient, doctor or appointment status..."
              value="<?= htmlspecialchars((string) ($p['q'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" class="form-control pl-10">
          </div>
          <button type="submit" class="action-btn btn-primary px-5 py-2.5">Search Records</button>
          <?php if (($p['q'] ?? '') !== ''): ?>
            <a href="./manage-appointments.php" class="action-btn btn-secondary px-5 py-2.5">Clear Search</a>
          <?php endif; ?>
        </form>
      </div>

      <!-- Appointments Table -->
      <div class="panel overflow-hidden">
        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200">
              <tr>
                <th class="text-left px-5 py-4 text-xs font-bold uppercase tracking-wider text-slate-500">Date &amp;
                  Time</th>
                <th class="text-left px-5 py-4 text-xs font-bold uppercase tracking-wider text-slate-500">Patient</th>
                <?php if (!$isDoctor): ?>
                  <th class="text-left px-5 py-4 text-xs font-bold uppercase tracking-wider text-slate-500">Assigned
                    Doctor</th>
                <?php endif; ?>
                <th class="text-left px-5 py-4 text-xs font-bold uppercase tracking-wider text-slate-500">Status</th>
                <th class="text-right px-5 py-4 text-xs font-bold uppercase tracking-wider text-slate-500">Actions</th>
              </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rows as $r): ?>
                <?php
                $st = (string) ($r['status'] ?? 'scheduled');
                $statusClass = match ($st) {
                  'completed' => 'status-completed',
                  'cancelled' => 'status-cancelled',
                  'scheduled' => 'status-scheduled',
                  default => 'status-default',
                };
                $pf = (string) ($r['pf'] ?? '');
                $pl = (string) ($r['pl'] ?? '');
                $initials = strtoupper(substr($pf, 0, 1) . substr($pl, 0, 1));
                ?>
                <tr class="table-row">
                  <td class="px-5 py-4 whitespace-nowrap font-semibold text-slate-800 text-xs">
                <?= htmlspecialchars((string) ($r['appointment_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                  </td>
                  <td class="px-5 py-4">
                    <div class="flex items-center gap-3">
                      <div
                        class="w-9 h-9 rounded-full bg-teal-50 text-teal-800 flex items-center justify-center text-xs font-bold uppercase">
                <?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?>
                      </div>
                      <span class="font-semibold text-slate-800 text-xs">
                <?= htmlspecialchars(trim($pf . ' ' . $pl), ENT_QUOTES, 'UTF-8') ?>
                      </span>
                    </div>
                  </td>
                <?php if (!$isDoctor): ?>
                  <td class="px-5 py-4 text-xs text-slate-700 font-medium">
                  <?= htmlspecialchars(trim((string) ($r['df'] ?? '') . ' ' . (string) ($r['dl'] ?? '')), ENT_QUOTES, 'UTF-8') ?>
                  </td>
                <?php endif; ?>
                  <td class="px-5 py-4">
                    <span class="status-badge <?= $statusClass ?>">
                      <span class="status-dot"></span>
                <?= htmlspecialchars(ucfirst($st), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                  </td>
                  <td class="px-5 py-4 text-right whitespace-nowrap">
                    <div class="inline-flex items-center justify-end gap-2">
                      <a class="action-btn border border-teal-200 text-teal-800 hover:bg-teal-50"
                        href="?edit=<?= (int) $r['id'] ?>">Edit</a>

                <?php if ($isDoctor && $doctorId && (int) ($r['doctor_id'] ?? 0) === (int) $doctorId && ($r['status'] ?? 'scheduled') !== 'cancelled'): ?>
                  <a class="action-btn border border-emerald-200 text-emerald-700 hover:bg-emerald-50"
                    href="manage-treatments.php?appointment_id=<?= (int) $r['id'] ?>">+ Treatment</a>
                <?php endif; ?>

                <?php if (!$isDoctor): ?>
                  <form method="POST" action="./manage-appointments.php" class="inline"
                    onsubmit="return confirm('Delete appointment?')">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <button type="submit" class="action-btn btn-danger">Delete</button>
                  </form>
                <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>

              <?php if (!$rows): ?>
                <tr>
                  <td colspan="<?= $isDoctor ? 4 : 5 ?>" class="px-5 py-16 text-center">
                    <h3 class="text-base font-bold text-slate-800">No Appointments Found</h3>
                    <p class="text-xs text-slate-500 mt-2">No appointment records match your current search.</p>
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div
          class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 px-5 py-4 border-t border-slate-100 bg-slate-50/60">
          <p class="text-xs text-slate-500">Showing <strong class="text-slate-700"><?= count($rows) ?></strong> records
            on this page.</p>
          <p class="text-xs text-slate-400">HPMRMS Appointment Records</p>
        </div>
      </div>

      <?php if ($pages > 1): ?>
        <nav aria-label="Appointment pagination" class="mt-5 flex flex-wrap items-center gap-2">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
          <a href="?page=<?= $i ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode((string) ($p['q'] ?? '')) ?>"
            class="min-w-9 h-9 px-3 inline-flex items-center justify-center rounded-lg border text-xs font-semibold
                            <?= $i === (int) $p['page'] ? 'bg-teal-700 text-white border-teal-700' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-100' ?>">
          <?= $i ?>
          </a>
        <?php endfor; ?>
        </nav>
      <?php endif; ?>

      <footer
        class="mt-10 pt-5 border-t border-slate-200 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-slate-400">
        <span>HPMRMS &middot; Hospital Patient and Medical Record Management System</span>
        <span>&copy; <?= date('Y') ?> HPMRMS. All rights reserved.</span>
      </footer>
    </div>
  </main>
</body>
</html>