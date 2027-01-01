<?php

require_once __DIR__ . '/../config/rbac.php';
require_roles(['RECEPTIONIST', 'DOCTOR', 'NURSE', 'MRO', 'LAB', 'STAFF', 'ADMIN']);

require_once __DIR__ . '/../database.php';
require_any_role([
  ROLE_ADMIN,
  ROLE_STAFF,
  ROLE_DOCTOR,
  ROLE_LAB,
  ROLE_NURSE,
  ROLE_RECEPTIONIST,
  ROLE_MRO
]);

$isDoctor = has_role(ROLE_DOCTOR);
$currentUser = function_exists('current_user') ? current_user() : [];
$roleLabel = strtoupper(trim((string) ($currentUser['role'] ?? 'STAFF')));

/* ---------------------------------------------------------
   Helpers
--------------------------------------------------------- */

function hpm_h($value): string
{
  return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function hpm_db_pdo(): ?PDO
{
  global $pdo;

  if (isset($pdo) && $pdo instanceof PDO) {
    return $pdo;
  }

  if (function_exists('db')) {
    $conn = db();

    if ($conn instanceof PDO) {
      return $conn;
    }
  }

  return null;
}

function hpm_norm_phone(?string $phone): string
{
  return (string) preg_replace('/\D+/', '', (string) $phone);
}

function hpm_has_mrn_column(?PDO $conn): bool
{
  if (!$conn) {
    return false;
  }

  try {
    $stmt = $conn->query("SHOW COLUMNS FROM patients LIKE 'mrn'");
    return (bool) $stmt->fetch();
  } catch (Throwable $e) {
    return false;
  }
}

function hpm_find_duplicates(?PDO $conn, array $input, bool $hasMrn): array
{
  if (!$conn) {
    return [];
  }

  $phone = hpm_norm_phone($input['phone'] ?? '');
  $fn = trim((string) ($input['first_name'] ?? ''));
  $ln = trim((string) ($input['last_name'] ?? ''));
  $dob = trim((string) ($input['birthdate'] ?? ''));

  $mrnSelect = $hasMrn ? 'mrn' : 'NULL AS mrn';

  $sql = "SELECT id, {$mrnSelect}, first_name, last_name, birthdate, phone
          FROM patients
          WHERE (
            :phone <> ''
            AND REPLACE(
              REPLACE(
                REPLACE(
                  REPLACE(COALESCE(phone, ''), ' ', ''),
                '-', ''),
              '+', ''),
            '(', '') LIKE :phone_like
          )
          OR (
            :fn <> ''
            AND :ln <> ''
            AND :dob <> ''
            AND LOWER(first_name) = LOWER(:fn)
            AND LOWER(last_name) = LOWER(:ln)
            AND birthdate = :dob
          )
          LIMIT 5";

  $stmt = $conn->prepare($sql);

  $stmt->execute([
    ':phone' => $phone,
    ':phone_like' => '%' . $phone . '%',
    ':fn' => $fn,
    ':ln' => $ln,
    ':dob' => $dob,
  ]);

  return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function hpm_next_mrn(?PDO $conn, bool $hasMrn): string
{
  $prefix = 'HPM-' . date('Y') . '-';

  if (!$conn || !$hasMrn) {
    return $prefix . str_pad(
      (string) random_int(1, 999999),
      6,
      '0',
      STR_PAD_LEFT
    );
  }

  $stmt = $conn->prepare(
    'SELECT mrn FROM patients WHERE mrn LIKE :p ORDER BY id DESC LIMIT 1'
  );

  $stmt->execute([':p' => $prefix . '%']);

  $last = $stmt->fetchColumn();

  $num = ($last && preg_match('/(\d+)$/', (string) $last, $m))
    ? ((int) $m[1] + 1)
    : 1;

  return $prefix . str_pad((string) $num, 6, '0', STR_PAD_LEFT);
}

/* ---------------------------------------------------------
   Initial data
--------------------------------------------------------- */

$conn = hpm_db_pdo();
$hasMrn = hpm_has_mrn_column($conn);

$duplicates = [];
$draftInput = null;

/* ---------------------------------------------------------
   Create patient
--------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
  if ($isDoctor) {
    http_response_code(403);
    exit('Forbidden');
  }

  verify_csrf_or_die();

  $confirmed = ($_POST['confirm_duplicate'] ?? '') === '1';
  $duplicates = hpm_find_duplicates($conn, $_POST, $hasMrn);

  if ($duplicates && !$confirmed) {
    $draftInput = $_POST;
    flash_add(
      'warning',
      'Possible duplicate patient records were found. Review them before confirming registration.'
    );
  } else {
    if (empty($_POST['mrn'])) {
      $_POST['mrn'] = hpm_next_mrn($conn, $hasMrn);
    }

    try {
      patients_create($_POST);
      flash_add('success', 'Patient registered successfully.');
      redirect('./manage-patients.php');
      exit;
    } catch (Throwable $e) {
      flash_add('error', 'Unable to register patient. Please review the information and try again.');
    }
  }
}

/* ---------------------------------------------------------
   Update patient
--------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
  if ($isDoctor) {
    http_response_code(403);
    exit('Forbidden');
  }

  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id > 0) {
    try {
      $existing = patients_get($id);

      if (!$existing) {
        flash_add('error', 'Patient record not found.');
      } else {
        if (!empty($existing['mrn'])) {
          $_POST['mrn'] = $existing['mrn'];
        } else {
          unset($_POST['mrn']);
        }

        patients_update($id, $_POST);
        flash_add('success', 'Patient information updated successfully.');
      }
    } catch (Throwable $e) {
      flash_add('error', 'Unable to update patient information.');
    }
  } else {
    flash_add('error', 'Invalid patient record.');
  }

  redirect('./manage-patients.php');
  exit;
}

/* ---------------------------------------------------------
   Delete patient
--------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
  if ($isDoctor) {
    http_response_code(403);
    exit('Forbidden');
  }

  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id > 0) {
    try {
      patients_delete($id);
      flash_add('success', 'Patient deletion request completed.');
    } catch (Throwable $e) {
      flash_add(
        'error',
        'Unable to delete this patient. The record may be linked to existing medical information.'
      );
    }
  } else {
    flash_add('error', 'Invalid patient record.');
  }

  redirect('./manage-patients.php');
  exit;
}

/* ---------------------------------------------------------
   Listing and editing
--------------------------------------------------------- */

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId > 0 ? patients_get($editId) : null;

$formRow = $editRow ?: $draftInput;
$isEditing = (bool) $editRow;

$p = get_pagination_params(10);
$perPage = max(1, (int) ($p['per'] ?? 10));
$currentPage = max(1, (int) ($p['page'] ?? 1));
$offset = max(0, (int) ($p['offset'] ?? 0));
$searchQuery = (string) ($p['q'] ?? '');

$data = patients_list(
  $searchQuery,
  (int) ($p['limit'] ?? $perPage),
  $offset
);

$rows = $data['rows'] ?? [];
$totalPatients = (int) ($data['total'] ?? 0);
$pages = (int) ceil(max(1, $totalPatients) / $perPage);

$displayedCount = count($rows);
$startRecord = $totalPatients > 0 ? $offset + 1 : 0;
$endRecord = min($offset + $displayedCount, $totalPatients);
$csrf = hpm_h(function_exists('csrf_token') ? (string) csrf_token() : '');
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#062835">

  <title>Patient Management | HPMRMS</title>

  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
    rel="stylesheet">

  <style>
    :root {
      color-scheme: light;
    }

    * {
      box-sizing: border-box;
      font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', system-ui, -apple-system, sans-serif);
    }

    body {
      background: var(--hpm-bg, #f3f6f9);
      color: #1e293b;
      margin: 0;
    }

    .pat-main {
      min-height: 100vh;
      margin-left: var(--hpm-sidebar-width, 270px);
      padding: 24px 16px;
      transition: margin-left .25s ease;
    }

    @media (min-width: 768px) {
      .pat-main {
        padding: 30px 28px;
      }
    }

    @media (max-width: 768px) {
      .pat-main {
        margin-left: 0 !important;
        padding-top: 86px !important;
      }
    }

    .page-container {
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
      border: 1px solid var(--hpm-border, #e5eaf1);
      border-radius: 16px;
      box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
    }

    .stat-card {
      position: relative;
      overflow: hidden;
      transition: transform .2s ease, box-shadow .2s ease;
    }

    .stat-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 22px rgba(15, 23, 42, .07);
    }

    .form-control {
      display: block;
      width: 100%;
      min-height: 43px;
      padding: 10px 13px;
      border: 1px solid #dbe2ea;
      border-radius: 9px;
      background: #fff;
      color: #334155;
      font-size: 13px;
      outline: none;
      transition: border-color .2s ease, box-shadow .2s ease;
    }

    .form-control::placeholder {
      color: #a0aaba;
    }

    .form-control:focus {
      border-color: #0d9488;
      box-shadow: 0 0 0 3px rgba(13, 148, 136, .13);
    }

    .form-control[readonly] {
      background: #f1f5f9;
      color: #64748b;
      cursor: not-allowed;
    }

    .form-label {
      display: block;
      margin-bottom: 7px;
      color: #475569;
      font-size: 12px;
      font-weight: 700;
      letter-spacing: .01em;
    }

    .section-heading {
      display: flex;
      align-items: center;
      gap: 10px;
      color: #334155;
      font-size: 13px;
      font-weight: 750;
    }

    .section-heading::before {
      content: "";
      display: block;
      width: 4px;
      height: 19px;
      border-radius: 5px;
      background: #0f766e;
    }

    .table-row {
      transition: background .15s ease;
    }

    .table-row:hover {
      background: #f8fafc;
    }

    .table-head th {
      padding: 13px 17px;
      color: #64748b;
      font-size: 11px;
      font-weight: 750;
      letter-spacing: .045em;
      text-transform: uppercase;
      white-space: nowrap;
    }

    .table-cell {
      padding: 15px 17px;
      vertical-align: middle;
    }

    .action-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
      min-height: 31px;
      padding: 6px 10px;
      border: 1px solid transparent;
      border-radius: 7px;
      font-size: 11px;
      font-weight: 700;
      white-space: nowrap;
      text-decoration: none;
      transition: background .15s ease, border-color .15s ease;
    }

    .primary-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      min-height: 42px;
      padding: 10px 17px;
      border-radius: 9px;
      background: #0f766e;
      color: #fff;
      font-size: 13px;
      font-weight: 700;
      text-decoration: none;
      transition: background .2s ease, transform .2s ease;
    }

    .primary-btn:hover {
      background: #115e59;
      transform: translateY(-1px);
    }

    .secondary-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      min-height: 40px;
      padding: 9px 14px;
      border: 1px solid #dbe2ea;
      border-radius: 9px;
      background: #fff;
      color: #475569;
      font-size: 12px;
      font-weight: 650;
      text-decoration: none;
      transition: background .2s ease;
    }

    .secondary-btn:hover {
      background: #f8fafc;
    }

    .avatar {
      display: flex;
      width: 39px;
      height: 39px;
      flex-shrink: 0;
      align-items: center;
      justify-content: center;
      border-radius: 12px;
      background: #f0fdfa;
      color: #0f766e;
      border: 1px solid #ccfbf1;
      font-size: 13px;
      font-weight: 800;
    }

    .pagination-link {
      display: inline-flex;
      min-width: 34px;
      height: 34px;
      align-items: center;
      justify-content: center;
      padding: 0 10px;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      color: #64748b;
      font-size: 12px;
      font-weight: 650;
      text-decoration: none;
      transition: all .15s ease;
    }

    .pagination-link:hover {
      background: #f8fafc;
      border-color: #cbd5e1;
    }

    .pagination-active {
      background: #0f766e;
      border-color: #0f766e;
      color: #fff;
    }

    .pagination-active:hover {
      background: #115e59;
      border-color: #115e59;
    }

    @media print {
      body {
        background: #fff;
      }

      .no-print,
      aside,
      nav {
        display: none !important;
      }

      .pat-main {
        margin: 0 !important;
        padding: 0 !important;
      }

      .surface {
        box-shadow: none;
      }
    }
  </style>
