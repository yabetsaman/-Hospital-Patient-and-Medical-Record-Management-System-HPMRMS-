<?php
declare(strict_types=1);

require_once __DIR__ . '/../database.php';

require_any_role([ROLE_ADMIN]);

$departments = departments_options();

/*
|--------------------------------------------------------------------------
| Helper
|--------------------------------------------------------------------------
*/

function doctor_h($value): string
{
  return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| POST Actions
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf_or_die();

  $action = (string) ($_POST['action'] ?? '');
  $id = (int) ($_POST['id'] ?? 0);

  try {
    switch ($action) {
      case 'create':
        doctors_create($_POST);
        flash_add('success', 'Doctor added successfully.');
        break;

      case 'update':
        if ($id <= 0) {
          throw new InvalidArgumentException('Invalid doctor ID.');
        }

        doctors_update($id, $_POST);
        flash_add('success', 'Doctor updated successfully.');
        break;

      case 'delete':
        if ($id <= 0) {
          throw new InvalidArgumentException('Invalid doctor ID.');
        }

        doctors_delete($id);
        flash_add('success', 'Doctor deleted successfully.');
        break;

      default:
        flash_add('error', 'Invalid request.');
        break;
    }
  } catch (Throwable $e) {
    error_log('Doctor management error: ' . $e->getMessage());

    if ($action === 'create') {
      flash_add('error', 'Could not add doctor. Check the information and ensure the email is not already registered.');
    } elseif ($action === 'update') {
      flash_add('error', 'Could not update doctor. Please check the information and try again.');
    } elseif ($action === 'delete') {
      flash_add('error', 'Could not delete doctor. The doctor may have linked accounts or related records.');
    } else {
      flash_add('error', 'The requested operation could not be completed.');
    }
  }

  redirect('./manage-doctors.php');
  exit;
}

/*
|--------------------------------------------------------------------------
| Edit Doctor
|--------------------------------------------------------------------------
*/

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = null;

if ($editId > 0) {
  try {
    $editRow = doctors_get($editId);

    if (!$editRow) {
      flash_add('error', 'Doctor record not found.');
      redirect('./manage-doctors.php');
      exit;
    }
  } catch (Throwable $e) {
    error_log('Doctor lookup error: ' . $e->getMessage());
    flash_add('error', 'Could not load the selected doctor.');
    redirect('./manage-doctors.php');
    exit;
  }
}

/*
|--------------------------------------------------------------------------
| Pagination and Listing
|--------------------------------------------------------------------------
*/

$p = get_pagination_params(10);

$data = doctors_list(
  (string) ($p['q'] ?? ''),
  (int) ($p['limit'] ?? 10),
  (int) ($p['offset'] ?? 0)
);

$rows = $data['rows'] ?? [];
$totalDoctors = (int) ($data['total'] ?? 0);

$perPage = max(1, (int) ($p['per'] ?? $p['limit'] ?? 10));
$pages = (int) ceil(max(1, $totalDoctors) / $perPage);

$displayedCount = count($rows);

$startRecord = $totalDoctors > 0
  ? (int) ($p['offset'] ?? 0) + 1
  : 0;

$endRecord = min(
  (int) ($p['offset'] ?? 0) + $displayedCount,
  $totalDoctors
);

$firstName = (string) ($editRow['first_name'] ?? '');
$lastName = (string) ($editRow['last_name'] ?? '');
$email = (string) ($editRow['email'] ?? '');
$phone = (string) ($editRow['phone'] ?? '');
$specialization = (string) ($editRow['specialization'] ?? '');
$selectedDepartment = (int) ($editRow['department_id'] ?? 0);

