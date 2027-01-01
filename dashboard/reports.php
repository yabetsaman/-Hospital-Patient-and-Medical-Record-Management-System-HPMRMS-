<?php
declare(strict_types=1);

require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

require_roles(['ADMIN', 'MRO'], false);

function hpm_reports_pdo(): ?PDO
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

function hpm_reports_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $stmt->execute([':t' => $table]);

    return (int) $stmt->fetchColumn() > 0;
}

function hpm_reports_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
         AND table_name = :t AND column_name = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);

    return (int) $stmt->fetchColumn() > 0;
}

function hpm_csv_safe(string $value): string
{
    $trimmed = ltrim($value);

    if (
        $trimmed !== ''
        && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)
    ) {
        return "'" . $value;
    }

    return $value;
}

$h = static function ($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

$pdo = hpm_reports_pdo();

if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection not available.');
}

$fromDate = trim((string) ($_GET['from'] ?? date('Y-m-01')));
$toDate = trim((string) ($_GET['to'] ?? date('Y-m-d')));
$reportType = strtolower(trim((string) ($_GET['report'] ?? 'appointments')));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
    $fromDate = date('Y-m-01');
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
    $toDate = date('Y-m-d');
}

if ($fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
}

$allowedReports = ['appointments', 'patients', 'lab_orders', 'audit_logs'];

if (!in_array($reportType, $allowedReports, true)) {
    $reportType = 'appointments';
}

$fromDt = $fromDate . ' 00:00:00';
$toDt = $toDate . ' 23:59:59';

