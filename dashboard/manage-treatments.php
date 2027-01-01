<?php

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../services/treatment_versioning.php';

require_any_role([ROLE_ADMIN, ROLE_RECEPTIONIST, ROLE_DOCTOR]);

$pdo = hpm_versioning_pdo();

$isDoctor = has_role(ROLE_DOCTOR);
$user = current_user();
$userId = (int) ($user['id'] ?? 0) ?: null;

$doctorId = $isDoctor
    ? (int) ($user['linked_doctor_id'] ?? 0)
    : null;

$doctorUnlinked = $isDoctor && !$doctorId;

$patients = patients_options();
$doctors = doctors_options();

$apptsParamId = isset($_GET['appointment_id'])
    ? (int) $_GET['appointment_id']
    : 0;

$appts = appointments_minimal_recent(300);

/* =========================================================
   CREATE TREATMENT
========================================================= */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'create'
) {
    verify_csrf_or_die();

    if ($doctorUnlinked) {
        http_response_code(403);
        exit('Forbidden: Doctor account is not linked.');
    }

    $payload = $_POST;

    if ($isDoctor) {
        $payload['doctor_id'] = $doctorId;
    }

    $newId = treatments_create($payload);

    if ($pdo instanceof PDO) {
        $createdId = is_numeric($newId)
            ? (int) $newId
            : (int) $pdo->lastInsertId();

        if ($createdId > 0) {
            $snapshot = treatments_get($createdId) ?: $payload;

            hpm_treatment_snapshot_version(
                $pdo,
                $createdId,
                $snapshot,
                $userId,
                'Initial version (v1)'
            );

            if (function_exists('audit_log')) {
                audit_log(
                    $pdo,
                    'TREATMENT_CREATE',
                    'treatments',
                    (string) $createdId,
                    null,
                    $snapshot
                );
            }
        }
    }

    flash_add('success', 'Treatment added (v1 recorded).');
    redirect('./manage-treatments.php');
    exit;
}

/* =========================================================
   UPDATE TREATMENT
========================================================= */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'update'
) {
    verify_csrf_or_die();

    if ($doctorUnlinked) {
        http_response_code(403);
        exit('Forbidden: Doctor account is not linked.');
    }

    $id = (int) ($_POST['id'] ?? 0);

    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid treatment ID.');
    }

    $oldRow = treatments_get($id);

    if (!$oldRow) {
        http_response_code(404);
        exit('Treatment not found.');
    }

    if ($isDoctor && (int) ($oldRow['doctor_id'] ?? 0) !== $doctorId) {
        http_response_code(403);
        exit('Forbidden');
    }

    $reason = trim((string) ($_POST['change_reason'] ?? ''));

    if ($reason === '') {
        flash_add('error', 'Change reason is required when updating a treatment.');
        redirect('./manage-treatments.php?edit=' . $id);
        exit;
    }

    $payload = $_POST;

    if ($isDoctor) {
        $payload['doctor_id'] = $doctorId;
    }

    if ($pdo instanceof PDO) {
        if (hpm_treatment_next_version($pdo, $id) === 1) {
            hpm_treatment_snapshot_version(
                $pdo,
                $id,
                $oldRow,
                $userId,
                'Baseline snapshot'
            );
        }
    }

    treatments_update($id, $payload);

    if ($pdo instanceof PDO) {
        $newRow = treatments_get($id) ?: array_merge($oldRow, $payload);

        hpm_treatment_snapshot_version(
            $pdo,
            $id,
            $newRow,
            $userId,
            $reason
        );

        if (function_exists('hpm_record_treatment_amendment')) {
            hpm_record_treatment_amendment(
                $pdo,
                $id,
                $oldRow,
                $newRow,
                $reason,
                $userId
            );
        }

        if (function_exists('audit_log')) {
            audit_log(
                $pdo,
                'TREATMENT_UPDATE',
                'treatments',
                (string) $id,
                $oldRow,
                $newRow
            );
        }
    }

    flash_add('success', 'Treatment updated, version history and amendment saved.');
    redirect('./manage-treatments.php?history=' . $id);
    exit;
}

