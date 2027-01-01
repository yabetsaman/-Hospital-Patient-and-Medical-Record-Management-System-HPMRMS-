<?php
declare(strict_types=1);

require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

require_roles(['NURSE', 'DOCTOR'], true);

function hpm_vitals_pdo(): ?PDO
{
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        return $GLOBALS['pdo'];
    }

    if (function_exists('db')) {
        $conn = db();
        if ($conn instanceof PDO) {
            return $conn;
        }
    }

    return null;
}

function hpm_vitals_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $stmt->execute([':t' => $table]);

    return (int) $stmt->fetchColumn() > 0;
}

function hpm_vitals_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
         AND table_name = :t AND column_name = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);

    return (int) $stmt->fetchColumn() > 0;
}

$pdo = hpm_vitals_pdo();

if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection not available.');
}

$vitalsTable = hpm_vitals_table_exists($pdo, 'vital_signs')
    ? 'vital_signs'
    : (hpm_vitals_table_exists($pdo, 'nursing_vitals') ? 'nursing_vitals' : null);

$canWrite = current_role() === 'NURSE';

/* Record vital signs */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_vitals') {
    if (!$canWrite) {
        http_response_code(403);
        exit('403 Forbidden: Only nurses can record vital signs.');
    }

    if (function_exists('verify_csrf_or_die')) {
        verify_csrf_or_die();
    }

    if ($vitalsTable === null) {
        if (function_exists('flash_add')) {
            flash_add('error', 'Vital signs table is not migrated yet.');
        }
        header('Location: ./nursing-vitals.php');
        exit;
    }

    $patientId = (int) ($_POST['patient_id'] ?? 0);
    $bpSys = trim((string) ($_POST['bp_systolic'] ?? ''));
    $bpDia = trim((string) ($_POST['bp_diastolic'] ?? ''));
    $heartRate = trim((string) ($_POST['heart_rate'] ?? ''));
    $tempC = trim((string) ($_POST['temperature_c'] ?? ''));
    $respRate = trim((string) ($_POST['respiratory_rate'] ?? ''));
    $spo2 = trim((string) ($_POST['spo2'] ?? ''));
    $allergies = trim((string) ($_POST['allergies'] ?? ''));
    $notes = trim((string) ($_POST['notes'] ?? ''));

    if ($patientId <= 0) {
        if (function_exists('flash_add')) {
            flash_add('error', 'Please select a valid patient.');
        }
        header('Location: ./nursing-vitals.php');
        exit;
    }

    $candidateData = [
        'patient_id' => $patientId,
        'recorded_by' => function_exists('current_user_id') ? current_user_id() : null,
        'bp_systolic' => $bpSys !== '' ? (int) $bpSys : null,
        'bp_diastolic' => $bpDia !== '' ? (int) $bpDia : null,
        'heart_rate' => $heartRate !== '' ? (int) $heartRate : null,
        'temperature_c' => $tempC !== '' ? (float) $tempC : null,
        'respiratory_rate' => $respRate !== '' ? (int) $respRate : null,
        'spo2' => $spo2 !== '' ? (int) $spo2 : null,
        'allergies' => $allergies !== '' ? $allergies : null,
        'notes' => $notes !== '' ? $notes : null,
    ];

    $cols = [];
    $placeholders = [];
    $params = [];

    foreach ($candidateData as $col => $val) {
        if (hpm_vitals_column_exists($pdo, $vitalsTable, $col)) {
            $cols[] = "`{$col}`";
            $ph = ':' . $col;
            $placeholders[] = $ph;
            $params[$ph] = $val;
        }
    }

    if (!$cols) {
        if (function_exists('flash_add')) {
            flash_add('error', 'No compatible columns found in ' . $vitalsTable);
        }
        header('Location: ./nursing-vitals.php');
        exit;
    }

    try {
        $sql = "INSERT INTO `{$vitalsTable}` (" .
            implode(', ', $cols) .
            ') VALUES (' .
            implode(', ', $placeholders) .
            ')';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $newId = (string) $pdo->lastInsertId();

        if (function_exists('audit_log')) {
            audit_log($pdo, 'CREATE', $vitalsTable, $newId, null, $candidateData);
        }

        if (function_exists('flash_add')) {
            flash_add('success', 'Vital signs recorded successfully.');
        }
    } catch (Throwable $e) {
        if (function_exists('flash_add')) {
            flash_add('error', 'Failed to save vital signs: ' . $e->getMessage());
        }
    }

    header('Location: ./nursing-vitals.php?patient_id=' . $patientId);
    exit;
}

