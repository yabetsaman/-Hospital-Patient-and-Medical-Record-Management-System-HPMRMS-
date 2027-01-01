<?php

require_once __DIR__ . '/../config/rbac.php';
require_roles(['DOCTOR']);

require_once __DIR__ . '/../database.php';

require_any_role([ROLE_ADMIN, ROLE_STAFF, ROLE_DOCTOR]);

$isDoctor = has_role(ROLE_DOCTOR);
$user = current_user();

$doctorId = $isDoctor
    ? (int) ($user['linked_doctor_id'] ?? 0)
    : null;

$doctorUnlinked = $isDoctor && !$doctorId;

$treatmentsParamId = isset($_GET['treatment_id'])
    ? (int) $_GET['treatment_id']
    : 0;

$meds = medications_options();

function rx_h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| CREATE PRESCRIPTION
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    verify_csrf_or_die();

    if ($doctorUnlinked) {
        http_response_code(403);
        exit('Forbidden: Doctor account is not linked.');
    }

    $treatmentId = (int) ($_POST['treatment_id'] ?? 0);
    $treatment = $treatmentId > 0 ? treatments_get($treatmentId) : null;

    if (!$treatment) {
        http_response_code(400);
        exit('Invalid treatment.');
    }

    if ($isDoctor && (int) ($treatment['doctor_id'] ?? 0) !== $doctorId) {
        http_response_code(403);
        exit('Forbidden');
    }

    prescriptions_create($_POST);

    flash_add('success', 'Prescription added.');
    redirect('./manage-prescriptions.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| UPDATE PRESCRIPTION
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
    verify_csrf_or_die();

    if ($doctorUnlinked) {
        http_response_code(403);
        exit('Forbidden: Doctor account is not linked.');
    }

    $id = (int) ($_POST['id'] ?? 0);

    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid prescription ID.');
    }

    $row = prescriptions_get($id);

    if (!$row) {
        http_response_code(404);
        exit('Prescription not found.');
    }

    $newTreatmentId = (int) ($_POST['treatment_id'] ?? 0);
    $newTreatment = $newTreatmentId > 0
        ? treatments_get($newTreatmentId)
        : null;

    if (!$newTreatment) {
        http_response_code(400);
        exit('Invalid treatment.');
    }

    if ($isDoctor) {
        $oldTreatment = treatments_get((int) $row['treatment_id']);

        if (
            !$oldTreatment ||
            (int) ($oldTreatment['doctor_id'] ?? 0) !== $doctorId ||
            (int) ($newTreatment['doctor_id'] ?? 0) !== $doctorId
        ) {
            http_response_code(403);
            exit('Forbidden');
        }
    }

    prescriptions_update($id, $_POST);

    flash_add('success', 'Prescription updated.');
    redirect('./manage-prescriptions.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| DELETE PRESCRIPTION - POST + CSRF
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    verify_csrf_or_die();

    if ($isDoctor) {
        http_response_code(403);
        exit('Forbidden');
    }

    $id = (int) ($_POST['id'] ?? 0);

    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid prescription ID.');
    }

    $row = prescriptions_get($id);

    if (!$row) {
        http_response_code(404);
        exit('Prescription not found.');
    }

    prescriptions_delete($id);

    flash_add('success', 'Prescription deleted.');
    redirect('./manage-prescriptions.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| LOAD TREATMENT OPTIONS
|--------------------------------------------------------------------------
*/
if ($doctorUnlinked) {
    $treatments = [];
} elseif ($isDoctor) {
    $treatments = treatments_options_recent_with_patient_for_doctor($doctorId, 200);
} else {
    $treatments = treatments_options_recent_with_patient(200);
}

/*
|--------------------------------------------------------------------------
| VALIDATE TREATMENT URL PARAMETER
|--------------------------------------------------------------------------
*/
if ($treatmentsParamId > 0 && $isDoctor) {
    $requestedTreatment = treatments_get($treatmentsParamId);

    if (
        !$requestedTreatment ||
        (int) ($requestedTreatment['doctor_id'] ?? 0) !== $doctorId
    ) {
        http_response_code(403);
        exit('Forbidden');
    }
}

/*
|--------------------------------------------------------------------------
| LOAD EDIT RECORD
|--------------------------------------------------------------------------
*/
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId > 0 ? prescriptions_get($editId) : null;

if ($editId > 0 && !$editRow) {
    http_response_code(404);
    exit('Prescription not found.');
}

if ($doctorUnlinked && $editId > 0) {
    http_response_code(403);
    exit('Forbidden');
}

if ($isDoctor && $editRow) {
    $editTreatment = treatments_get((int) $editRow['treatment_id']);

    if (
        !$editTreatment ||
        (int) ($editTreatment['doctor_id'] ?? 0) !== $doctorId
    ) {
        http_response_code(403);
        exit('Forbidden');
    }
}

/*
|--------------------------------------------------------------------------
| LOAD PRESCRIPTION LIST
|--------------------------------------------------------------------------
*/
$p = get_pagination_params(10);
$perPage = max(1, (int) ($p['per'] ?? 10));
$currentPage = max(1, (int) ($p['page'] ?? 1));
$offset = max(0, (int) ($p['offset'] ?? 0));
$searchQuery = (string) ($p['q'] ?? '');

if ($doctorUnlinked) {
    flash_add(
        'error',
        'Your account is not linked to a doctor profile. Please contact an administrator.'
    );

    $rows = [];
    $pages = 1;
    $totalRecords = 0;
} elseif ($isDoctor) {
    $data = prescriptions_list_for_doctor(
        $doctorId,
        $searchQuery,
        (int) ($p['limit'] ?? $perPage),
        $offset
    );

    $rows = $data['rows'] ?? [];
    $totalRecords = (int) ($data['total'] ?? 0);
    $pages = (int) ceil(max(1, $totalRecords) / $perPage);
} else {
    $data = prescriptions_list(
        $searchQuery,
        (int) ($p['limit'] ?? $perPage),
        $offset
    );

    $rows = $data['rows'] ?? [];
    $totalRecords = (int) ($data['total'] ?? 0);
    $pages = (int) ceil(max(1, $totalRecords) / $perPage);
}

$displayedCount = count($rows);
$startRecord = $displayedCount > 0 ? $offset + 1 : 0;
$endRecord = min($offset + $displayedCount, $totalRecords);
$csrf = rx_h(function_exists('csrf_token') ? (string) csrf_token() : '');
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#062835">

    <title>Prescription Management | HPMRMS</title>

    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
        rel="stylesheet">

    <style>
        :root {
            --surface: #ffffff;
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

        .rx-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            padding: 24px 16px;
            transition: margin-left .25s ease;
        }

        @media (min-width: 768px) {
            .rx-main {
                padding: 30px 28px;
            }
        }

        @media (max-width: 768px) {
            .rx-main {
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
            background: var(--hpm-surface, var(--surface));
            border: 1px solid var(--hpm-border, var(--border));
            border-radius: 16px;
            box-shadow: 0 4px 18px rgba(15, 23, 42, .035);
        }

        .stat-card {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 20px;
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(15, 23, 42, .06);
        }

        .stat-icon {
            display: flex;
            width: 48px;
            height: 48px;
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

        .form-control:disabled {
            background: #f1f5f9;
            color: #64748b;
            cursor: not-allowed;
        }

        .section-heading {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-bottom: 17px;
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
            color: white;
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
            min-height: 42px;
            align-items: center;
            justify-content: center;
            gap: 7px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 9px 14px;
            background: #fff;
            color: #475569;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            transition: all .2s ease;
        }

        .secondary-btn:hover {
            border-color: #94a3b8;
            background: #f8fafc;
        }

        .action-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            border: 1px solid;
            border-radius: 8px;
            padding: 7px 10px;
            font-size: 12px;
            font-weight: 650;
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
            border-color: #5eead4;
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

        .table-head {
            background: #f8fafc;
        }

        .table-head th {
            padding: 14px 18px;
            color: #64748b;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .065em;
            text-transform: uppercase;
        }

        .table-cell {
            padding: 15px 18px;
            vertical-align: middle;
        }

        .table-row:hover {
            background: #f8fafc;
        }

        .pagination-link {
            display: inline-flex;
            min-width: 36px;
            height: 36px;
            align-items: center;
            justify-content: center;
            border: 1px solid #e2e8f0;
            border-radius: 9px;
            padding: 0 11px;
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

        .pagination-active:hover {
            border-color: #115e59;
            background: #115e59;
            color: #fff;
        }

        .info-item {
            border: 1px solid #e8edf5;
            border-radius: 12px;
            padding: 14px;
            background: #fff;
        }

        .info-label {
            margin-bottom: 6px;
            color: #94a3b8;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .07em;
            text-transform: uppercase;
        }

        .info-value {
            color: #1e293b;
            font-size: 13px;
            font-weight: 650;
        }

        .table-scroll {
            overflow-x: auto;
            scrollbar-width: thin;
        }
    </style>
</head>

<body class="min-h-screen">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="rx-main">
        <div class="page-container">

            <!-- Hero Banner (Audit & Activity Center style) -->
            <section class="hero-banner mb-7">
                <div class="hero-content">
                    <div class="hero-crumb">Dashboard / Clinical Operations</div>
                    <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
                        <div>
                            <div class="hero-pill">
                                <span class="hero-pill-dot"></span>
                                <span>Clinical Prescriptions</span>
                            </div>
                            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                                <?= $editRow ? 'Edit Prescription' : 'Prescription Management' ?>
                            </h1>
                            <p class="mt-2 text-sm text-slate-200/90 max-w-2xl leading-relaxed">
                                Manage patient medication prescriptions, dosage instructions, and linked treatment
                                records.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                            <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
                            <?php if (!$doctorUnlinked && !$editRow): ?>
                                <a href="#prescription-form" class="hero-btn-teal">+ New Prescription</a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="hero-meta">
                        <span>Total: <strong><?= number_format($totalRecords) ?></strong></span>
                        <span>Showing: <strong><?= $startRecord ?>&ndash;<?= $endRecord ?></strong></span>
                        <span>Page: <strong><?= $currentPage ?> / <?= $pages ?></strong></span>
                    </div>
                </div>
            </section>

            <?php render_flash(); ?>

            <!-- Summary -->
            <section class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div class="surface stat-card">
                    <div class="stat-icon bg-teal-50 text-teal-700">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor" stroke-width="1.7">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M8 4h8a2 2 0 0 1 2 2v14H6V6a2 2 0 0 1 2-2Z" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 10h6M9 14h6M9 18h3" />
                        </svg>
                    </div>
                    <div>
                        <p class="text-xs font-semibold text-slate-500">Records on This Page</p>
                        <p class="mt-1 text-2xl font-extrabold tracking-tight text-slate-900"><?= $displayedCount ?></p>
                    </div>
                </div>

                <div class="surface stat-card">
                    <div class="stat-icon bg-emerald-50 text-emerald-600">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor" stroke-width="1.7">
                            <circle cx="12" cy="12" r="9" />
                            <path stroke-linecap="round" stroke-linejoin="round" d="m9 12 2 2 4-4" />
                        </svg>
                    </div>
                    <div>
                        <p class="text-xs font-semibold text-slate-500">Current Page</p>
                        <p class="mt-1 text-2xl font-extrabold tracking-tight text-slate-900"><?= $currentPage ?></p>
                    </div>
                </div>

                <div class="surface stat-card sm:col-span-2 lg:col-span-1">
                    <div class="stat-icon bg-cyan-50 text-cyan-700">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor" stroke-width="1.7">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M4 19V5m0 14h16M8 15v-4m4 4V7m4 8V9" />
                        </svg>
                    </div>
                    <div>
                        <p class="text-xs font-semibold text-slate-500">Total Records</p>
                        <p class="mt-1 text-2xl font-extrabold tracking-tight text-slate-900"><?= $totalRecords ?></p>
                    </div>
                </div>
            </section>

            <!-- Search -->
            <section class="surface mb-6 p-5 sm:p-6">
                <div class="mb-5 flex items-center gap-3">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-600">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24"
                            stroke="currentColor" stroke-width="1.7">
                            <circle cx="11" cy="11" r="7" />
                            <path stroke-linecap="round" d="m16 16 4 4" />
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-sm font-bold text-slate-900">Search Prescriptions</h2>
                        <p class="mt-0.5 text-xs text-slate-500">Find records using patient or medication
                            information.</p>
                    </div>
                </div>

                <form method="get" class="flex flex-col gap-3 sm:flex-row">
                    <div class="relative flex-1">
                        <input class="form-control" name="q" placeholder="Search by patient name or medication..."
                            value="<?= rx_h($searchQuery) ?>">
                    </div>
                    <button type="submit" class="primary-btn">Search</button>
                    <?php if ($searchQuery !== ''): ?>
                        <a href="./manage-prescriptions.php" class="secondary-btn">Clear Search</a>
                    <?php endif; ?>
                </form>
            </section>

            <!-- Linked Treatment -->
            <?php if ($editRow || (!$editRow && $treatmentsParamId)): ?>
                <?php
                $linkedTreatmentId = $editRow
                    ? (int) $editRow['treatment_id']
                    : $treatmentsParamId;

                $t = treatments_get($linkedTreatmentId);
                $patient = $t ? patients_get((int) $t['patient_id']) : null;
                $doctor = $t ? doctors_get((int) $t['doctor_id']) : null;
                ?>
                <?php if ($t): ?>
                    <section class="surface mb-6 overflow-hidden">
                        <div class="flex items-center gap-3 border-b border-slate-100 bg-slate-50/80 px-5 py-4 sm:px-6">
                            <div>
                                <h2 class="text-sm font-bold text-slate-900">Linked Treatment Information</h2>
                                <p class="mt-0.5 text-xs text-slate-500">Treatment details associated with this
                                    prescription.</p>
                            </div>
                            <span
                                class="ml-auto rounded-full border border-teal-200 bg-teal-50 px-3 py-1 text-[10px] font-bold uppercase tracking-wide text-teal-800">
                                Treatment #<?= (int) $linkedTreatmentId ?>
                            </span>
                        </div>

                        <div class="grid gap-3 p-5 sm:grid-cols-3 sm:p-6">
                            <div class="info-item">
                                <p class="info-label">Treatment Date</p>
                                <p class="info-value"><?= rx_h($t['treatment_date'] ?? '') ?></p>
                            </div>
                            <div class="info-item">
                                <p class="info-label">Doctor</p>
                                <p class="info-value">
                    <?= $doctor ? rx_h(($doctor['first_name'] ?? '') . ' ' . ($doctor['last_name'] ?? '')) : 'Not available' ?>
                                </p>
                            </div>
                            <div class="info-item">
                                <p class="info-label">Patient</p>
                                <p class="info-value">
                    <?= $patient ? rx_h(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')) : 'Not available' ?>
                                </p>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>
            <?php endif; ?>

            <!-- Prescription Form -->
            <?php if (!$doctorUnlinked): ?>
                <section id="prescription-form" class="surface mb-7 overflow-hidden">
                    <div class="flex items-center gap-3 border-b border-slate-100 px-5 py-5 sm:px-6">
                        <div>
                            <h2 class="text-base font-bold text-slate-900">
                <?= $editRow ? 'Update Prescription Details' : 'Create New Prescription' ?>
                            </h2>
                            <p class="mt-1 text-xs text-slate-500">Provide the medication and dosage instructions below.</p>
                        </div>

                <?php if ($editRow): ?>
                    <span
                        class="ml-auto rounded-full border border-amber-100 bg-amber-50 px-3 py-1 text-[10px] font-bold uppercase tracking-wide text-amber-700">
                        Editing #<?= (int) $editRow['id'] ?>
                    </span>
                <?php endif; ?>
                    </div>

                    <form method="post" class="p-5 sm:p-6">
                        <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
                <?php endif; ?>
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

                        <div class="mb-6">
                            <h3 class="section-heading">Prescription Information</h3>

                            <div class="grid grid-cols-1 gap-x-5 gap-y-5 sm:grid-cols-2 lg:grid-cols-3">
                                <div>
                                    <label class="form-label">Treatment <span class="text-red-500">*</span></label>
                                    <select name="treatment_id" required class="form-control"
                <?= $treatmentsParamId ? 'disabled' : '' ?>>
                                        <option value="">Select treatment</option>
                <?php foreach ($treatments as $treatmentOption): ?>
                    <?php
                    $selected = $editRow
                        ? ((int) $editRow['treatment_id'] === (int) $treatmentOption['id'])
                        : ($treatmentsParamId && (int) $treatmentOption['id'] === $treatmentsParamId);
                    ?>
                    <option value="<?= (int) $treatmentOption['id'] ?>"
                    <?= $selected ? 'selected' : '' ?>>
                        #<?= (int) $treatmentOption['id'] ?> -
                    <?= rx_h($treatmentOption['treatment_date'] . ' - ' . $treatmentOption['first_name'] . ' ' . $treatmentOption['last_name']) ?>
                    </option>
                <?php endforeach; ?>
                                    </select>
                <?php if ($treatmentsParamId): ?>
                    <input type="hidden" name="treatment_id" value="<?= (int) $treatmentsParamId ?>">
                <?php endif; ?>
                                    <p class="mt-2 text-[11px] text-slate-400">Select the treatment associated with this
                                        prescription.</p>
                                </div>

                                <div>
                                    <label class="form-label">Medication <span class="text-red-500">*</span></label>
                                    <select name="medication_id" required class="form-control">
                                        <option value="">Select medication</option>
                <?php foreach ($meds as $m): ?>
                    <option value="<?= (int) $m['id'] ?>"
                    <?= $editRow && (int) $editRow['medication_id'] === (int) $m['id'] ? 'selected' : '' ?>>
                    <?= rx_h($m['name']) ?>
                    </option>
                <?php endforeach; ?>
                                    </select>
                                    <p class="mt-2 text-[11px] text-slate-400">Choose the prescribed medication.</p>
                                </div>

                                <div>
                                    <label class="form-label">Dosage <span class="text-red-500">*</span></label>
                                    <input class="form-control" name="dosage" placeholder="e.g. 500 mg"
                                        value="<?= rx_h($editRow['dosage'] ?? '') ?>" required>
                                    <p class="mt-2 text-[11px] text-slate-400">Specify the medication dosage.</p>
                                </div>

                                <div>
                                    <label class="form-label">Frequency <span class="text-red-500">*</span></label>
                                    <input class="form-control" name="frequency" placeholder="e.g. Twice daily"
                                        value="<?= rx_h($editRow['frequency'] ?? '') ?>" required>
                                    <p class="mt-2 text-[11px] text-slate-400">Specify how often the medication is
                                        taken.</p>
                                </div>

                                <div>
                                    <label class="form-label">Duration (Days) <span class="text-red-500">*</span></label>
                                    <input class="form-control" name="duration_days" type="number" min="1"
                                        placeholder="e.g. 7" value="<?= rx_h($editRow['duration_days'] ?? '') ?>" required>
                                    <p class="mt-2 text-[11px] text-slate-400">Enter the prescribed duration in days.</p>
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-col-reverse gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center">
                            <button type="submit" class="primary-btn">
                <?= $editRow ? 'Update Prescription' : 'Save Prescription' ?>
                            </button>
                <?php if ($editRow): ?>
                    <a href="./manage-prescriptions.php" class="secondary-btn">Cancel</a>
                <?php endif; ?>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <!-- Prescription Directory -->
            <section class="surface overflow-hidden">
                <div
                    class="flex flex-col gap-3 border-b border-slate-100 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                    <div>
                        <h2 class="text-base font-extrabold text-slate-900">Prescription Directory</h2>
                        <p class="mt-1 text-xs text-slate-500">View and manage prescription records.</p>
                    </div>
                    <div
                        class="inline-flex w-fit items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-600">
                        <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                        <?= $displayedCount ?> records displayed
                    </div>
                </div>

                <div class="table-scroll">
                    <table class="min-w-full divide-y divide-slate-100 text-sm">
                        <thead class="table-head">
                            <tr>
                                <th class="text-left">Prescription ID</th>
                                <th class="text-left">Patient</th>
                                <th class="text-left">Medication</th>
                                <th class="text-left">Dosage</th>
                                <th class="text-left">Frequency</th>
                                <th class="text-left">Duration</th>
                                <th class="text-right">Actions</th>
                            </tr>
                        </thead>

                        <tbody class="divide-y divide-slate-100 bg-white">
                            <?php foreach ($rows as $r): ?>
                                <?php
                                $first = (string) ($r['first_name'] ?? '');
                                $last = (string) ($r['last_name'] ?? '');
                                $initials = strtoupper(substr($first, 0, 1) . substr($last, 0, 1));
                                ?>
                                <tr class="table-row">
                                    <td class="table-cell whitespace-nowrap">
                                        <span
                                            class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs font-bold text-slate-600">
                                            #<?= (int) ($r['id'] ?? 0) ?>
                                        </span>
                                    </td>

                                    <td class="table-cell whitespace-nowrap">
                                        <div class="flex items-center gap-3">
                                            <div
                                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-teal-50 text-xs font-extrabold text-teal-800 border border-teal-100">
                                <?= rx_h($initials !== '' ? $initials : 'P') ?>
                                            </div>
                                            <div>
                                                <p class="font-bold text-slate-800"><?= rx_h($first . ' ' . $last) ?></p>
                                                <p class="mt-0.5 text-[11px] text-slate-400">Patient</p>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell whitespace-nowrap">
                                        <span class="font-semibold text-slate-700"><?= rx_h($r['med_name'] ?? '') ?></span>
                                    </td>

                                    <td class="table-cell whitespace-nowrap">
                                        <span
                                            class="inline-flex rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-xs font-bold text-teal-800">
                                <?= rx_h($r['dosage'] ?? '') ?>
                                        </span>
                                    </td>

                                    <td class="table-cell whitespace-nowrap">
                                        <span class="font-medium text-slate-600"><?= rx_h($r['frequency'] ?? '') ?></span>
                                    </td>

                                    <td class="table-cell whitespace-nowrap">
                                        <span
                                            class="font-bold text-slate-700"><?= (int) ($r['duration_days'] ?? 0) ?></span>
                                        <span class="text-xs text-slate-400">days</span>
                                    </td>

                                    <td class="table-cell whitespace-nowrap text-right">
                                        <div class="flex items-center justify-end gap-2">
                                            <a class="action-btn edit-btn"
                                                href="?edit=<?= (int) ($r['id'] ?? 0) ?>">Edit</a>
                                <?php if (!$isDoctor): ?>
                                    <form method="post" class="inline"
                                        onsubmit="return confirm('Are you sure you want to delete this prescription?');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                        <button type="submit" class="action-btn delete-btn">Delete</button>
                                    </form>
                                <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$rows): ?>
                                <tr>
                                    <td colspan="7" class="px-5 py-16 text-center">
                                        <h3 class="text-sm font-bold text-slate-700">No prescriptions found</h3>
                                        <p class="mt-1 text-xs text-slate-400">No prescription records match your current
                                            search.</p>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($pages > 1): ?>
                    <div
                        class="flex flex-col gap-4 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                        <p class="text-xs text-slate-500">
                            Showing <span class="font-bold text-slate-700"><?= $startRecord ?></span>
                            to <span class="font-bold text-slate-700"><?= $endRecord ?></span> records
                        </p>

                        <nav aria-label="Prescription pagination" class="flex flex-wrap items-center gap-1.5">
                    <?php if ($currentPage > 1): ?>
                        <a
                            href="?<?= rx_h(http_build_query(['per' => $perPage, 'q' => $searchQuery, 'page' => $currentPage - 1])) ?>"
                            class="pagination-link">Previous</a>
                    <?php endif; ?>

                    <?php for ($i = 1; $i <= $pages; $i++): ?>
                        <a href="?<?= rx_h(http_build_query(['per' => $perPage, 'q' => $searchQuery, 'page' => $i])) ?>"
                            class="pagination-link <?= $i === $currentPage ? 'pagination-active' : '' ?>"><?= $i ?></a>
                    <?php endfor; ?>

                    <?php if ($currentPage < $pages): ?>
                        <a
                            href="?<?= rx_h(http_build_query(['per' => $perPage, 'q' => $searchQuery, 'page' => $currentPage + 1])) ?>"
                            class="pagination-link">Next</a>
                    <?php endif; ?>
                        </nav>
                    </div>
                <?php endif; ?>
            </section>

            <footer class="mt-7 pb-5 text-center">
                <p class="text-[11px] font-medium tracking-wide text-slate-400">
                    HPMRMS &middot; Hospital Patient and Medical Record Management System
                </p>
                <p class="mt-1 text-[10px] text-slate-400">Prescription Management Module</p>
            </footer>
        </div>
    </main>

</body>
</html>