/* =========================================================
   DELETE TREATMENT
========================================================= */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'delete'
) {
    verify_csrf_or_die();

    if ($isDoctor) {
        http_response_code(403);
        exit('Forbidden');
    }

    $id = (int) ($_POST['id'] ?? 0);

    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid treatment ID.');
    }

    $row = treatments_get($id);

    if (!$row) {
        http_response_code(404);
        exit('Treatment not found.');
    }

    treatments_delete($id);

    if ($pdo instanceof PDO && function_exists('audit_log')) {
        audit_log(
            $pdo,
            'TREATMENT_DELETE',
            'treatments',
            (string) $id,
            $row,
            null
        );
    }

    flash_add('success', 'Treatment deleted.');
    redirect('./manage-treatments.php');
    exit;
}

/* =========================================================
   EDIT / HISTORY
========================================================= */
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$historyId = isset($_GET['history']) ? (int) $_GET['history'] : 0;

$editRow = $editId ? treatments_get($editId) : null;

if ($isDoctor && $editId) {
    if (!$editRow || (int) ($editRow['doctor_id'] ?? 0) !== (int) $doctorId) {
        http_response_code(403);
        exit('Forbidden');
    }
}

$activeHistoryId = $editId ?: $historyId;

$versions = ($pdo instanceof PDO && $activeHistoryId > 0)
    ? hpm_treatment_versions_list($pdo, $activeHistoryId)
    : [];

/* =========================================================
   PAGINATION AND LIST
========================================================= */
$p = get_pagination_params(10);

if ($doctorUnlinked) {
    flash_add(
        'error',
        'Your account is not linked to a doctor profile. Please contact an administrator.'
    );

    $rows = [];
    $pages = 1;
} elseif ($isDoctor && $doctorId) {
    $data = treatments_list_for_doctor(
        $doctorId,
        $p['q'],
        $p['limit'],
        $p['offset']
    );

    $rows = $data['rows'] ?? [];
    $pages = (int) ceil(max(1, (int) ($data['total'] ?? 0)) / max(1, (int) $p['per']));
} else {
    $data = treatments_list(
        $p['q'],
        $p['limit'],
        $p['offset']
    );

    $rows = $data['rows'] ?? [];
    $pages = (int) ceil(max(1, (int) ($data['total'] ?? 0)) / max(1, (int) $p['per']));
}

/* =========================================================
   APPOINTMENT PREFILL
========================================================= */
$lockedAppointmentId = 0;
$defaultPatientId = 0;
$defaultDoctorId = 0;

if ($apptsParamId > 0) {
    foreach ($appts as $a) {
        if ((int) $a['id'] === $apptsParamId) {
            $lockedAppointmentId = (int) $a['id'];
            $defaultPatientId = (int) $a['patient_id'];
            $defaultDoctorId = (int) $a['doctor_id'];
            break;
        }
    }
}

if ($isDoctor && $doctorId && !$defaultDoctorId) {
    $defaultDoctorId = $doctorId;
}