/* Filters and pagination */
$selectedPatientId = (int) ($_GET['patient_id'] ?? 0);
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));

$per = 15;
$offset = ($page - 1) * $per;

$patients = $pdo->query(
    'SELECT id, first_name, last_name, phone
     FROM patients
     ORDER BY first_name, last_name
     LIMIT 500'
)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$rows = [];
$total = 0;
$pages = 1;

if ($vitalsTable !== null) {
    $where = [];
    $params = [];

    if ($selectedPatientId > 0) {
        $where[] = 'v.patient_id = :pid';
        $params[':pid'] = $selectedPatientId;
    }

    if ($q !== '') {
        $where[] = '(p.first_name LIKE :q OR p.last_name LIKE :q OR v.notes LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM `{$vitalsTable}` v
         LEFT JOIN patients p ON p.id = v.patient_id
         {$whereSql}"
    );
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();
    $pages = (int) ceil(max(1, $total) / $per);

    $sql = "SELECT v.*,
                   p.first_name,
                   p.last_name,
                   u.username AS recorded_by_name
            FROM `{$vitalsTable}` v
            LEFT JOIN patients p ON p.id = v.patient_id
            LEFT JOIN users u ON u.id = v.recorded_by
            {$whereSql}
            ORDER BY v.id DESC
            LIMIT :lim OFFSET :off";

    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':lim', $per, PDO::PARAM_INT);
    $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$totalPages = max(1, $pages);

