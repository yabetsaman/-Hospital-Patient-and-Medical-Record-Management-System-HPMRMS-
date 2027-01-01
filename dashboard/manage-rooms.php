<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

require_any_role([ROLE_ADMIN, ROLE_STAFF, 'RECEPTIONIST', 'NURSE']);

$isAdmin = has_role(ROLE_ADMIN);
$isStaff = has_role(ROLE_STAFF);

function rooms_h($value): string
{
  return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// CREATE ROOM
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_room') {
  verify_csrf_or_die();

  rooms_create($_POST);
  flash_add('success', 'Room added.');
  redirect('./manage-rooms.php');
  exit;
}

// UPDATE ROOM
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_room') {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id > 0) {
    rooms_update($id, $_POST);
    flash_add('success', 'Room updated.');
  }

  redirect('./manage-rooms.php');
  exit;
}

// DELETE ROOM, DISCHARGE, AND DELETE ADMISSION
if (
  $_SERVER['REQUEST_METHOD'] === 'POST' &&
  in_array($_POST['action'] ?? '', ['delete_room', 'discharge', 'delete_admission'], true)
) {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id <= 0) {
    http_response_code(400);
    exit('Invalid ID.');
  }

  $action = $_POST['action'];

  if ($action === 'delete_room') {
    rooms_delete($id);
    flash_add('success', 'Room deleted.');
  } elseif ($action === 'discharge') {
    admissions_discharge($id);
    flash_add('success', 'Patient discharged.');
  } elseif ($action === 'delete_admission') {
    admissions_delete($id);
    flash_add('success', 'Admission deleted.');
  }

  redirect('./manage-rooms.php');
  exit;
}

// ADMIT PATIENT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'admit') {
  verify_csrf_or_die();

  admissions_create($_POST);
  flash_add('success', 'Patient admitted.');
  redirect('./manage-rooms.php');
  exit;
}

// UPDATE ADMISSION
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_admission') {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id > 0) {
    admissions_update($id, $_POST);
    flash_add('success', 'Admission updated.');
  }

  redirect('./manage-rooms.php');
  exit;
}

// Separate pagination params for Rooms and Admissions
$rPage = max(1, (int) ($_GET['rpage'] ?? $_GET['page'] ?? 1));
$rPer = max(1, min(100, (int) ($_GET['rper'] ?? $_GET['per'] ?? 10)));
$rQ = trim((string) ($_GET['rq'] ?? $_GET['q'] ?? ''));
$rOffset = ($rPage - 1) * $rPer;

$roomsData = rooms_list($rQ, $rPer, $rOffset);
$rooms = $roomsData['rows'] ?? [];
$roomsPages = (int) ceil(max(1, (int) ($roomsData['total'] ?? 0)) / $rPer);

$patients = patients_options();
$prefillPatientId = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;

$availableRooms = rooms_options_available();

$roomEditId = isset($_GET['edit_room']) ? (int) $_GET['edit_room'] : 0;
$roomEditRow = $roomEditId ? rooms_get($roomEditId) : null;

$aPage = max(1, (int) ($_GET['apage'] ?? $_GET['page'] ?? 1));
$aPer = max(1, min(100, (int) ($_GET['aper'] ?? $_GET['per'] ?? 10)));
$aQ = trim((string) ($_GET['aq'] ?? $_GET['q'] ?? ''));
$aOffset = ($aPage - 1) * $aPer;

$admData = admissions_list($aQ, $aPer, $aOffset);
$admissions = $admData['rows'] ?? [];
$admPages = (int) ceil(max(1, (int) ($admData['total'] ?? 0)) / $aPer);

$admEditId = isset($_GET['edit_admission']) ? (int) $_GET['edit_admission'] : 0;
$admEditRow = $admEditId ? admissions_get($admEditId) : null;

$totalRooms = (int) ($roomsData['total'] ?? 0);
$totalAdmissions = (int) ($admData['total'] ?? 0);

$availableCount = 0;
$occupiedCount = 0;
$maintenanceCount = 0;
$activeAdmissionsCount = 0;

foreach ($rooms as $room) {
  $status = strtolower((string) ($room['status'] ?? ''));

  if ($status === 'available') {
    $availableCount++;
  } elseif ($status === 'occupied') {
    $occupiedCount++;
  } elseif ($status === 'maintenance') {
    $maintenanceCount++;
  }
}