$searchQuery = (string) ($p['q'] ?? '');
$currentPage = max(1, (int) ($p['page'] ?? 1));
$csrf = doctor_h(function_exists('csrf_token') ? (string) csrf_token() : '');
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#062835">

  <title>Manage Doctors | HPMRMS</title>

  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
    rel="stylesheet">

  <style>
    * {
      box-sizing: border-box;
      font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', system-ui, -apple-system, sans-serif);
    }

    body {
      background: var(--hpm-bg, #f3f6f9);
      color: #0f172a;
      margin: 0;
    }

    .doc-main {
      min-height: 100vh;
      margin-left: var(--hpm-sidebar-width, 270px);
      padding: 24px 16px;
      transition: margin-left .25s ease;
    }

    @media (min-width: 768px) {
      .doc-main {
        padding: 30px 28px;
      }
    }

    @media (max-width: 768px) {
      .doc-main {
        margin-left: 0 !important;
        padding-top: 86px !important;
      }
    }

    .page-shell {
      max-width: 1280px;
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

    .page-card {
      background: var(--hpm-surface, #fff);
      border: 1px solid var(--hpm-border, #e2e8f0);
      border-radius: 15px;
      box-shadow: 0 4px 20px rgba(15, 23, 42, .04);
    }

    .form-control {
      width: 100%;
      min-height: 43px;
      border: 1px solid #cbd5e1;
      border-radius: 9px;
      padding: 10px 13px;
      background: #fff;
      color: #0f172a;
      outline: none;
      font-size: 13px;
      transition: border-color .2s, box-shadow .2s;
    }

    .form-control::placeholder {
      color: #94a3b8;
    }

    .form-control:focus {
      border-color: #0d9488;
      box-shadow: 0 0 0 3px rgba(13, 148, 136, .14);
    }

    .form-control:disabled {
      background: #f8fafc;
      cursor: not-allowed;
    }

    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 7px;
      min-height: 38px;
      border-radius: 9px;
      padding: 9px 14px;
      font-size: 13px;
      font-weight: 600;
      transition: background .2s, border-color .2s, transform .2s;
      cursor: pointer;
      white-space: nowrap;
      text-decoration: none;
    }

    .btn:focus-visible,
    a:focus-visible {
      outline: 3px solid rgba(13, 148, 136, .35);
      outline-offset: 2px;
    }

    .btn:active {
      transform: scale(.98);
    }

    .btn-primary {
      background: #0f766e;
      color: #fff;
      border: 1px solid #0f766e;
    }

    .btn-primary:hover {
      background: #115e59;
      border-color: #115e59;
    }

    .btn-secondary {
      border: 1px solid #cbd5e1;
      color: #475569;
      background: #fff;
    }

    .btn-secondary:hover {
      background: #f8fafc;
      border-color: #94a3b8;
    }

    .btn-danger {
      border: 1px solid #fecaca;
      color: #dc2626;
      background: #fff;
    }

    .btn-danger:hover {
      background: #fef2f2;
      border-color: #fca5a5;
    }

    .stat-card {
      border: 1px solid var(--hpm-border, #e2e8f0);
      border-radius: 14px;
      background: #fff;
      padding: 19px;
      box-shadow: 0 4px 20px rgba(15, 23, 42, .035);
      transition: transform .2s, box-shadow .2s;
    }

    .stat-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 25px rgba(15, 23, 42, .06);
    }

    .table-row {
      transition: background .15s;
    }

    .table-row:hover {
      background: #f8fafc;
    }

    .doctor-avatar {
      width: 43px;
      height: 43px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      background: #f0fdfa;
      color: #0f766e;
      border: 1px solid #ccfbf1;
      font-weight: 700;
      font-size: 14px;
      flex-shrink: 0;
    }

    .pagination-link {
      min-width: 36px;
      height: 36px;
      padding: 0 10px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      color: #475569;
      font-size: 13px;
      font-weight: 600;
      transition: .2s;
      text-decoration: none;
    }

    .pagination-link:hover {
      background: #f1f5f9;
    }

    .pagination-active {
      background: #0f766e;
      border-color: #0f766e;
      color: #fff;
    }

    .pagination-active:hover {
      background: #115e59;
    }

    .section-label {
      display: flex;
      align-items: center;
      gap: 10px;
      margin-bottom: 18px;
    }

    .section-icon {
      width: 34px;
      height: 34px;
      border-radius: 9px;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    @media (max-width: 640px) {
      .mobile-full {
        width: 100%;
      }
    }
  </style>
</head>

<body class="bg-slate-50 text-slate-800">

  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="doc-main">
    <div class="page-shell">

      <!-- Hero Banner (Audit & Activity Center style) -->
      <section class="hero-banner mb-7">
        <div class="hero-content">
          <div class="hero-crumb">Dashboard / Administration</div>
          <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
            <div>
              <div class="hero-pill">
                <span class="hero-pill-dot"></span>
                <span>Medical Staff</span>
              </div>
              <h1 class="text-2xl md:text-3xl font-extrabold tracking-tight text-white">
                Doctor Management
              </h1>
              <p class="text-sm text-slate-200/90 mt-2 max-w-2xl leading-relaxed">
                Manage doctor profiles, contact details, specializations, and hospital department assignments.
              </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
              <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
              <?php if (!$editRow): ?>
                <a href="#doctor-form" class="hero-btn-teal mobile-full">+ Add Doctor</a>
              <?php endif; ?>
            </div>
          </div>

          <div class="hero-meta">
            <span>Total: <strong><?= number_format($totalDoctors) ?></strong></span>
            <span>Showing: <strong><?= $startRecord ?>&ndash;<?= $endRecord ?></strong></span>
            <span>Page: <strong><?= $currentPage ?> / <?= $pages ?></strong></span>
          </div>
        </div>
      </section>

      <?php render_flash(); ?>

      <!-- Statistics -->
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-7">
        <div class="stat-card">
          <div class="flex items-center justify-between gap-3">
            <div>
              <p class="text-sm font-medium text-slate-500">Total Doctors</p>
              <p class="text-3xl font-bold text-slate-900 mt-2 tabular-nums"><?= number_format($totalDoctors) ?></p>
              <p class="text-xs text-slate-400 mt-1">
                <?= $searchQuery !== '' ? 'Matching search results' : 'Registered doctor profiles' ?>
              </p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                  d="M16 21v-2a4 4 0 00-4-4H6a4 4 0 00-4 4v2m8-10a4 4 0 100-8 4 4 0 000 8zm10 10v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75" />
              </svg>
            </div>
          </div>
        </div>

        <div class="stat-card">
          <div class="flex items-center justify-between gap-3">
            <div>
              <p class="text-sm font-medium text-slate-500">Displayed Doctors</p>
              <p class="text-3xl font-bold text-emerald-600 mt-2 tabular-nums"><?= number_format($displayedCount) ?></p>
              <p class="text-xs text-slate-400 mt-1">Doctors on this page</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                  d="M9 12l2 2 4-4m6 0a9 9 0 11-18 0 9 9 0 0118 0z" />
              </svg>
            </div>
          </div>
        </div>
      </div>

      <!-- Doctor Form -->
      <section id="doctor-form" class="page-card mb-7 scroll-mt-5">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3">
          <div>
            <h2 class="font-bold text-slate-900">
              <?= $editRow ? 'Edit Doctor Profile' : 'Register New Doctor' ?>
            </h2>
            <p class="text-xs text-slate-500 mt-1">
              <?= $editRow
                ? 'Update the selected doctor information.'
                : 'Complete the information to register a doctor.' ?>
            </p>
          </div>

          <?php if ($editRow): ?>
            <span class="text-xs font-semibold px-3 py-1.5 rounded-full bg-amber-50 text-amber-700 whitespace-nowrap">
              Editing #<?= (int) $editRow['id'] ?>
            </span>
          <?php else: ?>
            <span class="text-xs font-semibold px-3 py-1.5 rounded-full bg-teal-50 text-teal-800 whitespace-nowrap">
              New Record
            </span>
          <?php endif; ?>
        </div>

        <form method="post" action="./manage-doctors.php" class="p-5">
          <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>">
          <?php if ($editRow): ?>
            <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
          <?php endif; ?>
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

          <!-- Personal Information -->
          <div class="mb-6">
            <div class="section-label">
              <div class="section-icon bg-teal-50 text-teal-700">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                    d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2m8-10a4 4 0 100-8 4 4 0 000 8z" />
                </svg>
              </div>
              <div>
                <h3 class="font-semibold text-slate-800">Personal Information</h3>
                <p class="text-xs text-slate-400 mt-0.5">Basic identity and contact details</p>
              </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
              <div>
                <label for="first-name" class="block text-sm font-semibold text-slate-700 mb-2">
                  First Name <span class="text-red-500">*</span>
                </label>
                <input id="first-name" class="form-control" name="first_name" value="<?= doctor_h($firstName) ?>"
                  placeholder="Enter first name" autocomplete="given-name" maxlength="100" required>
              </div>

              <div>
                <label for="last-name" class="block text-sm font-semibold text-slate-700 mb-2">
                  Last Name <span class="text-red-500">*</span>
                </label>
                <input id="last-name" class="form-control" name="last_name" value="<?= doctor_h($lastName) ?>"
                  placeholder="Enter last name" autocomplete="family-name" maxlength="100" required>
              </div>

              <div>
                <label for="email" class="block text-sm font-semibold text-slate-700 mb-2">
                  Email Address <span class="text-red-500">*</span>
                </label>
                <input id="email" class="form-control" name="email" type="email" value="<?= doctor_h($email) ?>"
                  placeholder="doctor@hospital.com" autocomplete="email" maxlength="190" required>
              </div>

              <div>
                <label for="phone" class="block text-sm font-semibold text-slate-700 mb-2">Phone Number</label>
                <input id="phone" class="form-control" name="phone" type="tel" value="<?= doctor_h($phone) ?>"
                  placeholder="Enter phone number" autocomplete="tel" maxlength="30">
              </div>
            </div>
          </div>

          <div class="border-t border-slate-100 my-6"></div>

          <!-- Professional Information -->
          <div>
            <div class="section-label">
              <div class="section-icon bg-emerald-50 text-emerald-600">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                    d="M12 3v18m9-9H3m12-7h-6a3 3 0 000 6h6a3 3 0 010 6H9" />
                </svg>
              </div>
              <div>
                <h3 class="font-semibold text-slate-800">Professional Information</h3>
                <p class="text-xs text-slate-400 mt-0.5">Medical specialty and department assignment</p>
              </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
              <div>
                <label for="specialization"
                  class="block text-sm font-semibold text-slate-700 mb-2">Specialization</label>
                <input id="specialization" class="form-control" name="specialization"
                  value="<?= doctor_h($specialization) ?>" placeholder="e.g. Cardiology" maxlength="150">
                <p class="text-xs text-slate-400 mt-2">Enter the doctor's medical specialty.</p>
              </div>

              <div>
                <label for="department" class="block text-sm font-semibold text-slate-700 mb-2">Department</label>
                <select id="department" name="department_id" class="form-control">
                  <option value="">-- Select Department --</option>
                  <?php foreach ($departments as $d): ?>
                    <option value="<?= (int) $d['id'] ?>" <?= $selectedDepartment === (int) $d['id'] ? 'selected' : '' ?>>
                    <?= doctor_h($d['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <p class="text-xs text-slate-400 mt-2">Assign the doctor to a hospital department.</p>
              </div>
            </div>
          </div>

          <!-- Form Actions -->
          <div class="flex flex-wrap items-center gap-3 mt-7 pt-5 border-t border-slate-100">
            <button type="submit" class="btn btn-primary">
              <?= $editRow ? 'Save Changes' : 'Register Doctor' ?>
            </button>

            <?php if ($editRow): ?>
              <a href="./manage-doctors.php" class="btn btn-secondary">Cancel</a>
            <?php else: ?>
              <button type="reset" class="btn btn-secondary">Clear Form</button>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <!-- Doctor Directory -->
      <section class="page-card overflow-hidden">
        <div class="p-5 border-b border-slate-100">
          <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
              <h2 class="font-bold text-slate-900">Doctor Directory</h2>
              <p class="text-xs text-slate-500 mt-1">View, search and manage registered doctors.</p>
            </div>

            <form method="get" action="./manage-doctors.php" class="flex flex-col sm:flex-row gap-2">
              <div class="relative">
                <input class="form-control sm:w-72" name="q" type="search" placeholder="Search name or email..."
                  value="<?= doctor_h($searchQuery) ?>" aria-label="Search doctors">
              </div>
              <button type="submit" class="btn btn-primary">Search</button>
              <?php if ($searchQuery !== ''): ?>
                <a href="./manage-doctors.php" class="btn btn-secondary">Reset</a>
              <?php endif; ?>
            </form>
          </div>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50 text-slate-500 uppercase text-xs tracking-wide">
              <tr>
                <th scope="col" class="px-5 py-4 font-semibold">Doctor</th>
                <th scope="col" class="px-5 py-4 font-semibold">Contact</th>
                <th scope="col" class="px-5 py-4 font-semibold">Specialization</th>
                <th scope="col" class="px-5 py-4 font-semibold">Department</th>
                <th scope="col" class="px-5 py-4 font-semibold text-right">Actions</th>
              </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rows as $r): ?>
                <?php
                $doctorFullName = trim(
                  (string) ($r['first_name'] ?? '') . ' ' .
                    (string) ($r['last_name'] ?? '')
                );

                $initials = '';
                $nameParts = preg_split('/\s+/', $doctorFullName);
                foreach (array_slice($nameParts ?: [], 0, 2) as $part) {
                  if ($part !== '') {
                    $initials .= function_exists('mb_substr')
                      ? mb_substr($part, 0, 1, 'UTF-8')
                      : substr($part, 0, 1);
                  }
                }
                $initials = function_exists('mb_strtoupper')
                  ? mb_strtoupper($initials, 'UTF-8')
                  : strtoupper($initials);
                ?>
                <tr class="table-row">
                  <td class="px-5 py-4">
                    <div class="flex items-center gap-3">
                      <div class="doctor-avatar" aria-hidden="true"><?= doctor_h($initials ?: 'D') ?></div>
                      <div class="min-w-0">
                        <p class="font-semibold text-slate-800"><?= doctor_h($doctorFullName) ?></p>
                        <p class="text-xs text-slate-400 mt-1">Doctor ID #<?= (int) ($r['id'] ?? 0) ?></p>
                      </div>
                    </div>
                  </td>

                  <td class="px-5 py-4">
                    <p class="text-slate-700 break-all"><?= doctor_h($r['email'] ?? '') ?></p>
                <?php if (!empty($r['phone'])): ?>
                  <p class="text-xs text-slate-400 mt-1"><?= doctor_h($r['phone']) ?></p>
                <?php else: ?>
                  <p class="text-xs text-slate-400 mt-1">No phone provided</p>
                <?php endif; ?>
                  </td>

                  <td class="px-5 py-4">
                <?php if (!empty($r['specialization'])): ?>
                  <span
                    class="inline-flex items-center px-2.5 py-1 rounded-md bg-teal-50 text-teal-800 text-xs font-semibold">
                  <?= doctor_h($r['specialization']) ?>
                  </span>
                <?php else: ?>
                  <span class="text-xs text-slate-400 italic">Not specified</span>
                <?php endif; ?>
                  </td>

                  <td class="px-5 py-4">
                <?php if (!empty($r['dept_name'])): ?>
                  <span
                    class="inline-flex items-center px-2.5 py-1 rounded-md bg-emerald-50 text-emerald-700 text-xs font-semibold">
                  <?= doctor_h($r['dept_name']) ?>
                  </span>
                <?php else: ?>
                  <span class="text-xs text-slate-400 italic">Not assigned</span>
                <?php endif; ?>
                  </td>

                  <td class="px-5 py-4">
                    <div class="flex items-center justify-end gap-2">
                      <a href="?edit=<?= (int) ($r['id'] ?? 0) ?>" class="btn btn-secondary"
                        aria-label="Edit <?= doctor_h($doctorFullName) ?>">Edit</a>

                      <form method="post" action="./manage-doctors.php"
                        onsubmit="return confirm('Are you sure you want to delete this doctor? This may affect linked accounts and related records.');">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                        <button type="submit" class="btn btn-danger"
                          aria-label="Delete <?= doctor_h($doctorFullName) ?>">Delete</button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>

              <?php if (!$rows): ?>
                <tr>
                  <td colspan="5" class="px-5 py-16 text-center">
                    <h3 class="font-semibold text-slate-700">No doctors found</h3>
                    <p class="text-sm text-slate-400 mt-1">
                <?= $searchQuery !== '' ? 'Try another search term.' : 'There are no doctor records registered yet.' ?>
                    </p>
                <?php if ($searchQuery === ''): ?>
                  <a href="#doctor-form" class="btn btn-primary mt-4">Register First Doctor</a>
                <?php else: ?>
                  <a href="./manage-doctors.php" class="btn btn-secondary mt-4">Clear Search</a>
                <?php endif; ?>
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div
          class="px-5 py-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <p class="text-xs text-slate-500">
            Showing <strong class="text-slate-700"><?= $startRecord ?></strong> to
            <strong class="text-slate-700"><?= $endRecord ?></strong> of
            <strong class="text-slate-700"><?= $totalDoctors ?></strong> doctors
          </p>

          <?php if ($pages > 1): ?>
            <nav aria-label="Doctor pagination" class="flex items-center flex-wrap gap-1">
            <?php if ($currentPage > 1): ?>
              <a class="pagination-link"
                href="?page=<?= $currentPage - 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= rawurlencode($searchQuery) ?>">&larr;</a>
            <?php endif; ?>

            <?php
            $windowStart = max(1, $currentPage - 2);
            $windowEnd = min($pages, $currentPage + 2);
            ?>

            <?php if ($windowStart > 1): ?>
              <a class="pagination-link"
                href="?page=1&amp;per=<?= $perPage ?>&amp;q=<?= rawurlencode($searchQuery) ?>">1</a>
              <?php if ($windowStart > 2): ?>
                <span class="px-1 text-slate-400">...</span>
              <?php endif; ?>
            <?php endif; ?>

            <?php for ($i = $windowStart; $i <= $windowEnd; $i++): ?>
              <a class="pagination-link <?= $i === $currentPage ? 'pagination-active' : '' ?>"
                href="?page=<?= $i ?>&amp;per=<?= $perPage ?>&amp;q=<?= rawurlencode($searchQuery) ?>"
              <?= $i === $currentPage ? 'aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor; ?>

            <?php if ($windowEnd < $pages): ?>
              <?php if ($windowEnd < $pages - 1): ?>
                <span class="px-1 text-slate-400">...</span>
              <?php endif; ?>
              <a class="pagination-link"
                href="?page=<?= $pages ?>&amp;per=<?= $perPage ?>&amp;q=<?= rawurlencode($searchQuery) ?>"><?= $pages ?></a>
            <?php endif; ?>

            <?php if ($currentPage < $pages): ?>
              <a class="pagination-link"
                href="?page=<?= $currentPage + 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= rawurlencode($searchQuery) ?>">&rarr;</a>
            <?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
      </section>

      <footer class="mt-7 pb-4 text-center text-xs text-slate-400">
        HPMRMS &middot; Hospital Patient and Medical Record Management System | Doctor Administration
      </footer>
    </div>
  </main>

</body>
</html>