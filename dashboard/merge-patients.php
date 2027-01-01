<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';

require_roles([
    'RECEPTIONIST',
    'DOCTOR',
    'NURSE',
    'MRO',
    'LAB',
    'STAFF',
    'ADMIN'
]);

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

/* =========================================================
   DATABASE AND HELPERS
========================================================= */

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

function hpm_patient_escape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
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

function hpm_find_duplicates(
    ?PDO $conn,
    array $input,
    bool $hasMrn
): array {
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
        'SELECT mrn
         FROM patients
         WHERE mrn LIKE :p
         ORDER BY id DESC
         LIMIT 1'
    );
    $stmt->execute([':p' => $prefix . '%']);
    $last = $stmt->fetchColumn();

    $num = ($last && preg_match('/(\d+)$/', (string) $last, $m))
        ? ((int) $m[1] + 1)
        : 1;

    return $prefix . str_pad((string) $num, 6, '0', STR_PAD_LEFT);
}

/* =========================================================
   CREATE PATIENT
========================================================= */

$conn = hpm_db_pdo();
$hasMrn = hpm_has_mrn_column($conn);

$duplicates = [];
$draftInput = null;

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'create'
) {
    if ($isDoctor) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    verify_csrf_or_die();

    $confirmed = ($_POST['confirm_duplicate'] ?? '') === '1';
    $duplicates = hpm_find_duplicates($conn, $_POST, $hasMrn);

    if ($duplicates && !$confirmed) {
        $draftInput = $_POST;
        flash_add('warning', 'Possible duplicate patient found. Confirm to save anyway.');
    } else {
        if (empty($_POST['mrn'])) {
            $_POST['mrn'] = hpm_next_mrn($conn, $hasMrn);
        }

        $newId = patients_create($_POST);

        if ($conn && function_exists('audit_log')) {
            audit_log(
                $conn,
                'PATIENT_CREATE',
                'patients',
                (string) $newId,
                null,
                ['mrn' => $_POST['mrn']]
            );
        }

        flash_add('success', 'Patient added.');
        redirect('./manage-patients.php');
        exit;
    }
}

/* =========================================================
   UPDATE PATIENT
========================================================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'update'
) {
    if ($isDoctor) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    verify_csrf_or_die();

    $id = (int) ($_POST['id'] ?? 0);

    if ($id > 0) {
        $existing = patients_get($id);

        if (!empty($existing['mrn'])) {
            $_POST['mrn'] = $existing['mrn'];
        } else {
            unset($_POST['mrn']);
        }

        patients_update($id, $_POST);

        if ($conn && function_exists('audit_log')) {
            audit_log(
                $conn,
                'PATIENT_UPDATE',
                'patients',
                (string) $id,
                $existing,
                $_POST
            );
        }

        flash_add('success', 'Patient updated.');
    }

    redirect('./manage-patients.php');
    exit;
}

/* =========================================================
   DELETE PATIENT
========================================================= */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'delete'
) {
    if ($isDoctor) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    verify_csrf_or_die();

    $id = (int) ($_POST['id'] ?? 0);

    if ($id > 0) {
        $existing = patients_get($id);
        patients_delete($id);

        if ($conn && function_exists('audit_log')) {
            audit_log(
                $conn,
                'PATIENT_DELETE',
                'patients',
                (string) $id,
                $existing,
                null
            );
        }

        flash_add('success', 'Patient deleted.');
    }

    redirect('./manage-patients.php');
    exit;
}

/* =========================================================
   PAGE DATA
========================================================= */

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId ? patients_get($editId) : null;
$formRow = $editRow ?: $draftInput;
$isEditing = (bool) $editRow;

$p = get_pagination_params(10);
$perPage = max(1, (int) ($p['per'] ?? 10));
$currentPage = max(1, (int) ($p['page'] ?? 1));
$searchQuery = (string) ($p['q'] ?? '');

$data = patients_list(
    $searchQuery,
    (int) ($p['limit'] ?? $perPage),
    (int) ($p['offset'] ?? 0)
);