foreach ($admissions as $admission) {
  if (($admission['discharged_on'] ?? null) === null) {
    $activeAdmissionsCount++;
  }
}

$admDtVal = '';

if ($admEditRow) {
  $dt = (string) ($admEditRow['admitted_on'] ?? '');

  if ($dt !== '' && strpos($dt, ' ') !== false) {
    $admDtVal = str_replace(' ', 'T', substr($dt, 0, 16));
  } else {
    $admDtVal = $dt;
  }
}

$csrf = rooms_h(function_exists('csrf_token') ? (string) csrf_token() : '');
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#062835">

  <title>Rooms &amp; Admissions Management | HPMRMS</title>

  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
    rel="stylesheet">

  <style>
    :root {
      --border: #e2e8f0;
    }

    * {
      box-sizing: border-box;
      font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', system-ui, -apple-system, sans-serif);
    }

    body {
      background: var(--hpm-bg, #f3f6f9);
      color: #334155;
      margin: 0;
    }

    .rooms-main {
      min-height: 100vh;
      margin-left: var(--hpm-sidebar-width, 270px);
      padding: 24px 16px;
      transition: margin-left .25s ease;
    }

    @media (min-width: 768px) {
      .rooms-main {
        padding: 30px 28px;
      }
    }

    @media (max-width: 768px) {
      .rooms-main {
        margin-left: 0 !important;
        padding-top: 86px !important;
      }
    }

    .page-container {
      width: 100%;
      max-width: 1400px;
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

    .surface {
      background: var(--hpm-surface, #fff);
      border: 1px solid var(--hpm-border, var(--border));
      border-radius: 16px;
      box-shadow: 0 4px 18px rgba(15, 23, 42, .035);
    }

    .stat-card {
      display: flex;
      align-items: center;
      gap: 15px;
      padding: 19px;
      transition: transform .2s ease, box-shadow .2s ease;
    }

    .stat-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 24px rgba(15, 23, 42, .06);
    }

    .stat-icon {
      display: flex;
      width: 47px;
      height: 47px;
      flex-shrink: 0;
      align-items: center;
      justify-content: center;
      border-radius: 13px;
    }

    .form-label {
      display: block;
      margin-bottom: 8px;
      color: #334155;
      font-size: 13px;
      font-weight: 650;
    }

    .form-control {
      display: block;
      width: 100%;
      min-height: 44px;
      border: 1px solid #cbd5e1;
      border-radius: 10px;
      padding: 10px 13px;
      background: #fff;
      color: #0f172a;
      font-size: 13px;
      outline: none;
      transition: border-color .2s ease, box-shadow .2s ease;
    }

    .form-control:hover {
      border-color: #94a3b8;
    }

    .form-control:focus {
      border-color: #0d9488;
      box-shadow: 0 0 0 3px rgba(13, 148, 136, .13);
    }

    .section-heading {
      display: flex;
      align-items: center;
      gap: 9px;
      margin-bottom: 18px;
      color: #334155;
      font-size: 12px;
      font-weight: 800;
      letter-spacing: .075em;
      text-transform: uppercase;
    }

    .section-heading::before {
      width: 4px;
      height: 17px;
      border-radius: 5px;
      background: #0f766e;
      content: "";
    }

    .primary-btn {
      display: inline-flex;
      min-height: 42px;
      align-items: center;
      justify-content: center;
      gap: 8px;
      border: 1px solid #0f766e;
      border-radius: 10px;
      padding: 10px 16px;
      background: #0f766e;
      color: #fff;
      font-size: 13px;
      font-weight: 650;
      text-decoration: none;
      cursor: pointer;
      transition: all .2s ease;
    }

    .primary-btn:hover {
      border-color: #115e59;
      background: #115e59;
    }

    .secondary-btn {
      display: inline-flex;
      min-height: 40px;
      align-items: center;
      justify-content: center;
      gap: 7px;
      border: 1px solid #cbd5e1;
      border-radius: 9px;
      padding: 9px 13px;
      background: #fff;
      color: #475569;
      font-size: 12px;
      font-weight: 650;
      text-decoration: none;
      transition: all .2s ease;
    }

    .secondary-btn:hover {
      border-color: #94a3b8;
      background: #f8fafc;
    }

    .action-btn {
      display: inline-flex;
      min-height: 32px;
      align-items: center;
      justify-content: center;
      gap: 5px;
      border: 1px solid;
      border-radius: 8px;
      padding: 6px 10px;
      font-size: 11px;
      font-weight: 700;
      text-decoration: none;
      cursor: pointer;
      transition: all .2s ease;
    }

    .edit-btn {
      border-color: #99f6e4;
      background: #f0fdfa;
      color: #0f766e;
    }

    .edit-btn:hover {
      background: #ccfbf1;
    }

    .delete-btn {
      border-color: #fecaca;
      background: #fff;
      color: #dc2626;
    }

    .delete-btn:hover {
      background: #fef2f2;
    }

    .discharge-btn {
      border-color: #a7f3d0;
      background: #ecfdf5;
      color: #047857;
    }

    .discharge-btn:hover {
      background: #d1fae5;
    }

    .table-head {
      background: #f8fafc;
    }

    .table-head th {
      padding: 14px 17px;
      color: #64748b;
      font-size: 10px;
      font-weight: 800;
      letter-spacing: .065em;
      text-transform: uppercase;
    }

    .table-cell {
      padding: 14px 17px;
      vertical-align: middle;
    }

    .table-row:hover {
      background: #f8fafc;
    }

    .pagination-link {
      display: inline-flex;
      min-width: 35px;
      height: 35px;
      align-items: center;
      justify-content: center;
      border: 1px solid #e2e8f0;
      border-radius: 9px;
      padding: 0 10px;
      background: #fff;
      color: #475569;
      font-size: 12px;
      font-weight: 650;
      text-decoration: none;
      transition: all .15s ease;
    }

    .pagination-link:hover {
      border-color: #99f6e4;
      background: #f0fdfa;
      color: #0f766e;
    }

    .pagination-active {
      border-color: #0f766e;
      background: #0f766e;
      color: #fff;
    }

    .status-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      border: 1px solid;
      border-radius: 999px;
      padding: 5px 10px;
      font-size: 10px;
      font-weight: 750;
      text-transform: capitalize;
    }

    .status-badge::before {
      width: 6px;
      height: 6px;
      border-radius: 50%;
      background: currentColor;
      content: "";
    }

    .status-available,
    .status-active {
      border-color: #a7f3d0;
      background: #ecfdf5;
      color: #047857;
    }

    .status-occupied {
      border-color: #99f6e4;
      background: #f0fdfa;
      color: #0f766e;
    }

    .status-maintenance {
      border-color: #fde68a;
      background: #fffbeb;
      color: #b45309;
    }

    .status-discharged {
      border-color: #e2e8f0;
      background: #f8fafc;
      color: #64748b;
    }

    .table-scroll {
      overflow-x: auto;
      scrollbar-width: thin;
    }
  </style>
</head>

<body class="min-h-screen">

  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="rooms-main">
    <div class="page-container">

      <!-- Hero Banner (Audit & Activity Center style) -->
      <section class="hero-banner mb-7">
        <div class="hero-content">
          <div class="hero-crumb">Dashboard / Inpatient Operations</div>
          <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
            <div>
              <div class="hero-pill">
                <span class="hero-pill-dot"></span>
                <span>Ward &amp; Admissions</span>
              </div>
              <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                <?= $roomEditRow ? 'Edit Room' : ($admEditRow ? 'Edit Admission' : 'Rooms &amp; Admissions') ?>
              </h1>
              <p class="mt-2 text-sm text-slate-200/90 max-w-2xl leading-relaxed">
                Manage hospital rooms, patient admissions, room availability, and discharge records.
              </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
              <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
              <a href="#room-form" class="hero-btn-teal">+ New Room</a>
              <a href="#admission-form" class="hero-btn-ghost">+ Admit Patient</a>
            </div>
          </div>

          <div class="hero-meta">
            <span>Rooms: <strong><?= number_format($totalRooms) ?></strong></span>
            <span>Admissions: <strong><?= number_format($totalAdmissions) ?></strong></span>
            <span>Active (page): <strong><?= number_format($activeAdmissionsCount) ?></strong></span>
            <span>Pages: <strong>R <?= $rPage ?>/<?= $roomsPages ?> &middot; A
              <?= $aPage ?>/<?= $admPages ?></strong></span>
          </div>
        </div>
      </section>

      <?php render_flash(); ?>

      <!-- Summary Cards -->
      <section class="mb-7 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="surface stat-card">
          <div class="stat-icon bg-teal-50 text-teal-700">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
              stroke="currentColor" stroke-width="1.7">
              <path stroke-linecap="round" stroke-linejoin="round" d="M3 21h18M5 21V7l8-4 6 4v14M9 21v-6h6v6" />
            </svg>
          </div>
          <div>
            <p class="text-xs font-semibold text-slate-500">Total Rooms</p>
            <p class="mt-1 text-2xl font-extrabold tracking-tight text-slate-900"><?= $totalRooms ?></p>
          </div>
        </div>

        <div class="surface stat-card">
          <div class="stat-icon bg-emerald-50 text-emerald-600">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
              stroke="currentColor" stroke-width="1.7">
              <path stroke-linecap="round" stroke-linejoin="round" d="M5 12h14M12 5v14M4 4h16v16H4z" />
            </svg>
          </div>
          <div>
            <p class="text-xs font-semibold text-slate-500">Available Rooms (page)</p>
            <p class="mt-1 text-2xl font-extrabold tracking-tight text-emerald-700"><?= $availableCount ?></p>
          </div>
        </div>

        <div class="surface stat-card">
          <div class="stat-icon bg-amber-50 text-amber-600">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
              stroke="currentColor" stroke-width="1.7">
              <circle cx="12" cy="12" r="9" />
              <path stroke-linecap="round" stroke-linejoin="round" d="M12 7v5l3 2" />
            </svg>
          </div>
          <div>
            <p class="text-xs font-semibold text-slate-500">Occupied Rooms (page)</p>
            <p class="mt-1 text-2xl font-extrabold tracking-tight text-amber-700"><?= $occupiedCount ?></p>
          </div>
        </div>

        <div class="surface stat-card">
          <div class="stat-icon bg-cyan-50 text-cyan-700">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
              stroke="currentColor" stroke-width="1.7">
              <path stroke-linecap="round" stroke-linejoin="round"
                d="M3 12h18M12 3v18M5.6 5.6l12.8 12.8M18.4 5.6 5.6 18.4" />
            </svg>
          </div>
          <div>
            <p class="text-xs font-semibold text-slate-500">Admissions Listed</p>
            <p class="mt-1 text-2xl font-extrabold tracking-tight text-slate-900"><?= $totalAdmissions ?></p>
          </div>
        </div>
      </section>

      <!-- Room Form -->
      <section id="room-form" class="surface mb-7 overflow-hidden">
        <div class="flex items-center gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
          <div>
            <h2 class="text-base font-bold text-slate-900">
              <?= $roomEditRow ? 'Update Room Details' : 'Add New Room' ?>
            </h2>
            <p class="mt-1 text-xs text-slate-500">Enter the room number, category, and availability status.</p>
          </div>
          <?php if ($roomEditRow): ?>
            <span
              class="ml-auto rounded-full border border-amber-100 bg-amber-50 px-3 py-1 text-[10px] font-bold uppercase tracking-wide text-amber-700">
              Editing #<?= (int) $roomEditRow['id'] ?>
            </span>
          <?php endif; ?>
        </div>

        <form method="post" class="p-5 sm:p-6">
          <input type="hidden" name="action" value="<?= $roomEditRow ? 'update_room' : 'create_room' ?>">
          <?php if ($roomEditRow): ?>
            <input type="hidden" name="id" value="<?= (int) $roomEditRow['id'] ?>">
          <?php endif; ?>
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

          <h3 class="section-heading">Room Information</h3>

          <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
            <div>
              <label class="form-label">Room Number <span class="text-red-500">*</span></label>
              <input class="form-control" name="room_number" placeholder="e.g. R-101"
                value="<?= rooms_h($roomEditRow['room_number'] ?? '') ?>" required>
              <p class="mt-2 text-[11px] text-slate-400">Enter the unique room number.</p>
            </div>

            <div>
              <label class="form-label">Room Type</label>
              <select name="type" class="form-control">
                <option value="">Select room type</option>
                <?php foreach (['General', 'Private', 'ICU', 'Emergency', 'Maternity'] as $rt): ?>
                  <option value="<?= rooms_h($rt) ?>" <?= ($roomEditRow['type'] ?? '') === $rt ? 'selected' : '' ?>>
                  <?= rooms_h($rt) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <p class="mt-2 text-[11px] text-slate-400">Choose the room category.</p>
            </div>

            <div>
              <label class="form-label">Room Status</label>
              <select name="status" class="form-control">
                <?php foreach (['available', 'occupied', 'maintenance'] as $rs): ?>
                  <option value="<?= rooms_h($rs) ?>"
                  <?= ($roomEditRow['status'] ?? 'available') === $rs ? 'selected' : '' ?>>
                  <?= ucfirst($rs) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <p class="mt-2 text-[11px] text-slate-400">Set the current room availability.</p>
            </div>
          </div>

          <div class="mt-6 flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center">
            <button type="submit" class="primary-btn">
              <?= $roomEditRow ? 'Update Room' : 'Save Room' ?>
            </button>
            <?php if ($roomEditRow): ?>
              <a href="./manage-rooms.php" class="secondary-btn">Cancel</a>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <!-- Rooms Directory -->
      <section class="surface mb-8 overflow-hidden">
        <div class="flex flex-col gap-4 border-b border-slate-100 px-5 py-5 sm:px-6">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <h2 class="text-base font-extrabold text-slate-900">Room Directory</h2>
              <p class="mt-1 text-xs text-slate-500">View and manage hospital room information.</p>
            </div>
            <span
              class="inline-flex w-fit items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-600">
              <span class="h-2 w-2 rounded-full bg-teal-600"></span>
              <?= count($rooms) ?> rooms displayed
            </span>
          </div>

          <form method="get" class="flex flex-col gap-2 sm:flex-row">
            <input type="hidden" name="apage" value="<?= (int) $aPage ?>">
            <input type="hidden" name="aper" value="<?= (int) $aPer ?>">
            <input type="hidden" name="aq" value="<?= rooms_h($aQ) ?>">

            <div class="relative flex-1">
              <input class="form-control" name="rq" placeholder="Search rooms by number, type or status..."
                value="<?= rooms_h($rQ) ?>">
            </div>

            <button type="submit" class="primary-btn">Search Rooms</button>
            <?php if ($rQ !== ''): ?>
              <a href="?apage=<?= (int) $aPage ?>&amp;aper=<?= (int) $aPer ?>&amp;aq=<?= urlencode($aQ) ?>"
                class="secondary-btn">Clear</a>
            <?php endif; ?>
          </form>
        </div>

        <div class="table-scroll">
          <table class="min-w-full divide-y divide-slate-100 text-sm">
            <thead class="table-head">
              <tr>
                <th class="text-left">Room</th>
                <th class="text-left">Room Type</th>
                <th class="text-left">Availability</th>
                <th class="text-right">Actions</th>
              </tr>
            </thead>

            <tbody class="divide-y divide-slate-100 bg-white">
              <?php foreach ($rooms as $r): ?>
                <?php
                $roomStatus = strtolower((string) ($r['status'] ?? ''));
                $roomStatusClass = 'status-maintenance';
                if ($roomStatus === 'available') {
                  $roomStatusClass = 'status-available';
                } elseif ($roomStatus === 'occupied') {
                  $roomStatusClass = 'status-occupied';
                }
                ?>
                <tr class="table-row">
                  <td class="table-cell whitespace-nowrap">
                    <div class="flex items-center gap-3">
                      <div
                        class="flex h-10 w-10 items-center justify-center rounded-xl bg-teal-50 text-teal-700 border border-teal-100 font-bold text-xs">
                        R
                      </div>
                      <div>
                        <p class="font-bold text-slate-800"><?= rooms_h($r['room_number'] ?? '') ?></p>
                        <p class="mt-0.5 text-[10px] text-slate-400">Room ID: #<?= (int) ($r['id'] ?? 0) ?></p>
                      </div>
                    </div>
                  </td>

                  <td class="table-cell whitespace-nowrap">
                    <span
                      class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs font-semibold text-slate-600">
                <?= rooms_h($r['type'] ?? 'Not specified') ?>
                    </span>
                  </td>

                  <td class="table-cell whitespace-nowrap">
                    <span class="status-badge <?= $roomStatusClass ?>">
                <?= rooms_h($r['status'] ?? '') ?>
                    </span>
                  </td>

                  <td class="table-cell whitespace-nowrap text-right">
                    <div class="flex items-center justify-end gap-2">
                      <a class="action-btn edit-btn"
                        href="?edit_room=<?= (int) ($r['id'] ?? 0) ?>&amp;rpage=<?= $rPage ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $aPage ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>">
                        Edit
                      </a>

                      <form method="post" class="inline" onsubmit="return confirm('Delete room?');">
                        <input type="hidden" name="action" value="delete_room">
                        <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <button type="submit" class="action-btn delete-btn">Delete</button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>

              <?php if (!$rooms): ?>
                <tr>
                  <td colspan="4" class="px-5 py-16 text-center">
                    <h3 class="text-sm font-bold text-slate-700">No rooms found</h3>
                    <p class="mt-1 text-xs text-slate-400">No room records match your current search.</p>
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php if ($roomsPages > 1): ?>
          <div
            class="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
            <p class="text-xs text-slate-500">
              Page <span class="font-bold text-slate-700"><?= $rPage ?></span> of <span
                class="font-bold text-slate-700"><?= $roomsPages ?></span>
            </p>
            <nav aria-label="Room pagination" class="flex flex-wrap items-center gap-1.5">
          <?php if ($rPage > 1): ?>
            <a class="pagination-link"
              href="?rpage=<?= $rPage - 1 ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $aPage ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>">Previous</a>
          <?php endif; ?>
          <?php for ($i = 1; $i <= $roomsPages; $i++): ?>
            <a class="pagination-link <?= $i === $rPage ? 'pagination-active' : '' ?>"
              href="?rpage=<?= $i ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $aPage ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($rPage < $roomsPages): ?>
            <a class="pagination-link"
              href="?rpage=<?= $rPage + 1 ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $aPage ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>">Next</a>
          <?php endif; ?>
            </nav>
          </div>
        <?php endif; ?>
      </section>

      <!-- Admission Form -->
      <section id="admission-form" class="surface mb-7 overflow-hidden">
        <div class="flex items-center gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
          <div>
            <h2 class="text-base font-bold text-slate-900">
              <?= $admEditRow ? 'Update Admission Details' : 'Admit Patient' ?>
            </h2>
            <p class="mt-1 text-xs text-slate-500">Register a patient for inpatient care and assign a hospital room.</p>
          </div>
          <?php if ($admEditRow): ?>
            <span
              class="ml-auto rounded-full border border-amber-100 bg-amber-50 px-3 py-1 text-[10px] font-bold uppercase tracking-wide text-amber-700">
              Editing #<?= (int) $admEditRow['id'] ?>
            </span>
          <?php endif; ?>
        </div>

        <form method="post" class="p-5 sm:p-6">
          <input type="hidden" name="action" value="<?= $admEditRow ? 'update_admission' : 'admit' ?>">
          <?php if ($admEditRow): ?>
            <input type="hidden" name="id" value="<?= (int) $admEditRow['id'] ?>">
          <?php endif; ?>
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

          <h3 class="section-heading">Admission Information</h3>

          <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
            <div>
              <label class="form-label">Patient <span class="text-red-500">*</span></label>
              <select name="patient_id" required class="form-control">
                <?php foreach ($patients as $p): ?>
                  <?php
                  $sel = $admEditRow
                    ? ((int) $admEditRow['patient_id'] === (int) $p['id'])
                    : ($prefillPatientId && (int) $p['id'] === $prefillPatientId);
                  ?>
                  <option value="<?= (int) $p['id'] ?>" <?= $sel ? 'selected' : '' ?>>
                  <?= rooms_h(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? '')) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <p class="mt-2 text-[11px] text-slate-400">Select the patient to be admitted.</p>
            </div>

            <div>
              <label class="form-label">Room <span class="text-red-500">*</span></label>
              <select name="room_id" required class="form-control">
                <?php if ($admEditRow): ?>
                  <?php
                  $currentRoomId = (int) $admEditRow['room_id'];
                  $currentRoom = rooms_get($currentRoomId);
                  ?>
                  <?php if ($currentRoom): ?>
                    <option value="<?= (int) $currentRoom['id'] ?>" selected>
                    <?= rooms_h($currentRoom['room_number'] ?? '') ?> (Current Room)
                    </option>
                  <?php endif; ?>
                <?php else: ?>
                  <option value="">Select available room</option>
                <?php endif; ?>

                <?php foreach ($availableRooms as $r): ?>
                  <?php if ($admEditRow && (int) $r['id'] === (int) $admEditRow['room_id']) {
                    continue;
                  } ?>
                  <option value="<?= (int) $r['id'] ?>"><?= rooms_h($r['room_number'] ?? '') ?></option>
                <?php endforeach; ?>
              </select>
              <p class="mt-2 text-[11px] text-slate-400">Choose an available hospital room.</p>
            </div>

            <div>
              <label class="form-label">Admitted On <span class="text-red-500">*</span></label>
              <input class="form-control" type="datetime-local" name="admitted_on" value="<?= rooms_h($admDtVal) ?>"
                required>
              <p class="mt-2 text-[11px] text-slate-400">Enter the patient's admission date and time.</p>
            </div>
          </div>

          <div class="mt-5">
            <label class="form-label">Admission Notes</label>
            <textarea class="form-control" name="notes" rows="3"
              placeholder="Enter relevant admission notes..."><?= rooms_h($admEditRow['notes'] ?? '') ?></textarea>
            <p class="mt-2 text-[11px] text-slate-400">Add any relevant information about the admission.</p>
          </div>

          <div class="mt-6 flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center">
            <button type="submit" class="primary-btn">
              <?= $admEditRow ? 'Update Admission' : 'Admit Patient' ?>
            </button>
            <?php if ($admEditRow): ?>
              <a href="./manage-rooms.php" class="secondary-btn">Cancel</a>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <!-- Admissions Directory -->
      <section class="surface overflow-hidden">
        <div class="flex flex-col gap-4 border-b border-slate-100 px-5 py-5 sm:px-6">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
              <h2 class="text-base font-extrabold text-slate-900">Admission Directory</h2>
              <p class="mt-1 text-xs text-slate-500">Monitor patient admissions, room assignments, and discharge
                records.</p>
            </div>
            <span
              class="inline-flex w-fit items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-600">
              <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
              <?= count($admissions) ?> records displayed
            </span>
          </div>

          <form method="get" class="flex flex-col gap-2 sm:flex-row">
            <input type="hidden" name="rpage" value="<?= (int) $rPage ?>">
            <input type="hidden" name="rper" value="<?= (int) $rPer ?>">
            <input type="hidden" name="rq" value="<?= rooms_h($rQ) ?>">

            <div class="relative flex-1">
              <input class="form-control" name="aq" placeholder="Search admissions by patient or room..."
                value="<?= rooms_h($aQ) ?>">
            </div>

            <button type="submit" class="primary-btn">Search Admissions</button>
            <?php if ($aQ !== ''): ?>
              <a href="?rpage=<?= $rPage ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>"
                class="secondary-btn">Clear</a>
            <?php endif; ?>
          </form>
        </div>

        <div class="table-scroll">
          <table class="min-w-full divide-y divide-slate-100 text-sm">
            <thead class="table-head">
              <tr>
                <th class="text-left">Admission Date</th>
                <th class="text-left">Patient</th>
                <th class="text-left">Assigned Room</th>
                <th class="text-left">Discharge Date</th>
                <th class="text-left">Status</th>
                <th class="text-right">Actions</th>
              </tr>
            </thead>

            <tbody class="divide-y divide-slate-100 bg-white">
              <?php foreach ($admissions as $a): ?>
                <?php
                $isDischarged = (($a['discharged_on'] ?? null) !== null);
                $pf = (string) ($a['pf'] ?? '');
                $pl = (string) ($a['pl'] ?? '');
                $initials = strtoupper(substr($pf, 0, 1) . substr($pl, 0, 1));
                ?>
                <tr class="table-row">
                  <td class="table-cell whitespace-nowrap">
                    <p class="font-semibold text-slate-700"><?= rooms_h($a['admitted_on'] ?? '') ?></p>
                    <p class="mt-0.5 text-[10px] text-slate-400">Admission #<?= (int) ($a['id'] ?? 0) ?></p>
                  </td>

                  <td class="table-cell whitespace-nowrap">
                    <div class="flex items-center gap-3">
                      <div
                        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-teal-50 text-xs font-extrabold text-teal-800 border border-teal-100">
                <?= rooms_h($initials !== '' ? $initials : 'P') ?>
                      </div>
                      <div>
                        <p class="font-bold text-slate-800"><?= rooms_h($pf . ' ' . $pl) ?></p>
                        <p class="mt-0.5 text-[10px] text-slate-400">Patient</p>
                      </div>
                    </div>
                  </td>

                  <td class="table-cell whitespace-nowrap">
                    <span
                      class="inline-flex items-center gap-2 rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-xs font-bold text-teal-800">
                <?= rooms_h($a['room_number'] ?? '') ?>
                    </span>
                  </td>

                  <td class="table-cell whitespace-nowrap">
                <?php if ($isDischarged): ?>
                  <span class="text-xs font-medium text-slate-600"><?= rooms_h($a['discharged_on'] ?? '') ?></span>
                <?php else: ?>
                  <span class="text-xs text-slate-400">Not discharged</span>
                <?php endif; ?>
                  </td>

                  <td class="table-cell whitespace-nowrap">
                <?php if ($isDischarged): ?>
                  <span class="status-badge status-discharged">Discharged</span>
                <?php else: ?>
                  <span class="status-badge status-active">Active</span>
                <?php endif; ?>
                  </td>

                  <td class="table-cell whitespace-nowrap text-right">
                    <div class="flex items-center justify-end gap-2">
                      <a class="action-btn edit-btn"
                        href="?edit_admission=<?= (int) ($a['id'] ?? 0) ?>&amp;rpage=<?= $rPage ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $aPage ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>">
                        Edit
                      </a>

                <?php if (!$isDischarged): ?>
                  <form method="post" class="inline" onsubmit="return confirm('Discharge this patient?');">
                    <input type="hidden" name="action" value="discharge">
                    <input type="hidden" name="id" value="<?= (int) ($a['id'] ?? 0) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <button type="submit" class="action-btn discharge-btn">Discharge</button>
                  </form>
                <?php endif; ?>

                      <form method="post" class="inline" onsubmit="return confirm('Delete admission?');">
                        <input type="hidden" name="action" value="delete_admission">
                        <input type="hidden" name="id" value="<?= (int) ($a['id'] ?? 0) ?>">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <button type="submit" class="action-btn delete-btn">Delete</button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>

              <?php if (!$admissions): ?>
                <tr>
                  <td colspan="6" class="px-5 py-16 text-center">
                    <h3 class="text-sm font-bold text-slate-700">No admissions found</h3>
                    <p class="mt-1 text-xs text-slate-400">No admission records match your current search.</p>
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php if ($admPages > 1): ?>
          <div
            class="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
            <p class="text-xs text-slate-500">
              Page <span class="font-bold text-slate-700"><?= $aPage ?></span> of <span
                class="font-bold text-slate-700"><?= $admPages ?></span>
            </p>
            <nav aria-label="Admissions pagination" class="flex flex-wrap items-center gap-1.5">
          <?php if ($aPage > 1): ?>
            <a class="pagination-link"
              href="?rpage=<?= $rPage ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $aPage - 1 ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>">Previous</a>
          <?php endif; ?>
          <?php for ($i = 1; $i <= $admPages; $i++): ?>
            <a class="pagination-link <?= $i === $aPage ? 'pagination-active' : '' ?>"
              href="?rpage=<?= $rPage ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $i ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>"><?= $i ?></a>
          <?php endfor; ?>
          <?php if ($aPage < $admPages): ?>
            <a class="pagination-link"
              href="?rpage=<?= $rPage ?>&amp;rper=<?= $rPer ?>&amp;rq=<?= urlencode($rQ) ?>&amp;apage=<?= $aPage + 1 ?>&amp;aper=<?= $aPer ?>&amp;aq=<?= urlencode($aQ) ?>">Next</a>
          <?php endif; ?>
            </nav>
          </div>
        <?php endif; ?>
      </section>

      <footer class="mt-7 pb-5 text-center">
        <p class="text-[11px] font-medium tracking-wide text-slate-400">
          HPMRMS &middot; Hospital Patient and Medical Record Management System
        </p>
        <p class="mt-1 text-[10px] text-slate-400">Rooms &amp; Admissions Management Module</p>
      </footer>
    </div>
  </main>

</body>
</html>