$h = static function ($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

$firstCharUpper = static function (string $value, string $fallback): string {
    $target = $value !== '' ? $value : $fallback;
    $ch = function_exists('mb_substr')
        ? mb_substr($target, 0, 1, 'UTF-8')
        : substr($target, 0, 1);
    return strtoupper($ch !== '' ? $ch : $fallback);
};

$displayName = static function (array $row): string {
    return trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
};

$patientInitial = static function (array $row) use ($displayName, $firstCharUpper): string {
    return $firstCharUpper($displayName($row), 'P');
};

$csrf = function_exists('csrf_token') ? (string) csrf_token() : '';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#062835">

    <title>Nursing Vitals &amp; Triage | HPMRMS</title>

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
            color: #172033;
            margin: 0;
        }

        .vitals-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            padding: 24px 16px;
            transition: margin-left .25s ease;
        }

        @media (min-width: 768px) {
            .vitals-main {
                padding: 30px 28px;
            }
        }

        @media (max-width: 768px) {
            .vitals-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .page-shell {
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

        .hero-role-badge {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 9px 13px;
            border-radius: 10px;
            background: rgba(15, 118, 110, .38);
            border: 1px solid rgba(94, 234, 212, .32);
            color: #ccfbf1;
            font-size: 11.5px;
            font-weight: 800;
            letter-spacing: .04em;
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
            border: 1px solid var(--hpm-border, #e6ebf2);
            border-radius: 18px;
            box-shadow: 0 5px 24px rgba(15, 23, 42, .035);
        }

        .stat-card {
            position: relative;
            overflow: hidden;
            min-height: 128px;
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #e6ebf2);
            border-radius: 17px;
            padding: 20px;
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px rgba(15, 23, 42, .06);
        }

        .form-label {
            display: block;
            margin-bottom: 7px;
            color: #475569;
            font-size: 12px;
            font-weight: 700;
        }

        .form-control {
            display: block;
            width: 100%;
            min-height: 44px;
            border: 1px solid #dce4ee;
            border-radius: 10px;
            padding: 10px 12px;
            background: #fff;
            color: #1e293b;
            font-size: 13px;
            outline: none;
            transition: border-color .18s ease, box-shadow .18s ease;
        }

        .form-control::placeholder {
            color: #a0aaba;
        }

        .form-control:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, .12);
        }

        textarea.form-control {
            min-height: 105px;
            resize: vertical;
        }

        .section-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 34px;
            height: 34px;
            border-radius: 10px;
            background: #ecfdf9;
            color: #0f766e;
            font-size: 15px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .btn-primary {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            min-height: 43px;
            padding: 10px 17px;
            border: 1px solid #0f766e;
            border-radius: 10px;
            background: #0f766e;
            color: #fff;
            font-size: 13px;
            font-weight: 750;
            text-decoration: none;
            cursor: pointer;
            transition: background .2s, transform .2s;
        }

        .btn-primary:hover {
            background: #115e59;
            transform: translateY(-1px);
        }

        .btn-secondary {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            min-height: 42px;
            padding: 9px 14px;
            border: 1px solid #dce4ee;
            border-radius: 10px;
            background: #fff;
            color: #475569;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            transition: background .2s;
        }

        .btn-secondary:hover {
            background: #f8fafc;
        }

        .table-row {
            transition: background .15s ease;
        }

        .table-row:hover {
            background: #f8fbfd;
        }

        .metric-box {
            display: flex;
            align-items: center;
            gap: 9px;
            min-width: 95px;
        }

        .metric-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            border-radius: 9px;
            flex-shrink: 0;
            font-size: 13px;
        }

        .metric-number {
            color: #1e293b;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 13px;
            font-weight: 800;
            white-space: nowrap;
        }

        .metric-unit {
            display: block;
            margin-top: 2px;
            color: #94a3b8;
            font-size: 10px;
        }

        .patient-avatar {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 39px;
            height: 39px;
            border-radius: 12px;
            flex-shrink: 0;
            background: #e7f8f5;
            color: #0f766e;
            font-size: 13px;
            font-weight: 800;
        }

        .table-head {
            background: #f8fafc;
            color: #64748b;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .07em;
            text-transform: uppercase;
        }

        .table-head th {
            padding: 15px 13px;
            white-space: nowrap;
        }

        .table-cell {
            padding: 15px 13px;
            vertical-align: middle;
        }

        .allergy-tag {
            display: inline-flex;
            align-items: flex-start;
            gap: 5px;
            border: 1px solid #ffe0e0;
            border-radius: 8px;
            background: #fff5f5;
            padding: 5px 8px;
            color: #be123c;
            font-size: 11px;
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .pagination-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 36px;
            min-height: 36px;
            padding: 7px 11px;
            border: 1px solid #e2e8f0;
            border-radius: 9px;
            background: #fff;
            color: #475569;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            transition: .15s;
        }

        .pagination-link:hover {
            background: #f1f5f9;
        }

        .pagination-link.active {
            border-color: #0f766e;
            background: #0f766e;
            color: #fff;
        }

        .pagination-link.disabled {
            pointer-events: none;
            opacity: .4;
        }
    </style>
</head>