$rows = $data['rows'] ?? [];
$totalPatients = (int) ($data['total'] ?? 0);
$pages = (int) ceil(max(1, $totalPatients) / $perPage);
$csrf = hpm_patient_escape(function_exists('csrf_token') ? (string) csrf_token() : '');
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
        * {
            box-sizing: border-box;
            font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', system-ui, -apple-system, sans-serif);
        }

        body {
            background: var(--hpm-bg, #f3f6f9);
            color: #1e293b;
            margin: 0;
        }

        .patients-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            padding: 24px 16px;
            transition: margin-left .25s ease;
        }

        @media (min-width: 768px) {
            .patients-main {
                padding: 30px 28px;
            }
        }

        @media (max-width: 768px) {
            .patients-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .page-container {
            max-width: 1440px;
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
            background: var(--hpm-surface, #ffffff);
            border: 1px solid var(--hpm-border, #e2e8f0);
            border-radius: 16px;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .035);
            transition: transform .22s cubic-bezier(.22, 1, .36, 1),
                box-shadow .22s cubic-bezier(.22, 1, .36, 1),
                border-color .22s ease;
        }

        .page-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 26px rgba(15, 23, 42, .07);
            border-color: #cbd5e1;
        }

        .dup-card {
            transition: transform .22s cubic-bezier(.22, 1, .36, 1),
                box-shadow .22s cubic-bezier(.22, 1, .36, 1),
                border-color .22s ease;
        }

        .dup-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 14px 28px rgba(180, 83, 9, .12);
            border-color: #fcd34d;
        }

        .form-label {
            display: block;
            margin-bottom: 7px;
            color: #475569;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .055em;
        }

        .form-input {
            width: 100%;
            min-height: 43px;
            border: 1px solid #cbd5e1;
            border-radius: 9px;
            padding: 10px 12px;
            background: #fff;
            color: #0f172a;
            font-size: 13px;
            outline: none;
            transition: border-color .2s, box-shadow .2s;
        }

        .form-input:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, .13);
        }

        .form-input[readonly] {
            background: #f1f5f9;
            color: #475569;
            cursor: default;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            min-height: 38px;
            padding: 8px 13px;
            border-radius: 9px;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            transition: all .2s;
            cursor: pointer;
            white-space: nowrap;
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
            border: 1px solid #e2e8f0;
        }

        .btn-light:hover {
            background: #f8fafc;
        }

        .btn-danger {
            background: #fff;
            color: #dc2626;
            border: 1px solid #fecaca;
        }

        .btn-danger:hover {
            background: #fef2f2;
        }

        .btn-success {
            background: #fff;
            color: #047857;
            border: 1px solid #a7f3d0;
        }

        .btn-success:hover {
            background: #ecfdf5;
        }

        .table-head {
            background: #f8fafc;
            color: #64748b;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .07em;
            text-transform: uppercase;
        }

        .table-cell {
            padding: 14px 16px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
        }

        .stat-card {
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #e2e8f0);
            border-radius: 14px;
            padding: 17px;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .035);
            transition: transform .22s cubic-bezier(.22, 1, .36, 1),
                box-shadow .22s cubic-bezier(.22, 1, .36, 1),
                border-color .22s ease;
        }

        .stat-card:hover .stat-badge {
            transform: scale(1.06);
        }

        .stat-badge {
            transition: transform .22s cubic-bezier(.22, 1, .36, 1);
        }

        .patient-avatar {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 39px;
            height: 39px;
            flex-shrink: 0;
            border-radius: 12px;
            background: #f0fdfa;
            color: #0f766e;
            border: 1px solid #99f6e4;
            font-size: 13px;
            font-weight: 800;
        }

        .section-number {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 25px;
            height: 25px;
            flex-shrink: 0;
            border-radius: 8px;
            background: #f0fdfa;
            color: #0f766e;
            font-size: 10px;
            font-weight: 800;
        }

        /* Interactive motion override for summary cards */
        .page-container .stat-card,
        main.patients-main .stat-card {
            position: relative !important;
            will-change: transform, box-shadow !important;
            cursor: pointer !important;
            transition: transform 0.24s cubic-bezier(0.22, 1, 0.36, 1),
                box-shadow 0.24s cubic-bezier(0.22, 1, 0.36, 1),
                border-color 0.24s ease,
                background-color 0.24s ease !important;
        }

        .page-container .stat-card:hover,
        main.patients-main .stat-card:hover,
        .page-container .stat-card:focus-within,
        main.patients-main .stat-card:focus-within {
            transform: translate3d(0, -8px, 0) scale(1.015) !important;
            box-shadow: 0 20px 36px rgba(5, 38, 51, 0.14) !important;
            border-color: #2dd4bf !important;
            background-color: #ffffff !important;
        }

        .page-container .stat-card:active,
        main.patients-main .stat-card:active {
            transform: translate3d(0, -2px, 0) scale(0.992) !important;
            box-shadow: 0 8px 18px rgba(5, 38, 51, 0.10) !important;
        }

        .stat-card:hover .stat-badge {
            transform: translate3d(0, -2px, 0) scale(1.12) rotate(-3deg) !important;
        }

        @media (prefers-reduced-motion: reduce) {
            .stat-card,
            .stat-badge,
            .page-card,
            .dup-card,
            .btn,
            .hero-btn-teal,
            .hero-btn-ghost {
                transition: none !important;
            }

            .stat-card:hover,
            .stat-card:focus-within,
            .stat-card:active,
            .page-card:hover,
            .dup-card:hover,
            .hero-btn-teal:hover {
                transform: none !important;
            }
        }
    </style>