$h = static function ($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

$startPage = max(1, (int) $p['page'] - 2);
$endPage = min($pages, (int) $p['page'] + 2);
$csrf = $h(function_exists('csrf_token') ? (string) csrf_token() : '');
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#062835">

    <title>Manage Treatments | HPMRMS</title>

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

        .tx-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            padding: 24px 16px;
            transition: margin-left .25s ease;
        }

        @media (min-width: 768px) {
            .tx-main {
                padding: 30px 28px;
            }
        }

        @media (max-width: 768px) {
            .tx-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .page-wrap {
            max-width: 1440px;
            margin: 0 auto;
        }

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
            border: 1px solid var(--hpm-border, #e5eaf1);
            border-radius: 16px;
            box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
        }

        .field {
            display: block;
            width: 100%;
            min-height: 43px;
            padding: 10px 13px;
            border: 1px solid #d7dee8;
            border-radius: 9px;
            background: #fff;
            color: #172033;
            font-size: 12px;
            outline: none;
            transition: border-color .2s, box-shadow .2s, background .2s;
        }

        .field:hover {
            border-color: #aebdce;
        }

        .field:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, .13);
        }

        .field:disabled {
            background: #f1f5f9;
            color: #64748b;
            cursor: not-allowed;
        }

        textarea.field {
            min-height: 145px;
            line-height: 1.7;
        }

        .field-label {
            display: block;
            margin-bottom: 7px;
            color: #475569;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .025em;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-height: 36px;
            padding: 8px 12px;
            border-radius: 9px;
            font-size: 11px;
            font-weight: 750;
            white-space: nowrap;
            text-decoration: none;
            cursor: pointer;
            transition: background .18s, border-color .18s, transform .18s;
        }

        .btn:active {
            transform: translateY(1px);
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

        .btn-light {
            background: #fff;
            color: #475569;
            border: 1px solid #dbe2ea;
        }

        .btn-light:hover {
            background: #f8fafc;
            border-color: #cbd5e1;
        }

        .btn-violet {
            background: #f5f3ff;
            color: #6d28d9;
            border: 1px solid #ddd6fe;
        }

        .btn-violet:hover {
            background: #ede9fe;
        }

        .btn-amber {
            background: #fffbeb;
            color: #a16207;
            border: 1px solid #fde68a;
        }

        .btn-amber:hover {
            background: #fef3c7;
        }

        .btn-green {
            background: #ecfdf5;
            color: #047857;
            border: 1px solid #a7f3d0;
        }

        .btn-green:hover {
            background: #d1fae5;
        }

        .btn-red {
            background: #fef2f2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }

        .btn-red:hover {
            background: #fee2e2;
        }

        .section-heading {
            color: #0f172a;
            font-size: 14px;
            font-weight: 800;
            letter-spacing: -.02em;
        }

        .section-subtitle {
            margin-top: 4px;
            color: #94a3b8;
            font-size: 11px;
            line-height: 1.6;
        }

        .table-head {
            background: #f8fafc;
            color: #64748b;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .075em;
            text-transform: uppercase;
        }

        .table-cell {
            padding: 14px 15px;
            vertical-align: middle;
        }

        .table-row:hover {
            background: #f8fafc;
        }

        .section-marker {
            width: 4px;
            height: 19px;
            flex-shrink: 0;
            border-radius: 20px;
            background: #0f766e;
        }

        .section-marker.green {
            background: #10b981;
        }

        .stat-card {
            display: flex;
            min-height: 100px;
            align-items: center;
            gap: 14px;
            padding: 19px;
        }

        .stat-icon {
            display: flex;
            width: 43px;
            height: 43px;
            flex-shrink: 0;
            align-items: center;
            justify-content: center;
            border-radius: 12px;
        }

        .stat-label {
            color: #64748b;
            font-size: 10px;
            font-weight: 700;
        }

        .stat-value {
            margin-top: 5px;
            color: #0f172a;
            font-size: 19px;
            font-weight: 800;
            letter-spacing: -.04em;
        }

        .required {
            color: #dc2626;
        }

        @media (max-width: 640px) {
            .table-cell {
                padding: 11px 12px;
            }

            .btn {
                min-height: 34px;
                padding: 7px 10px;
            }
        }
    </style>
</head>

<body class="min-h-screen">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="tx-main">
        <div class="page-wrap">

            <!-- Hero Banner -->
            <section class="hero-banner mb-7">
                <div class="hero-content">
                    <div class="hero-crumb">HPMRMS / Clinical Management</div>
                    <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
                        <div>
                            <div class="hero-pill">
                                <span class="hero-pill-dot"></span>
                                <span>Clinical Treatments</span>
                            </div>
                            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                                <?= $editRow ? 'Edit Treatment' : 'Treatment Management' ?>
                            </h1>
                            <p class="mt-2 text-sm text-slate-200/90 max-w-2xl leading-relaxed">
                                Manage patient treatment records, clinical assessments, amendment timelines, and version
                                history.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                            <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
                            <?php if (!$doctorUnlinked && !$editRow): ?>
                                <a href="#treatment-form" class="hero-btn-teal">+ New Treatment</a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="hero-meta">
                        <span>Displayed: <strong><?= count($rows) ?></strong></span>
                        <span>Page: <strong><?= (int) $p['page'] ?> / <?= (int) $pages ?></strong></span>
                        <span>Versioning: <strong>Enabled</strong></span>
                        <?php if ($activeHistoryId > 0): ?>
                            <span>History: <strong>Record #<?= (int) $activeHistoryId ?></strong></span>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <?php render_flash(); ?>

            <!-- UNLINKED DOCTOR WARNING -->
            <?php if ($doctorUnlinked): ?>
                <div class="mb-6 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4">
                    <div
                        class="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-700 font-bold text-sm">
                        !
                    </div>
                    <div>
                        <p class="text-sm font-extrabold text-amber-900">Doctor profile not linked</p>
                        <p class="mt-1 text-xs leading-5 text-amber-800">
                            Your account is not linked to a doctor profile. Please contact an administrator to resolve this
                            issue.
                        </p>
                    </div>
                </div>
            <?php endif; ?>

            <!-- SUMMARY CARDS -->
            <div class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <div class="panel stat-card">
                    <div class="stat-icon bg-teal-50 text-teal-700">
                        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="1.8">
                            <rect x="3" y="4" width="18" height="17" rx="2"/>
                            <path d="M8 2v4m8-4v4M3 10h18"/>
                        </svg>
                    </div>
                    <div>
                        <p class="stat-label">Displayed Treatment Records</p>
                        <p class="stat-value"><?= count($rows) ?></p>
                    </div>
                </div>

                <div class="panel stat-card">
                    <div class="stat-icon bg-emerald-50 text-emerald-600">
                        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="1.8">
                            <path d="m9 12 2 2 4-4"/>
                            <circle cx="12" cy="12" r="9"/>
                        </svg>
                    </div>
                    <div>
                        <p class="stat-label">Version Tracking</p>
                        <p class="stat-value text-base text-emerald-700">Enabled</p>
                    </div>
                </div>

                <div class="panel stat-card sm:col-span-2 xl:col-span-1">
                    <div class="stat-icon bg-violet-50 text-violet-600">
                        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="1.8">
                            <path d="M3 12a9 9 0 1 0 3-6.7L3 8"/>
                            <path d="M3 3v5h5m4-1v5l3 2"/>
                        </svg>
                    </div>
                    <div>
                        <p class="stat-label">Clinical Record History</p>
                        <p class="stat-value text-base text-violet-700">Version Controlled</p>
                    </div>
                </div>
            </div>

            <!-- SEARCH -->
            <section class="panel mb-6 p-5">
                <div class="mb-4">
                    <h2 class="section-heading">Find Treatment Records</h2>
                    <p class="section-subtitle">Search by patient, doctor, or diagnosis.</p>
                </div>

                <form method="get" class="flex flex-col gap-3 sm:flex-row">
                    <div class="relative flex-1">
                        <input class="field" type="search" name="q" placeholder="Search patient, doctor or diagnosis..."
                            value="<?= $h($p['q']) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary px-5">Search Records</button>
                    <?php if ($p['q'] !== ''): ?>
                        <a href="./manage-treatments.php" class="btn btn-light">Clear Search</a>
                    <?php endif; ?>
                </form>
            </section>

            <!-- TREATMENT FORM -->
            <?php if (!$doctorUnlinked): ?>
                <section id="treatment-form" class="panel mb-6 overflow-hidden">
                    <div
                        class="flex flex-col gap-3 border-b border-slate-100 px-5 py-5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="section-heading">
                <?= $editRow ? 'Update Treatment Record' : 'Create New Treatment' ?>
                            </h2>
                            <p class="section-subtitle">
                <?= $editRow
                    ? 'Update the clinical record and document the reason for the change.'
                    : 'Enter patient information and clinical treatment details.' ?>
                            </p>
                        </div>

                <?php if ($editRow): ?>
                    <span
                        class="w-fit rounded-full border border-amber-200 bg-amber-50 px-3 py-1.5 text-[10px] font-extrabold text-amber-700">
                        Editing Record #<?= (int) $editRow['id'] ?>
                    </span>
                <?php else: ?>
                    <span
                        class="w-fit rounded-full border border-teal-200 bg-teal-50 px-3 py-1.5 text-[10px] font-extrabold text-teal-800">
                        Initial Version &middot; v1
                    </span>
                <?php endif; ?>
                    </div>

                    <form method="post" class="space-y-7 p-5 sm:p-6">
                        <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
                <?php endif; ?>
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

                        <!-- PATIENT INFORMATION -->
                        <div>
                            <div class="mb-5 flex items-center gap-3">
                                <span class="section-marker"></span>
                                <div>
                                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-700">
                                        Patient &amp; Appointment Information
                                    </h3>
                                    <p class="mt-1 text-[10px] text-slate-400">
                                        Select the patient and associated healthcare provider.
                                    </p>
                                </div>
                            </div>

                            <div class="grid gap-5 sm:grid-cols-2 xl:grid-cols-4">
                                <div>
                                    <label class="field-label" for="patient_id">
                                        Patient <span class="required">*</span>
                                    </label>
                                    <select name="patient_id" id="patient_id" required class="field">
                                        <option value="">Select patient</option>
                <?php foreach ($patients as $pt): ?>
                    <?php
                    $sel = $editRow
                        ? (int) $editRow['patient_id'] === (int) $pt['id']
                        : ($defaultPatientId && (int) $pt['id'] === $defaultPatientId);
                    ?>
                    <option value="<?= (int) $pt['id'] ?>" <?= $sel ? 'selected' : '' ?>>
                    <?= $h($pt['first_name'] . ' ' . $pt['last_name']) ?>
                    </option>
                <?php endforeach; ?>
                                    </select>
                                </div>

                                <div>
                                    <label class="field-label" for="doctor_id">Attending Doctor</label>
                                    <select name="doctor_id" id="doctor_id" class="field"
                <?= $isDoctor ? 'disabled' : '' ?>>
                                        <option value="">-- None --</option>
                <?php foreach ($doctors as $d): ?>
                    <?php
                    $docSel = $editRow
                        ? (int) ($editRow['doctor_id'] ?? 0) === (int) $d['id']
                        : (
                            ($defaultDoctorId && (int) $d['id'] === $defaultDoctorId) ||
                                ($isDoctor && $doctorId === (int) $d['id'])
                        );
                    ?>
                    <option value="<?= (int) $d['id'] ?>" <?= $docSel ? 'selected' : '' ?>>
                    <?= $h($d['first_name'] . ' ' . $d['last_name']) ?>
                    </option>
                <?php endforeach; ?>
                                    </select>
                <?php if ($isDoctor && $doctorId): ?>
                    <input type="hidden" name="doctor_id" value="<?= (int) $doctorId ?>">
                    <p class="mt-2 text-[10px] text-teal-700">Your doctor profile is automatically
                        assigned.</p>
                <?php endif; ?>
                                </div>

                                <div>
                                    <label class="field-label" for="appointment_id">Related Appointment</label>
                                    <select name="appointment_id" id="appointment_id" class="field"
                <?= $lockedAppointmentId ? 'disabled' : '' ?>>
                                        <option value="">-- None --</option>
                <?php foreach ($appts as $a): ?>
                    <?php
                    $keep = true;
                    if (!$editRow) {
                        if ($defaultPatientId && (int) $a['patient_id'] !== $defaultPatientId) {
                            $keep = false;
                        }
                        if ($defaultDoctorId && (int) $a['doctor_id'] !== $defaultDoctorId) {
                            $keep = false;
                        }
                    }
                    if ($keep):
                        $selected = $editRow
                            ? ((int) ($editRow['appointment_id'] ?? 0) === (int) $a['id'])
                            : ($lockedAppointmentId && (int) $a['id'] === $lockedAppointmentId);
                        ?>
                        <option value="<?= (int) $a['id'] ?>" <?= $selected ? 'selected' : '' ?>>
                        <?= $h($a['appointment_date']) ?>
                        </option>
                    <?php endif; ?>
                <?php endforeach; ?>
                                    </select>
                <?php if ($lockedAppointmentId): ?>
                    <input type="hidden" name="appointment_id" value="<?= (int) $lockedAppointmentId ?>">
                    <p class="mt-2 text-[10px] text-teal-700">Appointment is preselected and locked.</p>
                <?php else: ?>
                    <p class="mt-2 text-[10px] text-slate-400">Appointments update when the patient
                        changes.</p>
                <?php endif; ?>
                                </div>

                                <div>
                                    <label class="field-label" for="treatment_date">
                                        Treatment Date <span class="required">*</span>
                                    </label>
                                    <input class="field" type="date" id="treatment_date" name="treatment_date"
                                        value="<?= $h($editRow['treatment_date'] ?? date('Y-m-d')) ?>" required>
                                </div>
                            </div>
                        </div>

                        <!-- CLINICAL INFORMATION -->
                        <div class="border-t border-slate-100 pt-6">
                            <div class="mb-5 flex items-center gap-3">
                                <span class="section-marker green"></span>
                                <div>
                                    <h3 class="text-xs font-extrabold uppercase tracking-wider text-slate-700">
                                        Clinical Information
                                    </h3>
                                    <p class="mt-1 text-[10px] text-slate-400">
                                        Document the diagnosis and relevant clinical assessment.
                                    </p>
                                </div>
                            </div>

                            <div>
                                <label class="field-label" for="diagnosis">Diagnosis / Clinical Assessment</label>
                                <textarea class="field resize-y" id="diagnosis" name="diagnosis"
                                    placeholder="Enter diagnosis, clinical findings and relevant treatment assessment..."><?= $h($editRow['diagnosis'] ?? '') ?></textarea>
                                <p class="mt-2 text-[10px] text-slate-400">
                                    Enter accurate clinical information based on the patient's assessment.
                                </p>
                            </div>
                        </div>

                        <!-- AMENDMENT REASON -->
                <?php if ($editRow): ?>
                    <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-5">
                        <h3 class="text-xs font-extrabold text-amber-900">
                            Amendment Reason <span class="required">*</span>
                        </h3>
                        <p class="mt-1 mb-3 text-[10px] text-amber-700">
                            Required when modifying an existing clinical record.
                        </p>
                        <input class="field border-amber-200 bg-white" type="text" name="change_reason" required
                            maxlength="500" placeholder="Explain why this treatment record is being changed...">
                        <p class="mt-2 text-[10px] leading-5 text-amber-700">
                            This reason will be stored in the treatment version history and amendment record.
                        </p>
                    </div>
                <?php endif; ?>

                        <!-- FORM ACTIONS -->
                        <div
                            class="flex flex-col gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex flex-wrap gap-2">
                <?php if ($editRow): ?>
                    <a href="./manage-treatments.php" class="btn btn-light">Cancel</a>
                    <a href="treatment-history.php?id=<?= (int) $editRow['id'] ?>"
                        class="btn btn-amber">Amendment Timeline</a>
                    <a href="manage-prescriptions.php?treatment_id=<?= (int) $editRow['id'] ?>"
                        class="btn btn-green">Add Prescription</a>
                <?php endif; ?>
                            </div>

                            <button type="submit" class="btn btn-primary px-5 py-2.5">
                <?= $editRow ? 'Update &amp; Save Version' : 'Save Treatment Record' ?>
                            </button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <!-- VERSION HISTORY -->
            <?php if ($activeHistoryId > 0): ?>
                <section class="panel mb-6 overflow-hidden">
                    <div
                        class="flex flex-col gap-4 border-b border-slate-100 px-5 py-5 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="section-heading">Treatment Version History</h2>
                            <p class="section-subtitle">Record #<?= (int) $activeHistoryId ?> &middot; Historical
                                snapshots</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <a href="treatment-history.php?id=<?= (int) $activeHistoryId ?>" class="btn btn-amber">Full
                                Amendment Timeline</a>
                            <a href="./manage-treatments.php" class="btn btn-light">Close History</a>
                        </div>
                    </div>

                <?php if ($versions): ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-left text-sm">
                            <thead class="table-head">
                                <tr>
                                    <th class="table-cell">Version</th>
                                    <th class="table-cell">Treatment Date</th>
                                    <th class="table-cell">Diagnosis</th>
                                    <th class="table-cell">Change Reason</th>
                                    <th class="table-cell">Changed By</th>
                                    <th class="table-cell">Saved At</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                    <?php foreach ($versions as $v): ?>
                        <tr class="table-row">
                            <td class="table-cell">
                                <span
                                    class="inline-flex rounded-lg border border-violet-200 bg-violet-50 px-2.5 py-1 text-[10px] font-extrabold text-violet-700">
                                    v<?= (int) $v['version_number'] ?>
                                </span>
                            </td>
                            <td
                                class="table-cell whitespace-nowrap text-xs font-semibold text-slate-600"><?= $h($v['treatment_date']) ?></td>
                            <td
                                class="table-cell min-w-[180px] text-xs leading-5 text-slate-700"><?= $h($v['diagnosis'] ?: '—') ?></td>
                            <td
                                class="table-cell min-w-[180px] text-xs leading-5 text-slate-600"><?= $h($v['change_reason'] ?: '—') ?></td>
                            <td
                                class="table-cell text-xs font-medium text-slate-600"><?= $h($v['changed_by_username'] ?? 'system') ?></td>
                            <td
                                class="table-cell whitespace-nowrap text-xs text-slate-500"><?= $h($v['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="px-5 py-12 text-center">
                        <h3 class="text-sm font-bold text-slate-700">No version history available</h3>
                        <p class="mt-1 text-xs text-slate-500">No version snapshots have been recorded for this treatment
                            yet.</p>
                    </div>
                <?php endif; ?>
                </section>
            <?php endif; ?>

            <!-- TREATMENT RECORDS -->
            <section class="panel overflow-hidden">
                <div
                    class="flex flex-col gap-3 border-b border-slate-100 px-5 py-5 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 class="section-heading">Treatment Records</h2>
                        <p class="section-subtitle">Clinical treatment records and available management actions.</p>
                    </div>
                    <span
                        class="w-fit rounded-full border border-slate-200 bg-slate-50 px-3 py-1.5 text-[10px] font-extrabold text-slate-600">
                        <?= count($rows) ?> displayed
                    </span>
                </div>

                <?php if ($rows): ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-left text-sm">
                            <thead class="table-head">
                                <tr>
                                    <th class="table-cell">Treatment Date</th>
                                    <th class="table-cell">Patient</th>
                    <?php if (!$isDoctor): ?>
                        <th class="table-cell">Doctor</th>
                    <?php endif; ?>
                                    <th class="table-cell">Diagnosis</th>
                                    <th class="table-cell text-right">Actions</th>
                                </tr>
                            </thead>

                            <tbody class="divide-y divide-slate-100">
                    <?php foreach ($rows as $r): ?>
                        <?php
                        $own = (
                            $isDoctor &&
                                $doctorId &&
                                (int) ($r['doctor_id'] ?? 0) === (int) $doctorId
                        );
                        ?>
                        <tr class="table-row">
                            <td class="table-cell whitespace-nowrap">
                                <span
                                    class="text-xs font-bold text-slate-700"><?= $h($r['treatment_date']) ?></span>
                            </td>
                            <td class="table-cell">
                                <div class="font-bold text-slate-800"><?= $h($r['pf'] . ' ' . $r['pl']) ?></div>
                                <div
                                    class="mt-1 text-[9px] font-medium uppercase tracking-wider text-slate-400">Patient
                                    record</div>
                            </td>
                        <?php if (!$isDoctor): ?>
                            <td class="table-cell">
                                <span class="text-xs font-semibold text-slate-600">
                            <?= $h(trim(($r['df'] ?? '') . ' ' . ($r['dl'] ?? '')) ?: '—') ?>
                                </span>
                            </td>
                        <?php endif; ?>
                            <td class="table-cell min-w-[200px] max-w-sm">
                                <p class="line-clamp-3 text-xs leading-5 text-slate-600">
                        <?= $h($r['diagnosis'] ?: 'No diagnosis entered') ?>
                                </p>
                            </td>
                            <td class="table-cell">
                                <div class="flex flex-wrap justify-end gap-1.5">
                                    <a href="?history=<?= (int) $r['id'] ?>" class="btn btn-violet">History</a>
                                    <a href="treatment-history.php?id=<?= (int) $r['id'] ?>"
                                        class="btn btn-amber">Amendments</a>
                        <?php if (!$isDoctor || $own): ?>
                            <a href="?edit=<?= (int) $r['id'] ?>"
                                class="btn btn-light text-teal-800">Edit</a>
                            <a href="manage-prescriptions.php?treatment_id=<?= (int) $r['id'] ?>"
                                class="btn btn-green">Prescription</a>
                        <?php endif; ?>
                        <?php if (!$isDoctor): ?>
                            <form method="post" class="inline"
                                onsubmit="return confirm('Are you sure you want to delete this treatment record? This action cannot be undone.')">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <button type="submit" class="btn btn-red">Delete</button>
                            </form>
                        <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="px-5 py-14 text-center">
                        <h3 class="text-sm font-extrabold text-slate-700">No treatment records found</h3>
                        <p class="mx-auto mt-2 max-w-sm text-xs leading-5 text-slate-500">
                            There are no treatment records matching your search. Try another search term or create a new
                            treatment record.
                        </p>
                    <?php if (!$doctorUnlinked): ?>
                        <a href="#treatment-form" class="btn btn-primary mt-5">Add Treatment</a>
                    <?php endif; ?>
                    </div>
                <?php endif; ?>

                <!-- PAGINATION -->
                <?php if ($pages > 1): ?>
                    <div
                        class="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <p class="text-xs text-slate-500">
                            Page <strong class="text-slate-800"><?= (int) $p['page'] ?></strong> of <strong
                                class="text-slate-800"><?= (int) $pages ?></strong>
                        </p>
                        <nav aria-label="Treatment pagination" class="flex flex-wrap items-center gap-1.5">
                    <?php if ($p['page'] > 1): ?>
                        <a href="?page=<?= $p['page'] - 1 ?>&amp;per=<?= $p['per'] ?>&amp;q=<?= urlencode($p['q']) ?>"
                            class="btn btn-light px-3">Previous</a>
                    <?php endif; ?>
                    <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <a href="?page=<?= $i ?>&amp;per=<?= $p['per'] ?>&amp;q=<?= urlencode($p['q']) ?>"
                            aria-current="<?= $i === $p['page'] ? 'page' : 'false' ?>"
                            class="btn px-3 <?= $i === $p['page'] ? 'border border-teal-700 bg-teal-700 text-white' : 'btn-light' ?>"><?= $i ?></a>
                    <?php endfor; ?>
                    <?php if ($p['page'] < $pages): ?>
                        <a href="?page=<?= $p['page'] + 1 ?>&amp;per=<?= $p['per'] ?>&amp;q=<?= urlencode($p['q']) ?>"
                            class="btn btn-light px-3">Next</a>
                    <?php endif; ?>
                        </nav>
                    </div>
                <?php endif; ?>
            </section>

            <footer class="mt-7 pb-4 text-center text-[10px] font-medium tracking-wide text-slate-400">
                HPMRMS &middot; Treatment Management &middot; Secure Clinical Records
            </footer>
        </div>
    </main>

    <!-- APPOINTMENT AJAX -->
    <script>
        (function () {
            const patientSelect = document.getElementById('patient_id');
            const apptSelect = document.getElementById('appointment_id');

            if (!patientSelect || !apptSelect) return;
            if (apptSelect.hasAttribute('disabled')) return;

            const baseUrl = 'api/appointments_options.php';

            async function refreshAppointments() {
                const pid = patientSelect.value || '';

                if (!pid) {
                    const option = document.createElement('option');
                    option.value = '';
                    option.textContent = '-- None --';
                    apptSelect.replaceChildren(option);
                    return;
                }

                const loadingOption = document.createElement('option');
                loadingOption.value = '';
                loadingOption.textContent = 'Loading appointments...';
                apptSelect.replaceChildren(loadingOption);

                try {
                    const response = await fetch(
                        baseUrl + '?patient_id=' + encodeURIComponent(pid),
                        {
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json' }
                        }
                    );

                    if (!response.ok) {
                        throw new Error('Unable to load appointments.');
                    }

                    const data = await response.json();
                    const options = [];

                    const emptyOption = document.createElement('option');
                    emptyOption.value = '';
                    emptyOption.textContent = '-- None --';
                    options.push(emptyOption);

                    if (Array.isArray(data)) {
                        for (const appointment of data) {
                            const option = document.createElement('option');
                            option.value = appointment.id;
                            option.textContent = appointment.appointment_date || ('Appointment #' + appointment.id);
                            options.push(option);
                        }
                    }

                    apptSelect.replaceChildren(...options);
                } catch (error) {
                    const option = document.createElement('option');
                    option.value = '';
                    option.textContent = 'Unable to load appointments';
                    apptSelect.replaceChildren(option);
                }
            }

            patientSelect.addEventListener('change', refreshAppointments);
        })();
    </script>

</body>
</html>