</head>

<body class="min-h-screen">

  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="pat-main">
    <div class="page-container">

      <!-- Hero Banner (Audit & Activity Center style) -->
      <section class="hero-banner mb-7 no-print">
        <div class="hero-content">
          <div class="hero-crumb">Dashboard / Clinical Operations</div>
          <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
            <div>
              <div class="hero-pill">
                <span class="hero-pill-dot"></span>
                <span>Patient Registry</span>
              </div>
              <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                Patient Management
              </h1>
              <p class="mt-2 text-sm text-slate-200/90 max-w-2xl leading-relaxed">
                Manage patient registration, MRN records, demographics, and inpatient admissions.
              </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
              <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
              <?php if (!$isDoctor && !$isEditing): ?>
                <a href="#patient-form" class="hero-btn-teal">+ Register New Patient</a>
              <?php endif; ?>
            </div>
          </div>

          <div class="hero-meta">
            <span>Total: <strong><?= number_format($totalPatients) ?></strong></span>
            <span>Showing: <strong><?= $startRecord ?>&ndash;<?= $endRecord ?></strong></span>
            <span>Page: <strong><?= $currentPage ?> / <?= $pages ?></strong></span>
            <span>Role: <strong><?= hpm_h($roleLabel) ?></strong></span>
          </div>
        </div>
      </section>

      <?php render_flash(); ?>

      <!-- Statistics -->
      <section class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-7">
        <div class="surface stat-card p-5">
          <div class="flex items-center justify-between gap-4">
            <div>
              <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Total Patients</p>
              <p
                class="mt-2 text-3xl font-extrabold tracking-tight text-slate-800"><?= number_format($totalPatients) ?></p>
              <p class="mt-1 text-xs text-slate-400">Patient records matching your search</p>
            </div>
            <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-teal-50 text-teal-700">
              <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none"
                stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                <circle cx="10" cy="7" r="4"/>
                <path d="M20 8v6"/>
                <path d="M23 11h-6"/>
              </svg>
            </div>
          </div>
        </div>

        <div class="surface stat-card p-5">
          <div class="flex items-center justify-between gap-4">
            <div>
              <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Current Page</p>
              <p
                class="mt-2 text-3xl font-extrabold tracking-tight text-emerald-600"><?= number_format($displayedCount) ?></p>
              <p class="mt-1 text-xs text-slate-400">Records displayed on this page</p>
            </div>
            <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">
              <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none"
                stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="4" width="18" height="16" rx="2"/>
                <path d="M7 8h10M7 12h10M7 16h6"/>
              </svg>
            </div>
          </div>
        </div>
      </section>

      <!-- Duplicate Warning -->
      <?php if ($duplicates): ?>
        <section class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-5">
          <h3 class="font-bold text-amber-900">Possible Duplicate Records</h3>
          <p class="mt-1 text-sm text-amber-800">
            Similar patient information was found. Review these records before confirming registration.
          </p>

          <div class="mt-4 overflow-x-auto rounded-lg border border-amber-200 bg-white">
            <table class="min-w-full text-sm">
              <thead class="bg-amber-50 text-amber-900">
                <tr>
                  <th class="px-4 py-3 text-left text-xs font-bold">MRN</th>
                  <th class="px-4 py-3 text-left text-xs font-bold">Patient Name</th>
                  <th class="px-4 py-3 text-left text-xs font-bold">Birthdate</th>
                  <th class="px-4 py-3 text-left text-xs font-bold">Phone</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-amber-100">
        <?php foreach ($duplicates as $d): ?>
          <tr>
            <td class="px-4 py-3 font-mono text-xs text-slate-600"><?= hpm_h($d['mrn'] ?? 'No MRN') ?></td>
            <td class="px-4 py-3 font-semibold text-slate-700">
          <?= hpm_h(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? '')) ?>
            </td>
            <td class="px-4 py-3 text-slate-600"><?= hpm_h($d['birthdate'] ?? '-') ?></td>
            <td class="px-4 py-3 text-slate-600"><?= hpm_h($d['phone'] ?? '-') ?></td>
          </tr>
        <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      <?php endif; ?>

      <!-- Patient Registration Form -->
      <?php if (!$isDoctor): ?>
        <section id="patient-form" class="surface mb-7 overflow-hidden no-print">
          <div class="flex items-center justify-between gap-4 border-b border-slate-100 px-5 py-5 sm:px-7">
            <div>
              <h2 class="text-lg font-extrabold text-slate-800">
        <?= $isEditing ? 'Edit Patient Information' : 'Patient Registration' ?>
              </h2>
              <p class="mt-1 text-xs text-slate-500">
        <?= $isEditing
          ? 'Update the patient information in the fields below.'
          : 'Complete the form to add a new patient to the system.' ?>
              </p>
            </div>
            <span class="text-xs font-semibold px-3 py-1.5 rounded-full bg-teal-50 text-teal-800 whitespace-nowrap">
        <?= $isEditing ? 'Editing #' . (int) $editRow['id'] : 'New Record' ?>
            </span>
          </div>

          <form method="post" class="p-5 sm:p-7">
            <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'create' ?>" />
        <?php if ($isEditing): ?>
          <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>" />
        <?php endif; ?>
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>" />

            <div class="mb-7">
              <h3 class="section-heading mb-5">Personal Information</h3>

              <div class="grid grid-cols-1 gap-x-5 gap-y-5 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                  <label class="form-label" for="mrn">Medical Record Number</label>
                  <input id="mrn" class="form-control font-mono text-xs" name="mrn" readonly
                    value="<?= hpm_h($formRow['mrn'] ?? 'Auto-generated') ?>" />
                  <p class="mt-1.5 text-xs text-slate-400">System-generated patient identifier.</p>
                </div>

                <div>
                  <label class="form-label" for="first_name">First Name <span class="text-red-500">*</span></label>
                  <input id="first_name" class="form-control" name="first_name"
                    value="<?= hpm_h($formRow['first_name'] ?? '') ?>" required maxlength="100" autocomplete="given-name"
                    placeholder="Enter first name" />
                </div>

                <div>
                  <label class="form-label" for="last_name">Last Name <span class="text-red-500">*</span></label>
                  <input id="last_name" class="form-control" name="last_name"
                    value="<?= hpm_h($formRow['last_name'] ?? '') ?>" required maxlength="100" autocomplete="family-name"
                    placeholder="Enter last name" />
                </div>

                <div>
                  <label class="form-label" for="gender">Gender</label>
                  <select id="gender" class="form-control" name="gender">
                    <option value="">Select gender</option>
        <?php foreach (['male', 'female', 'other'] as $g): ?>
          <option value="<?= hpm_h($g) ?>" <?= ($formRow['gender'] ?? '') === $g ? 'selected' : '' ?>>
          <?= ucfirst($g) ?>
          </option>
        <?php endforeach; ?>
                  </select>
                </div>

                <div>
                  <label class="form-label" for="birthdate">Date of Birth</label>
                  <input id="birthdate" class="form-control" name="birthdate" type="date"
                    value="<?= hpm_h($formRow['birthdate'] ?? '') ?>" />
                </div>

                <div>
                  <label class="form-label" for="phone">Phone Number</label>
                  <input id="phone" class="form-control" name="phone" type="tel"
                    value="<?= hpm_h($formRow['phone'] ?? '') ?>" autocomplete="tel" placeholder="Enter phone number" />
                </div>

                <div class="sm:col-span-2 lg:col-span-3">
                  <label class="form-label" for="email">Email Address</label>
                  <input id="email" class="form-control" name="email" type="email"
                    value="<?= hpm_h($formRow['email'] ?? '') ?>" autocomplete="email" placeholder="example@email.com" />
                </div>
              </div>
            </div>

            <div class="mb-7">
              <h3 class="section-heading mb-5">Contact and Address</h3>
              <div>
                <label class="form-label" for="address">Residential Address</label>
                <textarea id="address" class="form-control resize-y" name="address" rows="3"
                  placeholder="Enter patient residential address..."><?= hpm_h($formRow['address'] ?? '') ?></textarea>
              </div>
            </div>

        <?php if ($duplicates): ?>
          <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4">
            <label class="flex cursor-pointer items-start gap-3 text-sm text-amber-900">
              <input type="checkbox" name="confirm_duplicate" value="1" required
                class="mt-1 h-4 w-4 rounded border-amber-400 text-amber-600 focus:ring-amber-500" />
              <span>I have reviewed the possible duplicate records and confirm that this is a different patient.</span>
            </label>
          </div>
        <?php endif; ?>

            <div
              class="flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-between">
              <p class="text-xs text-slate-400"><span class="text-red-500">*</span> Required fields</p>
              <div class="flex flex-wrap items-center gap-2">
        <?php if ($isEditing || $draftInput): ?>
          <a href="./manage-patients.php" class="secondary-btn">Cancel</a>
        <?php endif; ?>
                <button type="submit" class="primary-btn">
        <?= $isEditing ? 'Save Changes' : 'Register Patient' ?>
                </button>
              </div>
            </div>
          </form>
        </section>
      <?php endif; ?>

      <!-- Patient Directory -->
      <section class="surface overflow-hidden">
        <div
          class="flex flex-col gap-3 border-b border-slate-100 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
          <div>
            <div class="flex items-center gap-2">
              <h2 class="text-lg font-extrabold text-slate-800">Patient Directory</h2>
              <span class="rounded-full bg-teal-50 px-2.5 py-1 text-xs font-bold text-teal-800">
                <?= number_format($totalPatients) ?>
              </span>
            </div>
            <p class="mt-1 text-xs text-slate-500">View and manage registered patient records.</p>
          </div>
          <div class="text-xs text-slate-400">
            Showing <?= number_format($displayedCount) ?> records on this page
          </div>
        </div>

        <div class="border-b border-slate-100 bg-slate-50/70 px-5 py-4 sm:px-6 no-print">
          <form method="get" class="flex flex-col gap-2 sm:flex-row">
            <div class="relative flex-1">
              <input class="form-control" name="q" placeholder="Search by patient name, MRN, phone or email..."
                value="<?= hpm_h($searchQuery) ?>" />
            </div>
            <button type="submit" class="primary-btn">Search</button>
            <?php if ($searchQuery !== ''): ?>
              <a href="./manage-patients.php" class="secondary-btn">Clear Search</a>
            <?php endif; ?>
          </form>
        </div>

        <div class="overflow-x-auto">
          <table class="min-w-full text-sm">
            <thead class="table-head bg-slate-50">
              <tr>
                <th class="text-left">Patient ID</th>
                <th class="text-left">Medical Record No.</th>
                <th class="text-left">Patient</th>
                <th class="text-left">Gender</th>
                <th class="text-left">Phone</th>
                <th class="text-left">Email</th>
                <?php if (!$isDoctor): ?>
                  <th class="text-right">Actions</th>
                <?php endif; ?>
              </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rows as $r): ?>
                <?php
                $first = trim((string) ($r['first_name'] ?? ''));
                $last = trim((string) ($r['last_name'] ?? ''));
                $fullName = trim($first . ' ' . $last);
                $initial = function_exists('mb_substr')
                  ? mb_strtoupper(mb_substr($first !== '' ? $first : 'P', 0, 1, 'UTF-8'), 'UTF-8')
                  : strtoupper(substr($first !== '' ? $first : 'P', 0, 1));
                $g = strtolower((string) ($r['gender'] ?? ''));
                $gbg = $g === 'male'
                  ? 'bg-teal-50 text-teal-800 border-teal-200'
                  : ($g === 'female'
                    ? 'bg-pink-50 text-pink-700 border-pink-100'
                    : 'bg-slate-100 text-slate-600 border-slate-200');
                ?>
                <tr class="table-row">
                  <td class="table-cell">
                    <span class="font-mono text-xs font-semibold text-slate-500">#<?= (int) ($r['id'] ?? 0) ?></span>
                  </td>
                  <td class="table-cell">
                    <span class="rounded-md bg-slate-100 px-2 py-1 font-mono text-xs font-semibold text-slate-600">
                <?= hpm_h($r['mrn'] ?? '-') ?>
                    </span>
                  </td>
                  <td class="table-cell">
                    <div class="flex min-w-[175px] items-center gap-3">
                      <div class="avatar"><?= hpm_h($initial !== '' ? $initial : 'P') ?></div>
                      <div class="min-w-0">
                        <p class="truncate font-bold text-slate-800"><?= hpm_h($fullName) ?></p>
                        <p class="mt-0.5 text-[11px] text-slate-400">Patient record</p>
                      </div>
                    </div>
                  </td>
                  <td class="table-cell">
                    <span
                      class="inline-flex items-center rounded-full border px-2.5 py-1 text-[11px] font-bold <?= $gbg ?>">
                <?= $g !== '' ? hpm_h(ucfirst($g)) : 'Not specified' ?>
                    </span>
                  </td>
                  <td class="table-cell whitespace-nowrap text-slate-600"><?= hpm_h($r['phone'] ?? '-') ?></td>
                  <td class="table-cell text-slate-600">
                    <span class="block max-w-[190px] truncate"><?= hpm_h($r['email'] ?? '-') ?></span>
                  </td>
                <?php if (!$isDoctor): ?>
                  <td class="table-cell text-right">
                    <div class="flex items-center justify-end gap-1.5">
                      <a class="action-btn border-slate-200 bg-white text-slate-700 hover:bg-slate-50"
                        href="?edit=<?= (int) ($r['id'] ?? 0) ?>">Edit</a>

                      <form method="post" action="./manage-patients.php" class="inline"
                        onsubmit="return confirm('Are you sure you want to delete this patient record? Existing medical information may prevent deletion.');">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>" />
                        <input type="hidden" name="action" value="delete" />
                        <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>" />
                        <button type="submit" class="action-btn border-red-200 bg-red-50 text-red-600 hover:bg-red-100">
                          Delete
                        </button>
                      </form>

                      <a class="action-btn border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100"
                        href="manage-rooms.php?patient_id=<?= (int) ($r['id'] ?? 0) ?>">Admit</a>
                    </div>
                  </td>
                <?php endif; ?>
                </tr>
              <?php endforeach; ?>

              <?php if (!$rows): ?>
                <tr>
                  <td class="px-5 py-16 text-center" colspan="<?= $isDoctor ? 6 : 7 ?>">
                    <h3 class="font-bold text-slate-700">No Patient Records Found</h3>
                    <p class="mt-1 max-w-sm mx-auto text-xs text-slate-400">
                      No patient records match your search. Try another keyword or clear the search.
                    </p>
                <?php if ($searchQuery !== ''): ?>
                  <a href="./manage-patients.php"
                    class="mt-4 inline-block text-xs font-bold text-teal-700 hover:text-teal-900">
                    Clear search and view all patients
                  </a>
                <?php endif; ?>
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div
          class="flex flex-col gap-4 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
          <p class="text-xs text-slate-500">
            Showing <span class="font-bold text-slate-700"><?= $startRecord ?>&ndash;<?= $endRecord ?></span>
            of <span class="font-bold text-slate-700"><?= number_format($totalPatients) ?></span> patient records
          </p>

          <?php if ($pages > 1): ?>
            <nav aria-label="Patient pagination">
              <ul class="flex flex-wrap items-center gap-1.5">
            <?php if ($currentPage > 1): ?>
              <li>
                <a class="pagination-link"
                  href="?<?= hpm_h(http_build_query(['per' => $perPage, 'q' => $searchQuery, 'page' => $currentPage - 1])) ?>">
                  Previous
                </a>
              </li>
            <?php endif; ?>

            <?php for ($i = 1; $i <= $pages; $i++): ?>
              <li>
                <a class="pagination-link <?= $i === $currentPage ? 'pagination-active' : '' ?>"
                  href="?<?= hpm_h(http_build_query(['per' => $perPage, 'q' => $searchQuery, 'page' => $i])) ?>"
              <?= $i === $currentPage ? 'aria-current="page"' : '' ?>><?= $i ?></a>
              </li>
            <?php endfor; ?>

            <?php if ($currentPage < $pages): ?>
              <li>
                <a class="pagination-link"
                  href="?<?= hpm_h(http_build_query(['per' => $perPage, 'q' => $searchQuery, 'page' => $currentPage + 1])) ?>">
                  Next
                </a>
              </li>
            <?php endif; ?>
              </ul>
            </nav>
          <?php endif; ?>
        </div>
      </section>

      <footer class="py-7 text-center">
        <p class="text-xs font-medium text-slate-400">
          HPMRMS &middot; Hospital Patient and Medical Record Management System
        </p>
        <p class="mt-1 text-[10px] text-slate-400">Patient Management Module</p>
      </footer>
    </div>
  </main>

</body>
</html>