</head>

<body class="min-h-screen text-slate-800">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="patients-main">
        <div class="page-container">

            <!-- Hero Banner (Audit & Activity Center style) -->
            <section class="hero-banner mb-7">
                <div class="hero-content">
                    <div class="hero-crumb">Dashboard / Patient Management</div>
                    <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
                        <div>
                            <div class="hero-pill">
                                <span class="hero-pill-dot"></span>
                                <span>Patient Registry</span>
                            </div>
                            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                                <?= $isDoctor ? 'Patient Records' : 'Patient Management' ?>
                            </h1>
                            <p class="mt-2 text-sm text-slate-200/90 max-w-2xl leading-relaxed">
                                Manage patient registration, MRN assignment, duplicate checks, and demographic records.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                            <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
                            <?php if (!$isDoctor && !$isEditing): ?>
                                <a href="#patient-form" class="hero-btn-teal">+ New Patient</a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="hero-meta">
                        <span>Total Records: <strong><?= number_format($totalPatients) ?></strong></span>
                        <span>Showing: <strong><?= count($rows) ?></strong></span>
                        <span>Page: <strong><?= $currentPage ?> / <?= $pages ?></strong></span>
                        <span>ID Standard: <strong>MRN</strong></span>
                    </div>
                </div>
            </section>

            <?php render_flash(); ?>

            <!-- DUPLICATE WARNING -->
            <?php if ($duplicates): ?>
                <section class="dup-card mb-6 rounded-2xl border border-amber-200 bg-amber-50 overflow-hidden">
                    <div class="p-4 sm:p-5">
                        <h3 class="text-sm font-extrabold text-amber-900">Possible Duplicate Patient Records</h3>
                        <p class="text-xs text-amber-800 mt-1">
                            Similar patient information already exists. Review the records below before continuing.
                        </p>

                        <div class="mt-4 space-y-2">
                <?php foreach ($duplicates as $d): ?>
                    <div class="rounded-xl border border-amber-200 bg-white/80 p-3">
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                            <div>
                                <p class="text-xs font-bold text-slate-800">
                    <?= hpm_patient_escape(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? '')) ?>
                                </p>
                                <p class="text-[10px] text-slate-500 mt-1">
                                    MRN: <span
                                        class="font-mono font-semibold"><?= hpm_patient_escape($d['mrn'] ?? 'No MRN') ?></span>
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-2 text-[10px] text-slate-600">
                    <?php if (!empty($d['birthdate'])): ?>
                        <span class="rounded-md bg-slate-100 px-2 py-1">DOB:
                        <?= hpm_patient_escape($d['birthdate']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($d['phone'])): ?>
                        <span class="rounded-md bg-slate-100 px-2 py-1">Phone:
                        <?= hpm_patient_escape($d['phone']) ?></span>
                    <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
                        </div>

                        <p class="text-[11px] font-medium text-amber-900 mt-4">
                            If this is a different patient, you may confirm the registration using the checkbox in the form.
                        </p>
                    </div>
                </section>
            <?php endif; ?>

            <!-- SUMMARY CARDS -->
            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 mb-7">
                <div class="stat-card" tabindex="0">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500">Patient Records</p>
                            <h2
                                class="text-2xl font-extrabold text-slate-900 mt-2 tabular-nums"><?= number_format($totalPatients) ?></h2>
                            <p class="text-[11px] text-slate-400 mt-1">Matching registered patient records</p>
                        </div>
                        <div
                            class="stat-badge w-11 h-11 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center font-bold text-sm">P</div>
                    </div>
                </div>

                <div class="stat-card" tabindex="0">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500">Current Page</p>
                            <h2
                                class="text-2xl font-extrabold text-slate-900 mt-2 tabular-nums"><?= count($rows) ?></h2>
                            <p class="text-[11px] text-slate-400 mt-1">Patient records displayed</p>
                        </div>
                        <div
                            class="stat-badge w-11 h-11 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center font-bold text-sm">V</div>
                    </div>
                </div>

                <div class="stat-card" tabindex="0">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500">Patient Identification</p>
                            <h2 class="text-lg font-extrabold text-slate-900 mt-2">MRN</h2>
                            <p class="text-[11px] text-slate-400 mt-1">Medical Record Number</p>
                        </div>
                        <div
                            class="stat-badge w-11 h-11 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center font-bold text-sm">ID</div>
                    </div>
                </div>
            </div>

            <!-- PATIENT FORM -->
            <?php if (!$isDoctor): ?>
                <section id="patient-form" class="page-card mb-7 overflow-hidden">
                    <div class="px-5 sm:px-6 py-5 border-b border-slate-100 flex items-center justify-between gap-4">
                        <div>
                            <h2 class="font-bold text-slate-900">
                <?= $isEditing ? 'Edit Patient Information' : 'Register New Patient' ?>
                            </h2>
                            <p class="text-xs text-slate-500 mt-1">
                <?= $isEditing ? 'Update the patient demographic information.' : 'Enter patient information to create a medical record.' ?>
                            </p>
                        </div>
                        <span
                            class="hidden sm:inline-flex items-center rounded-full border <?= $isEditing ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-teal-200 bg-teal-50 text-teal-800' ?> px-3 py-1 text-[10px] font-bold">
                <?= $isEditing ? 'EDIT MODE' : 'NEW REGISTRATION' ?>
                        </span>
                    </div>

                    <form method="post" class="p-5 sm:p-6 space-y-6">
                        <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'create' ?>">
                <?php if ($isEditing): ?>
                    <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
                <?php endif; ?>
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

                        <div>
                            <div class="flex items-center gap-2 mb-4">
                                <span class="section-number">01</span>
                                <h3 class="text-sm font-bold text-slate-800">Patient Identification</h3>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
                                <div>
                                    <label class="form-label" for="mrn">MEDICAL RECORD NUMBER</label>
                                    <input id="mrn" class="form-input font-mono text-xs" name="mrn" readonly
                                        value="<?= hpm_patient_escape($formRow['mrn'] ?? 'Auto-generated') ?>">
                                    <p class="text-[10px] text-slate-400 mt-2">Automatically assigned medical record
                                        number.</p>
                                </div>

                                <div>
                                    <label class="form-label" for="first_name">FIRST NAME <span
                                        class="text-red-500">*</span></label>
                                    <input id="first_name" class="form-input" name="first_name" type="text"
                                        placeholder="Enter first name" autocomplete="given-name"
                                        value="<?= hpm_patient_escape($formRow['first_name'] ?? '') ?>" required>
                                </div>

                                <div>
                                    <label class="form-label" for="last_name">LAST NAME <span
                                        class="text-red-500">*</span></label>
                                    <input id="last_name" class="form-input" name="last_name" type="text"
                                        placeholder="Enter last name" autocomplete="family-name"
                                        value="<?= hpm_patient_escape($formRow['last_name'] ?? '') ?>" required>
                                </div>
                            </div>
                        </div>

                        <div class="border-t border-slate-100"></div>

                        <div>
                            <div class="flex items-center gap-2 mb-4">
                                <span class="section-number">02</span>
                                <h3 class="text-sm font-bold text-slate-800">Demographic Information</h3>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
                                <div>
                                    <label class="form-label" for="gender">GENDER</label>
                                    <select id="gender" name="gender" class="form-input">
                                        <option value="">Select gender</option>
                <?php foreach (['male', 'female', 'other'] as $g): ?>
                    <option value="<?= hpm_patient_escape($g) ?>"
                    <?= ($formRow['gender'] ?? '') === $g ? 'selected' : '' ?>>
                    <?= ucfirst($g) ?>
                    </option>
                <?php endforeach; ?>
                                    </select>
                                </div>

                                <div>
                                    <label class="form-label" for="birthdate">DATE OF BIRTH</label>
                                    <input id="birthdate" class="form-input" name="birthdate" type="date"
                                        value="<?= hpm_patient_escape($formRow['birthdate'] ?? '') ?>">
                                </div>

                                <div>
                                    <label class="form-label" for="phone">PHONE NUMBER</label>
                                    <input id="phone" class="form-input" name="phone" type="tel"
                                        placeholder="Enter phone number" autocomplete="tel"
                                        value="<?= hpm_patient_escape($formRow['phone'] ?? '') ?>">
                                </div>

                                <div class="md:col-span-2 xl:col-span-3">
                                    <label class="form-label" for="email">EMAIL ADDRESS</label>
                                    <input id="email" class="form-input" name="email" type="email"
                                        placeholder="patient@example.com" autocomplete="email"
                                        value="<?= hpm_patient_escape($formRow['email'] ?? '') ?>">
                                </div>
                            </div>
                        </div>

                        <div class="border-t border-slate-100"></div>

                        <div>
                            <div class="flex items-center gap-2 mb-4">
                                <span class="section-number">03</span>
                                <h3 class="text-sm font-bold text-slate-800">Contact &amp; Address Information</h3>
                            </div>

                            <div>
                                <label class="form-label" for="address">RESIDENTIAL ADDRESS</label>
                                <textarea id="address" name="address" rows="3" class="form-input resize-y"
                                    placeholder="Enter patient's residential address..."><?= hpm_patient_escape($formRow['address'] ?? '') ?></textarea>
                            </div>
                        </div>

                <?php if ($duplicates): ?>
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4">
                        <label class="flex items-start gap-3 cursor-pointer">
                            <input type="checkbox" name="confirm_duplicate" value="1" required
                                class="mt-0.5 h-4 w-4 accent-amber-600">
                            <span>
                                <span class="block text-xs font-bold text-amber-900">Confirm registration despite
                                    possible duplicate</span>
                                <span class="block text-[11px] text-amber-800 mt-1">
                                    I have reviewed the matching records and confirmed that this is a different patient.
                                </span>
                            </span>
                        </label>
                    </div>
                <?php endif; ?>

                        <div
                            class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-3 border-t border-slate-100 pt-5">
                            <p class="text-[11px] text-slate-400"><span class="text-red-500">*</span> Required fields</p>
                            <div class="flex items-center gap-2">
                <?php if ($isEditing || $draftInput): ?>
                    <a href="./manage-patients.php" class="btn btn-light">Cancel</a>
                <?php endif; ?>
                                <button type="submit" class="btn btn-primary">
                <?= $isEditing ? 'Save Changes' : 'Register Patient' ?>
                                </button>
                            </div>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <!-- PATIENT RECORDS -->
            <section class="page-card overflow-hidden">
                <div class="px-5 sm:px-6 py-5 border-b border-slate-100">
                    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                        <div>
                            <div class="flex items-center gap-2">
                                <h2 class="text-base font-extrabold text-slate-900">Patient Records</h2>
                                <span
                                    class="rounded-full bg-teal-50 text-teal-800 border border-teal-200 px-2.5 py-1 text-[10px] font-bold">
                                    <?= number_format($totalPatients) ?> RECORDS
                                </span>
                            </div>
                            <p class="text-xs text-slate-500 mt-1">View and access registered patient information.</p>
                        </div>

                        <form method="get" class="flex flex-col sm:flex-row gap-2">
                            <input type="search" name="q" value="<?= hpm_patient_escape($searchQuery) ?>"
                                placeholder="Search patients..." class="form-input sm:w-72">
                            <button type="submit" class="btn btn-primary">Search</button>
                            <?php if ($searchQuery !== ''): ?>
                                <a href="./manage-patients.php" class="btn btn-light">Clear</a>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1050px] text-left">
                        <thead class="table-head">
                            <tr>
                                <th class="px-5 py-4">Patient</th>
                                <th class="px-4 py-4">MRN</th>
                                <th class="px-4 py-4">Gender</th>
                                <th class="px-4 py-4">Phone</th>
                                <th class="px-4 py-4">Email</th>
                                <?php if (!$isDoctor): ?>
                                    <th class="px-5 py-4 text-right">Actions</th>
                                <?php endif; ?>
                            </tr>
                        </thead>

                        <tbody class="text-sm">
                            <?php foreach ($rows as $r): ?>
                                <?php
                                $gender = strtolower((string) ($r['gender'] ?? ''));
                                $genderClasses = $gender === 'male'
                                    ? 'bg-sky-50 text-sky-700 border-sky-200'
                                    : ($gender === 'female'
                                        ? 'bg-rose-50 text-rose-700 border-rose-200'
                                        : 'bg-slate-50 text-slate-600 border-slate-200');

                                $firstName = (string) ($r['first_name'] ?? '');
                                $lastName = (string) ($r['last_name'] ?? '');
                                $fullName = trim($firstName . ' ' . $lastName);
                                $initial = strtoupper(function_exists('mb_substr')
                                    ? mb_substr($firstName !== '' ? $firstName : 'P', 0, 1, 'UTF-8')
                                    : substr($firstName !== '' ? $firstName : 'P', 0, 1));
                                ?>
                                <tr class="hover:bg-slate-50/80 transition">
                                    <td class="table-cell">
                                        <div class="flex items-center gap-3">
                                            <div
                                                class="patient-avatar"><?= hpm_patient_escape($initial !== '' ? $initial : 'P') ?></div>
                                            <div>
                                                <p class="font-bold text-slate-800"><?= hpm_patient_escape($fullName) ?></p>
                                                <p class="text-[10px] text-slate-400 mt-1">Patient ID:
                                                    #<?= (int) ($r['id'] ?? 0) ?></p>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell">
                                <?php if (!empty($r['mrn'])): ?>
                                    <span
                                        class="inline-flex items-center rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 font-mono text-[11px] font-bold text-slate-700">
                                    <?= hpm_patient_escape($r['mrn']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="text-xs text-slate-400">Not assigned</span>
                                <?php endif; ?>
                                    </td>

                                    <td class="table-cell">
                                        <span
                                            class="inline-flex items-center rounded-lg border px-2.5 py-1 text-[10px] font-bold <?= $genderClasses ?>">
                                <?= $gender ? ucfirst(hpm_patient_escape($gender)) : 'Not specified' ?>
                                        </span>
                                    </td>

                                    <td class="table-cell">
                                <?php if (!empty($r['phone'])): ?>
                                    <span class="text-xs text-slate-600"><?= hpm_patient_escape($r['phone']) ?></span>
                                <?php else: ?>
                                    <span class="text-xs text-slate-400">Not provided</span>
                                <?php endif; ?>
                                    </td>

                                    <td class="table-cell">
                                <?php if (!empty($r['email'])): ?>
                                    <span class="text-xs text-slate-600"><?= hpm_patient_escape($r['email']) ?></span>
                                <?php else: ?>
                                    <span class="text-xs text-slate-400">Not provided</span>
                                <?php endif; ?>
                                    </td>

                                <?php if (!$isDoctor): ?>
                                    <td class="table-cell">
                                        <div class="flex items-center justify-end gap-1.5 whitespace-nowrap">
                                            <a href="?edit=<?= (int) ($r['id'] ?? 0) ?>"
                                                class="btn border border-teal-200 bg-teal-50 text-teal-800 hover:bg-teal-100">Edit</a>
                                            <a href="manage-rooms.php?patient_id=<?= (int) ($r['id'] ?? 0) ?>"
                                                class="btn btn-success">Admit</a>
                                            <a href="patient-card.php?id=<?= (int) ($r['id'] ?? 0) ?>"
                                                class="btn btn-light">ID Card</a>
                                            <form method="post" action="./manage-patients.php"
                                                onsubmit="return confirm('Delete this patient? This action may affect related records.');">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                                                <button type="submit" class="btn btn-danger">Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$rows): ?>
                                <tr>
                                    <td class="px-5 py-16 text-center" colspan="<?= $isDoctor ? 5 : 6 ?>">
                                        <h3 class="text-sm font-bold text-slate-700">No patient records found</h3>
                                        <p class="text-xs text-slate-400 mt-1">
                                <?= $searchQuery !== '' ? 'Try another search term.' : 'No patient records are available yet.' ?>
                                        </p>
                                <?php if ($searchQuery !== ''): ?>
                                    <a href="./manage-patients.php"
                                        class="text-xs font-bold text-teal-700 hover:text-teal-900 mt-3 inline-block">Clear
                                        search</a>
                                <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div
                    class="px-5 sm:px-6 py-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <p class="text-xs text-slate-500">
                        Showing <span class="font-bold text-slate-700"><?= count($rows) ?></span> of <span
                            class="font-bold text-slate-700"><?= number_format($totalPatients) ?></span> patient records
                    </p>

                    <?php if ($pages > 1): ?>
                        <nav aria-label="Patient pagination" class="flex items-center gap-1 flex-wrap">
                        <?php if ($currentPage > 1): ?>
                            <a
                                href="?page=<?= $currentPage - 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                                class="btn btn-light">&larr; Previous</a>
                        <?php endif; ?>

                        <?php
                        $startPage = max(1, $currentPage - 2);
                        $endPage = min($pages, $currentPage + 2);
                        ?>

                        <?php if ($startPage > 1): ?>
                            <a href="?page=1&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                                class="btn btn-light">1</a>
                            <?php if ($startPage > 2): ?><span class="px-1 text-slate-400">...</span><?php endif; ?>
                        <?php endif; ?>

                        <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                            <a href="?page=<?= $i ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                                aria-current="<?= $i === $currentPage ? 'page' : 'false' ?>"
                                class="btn <?= $i === $currentPage ? 'bg-teal-700 text-white border border-teal-700' : 'btn-light' ?>"><?= $i ?></a>
                        <?php endfor; ?>

                        <?php if ($endPage < $pages): ?>
                            <?php if ($endPage < $pages - 1): ?><span class="px-1 text-slate-400">...</span><?php endif; ?>
                            <a href="?page=<?= $pages ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                                class="btn btn-light"><?= $pages ?></a>
                        <?php endif; ?>

                        <?php if ($currentPage < $pages): ?>
                            <a
                                href="?page=<?= $currentPage + 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                                class="btn btn-light">Next &rarr;</a>
                        <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            </section>

            <footer class="mt-7 pb-5 text-center">
                <p class="text-[10px] text-slate-400">HPMRMS &middot; Hospital Patient and Medical Record Management
                    System</p>
                <p class="text-[10px] text-slate-400 mt-1">Patient Registration and Demographic Management</p>
            </footer>
        </div>
    </main>

</body>
</html>