<body class="min-h-screen">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="vitals-main">
        <div class="page-shell">

            <!-- Hero Banner (Audit & Activity Center style) -->
            <section class="hero-banner mb-7">
                <div class="hero-content">
                    <div class="hero-crumb">Dashboard / Nursing &amp; Triage</div>
                    <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
                        <div>
                            <div class="hero-pill">
                                <span class="hero-pill-dot"></span>
                                <span>Clinical Triage</span>
                            </div>
                            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                                Nursing Vitals &amp; Triage
                            </h1>
                            <p class="mt-2 text-sm text-slate-200/90 max-w-2xl leading-relaxed">
                                Patient observations, vital measurements, allergies, and nursing triage records.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
                            <span class="hero-role-badge">
                                <span class="h-2 w-2 rounded-full bg-teal-300"></span>
                                <?= $h(current_role()) ?> ACCESS
                            </span>
                            <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
                        </div>
                    </div>

                    <div class="hero-meta">
                        <span>Total Records: <strong><?= number_format($total) ?></strong></span>
                        <span>Page: <strong><?= number_format($page) ?> /
                            <?= number_format($totalPages) ?></strong></span>
                        <span>Mode: <strong><?= $canWrite ? 'Recording Enabled' : 'View Only' ?></strong></span>
                        <?php if ($vitalsTable !== null): ?>
                            <span>Storage: <strong><?= $h($vitalsTable) ?></strong></span>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <?php if (function_exists('render_flash')): ?>
                <div class="mb-5">
                <?php render_flash(); ?>
                </div>
            <?php endif; ?>

            <!-- Database status -->
            <?php if ($vitalsTable === null): ?>
                <div class="mb-6 rounded-2xl border border-amber-200 bg-amber-50 p-5">
                    <div class="flex gap-3">
                        <div
                            class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-700 font-bold">
                            !
                        </div>
                        <div>
                            <h3 class="font-bold text-amber-900">Vital signs storage is not available</h3>
                            <p class="mt-1 text-sm text-amber-800">
                                Neither <code>vital_signs</code> nor <code>nursing_vitals</code> was found.
                                A database migration is required before records can be saved.
                            </p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Overview -->
            <section class="mb-7 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <article class="stat-card">
                    <div class="flex items-start justify-between">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Total Records</p>
                            <p class="mt-3 text-3xl font-extrabold text-slate-900"><?= number_format($total) ?></p>
                            <p class="mt-2 text-xs text-slate-400">Matching records</p>
                        </div>
                        <div
                            class="flex h-11 w-11 items-center justify-center rounded-xl bg-teal-50 text-teal-700 text-lg font-bold">+</div>
                    </div>
                </article>

                <article class="stat-card">
                    <div class="flex items-start justify-between">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Current Page</p>
                            <p class="mt-3 text-3xl font-extrabold text-slate-900"><?= number_format($page) ?></p>
                            <p class="mt-2 text-xs text-slate-400">Of <?= number_format($totalPages) ?> pages</p>
                        </div>
                        <div
                            class="flex h-11 w-11 items-center justify-center rounded-xl bg-violet-50 text-violet-600 text-lg font-bold">#</div>
                    </div>
                </article>

                <article class="stat-card">
                    <div class="flex items-start justify-between">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Page Capacity</p>
                            <p class="mt-3 text-3xl font-extrabold text-slate-900"><?= number_format($per) ?></p>
                            <p class="mt-2 text-xs text-slate-400">Records per page</p>
                        </div>
                        <div
                            class="flex h-11 w-11 items-center justify-center rounded-xl bg-amber-50 text-amber-600 text-lg font-bold">=</div>
                    </div>
                </article>

                <article class="stat-card">
                    <div class="flex items-start justify-between">
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wider text-slate-400">Access Level</p>
                            <p class="mt-3 text-xl font-extrabold text-slate-900">
                                <?= $canWrite ? 'Recording Enabled' : 'View Only' ?>
                            </p>
                            <p class="mt-2 text-xs text-slate-400">
                                <?= $canWrite ? 'Nurse permissions' : 'Doctor permissions' ?>
                            </p>
                        </div>
                        <div
                            class="flex h-11 w-11 items-center justify-center rounded-xl <?= $canWrite ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600' ?> text-lg font-bold">
                            <?= $canWrite ? 'OK' : 'RO' ?>
                        </div>
                    </div>
                </article>
            </section>

            <!-- Nurse recording form -->
            <?php if ($canWrite && $vitalsTable !== null): ?>
                <section class="surface mb-7 overflow-hidden">
                    <div
                        class="flex flex-col gap-3 border-b border-slate-100 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                        <div class="flex items-center gap-3">
                            <div class="section-icon">+</div>
                            <div>
                                <h2 class="text-base font-extrabold text-slate-900">Record Patient Vitals</h2>
                                <p class="mt-1 text-xs text-slate-500">Add a new patient observation record.</p>
                            </div>
                        </div>
                        <span
                            class="w-fit rounded-full border border-teal-100 bg-teal-50 px-3 py-2 text-[11px] font-bold text-teal-800">
                            NURSE ENTRY
                        </span>
                    </div>

                    <form method="post" class="space-y-6 p-5 sm:p-6">
                        <input type="hidden" name="action" value="record_vitals">
                <?php if ($csrf !== ''): ?>
                    <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                <?php endif; ?>

                        <div>
                            <div class="mb-4 flex items-center gap-2">
                                <span class="section-icon">P</span>
                                <div>
                                    <h3 class="text-sm font-extrabold text-slate-800">Patient Information</h3>
                                    <p class="text-xs text-slate-400">Choose the patient for this observation.</p>
                                </div>
                            </div>

                            <div class="max-w-2xl">
                                <label class="form-label" for="patient_id">
                                    Select Patient <span class="text-rose-500">*</span>
                                </label>
                                <select id="patient_id" name="patient_id" required class="form-control">
                                    <option value="">-- Select a patient --</option>
                <?php foreach ($patients as $p): ?>
                    <option value="<?= (int) $p['id'] ?>"
                    <?= $selectedPatientId === (int) $p['id'] ? 'selected' : '' ?>>
                        #<?= (int) $p['id'] ?> &mdash; <?= $h($p['first_name'] . ' ' . $p['last_name']) ?>
                    <?= !empty($p['phone']) ? ' &middot; ' . $h($p['phone']) : '' ?>
                    </option>
                <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="border-t border-slate-100 pt-6">
                            <div class="mb-4 flex items-center gap-2">
                                <span class="section-icon">V</span>
                                <div>
                                    <h3 class="text-sm font-extrabold text-slate-800">Vital Measurements</h3>
                                    <p class="text-xs text-slate-400">Enter the measured values using the correct units.</p>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                <div>
                                    <label class="form-label" for="bp_systolic">Systolic Blood Pressure</label>
                                    <div class="relative">
                                        <input id="bp_systolic" type="number" name="bp_systolic" min="50" max="260"
                                            class="form-control pr-16" placeholder="120">
                                        <span
                                            class="absolute right-3 top-3 text-[11px] font-semibold text-slate-400">mmHg</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="form-label" for="bp_diastolic">Diastolic Blood Pressure</label>
                                    <div class="relative">
                                        <input id="bp_diastolic" type="number" name="bp_diastolic" min="30" max="180"
                                            class="form-control pr-16" placeholder="80">
                                        <span
                                            class="absolute right-3 top-3 text-[11px] font-semibold text-slate-400">mmHg</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="form-label" for="heart_rate">Heart Rate</label>
                                    <div class="relative">
                                        <input id="heart_rate" type="number" name="heart_rate" min="25" max="240"
                                            class="form-control pr-14" placeholder="72">
                                        <span
                                            class="absolute right-3 top-3 text-[11px] font-semibold text-slate-400">bpm</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="form-label" for="temperature_c">Body Temperature</label>
                                    <div class="relative">
                                        <input id="temperature_c" type="number" step="0.1" name="temperature_c" min="30"
                                            max="44" class="form-control pr-12" placeholder="36.8">
                                        <span
                                            class="absolute right-3 top-3 text-[11px] font-semibold text-slate-400">&deg;C</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="form-label" for="respiratory_rate">Respiratory Rate</label>
                                    <div class="relative">
                                        <input id="respiratory_rate" type="number" name="respiratory_rate" min="6" max="60"
                                            class="form-control pr-16" placeholder="16">
                                        <span
                                            class="absolute right-3 top-3 text-[11px] font-semibold text-slate-400">/min</span>
                                    </div>
                                </div>

                                <div>
                                    <label class="form-label" for="spo2">Oxygen Saturation (SpO&sub2;)</label>
                                    <div class="relative">
                                        <input id="spo2" type="number" name="spo2" min="50" max="100"
                                            class="form-control pr-10" placeholder="98">
                                        <span
                                            class="absolute right-3 top-3 text-[11px] font-semibold text-slate-400">%</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="border-t border-slate-100 pt-6">
                            <div class="mb-4 flex items-center gap-2">
                                <span class="section-icon">N</span>
                                <div>
                                    <h3 class="text-sm font-extrabold text-slate-800">Clinical Information</h3>
                                    <p class="text-xs text-slate-400">Document relevant allergies and nursing
                                        observations.</p>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                                <div>
                                    <label class="form-label" for="allergies">Known Allergies</label>
                                    <input id="allergies" type="text" name="allergies" class="form-control"
                                        placeholder="e.g. Penicillin, or NKDA if confirmed">
                                </div>

                                <div>
                                    <label class="form-label" for="notes">Nursing Notes / Triage Observations</label>
                                    <textarea id="notes" name="notes" class="form-control"
                                        placeholder="Enter relevant nursing observations..."></textarea>
                                </div>
                            </div>
                        </div>

                        <div
                            class="flex flex-col gap-3 border-t border-slate-100 pt-5 sm:flex-row sm:items-center sm:justify-between">
                            <p class="text-xs text-slate-400">
                                <span class="font-bold text-rose-500">*</span> Patient selection is required.
                            </p>
                            <button type="submit" class="btn-primary">Save Vital Signs</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <!-- Records -->
            <section class="surface overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-5 sm:px-6">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="section-icon">R</span>
                                <h2 class="text-base font-extrabold text-slate-900">Vital Signs Records</h2>
                            </div>
                            <p class="mt-2 text-xs text-slate-500">View and search recorded patient observations.</p>
                        </div>
                        <span
                            class="inline-flex w-fit items-center gap-2 rounded-full border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-600">
                            <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                            <?= number_format($total) ?> Records
                        </span>
                    </div>

                    <form method="get" class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12">
                        <div class="lg:col-span-4">
                            <label class="form-label" for="filter_patient">Filter by Patient</label>
                            <select id="filter_patient" name="patient_id" class="form-control">
                                <option value="">All Patients</option>
                                <?php foreach ($patients as $p): ?>
                                    <option value="<?= (int) $p['id'] ?>"
                                    <?= $selectedPatientId === (int) $p['id'] ? 'selected' : '' ?>>
                                    <?= $h($p['first_name'] . ' ' . $p['last_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="sm:col-span-2 lg:col-span-5">
                            <label class="form-label" for="search_records">Search Records</label>
                            <input id="search_records" type="search" name="q" value="<?= $h($q) ?>"
                                placeholder="Search patient name or nursing notes..." class="form-control">
                        </div>

                        <div class="flex items-end gap-2 lg:col-span-3">
                            <button type="submit" class="btn-primary flex-1">Search</button>
                            <a href="./nursing-vitals.php" class="btn-secondary">Reset</a>
                        </div>
                    </form>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1100px] text-left">
                        <thead class="table-head">
                            <tr>
                                <th class="pl-6">Patient</th>
                                <th>Blood Pressure</th>
                                <th>Heart Rate</th>
                                <th>Temperature</th>
                                <th>Respiratory</th>
                                <th>SpO&sub2;</th>
                                <th>Allergies / Notes</th>
                                <th>Recorded By</th>
                            </tr>
                        </thead>

                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($rows as $r): ?>
                                <tr class="table-row">
                                    <td class="table-cell pl-6">
                                        <div class="flex items-center gap-3">
                                            <div class="patient-avatar"><?= $h($patientInitial($r)) ?></div>
                                            <div>
                                                <p class="text-xs font-extrabold text-slate-800">
                                <?= $h($displayName($r) ?: 'Unknown Patient') ?>
                                                </p>
                                                <p class="mt-1 text-[10px] text-slate-400">
                                                    Patient #<?= (int) ($r['patient_id'] ?? 0) ?>
                                                </p>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell">
                                        <div class="metric-box">
                                            <div class="metric-icon bg-rose-50 text-rose-600 font-bold">BP</div>
                                            <div>
                                                <span
                                                    class="metric-number"><?= $h($r['bp_systolic'] ?? '-') ?>/<?= $h($r['bp_diastolic'] ?? '-') ?></span>
                                                <span class="metric-unit">mmHg</span>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell">
                                        <div class="metric-box">
                                            <div class="metric-icon bg-pink-50 text-pink-600 font-bold">HR</div>
                                            <div>
                                                <span class="metric-number"><?= $h($r['heart_rate'] ?? '-') ?></span>
                                                <span class="metric-unit">bpm</span>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell">
                                        <div class="metric-box">
                                            <div class="metric-icon bg-orange-50 text-orange-600 font-bold">T</div>
                                            <div>
                                                <span class="metric-number"><?= $h($r['temperature_c'] ?? '-') ?></span>
                                                <span class="metric-unit">Celsius</span>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell">
                                        <div class="metric-box">
                                            <div class="metric-icon bg-sky-50 text-sky-600 font-bold">RR</div>
                                            <div>
                                                <span class="metric-number"><?= $h($r['respiratory_rate'] ?? '-') ?></span>
                                                <span class="metric-unit">per minute</span>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell">
                                        <div class="metric-box">
                                            <div class="metric-icon bg-violet-50 text-violet-600 font-bold">O2</div>
                                            <div>
                                                <span class="metric-number"><?= $h($r['spo2'] ?? '-') ?></span>
                                                <span class="metric-unit">percent</span>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="table-cell max-w-xs">
                                <?php if (!empty($r['allergies'])): ?>
                                    <div class="mb-2">
                                        <span class="allergy-tag"><?= $h($r['allergies']) ?></span>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($r['notes'])): ?>
                                    <p class="max-w-[220px] break-words text-xs leading-5 text-slate-600">
                                    <?= $h($r['notes']) ?>
                                    </p>
                                <?php endif; ?>
                                <?php if (empty($r['allergies']) && empty($r['notes'])): ?>
                                    <span class="text-xs text-slate-400">No additional notes</span>
                                <?php endif; ?>
                                    </td>

                                    <td class="table-cell">
                                        <div class="flex items-center gap-2">
                                            <div
                                                class="flex h-7 w-7 items-center justify-center rounded-lg bg-slate-100 text-[10px] font-bold text-slate-500">
                                <?= $h($firstCharUpper((string) ($r['recorded_by_name'] ?? 'U'), 'U')) ?>
                                            </div>
                                            <span class="text-xs font-semibold text-slate-600">
                                <?= $h($r['recorded_by_name'] ?? 'Unknown') ?>
                                            </span>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$rows): ?>
                                <tr>
                                    <td colspan="8" class="px-5 py-16 text-center">
                                        <h3 class="text-sm font-extrabold text-slate-700">No Vital Signs Found</h3>
                                        <p class="mx-auto mt-2 max-w-sm text-xs leading-5 text-slate-400">
                                            There are no records matching the current filters. Try a different patient or
                                            search term.
                                        </p>
                                <?php if ($q !== '' || $selectedPatientId > 0): ?>
                                    <a href="./nursing-vitals.php"
                                        class="mt-4 inline-flex text-xs font-bold text-teal-700 hover:underline">
                                        Clear all filters
                                    </a>
                                <?php endif; ?>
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
                            Page <strong class="text-slate-800"><?= number_format($page) ?></strong>
                            of <strong class="text-slate-800"><?= number_format($pages) ?></strong>
                        </p>

                        <nav aria-label="Pagination" class="flex flex-wrap items-center gap-1">
                    <?php
                    $baseQuery = $_GET;
                    $previousPage = max(1, $page - 1);
                    $nextPage = min($pages, $page + 1);
                    $startPage = max(1, $page - 2);
                    $endPage = min($pages, $page + 2);
                    ?>
                            <a href="?<?= $h(http_build_query(array_merge($baseQuery, ['page' => $previousPage]))) ?>"
                                class="pagination-link <?= $page <= 1 ? 'disabled' : '' ?>">&larr; Prev</a>
                    <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <a href="?<?= $h(http_build_query(array_merge($baseQuery, ['page' => $i]))) ?>"
                            aria-current="<?= $i === $page ? 'page' : 'false' ?>"
                            class="pagination-link <?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
                    <?php endfor; ?>
                            <a href="?<?= $h(http_build_query(array_merge($baseQuery, ['page' => $nextPage]))) ?>"
                                class="pagination-link <?= $page >= $pages ? 'disabled' : '' ?>">Next &rarr;</a>
                        </nav>
                    </div>
                <?php endif; ?>
            </section>

            <footer class="py-7 text-center">
                <p class="text-[11px] font-medium text-slate-400">
                    HPMRMS &middot; Nursing Vitals &amp; Triage &middot; Patient Care Management
                </p>
            </footer>
        </div>
    </main>

</body>
</html>