/*
|--------------------------------------------------------------------------
| CSV Export
|--------------------------------------------------------------------------
*/
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (function_exists('audit_log')) {
        audit_log($pdo, 'REPORT_EXPORT_CSV', $reportType, null, null, [
            'from' => $fromDate,
            'to' => $toDate,
        ]);
    }

    if (ob_get_level() > 0) {
        @ob_end_clean();
    }

    $safeReport = preg_replace('/[^a-z0-9_-]/', '', $reportType) ?: 'report';
    $filename = 'hpmrms_' . $safeReport . '_' . $fromDate . '_to_' . $toDate . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    $out = fopen('php://output', 'w');
    if ($out === false) {
        http_response_code(500);
        exit('Unable to generate CSV export.');
    }

    fwrite($out, "\xEF\xBB\xBF");

    if ($reportType === 'patients' && hpm_reports_table_exists($pdo, 'patients')) {
        $hasMrn = hpm_reports_column_exists($pdo, 'patients', 'mrn');
        $hasBirthdate = hpm_reports_column_exists($pdo, 'patients', 'birthdate');
        $hasDob = hpm_reports_column_exists($pdo, 'patients', 'dob');
        $hasStatus = hpm_reports_column_exists($pdo, 'patients', 'record_status');

        $mrnExpr = $hasMrn ? 'mrn' : '""';
        $birthExpr = $hasBirthdate ? 'birthdate' : ($hasDob ? 'dob' : '""');
        $statusExpr = $hasStatus ? 'record_status' : '"ACTIVE"';

        fputcsv($out, [
            'ID',
            'MRN',
            'First Name',
            'Last Name',
            'Phone',
            'Birthdate',
            'Status'
        ]);

        $stmt = $pdo->prepare(
            "SELECT id, {$mrnExpr} AS mrn, first_name, last_name, phone,
                    {$birthExpr} AS birth_val, {$statusExpr} AS status_val
             FROM patients
             ORDER BY id DESC LIMIT 5000"
        );

        $stmt->execute();

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [
                (int) ($row['id'] ?? 0),
                hpm_csv_safe((string) ($row['mrn'] ?? '')),
                hpm_csv_safe((string) ($row['first_name'] ?? '')),
                hpm_csv_safe((string) ($row['last_name'] ?? '')),
                hpm_csv_safe((string) ($row['phone'] ?? '')),
                hpm_csv_safe((string) ($row['birth_val'] ?? '')),
                hpm_csv_safe((string) ($row['status_val'] ?? '')),
            ]);
        }
    } elseif (
        $reportType === 'lab_orders'
        && hpm_reports_table_exists($pdo, 'lab_orders')
    ) {
        $idCol = hpm_reports_column_exists($pdo, 'lab_orders', 'order_id')
            ? 'order_id'
            : 'id';

        $hasVerifiedBy = hpm_reports_column_exists($pdo, 'lab_orders', 'verified_by');
        $verExpr = $hasVerifiedBy ? 'verified_by' : '""';

        fputcsv($out, [
            'Order ID',
            'Patient ID',
            'Test Name',
            'Priority',
            'Status',
            'Verified By',
            'Ordered At'
        ]);

        $stmt = $pdo->prepare(
            "SELECT {$idCol} AS oid, patient_id, test_name, priority, status,
                    {$verExpr} AS verified_by, ordered_at
             FROM lab_orders
             WHERE ordered_at BETWEEN :from_dt AND :to_dt
             ORDER BY {$idCol} DESC LIMIT 5000"
        );

        $stmt->execute([
            ':from_dt' => $fromDt,
            ':to_dt' => $toDt
        ]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [
                (int) ($row['oid'] ?? 0),
                (int) ($row['patient_id'] ?? 0),
                hpm_csv_safe((string) ($row['test_name'] ?? '')),
                hpm_csv_safe((string) ($row['priority'] ?? '')),
                hpm_csv_safe((string) ($row['status'] ?? '')),
                hpm_csv_safe((string) ($row['verified_by'] ?? '')),
                hpm_csv_safe((string) ($row['ordered_at'] ?? '')),
            ]);
        }
    } elseif (
        $reportType === 'audit_logs'
        && hpm_reports_table_exists($pdo, 'audit_logs')
    ) {
        fputcsv($out, [
            'ID',
            'User ID',
            'Action Type',
            'Table Name',
            'Record ID',
            'IP Address',
            'Created At'
        ]);

        $stmt = $pdo->prepare(
            'SELECT id, user_id, action_type, table_name, record_id,
                    ip_address, created_at
             FROM audit_logs
             WHERE created_at BETWEEN :from_dt AND :to_dt
             ORDER BY id DESC LIMIT 5000'
        );

        $stmt->execute([
            ':from_dt' => $fromDt,
            ':to_dt' => $toDt
        ]);

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [
                (int) ($row['id'] ?? 0),
                hpm_csv_safe((string) ($row['user_id'] ?? '')),
                hpm_csv_safe((string) ($row['action_type'] ?? '')),
                hpm_csv_safe((string) ($row['table_name'] ?? '')),
                hpm_csv_safe((string) ($row['record_id'] ?? '')),
                hpm_csv_safe((string) ($row['ip_address'] ?? '')),
                hpm_csv_safe((string) ($row['created_at'] ?? '')),
            ]);
        }
    } else {
        fputcsv($out, [
            'ID',
            'Patient ID',
            'Doctor ID',
            'Status',
            'Appointment Date',
            'Cancellation Reason'
        ]);

        if (hpm_reports_table_exists($pdo, 'appointments')) {
            $hasReason = hpm_reports_column_exists(
                $pdo,
                'appointments',
                'cancellation_reason'
            );

            $reasonExpr = $hasReason ? 'cancellation_reason' : '""';

            $stmt = $pdo->prepare(
                "SELECT id, patient_id, doctor_id, status, appointment_date,
                        {$reasonExpr} AS reason_val
                 FROM appointments
                 WHERE appointment_date BETWEEN :from_dt AND :to_dt
                 ORDER BY id DESC LIMIT 5000"
            );

            $stmt->execute([
                ':from_dt' => $fromDt,
                ':to_dt' => $toDt
            ]);

            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                fputcsv($out, [
                    (int) ($row['id'] ?? 0),
                    (int) ($row['patient_id'] ?? 0),
                    (int) ($row['doctor_id'] ?? 0),
                    hpm_csv_safe((string) ($row['status'] ?? '')),
                    hpm_csv_safe((string) ($row['appointment_date'] ?? '')),
                    hpm_csv_safe((string) ($row['reason_val'] ?? '')),
                ]);
            }
        }
    }

    fclose($out);
    exit;
}

/*
|--------------------------------------------------------------------------
| Dashboard summary counts
|--------------------------------------------------------------------------
*/
$tablesToCount = [
    'patients',
    'doctors',
    'appointments',
    'treatments',
    'admissions',
    'lab_orders',
    'audit_logs',
    'backup_history'
];

$counts = [];

foreach ($tablesToCount as $tbl) {
    if (!in_array($tbl, $tablesToCount, true)) {
        continue;
    }

    if (hpm_reports_table_exists($pdo, $tbl)) {
        $counts[$tbl] = (int) $pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
    } else {
        $counts[$tbl] = null;
    }
}

/*
|--------------------------------------------------------------------------
| Appointment status breakdown
|--------------------------------------------------------------------------
*/
$apptStatusRows = [];

if (hpm_reports_table_exists($pdo, 'appointments')) {
    $stmt = $pdo->prepare(
        'SELECT COALESCE(status, "UNKNOWN") AS status_label,
                COUNT(*) AS total
         FROM appointments
         WHERE appointment_date BETWEEN :from_dt AND :to_dt
         GROUP BY status_label
         ORDER BY total DESC'
    );

    $stmt->execute([
        ':from_dt' => $fromDt,
        ':to_dt' => $toDt
    ]);

    $apptStatusRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/*
|--------------------------------------------------------------------------
| Laboratory status breakdown
|--------------------------------------------------------------------------
*/
$labStatusRows = [];

if (hpm_reports_table_exists($pdo, 'lab_orders')) {
    $stmt = $pdo->prepare(
        'SELECT COALESCE(status, "UNKNOWN") AS status_label,
                COUNT(*) AS total
         FROM lab_orders
         WHERE ordered_at BETWEEN :from_dt AND :to_dt
         GROUP BY status_label
         ORDER BY total DESC'
    );

    $stmt->execute([
        ':from_dt' => $fromDt,
        ':to_dt' => $toDt
    ]);

    $labStatusRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$reportLabels = [
    'appointments' => 'Appointments',
    'patients' => 'Patients',
    'lab_orders' => 'Laboratory Orders',
    'audit_logs' => 'Audit Logs',
];

$reportDescriptions = [
    'appointments' => 'Monitor appointment activity and operational status.',
    'patients' => 'Review registered patient information.',
    'lab_orders' => 'Review laboratory requests and their progress.',
    'audit_logs' => 'Review system activity and compliance records.',
];

$reportIcons = [
    'patients' => '♙',
    'doctors' => '✚',
    'appointments' => '▦',
    'treatments' => '✚',
    'admissions' => '⌂',
    'lab_orders' => '⚗',
    'audit_logs' => '☷',
    'backup_history' => '◈',
];

$reportColors = [
    'patients' => 'blue',
    'doctors' => 'violet',
    'appointments' => 'teal',
    'treatments' => 'emerald',
    'admissions' => 'amber',
    'lab_orders' => 'cyan',
    'audit_logs' => 'rose',
    'backup_history' => 'indigo',
];

$roleLabel = function_exists('current_role')
    ? (string) current_role()
    : (string) ($_SESSION['role'] ?? 'UNKNOWN');
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Reports &amp; Analytics | HPMRMS</title>

    <script src="https://cdn.tailwindcss.com"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: #f4f7fb;
        }

        .hero {
            background: radial-gradient(circle at 85% 15%, rgba(255,255,255,.15), transparent 27%),
                linear-gradient(120deg, #0f766e 0%, #155e75 48%, #172554 100%);
        }

        .panel {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 17px;
            box-shadow: 0 5px 20px rgba(15, 23, 42, .035);
            transition: transform .22s cubic-bezier(.22, 1, .36, 1),
                box-shadow .22s cubic-bezier(.22, 1, .36, 1),
                border-color .22s ease;
        }

        .panel:hover,
        .panel:focus-within {
            transform: translate3d(0, -3px, 0);
            box-shadow: 0 16px 32px rgba(15, 23, 42, .08);
            border-color: #cbd5e1;
        }

        .stat-card {
            position: relative;
            overflow: hidden;
            cursor: pointer;
            transition: transform .22s cubic-bezier(.22, 1, .36, 1),
                box-shadow .22s cubic-bezier(.22, 1, .36, 1),
                border-color .22s ease;
        }

        .stat-card:hover,
        .stat-card:focus-within {
            transform: translate3d(0, -6px, 0) scale(1.01);
            box-shadow: 0 18px 34px rgba(15, 23, 42, .11);
            border-color: #99f6e4;
        }

        .stat-card:active {
            transform: translate3d(0, -2px, 0) scale(0.99);
        }

        .stat-card::after {
            content: "";
            position: absolute;
            right: -20px;
            bottom: -30px;
            width: 100px;
            height: 100px;
            border-radius: 50%;
            background: currentColor;
            opacity: .035;
        }

        .field {
            width: 100%;
            min-height: 43px;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            background: #fff;
            color: #0f172a;
            font-size: 13px;
            outline: none;
            transition: .2s ease;
        }

        .field:focus {
            border-color: #0f766e;
            box-shadow: 0 0 0 3px rgba(15, 118, 110, .12);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 42px;
            padding: 10px 16px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 700;
            transition: .2s ease;
            white-space: nowrap;
        }

        .btn:hover {
            transform: translateY(-2px);
        }

        .btn:active {
            transform: translateY(0) scale(0.98);
        }

        .table-wrap {
            overflow-x: auto;
        }

        .report-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 12px;
        }

        .report-table th {
            padding: 13px 16px;
            text-align: left;
            background: #f8fafc;
            color: #64748b;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .07em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .report-table td {
            padding: 13px 16px;
            border-top: 1px solid #f1f5f9;
            color: #334155;
        }

        .report-table tbody tr:hover {
            background: #f8fafc;
        }

        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 9px;
            border-radius: 999px;
            background: #f1f5f9;
            color: #475569;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .035em;
        }

        .status-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        @media print {
            @page {
                size: A4;
                margin: 12mm;
            }

            body {
                background: #fff !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .no-print,
            aside,
            nav {
                display: none !important;
            }

            main {
                margin: 0 !important;
                padding: 0 !important;
                max-width: none !important;
            }

            .panel,
            .stat-card {
                box-shadow: none !important;
                transform: none !important;
                break-inside: avoid;
            }

            .hero {
                background: #e2e8f0 !important;
                color: #0f172a !important;
            }

            .hero p,
            .hero span {
                color: #334155 !important;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .panel,
            .stat-card,
            .btn,
            .field {
                transition: none !important;
            }

            .panel:hover,
            .panel:focus-within,
            .stat-card:hover,
            .stat-card:focus-within,
            .stat-card:active,
            .btn:hover,
            .btn:active {
                transform: none !important;
            }
        }
    </style>
</head>

<body class="min-h-screen text-slate-800">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="md:ml-64 min-h-screen">

        <!-- Header -->
        <section class="hero text-white px-5 sm:px-8 py-8">

            <div class="max-w-7xl mx-auto">

                <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-5">

                    <div>
                        <div
                            class="flex items-center gap-2 text-teal-100 text-xs font-bold uppercase tracking-widest mb-3">
                            <span class="w-2 h-2 rounded-full bg-emerald-300"></span>
                            HPMRMS Management Intelligence
                        </div>

                        <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight">
                            Reports &amp; Analytics
                        </h1>

                        <p class="text-blue-100 text-sm mt-2 max-w-2xl leading-relaxed">
                            Monitor hospital operations, review patient and laboratory
                            records, and generate reports for administrative oversight
                            and compliance.
                        </p>
                    </div>

                    <div class="flex flex-wrap gap-2 no-print">

                        <a href="index.php" class="btn bg-white/10 border border-white/20 text-white hover:bg-white/20">
                            <span aria-hidden="true">&larr;</span>
                            Dashboard
                        </a>

                        <button type="button" onclick="window.print()"
                            class="btn bg-white text-slate-900 hover:bg-blue-50">
                            <span aria-hidden="true">&#9635;</span>
                            Print Overview
                        </button>

                    </div>

                </div>

                <div class="mt-6 pt-4 border-t border-white/15 flex flex-wrap gap-x-6 gap-y-2 text-xs text-blue-100">

                    <span>
                        <strong class="text-white">Access Role:</strong>
                        <?= $h($roleLabel) ?>
                    </span>

                    <span>
                        <strong class="text-white">Report Period:</strong>
                        <?= $h($fromDate) ?> &mdash; <?= $h($toDate) ?>
                    </span>

                    <span>
                        <strong class="text-white">Report Type:</strong>
                        <?= $h($reportLabels[$reportType]) ?>
                    </span>

                </div>

            </div>

        </section>

        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-7">

            <!-- KPI Section -->
            <section class="mb-8">

                <div class="flex flex-wrap items-end justify-between gap-3 mb-4">

                    <div>
                        <h2 class="text-base font-extrabold text-slate-900">
                            System Overview
                        </h2>

                        <p class="text-xs text-slate-500 mt-1">
                            Current record totals across available system modules.
                        </p>
                    </div>

                    <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">
                        All-time totals
                    </span>

                </div>

                <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-3">

                    <?php foreach ($counts as $tbl => $cnt): ?>

                        <?php
                        $color = $reportColors[$tbl] ?? 'slate';
                        $icon = $reportIcons[$tbl] ?? '◈';
                        $label = ucwords(str_replace('_', ' ', $tbl));
                        ?>

                        <div class="panel stat-card p-4 sm:p-5" tabindex="0">

                            <div class="flex items-center justify-between gap-2">

                                <div class="w-10 h-10 rounded-xl flex items-center justify-center text-lg
                                    <?= $color === 'blue' ? 'bg-blue-50 text-blue-700' : '' ?>
                                    <?= $color === 'violet' ? 'bg-violet-50 text-violet-700' : '' ?>
                                    <?= $color === 'teal' ? 'bg-teal-50 text-teal-700' : '' ?>
                                    <?= $color === 'emerald' ? 'bg-emerald-50 text-emerald-700' : '' ?>
                                    <?= $color === 'amber' ? 'bg-amber-50 text-amber-700' : '' ?>
                                    <?= $color === 'cyan' ? 'bg-cyan-50 text-cyan-700' : '' ?>
                                    <?= $color === 'rose' ? 'bg-rose-50 text-rose-700' : '' ?>
                                    <?= $color === 'indigo' ? 'bg-indigo-50 text-indigo-700' : '' ?>">
                        <?= $h($icon) ?>
                                </div>

                                <span class="text-[9px] font-bold uppercase tracking-wider text-slate-400">
                                    Records
                                </span>

                            </div>

                            <p class="text-xs font-semibold text-slate-500 mt-4">
                        <?= $h($label) ?>
                            </p>

                            <div class="text-2xl sm:text-3xl font-extrabold text-slate-900 mt-1 tabular-nums">
                        <?php if ($cnt !== null): ?>
                            <?= number_format((int) $cnt) ?>
                        <?php else: ?>
                            <span class="text-sm text-amber-600">N/A</span>
                        <?php endif; ?>
                            </div>

                            <p class="text-[10px] text-slate-400 mt-2">
                        <?= $cnt !== null ? 'Available in database' : 'Table not available' ?>
                            </p>

                        </div>

                    <?php endforeach; ?>

                </div>

            </section>

            <!-- Report Filters -->
            <section class="panel p-5 sm:p-6 mb-8 no-print">

                <div class="flex items-center gap-3 mb-5">

                    <div class="w-10 h-10 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center text-lg">
                        &#9881;
                    </div>

                    <div>
                        <h2 class="text-sm font-extrabold text-slate-900">
                            Report Configuration
                        </h2>

                        <p class="text-xs text-slate-500 mt-1">
                            Select a report category and reporting period.
                        </p>
                    </div>

                </div>

                <form method="get" id="reportFilterForm">

                    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 items-end">

                        <label class="block">

                            <span class="block text-xs font-bold text-slate-600 mb-2">
                                Report Category
                            </span>

                            <select name="report" class="field">
                                <option value="appointments" <?= $reportType === 'appointments' ? 'selected' : '' ?>>
                                    Appointments
                                </option>
                                <option value="patients" <?= $reportType === 'patients' ? 'selected' : '' ?>>
                                    Patients
                                </option>
                                <option value="lab_orders" <?= $reportType === 'lab_orders' ? 'selected' : '' ?>>
                                    Laboratory Orders
                                </option>
                                <option value="audit_logs" <?= $reportType === 'audit_logs' ? 'selected' : '' ?>>
                                    Audit Logs
                                </option>
                            </select>

                        </label>

                        <label class="block">

                            <span class="block text-xs font-bold text-slate-600 mb-2">
                                Start Date
                            </span>

                            <input type="date" name="from" value="<?= $h($fromDate) ?>" max="<?= date('Y-m-d') ?>"
                                class="field">

                        </label>

                        <label class="block">

                            <span class="block text-xs font-bold text-slate-600 mb-2">
                                End Date
                            </span>

                            <input type="date" name="to" value="<?= $h($toDate) ?>" max="<?= date('Y-m-d') ?>"
                                class="field">

                        </label>

                        <div class="flex gap-2">

                            <button type="submit" class="btn flex-1 bg-blue-700 text-white hover:bg-blue-800">
                                <span aria-hidden="true">&#8981;</span>
                                Apply Filters
                            </button>

                            <a href="reports.php" class="btn border border-slate-200 text-slate-600 hover:bg-slate-50"
                                title="Reset filters">
                                &#8634;
                            </a>

                        </div>

                    </div>

                </form>

                <div
                    class="mt-5 pt-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">

                    <div>
                        <p class="text-xs font-bold text-slate-700">
                            <?= $h($reportLabels[$reportType]) ?>
                        </p>

                        <p class="text-[11px] text-slate-500 mt-1">
                            <?= $h($reportDescriptions[$reportType]) ?>
                        </p>
                    </div>

                    <a href="?<?= $h(http_build_query([
                        'report' => $reportType,
                        'from' => $fromDate,
                        'to' => $toDate,
                        'export' => 'csv'
                    ])) ?>" class="btn bg-emerald-700 text-white hover:bg-emerald-800">
                        <span aria-hidden="true">&darr;</span>
                        Export CSV
                    </a>

                </div>

            </section>

            <!-- Active Report Information -->
            <section class="mb-5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">

                <div>
                    <h2 class="text-base font-extrabold text-slate-900">
                        Operational Status Reports
                    </h2>

                    <p class="text-xs text-slate-500 mt-1">
                        Status summaries for the selected reporting period.
                    </p>
                </div>

                <div
                    class="inline-flex items-center gap-2 rounded-full bg-white border border-slate-200 px-3 py-2 text-[10px] font-bold text-slate-500">
                    <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                    <?= $h($fromDate) ?> &mdash; <?= $h($toDate) ?>
                </div>

            </section>

            <!-- Status Tables -->
            <div class="grid grid-cols-1 xl:grid-cols-2 gap-5">

                <!-- Appointment Status -->
                <section class="panel overflow-hidden">

                    <div class="p-5 border-b border-slate-100 flex items-center justify-between gap-3">

                        <div class="flex items-center gap-3">
                            <div
                                class="w-10 h-10 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center text-lg">
                                &#9638;
                            </div>

                            <div>
                                <h3 class="text-sm font-extrabold text-slate-900">
                                    Appointments by Status
                                </h3>

                                <p class="text-[11px] text-slate-500 mt-1">
                                    Appointment distribution
                                </p>
                            </div>
                        </div>

                        <span class="text-[10px] font-bold text-blue-700 bg-blue-50 px-2.5 py-1.5 rounded-full">
                            <?= count($apptStatusRows) ?> statuses
                        </span>

                    </div>

                    <div class="table-wrap">

                        <table class="report-table">

                            <thead>
                                <tr>
                                    <th>Status</th>
                                    <th class="text-right">Total Records</th>
                                    <th class="text-right">Share</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php
                                $apptGrandTotal = array_sum(
                                    array_map(
                                        static fn($row) => (int) ($row['total'] ?? 0),
                                        $apptStatusRows
                                    )
                                );
                                ?>

                                <?php foreach ($apptStatusRows as $row): ?>
                                    <?php
                                    $status = (string) ($row['status_label'] ?? 'UNKNOWN');
                                    $total = (int) ($row['total'] ?? 0);
                                    $share = $apptGrandTotal > 0
                                        ? round(($total / $apptGrandTotal) * 100, 1)
                                        : 0;
                                    ?>
                                    <tr>
                                        <td>
                                            <span class="status-pill">
                                                <span class="status-dot"></span>
                                    <?= $h($status) ?>
                                            </span>
                                        </td>

                                        <td class="text-right font-extrabold tabular-nums">
                                    <?= number_format($total) ?>
                                        </td>

                                        <td class="text-right">
                                            <div class="flex items-center justify-end gap-2">
                                                <div class="w-16 h-1.5 rounded-full bg-slate-100 overflow-hidden">
                                                    <div class="h-full rounded-full bg-blue-600"
                                                        style="width: <?= $share ?>%">
                                                    </div>
                                                </div>

                                                <span class="text-[10px] text-slate-500 w-10 text-right">
                                    <?= $share ?>%
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$apptStatusRows): ?>
                                    <tr>
                                        <td colspan="3" class="py-10 text-center">
                                            <div class="text-2xl text-slate-300 mb-2">&#9638;</div>
                                            <p class="text-xs font-bold text-slate-600">No appointment data found</p>
                                            <p class="text-[11px] text-slate-400 mt-1">
                                                Try selecting a different reporting period.
                                            </p>
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>

                            <?php if ($apptStatusRows): ?>
                                <tfoot>
                                    <tr class="bg-slate-50">
                                        <td class="px-4 py-3 text-xs font-extrabold text-slate-700">Total</td>
                                        <td class="px-4 py-3 text-right text-xs font-extrabold text-slate-900">
                                <?= number_format($apptGrandTotal) ?>
                                        </td>
                                        <td class="px-4 py-3 text-right text-xs font-bold text-slate-500">100%</td>
                                    </tr>
                                </tfoot>
                            <?php endif; ?>

                        </table>

                    </div>

                    <div class="px-5 py-3 border-t border-slate-100 text-[10px] text-slate-400">
                        Based on appointment dates within the selected period.
                    </div>

                </section>

                <!-- Laboratory Status -->
                <section class="panel overflow-hidden">

                    <div class="p-5 border-b border-slate-100 flex items-center justify-between gap-3">

                        <div class="flex items-center gap-3">
                            <div
                                class="w-10 h-10 rounded-xl bg-cyan-50 text-cyan-700 flex items-center justify-center text-lg">
                                &#9879;
                            </div>

                            <div>
                                <h3 class="text-sm font-extrabold text-slate-900">
                                    Laboratory Orders by Status
                                </h3>

                                <p class="text-[11px] text-slate-500 mt-1">
                                    Laboratory workflow distribution
                                </p>
                            </div>
                        </div>

                        <span class="text-[10px] font-bold text-cyan-700 bg-cyan-50 px-2.5 py-1.5 rounded-full">
                            <?= count($labStatusRows) ?> statuses
                        </span>

                    </div>

                    <div class="table-wrap">

                        <table class="report-table">

                            <thead>
                                <tr>
                                    <th>Status</th>
                                    <th class="text-right">Total Records</th>
                                    <th class="text-right">Share</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php
                                $labGrandTotal = array_sum(
                                    array_map(
                                        static fn($row) => (int) ($row['total'] ?? 0),
                                        $labStatusRows
                                    )
                                );
                                ?>

                                <?php foreach ($labStatusRows as $row): ?>
                                    <?php
                                    $status = (string) ($row['status_label'] ?? 'UNKNOWN');
                                    $total = (int) ($row['total'] ?? 0);
                                    $share = $labGrandTotal > 0
                                        ? round(($total / $labGrandTotal) * 100, 1)
                                        : 0;
                                    ?>
                                    <tr>
                                        <td>
                                            <span class="status-pill">
                                                <span class="status-dot"></span>
                                    <?= $h($status) ?>
                                            </span>
                                        </td>

                                        <td class="text-right font-extrabold tabular-nums">
                                    <?= number_format($total) ?>
                                        </td>

                                        <td class="text-right">
                                            <div class="flex items-center justify-end gap-2">
                                                <div class="w-16 h-1.5 rounded-full bg-slate-100 overflow-hidden">
                                                    <div class="h-full rounded-full bg-cyan-600"
                                                        style="width: <?= $share ?>%">
                                                    </div>
                                                </div>

                                                <span class="text-[10px] text-slate-500 w-10 text-right">
                                    <?= $share ?>%
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>

                                <?php if (!$labStatusRows): ?>
                                    <tr>
                                        <td colspan="3" class="py-10 text-center">
                                            <div class="text-2xl text-slate-300 mb-2">&#9879;</div>
                                            <p class="text-xs font-bold text-slate-600">No laboratory data found</p>
                                            <p class="text-[11px] text-slate-400 mt-1">
                                                Try selecting a different reporting period.
                                            </p>
                                        </td>
                                    </tr>
                                <?php endif; ?>

                            </tbody>

                            <?php if ($labStatusRows): ?>
                                <tfoot>
                                    <tr class="bg-slate-50">
                                        <td class="px-4 py-3 text-xs font-extrabold text-slate-700">Total</td>
                                        <td class="px-4 py-3 text-right text-xs font-extrabold text-slate-900">
                                <?= number_format($labGrandTotal) ?>
                                        </td>
                                        <td class="px-4 py-3 text-right text-xs font-bold text-slate-500">100%</td>
                                    </tr>
                                </tfoot>
                            <?php endif; ?>

                        </table>

                    </div>

                    <div class="px-5 py-3 border-t border-slate-100 text-[10px] text-slate-400">
                        Based on laboratory order dates within the selected period.
                    </div>

                </section>

            </div>

            <!-- Report Information -->
            <section class="panel mt-6 p-5">

                <div class="flex items-start gap-3">
                    <div
                        class="w-9 h-9 shrink-0 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center">
                        &#9432;
                    </div>

                    <div>
                        <h3 class="text-xs font-extrabold text-slate-800">
                            Report Information
                        </h3>

                        <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                            The overview cards display current database record totals.
                            Appointment and laboratory status summaries use the selected
                            reporting period. CSV exports are limited to 5,000 records
                            per report and are recorded in the system audit log when
                            audit logging is available.
                        </p>
                    </div>
                </div>

            </section>

            <!-- Footer -->
            <footer
                class="mt-8 pt-5 pb-6 border-t border-slate-200 flex flex-col sm:flex-row justify-between gap-2 text-[10px] text-slate-400">
                <p>HPMRMS &mdash; Hospital Patient and Medical Record Management System</p>
                <p>Reports &amp; Analytics Module</p>
            </footer>

        </div>

    </main>

    <script>
        // Keep the selected date range logical.
        const fromInput = document.querySelector('input[name="from"]');
        const toInput = document.querySelector('input[name="to"]');

        if (fromInput && toInput) {
            fromInput.addEventListener('change', function () {
                toInput.min = this.value || '';
            });

            toInput.addEventListener('change', function () {
                fromInput.max = this.value || '';
            });
        }
    </script>

</body>
</html>