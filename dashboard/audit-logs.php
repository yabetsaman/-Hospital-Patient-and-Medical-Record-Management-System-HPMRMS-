<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

require_roles(['ADMIN', 'MRO'], false);

/* =========================================================
   HPMRMS — AUDIT & ACTIVITY CENTER
   ========================================================= */

function audit_pdo(): ?PDO
{
    if (($GLOBALS['pdo'] ?? null) instanceof PDO) {
        return $GLOBALS['pdo'];
    }

    foreach (['db', 'hpm_db_pdo'] as $function) {
        if (!function_exists($function)) {
            continue;
        }

        try {
            $connection = $function();

            if ($connection instanceof PDO) {
                return $connection;
            }
        } catch (Throwable $e) {
            error_log('HPMRMS audit database connection error: ' . $e->getMessage());
        }
    }

    return null;
}

function audit_escape(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function audit_valid_date(string $date): bool
{
    if ($date === '') {
        return false;
    }

    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    if ($parsed === false) {
        return false;
    }

    $errors = DateTime::getLastErrors();
    if (
        $errors !== false &&
        ($errors['warning_count'] > 0 || $errors['error_count'] > 0)
    ) {
        return false;
    }

    return $parsed->format('Y-m-d') === $date;
}

function audit_pretty_json(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }

    $decoded = json_decode($value, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        return json_encode(
            $decoded,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ) ?: $value;
    }

    return $value;
}

function audit_action_class(string $action): string
{
    $action = strtoupper(trim($action));

    if (
        str_contains($action, 'SECURITY') ||
        str_contains($action, 'FAIL') ||
        str_contains($action, 'DENIED') ||
        str_contains($action, 'BLOCKED')
    ) {
        return 'action-security';
    }

    if (str_contains($action, 'DELETE') || str_contains($action, 'REMOVE')) {
        return 'action-delete';
    }

    if (str_contains($action, 'CREATE') || str_contains($action, 'INSERT')) {
        return 'action-create';
    }

    if (str_contains($action, 'UPDATE') || str_contains($action, 'EDIT')) {
        return 'action-update';
    }

    if (str_contains($action, 'LOGIN') || str_contains($action, 'LOGOUT')) {
        return 'action-auth';
    }

    return 'action-default';
}

function audit_csv_safe(mixed $value): string
{
    $value = (string) ($value ?? '');

    if (preg_match('/^[\s\x00-\x1F]*[=+\-@]/u', $value)) {
        return "'" . $value;
    }

    return $value;
}

function audit_page_url(int $page): string
{
    $params = $_GET;
    unset($params['export']);
    $params['page'] = $page;

    return '?' . http_build_query($params);
}

/* =========================================================
   DATABASE CONNECTION
   ========================================================= */

$pdo = audit_pdo();

if (!$pdo instanceof PDO) {
    error_log('HPMRMS audit page: Database connection unavailable.');
    http_response_code(500);
    exit('The audit service is temporarily unavailable. Please try again later.');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/* =========================================================
   FILTER INPUTS
   ========================================================= */

$actionFilter = strtoupper(trim((string) ($_GET['action_type'] ?? '')));
$tableFilter = trim((string) ($_GET['table_name'] ?? ''));
$userFilter = null;

if (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
    $validatedUserId = filter_var(
        $_GET['user_id'],
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($validatedUserId !== false) {
        $userFilter = (int) $validatedUserId;
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));

if (!audit_valid_date($dateFrom)) {
    $dateFrom = '';
}
if (!audit_valid_date($dateTo)) {
    $dateTo = '';
}
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}

$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $page !== false ? (int) $page : 1;

$per = filter_var($_GET['per'] ?? 25, FILTER_VALIDATE_INT);
$per = $per !== false ? max(10, min(100, (int) $per)) : 25;

/* =========================================================
   BUILD FILTER QUERY
   ========================================================= */

$where = [];
$params = [];

if ($actionFilter !== '') {
    $where[] = 'UPPER(a.action_type) = :action_type';
    $params[':action_type'] = $actionFilter;
}

if ($tableFilter !== '') {
    $where[] = 'a.table_name = :table_name';
    $params[':table_name'] = $tableFilter;
}

if ($userFilter !== null) {
    $where[] = 'a.user_id = :user_id';
    $params[':user_id'] = $userFilter;
}

if ($search !== '') {
    $where[] = "(
        a.record_id LIKE :search_record
        OR a.ip_address LIKE :search_ip
        OR a.old_values_json LIKE :search_old
        OR a.new_values_json LIKE :search_new
        OR u.username LIKE :search_username
    )";

    $term = '%' . $search . '%';
    $params[':search_record'] = $term;
    $params[':search_ip'] = $term;
    $params[':search_old'] = $term;
    $params[':search_new'] = $term;
    $params[':search_username'] = $term;
}

if ($dateFrom !== '') {
    $where[] = 'a.created_at >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}

if ($dateTo !== '') {
    $endDate = new DateTime($dateTo);
    $endDate->modify('+1 day');
    $where[] = 'a.created_at < :date_to';
    $params[':date_to'] = $endDate->format('Y-m-d') . ' 00:00:00';
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

/* =========================================================
   CSV EXPORT
   ========================================================= */

if (($_GET['export'] ?? '') === 'csv') {
    $exportSql = "
        SELECT
            a.id,
            a.created_at,
            a.user_id,
            u.username,
            u.role,
            a.action_type,
            a.table_name,
            a.record_id,
            a.ip_address,
            a.old_values_json,
            a.new_values_json
        FROM audit_logs a
        LEFT JOIN users u ON u.id = a.user_id
        {$whereSql}
        ORDER BY a.id DESC
        LIMIT 5000
    ";

    $exportStmt = $pdo->prepare($exportSql);
    $exportStmt->execute($params);

    $filename = 'HPMRMS_Audit_Logs_' . date('Ymd_His') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');

    $output = fopen('php://output', 'w');
    if ($output === false) {
        http_response_code(500);
        exit('Unable to generate CSV export.');
    }

    fwrite($output, "\xEF\xBB\xBF");

    $headers = [
        'ID',
        'Date',
        'User',
        'Role',
        'Action',
        'Table',
        'Record ID',
        'IP Address',
        'Old Values',
        'New Values'
    ];
    fputcsv($output, $headers, ',', '"', '');

    while ($row = $exportStmt->fetch(PDO::FETCH_ASSOC)) {
        $fields = [
            $row['id'],
            $row['created_at'],
            $row['username'] ?? ($row['user_id'] !== null ? '#' . $row['user_id'] : 'System'),
            $row['role'] ?? '',
            $row['action_type'],
            $row['table_name'],
            $row['record_id'] ?? '',
            $row['ip_address'] ?? '',
            $row['old_values_json'] ?? '',
            $row['new_values_json'] ?? ''
        ];
        $fields = array_map('audit_csv_safe', $fields);
        fputcsv($output, $fields, ',', '"', '');
    }

    fclose($output);
    exit;
}

/* =========================================================
   FILTERED RECORD COUNT & FETCH
   ========================================================= */

$countSql = "
    SELECT COUNT(*)
    FROM audit_logs a
    LEFT JOIN users u ON u.id = a.user_id
    {$whereSql}
";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();

$pages = max(1, (int) ceil($total / $per));
$page = min($page, $pages);
$offset = ($page - 1) * $per;

$sql = "
    SELECT a.*, u.username, u.role
    FROM audit_logs a
    LEFT JOIN users u ON u.id = a.user_id
    {$whereSql}
    ORDER BY a.id DESC
    LIMIT :limit OFFSET :offset
";
$stmt = $pdo->prepare($sql);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->bindValue(':limit', $per, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

/* =========================================================
   FILTER OPTIONS, SUMMARY & CHART
   ========================================================= */

$actions = $pdo->query("
    SELECT DISTINCT action_type
    FROM audit_logs
    WHERE action_type IS NOT NULL AND action_type <> ''
    ORDER BY action_type
")->fetchAll(PDO::FETCH_COLUMN) ?: [];

$tables = $pdo->query("
    SELECT DISTINCT table_name
    FROM audit_logs
    WHERE table_name IS NOT NULL AND table_name <> ''
    ORDER BY table_name
")->fetchAll(PDO::FETCH_COLUMN) ?: [];

$summarySql = "
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY), 0) AS today,
        COALESCE(SUM(UPPER(action_type) LIKE '%CREATE%' OR UPPER(action_type) LIKE '%INSERT%'), 0) AS creates,
        COALESCE(SUM(UPPER(action_type) LIKE '%UPDATE%' OR UPPER(action_type) LIKE '%EDIT%'), 0) AS updates,
        COALESCE(SUM(UPPER(action_type) LIKE '%DELETE%' OR UPPER(action_type) LIKE '%REMOVE%'), 0) AS deletes
    FROM audit_logs
";
$summary = $pdo->query($summarySql)->fetch(PDO::FETCH_ASSOC) ?: [];

$summaryTotal = (int) ($summary['total'] ?? 0);
$summaryToday = (int) ($summary['today'] ?? 0);
$summaryCreates = (int) ($summary['creates'] ?? 0);
$summaryUpdates = (int) ($summary['updates'] ?? 0);
$summaryDeletes = (int) ($summary['deletes'] ?? 0);
$summaryOther = max(0, $summaryTotal - $summaryCreates - $summaryUpdates - $summaryDeletes);

$chartSql = "
    SELECT DATE(created_at) AS activity_date, COUNT(*) AS activity_count
    FROM audit_logs
    WHERE created_at >= CURDATE() - INTERVAL 6 DAY
      AND created_at < CURDATE() + INTERVAL 1 DAY
    GROUP BY DATE(created_at)
    ORDER BY activity_date
";
$chartRows = $pdo->query($chartSql)->fetchAll(PDO::FETCH_ASSOC) ?: [];

$chartMap = [];
foreach ($chartRows as $chartRow) {
    $chartMap[$chartRow['activity_date']] = (int) $chartRow['activity_count'];
}

$chartLabels = [];
$chartValues = [];
for ($i = 6; $i >= 0; $i--) {
    $date = new DateTime();
    $date->modify("-{$i} days");
    $key = $date->format('Y-m-d');
    $chartLabels[] = $date->format('D');
    $chartValues[] = $chartMap[$key] ?? 0;
}

$exportParams = $_GET;
unset($exportParams['page']);
$exportParams['export'] = 'csv';
$exportUrl = '?' . http_build_query($exportParams);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#081a30">

    <title>Audit Center | HPMRMS</title>

    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://unpkg.com/lucide@latest"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
        rel="stylesheet">

    <style>
        * {
            font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', sans-serif);
        }

        body {
            background: var(--hpm-bg, #f3f6f9);
            color: var(--hpm-text, #0f172a);
            margin: 0;
        }

        .audit-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            transition: margin-left .25s ease;
        }

        @media (max-width: 768px) {
            .audit-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .page-wrap {
            max-width: 1500px;
        }

        .hero {
            background: linear-gradient(120deg, #071b35 0%, #104563 60%, #0f766e 145%);
            border-radius: 22px;
            position: relative;
            overflow: hidden;
            box-shadow: 0 16px 38px rgba(7, 27, 53, .13);
        }

        .hero:after {
            content: "";
            position: absolute;
            width: 260px;
            height: 260px;
            right: -90px;
            top: -120px;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, .12);
            pointer-events: none;
        }

        .panel {
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 18px;
            box-shadow: 0 4px 15px rgba(15, 23, 42, .03);
        }

        .stat-card {
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 16px;
            padding: 20px;
            transition: .2s ease;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 25px rgba(15, 23, 42, .07);
        }

        .stat-icon {
            width: 44px;
            height: 44px;
            display: grid;
            place-items: center;
            border-radius: 13px;
            font-size: 19px;
            font-weight: 700;
        }

        .field {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 9px;
            background: #fff;
            color: #334155;
            font-size: 12px;
            outline: none;
            transition: .2s;
        }

        .field:focus {
            border-color: #0f766e;
            box-shadow: 0 0 0 3px rgba(15, 118, 110, .12);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 10px 15px;
            border-radius: 9px;
            font-size: 12px;
            font-weight: 700;
            transition: .2s;
            white-space: nowrap;
        }

        .btn-primary {
            background: #0f766e;
            color: #fff;
        }

        .btn-primary:hover {
            background: #115e59;
        }

        .btn-white {
            background: #fff;
            color: #334155;
            border: 1px solid #e2e8f0;
        }

        .btn-white:hover {
            background: #f8fafc;
        }

        .action-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border: 1px solid;
            border-radius: 7px;
            padding: 5px 9px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .03em;
        }

        .action-create {
            color: #047857;
            background: #ecfdf5;
            border-color: #a7f3d0;
        }

        .action-update {
            color: #1d4ed8;
            background: #eff6ff;
            border-color: #bfdbfe;
        }

        .action-delete {
            color: #be123c;
            background: #fff1f2;
            border-color: #fecdd3;
        }

        .action-auth {
            color: #6d28d9;
            background: #f5f3ff;
            border-color: #ddd6fe;
        }

        .action-security {
            color: #b45309;
            background: #fffbeb;
            border-color: #fde68a;
        }

        .action-default {
            color: #475569;
            background: #f8fafc;
            border-color: #e2e8f0;
        }

        .audit-row {
            transition: background .15s ease;
        }

        .audit-row:hover {
            background: #f8fafc;
        }

        .json-box {
            max-height: 280px;
            overflow: auto;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
            font-family: Consolas, monospace;
        }

        details summary {
            cursor: pointer;
            list-style: none;
        }

        details summary::-webkit-details-marker {
            display: none;
        }

        .pagination-link {
            min-width: 34px;
            height: 34px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 0 10px;
            font-size: 11px;
            font-weight: 700;
            color: #475569;
            background: #fff;
        }

        .pagination-link:hover {
            background: #f1f5f9;
        }

        .pagination-active {
            background: #0f766e;
            color: #fff;
            border-color: #0f766e;
        }

        @media (max-width: 640px) {
            .hero {
                border-radius: 16px;
            }
        }

        @media print {
            .audit-main {
                margin-left: 0 !important;
                padding-top: 0 !important;
            }

            .no-print,
            details[open] > div {
                position: static !important;
                box-shadow: none !important;
            }

            .panel,
            .stat-card,
            .hero {
                box-shadow: none !important;
            }
        }
    </style>
</head>

<body>
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="audit-main">
        <div class="page-wrap mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-8">

            <header class="hero text-white p-6 sm:p-8 mb-7">
                <div class="relative z-10">
                    <div class="flex flex-wrap items-center gap-2 text-xs text-slate-300 mb-5">
                        <a href="index.php" class="hover:text-white">Dashboard</a>
                        <span>/</span>
                        <span class="text-teal-300">Security &amp; Audit</span>
                    </div>

                    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-5">
                        <div>
                            <div
                                class="inline-flex items-center gap-2 bg-white/10 border border-white/10 rounded-full px-3 py-1.5 text-[10px] font-bold tracking-wider uppercase mb-4">
                                <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                System accountability
                            </div>

                            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight">
                                Audit &amp; Activity Center
                            </h1>

                            <p class="text-sm text-slate-300 mt-2 max-w-xl leading-relaxed">
                                Monitor system activity, review user operations and inspect changes across hospital
                                records.
                            </p>
                        </div>

                        <div class="flex flex-wrap gap-2 no-print">
                            <a href="index.php"
                                class="btn bg-white/10 border border-white/20 text-white hover:bg-white/20">
                                &larr; Dashboard
                            </a>
                            <a href="<?= audit_escape($exportUrl) ?>"
                                class="btn bg-teal-500 text-white hover:bg-teal-400">
                                &darr; Export CSV
                            </a>
                        </div>
                    </div>

                    <div
                        class="flex flex-wrap gap-x-6 gap-y-2 mt-7 pt-5 border-t border-white/10 text-xs text-slate-300">
                        <span><span class="text-slate-400">Records:</span> <strong
                            class="text-white"><?= number_format($summaryTotal) ?></strong></span>
                        <span><span class="text-slate-400">Today:</span> <strong
                            class="text-white"><?= number_format($summaryToday) ?></strong></span>
                        <span><span class="text-slate-400">Chart:</span> <strong class="text-white">Last 7
                            days</strong></span>
                    </div>
                </div>
            </header>

            <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div>
                            <p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Total audit
                                events</p>
                            <h2
                                class="text-2xl font-extrabold text-slate-900 mt-2"><?= number_format($summaryTotal) ?></h2>
                        </div>
                        <div class="stat-icon bg-blue-50 text-blue-700">&#9780;</div>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-4">All recorded system events</p>
                </article>

                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div>
                            <p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Today's
                                activity</p>
                            <h2
                                class="text-2xl font-extrabold text-teal-700 mt-2"><?= number_format($summaryToday) ?></h2>
                        </div>
                        <div class="stat-icon bg-teal-50 text-teal-700">&#9719;</div>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-4">Events recorded today</p>
                </article>

                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div>
                            <p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Created records</p>
                            <h2
                                class="text-2xl font-extrabold text-emerald-700 mt-2"><?= number_format($summaryCreates) ?></h2>
                        </div>
                        <div class="stat-icon bg-emerald-50 text-emerald-700">+</div>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-4">Create and insert operations</p>
                </article>

                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div>
                            <p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Modified
                                records</p>
                            <h2
                                class="text-2xl font-extrabold text-amber-700 mt-2"><?= number_format($summaryUpdates + $summaryDeletes) ?></h2>
                        </div>
                        <div class="stat-icon bg-amber-50 text-amber-700">&#8635;</div>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-4">
                        <?= number_format($summaryUpdates) ?> updates &middot;
                        <?= number_format($summaryDeletes) ?> deletes
                    </p>
                </article>
            </section>

            <section class="grid grid-cols-1 xl:grid-cols-3 gap-5 mb-6">
                <div class="panel xl:col-span-2 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
                        <div>
                            <h2 class="font-extrabold text-slate-800 text-sm">Activity overview</h2>
                            <p class="text-xs text-slate-400 mt-1">Daily audit events over the last seven days</p>
                        </div>
                        <span class="rounded-lg bg-teal-50 text-teal-700 px-3 py-1.5 text-[10px] font-bold">7-DAY
                            REPORT</span>
                    </div>
                    <div class="relative h-64">
                        <canvas id="activityChart" aria-label="Daily audit activity chart" role="img"></canvas>
                    </div>
                </div>

                <div class="panel p-5 sm:p-6">
                    <div class="mb-5">
                        <h2 class="font-extrabold text-slate-800 text-sm">Activity distribution</h2>
                        <p class="text-xs text-slate-400 mt-1">Recorded operation categories</p>
                    </div>
                    <div class="flex items-center justify-center relative h-48">
                        <canvas id="distributionChart" aria-label="Audit operation distribution chart"
                            role="img"></canvas>
                    </div>
                    <div class="grid grid-cols-2 gap-3 mt-5 text-xs">
                        <div class="flex items-center gap-2"><span
                            class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span><span
                                class="text-slate-500">Create</span><strong
                                    class="ml-auto text-slate-700"><?= number_format($summaryCreates) ?></strong></div>
                        <div class="flex items-center gap-2"><span
                            class="w-2.5 h-2.5 rounded-full bg-blue-500"></span><span
                                class="text-slate-500">Update</span><strong
                                    class="ml-auto text-slate-700"><?= number_format($summaryUpdates) ?></strong></div>
                        <div class="flex items-center gap-2"><span
                            class="w-2.5 h-2.5 rounded-full bg-rose-500"></span><span
                                class="text-slate-500">Delete</span><strong
                                    class="ml-auto text-slate-700"><?= number_format($summaryDeletes) ?></strong></div>
                        <div class="flex items-center gap-2"><span
                            class="w-2.5 h-2.5 rounded-full bg-slate-400"></span><span
                                class="text-slate-500">Other</span><strong
                                    class="ml-auto text-slate-700"><?= number_format($summaryOther) ?></strong></div>
                    </div>
                </div>
            </section>

            <section class="panel p-5 sm:p-6 mb-6 no-print">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-5">
                    <div>
                        <h2 class="font-extrabold text-slate-800 text-sm">Advanced activity filters</h2>
                        <p class="text-xs text-slate-400 mt-1">Search and filter the audit history.</p>
                    </div>
                    <span class="text-xs text-slate-500"><strong
                        class="text-slate-800"><?= number_format($total) ?></strong> matching records</span>
                </div>

                <form method="get" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div>
                        <label for="filter_action_type" class="block text-[11px] font-bold text-slate-600 mb-2">ACTION
                            TYPE</label>
                        <select id="filter_action_type" name="action_type" class="field">
                            <option value="">All actions</option>
                            <?php foreach ($actions as $action): ?>
                                <option value="<?= audit_escape($action) ?>"
                                <?= $actionFilter === strtoupper((string) $action) ? 'selected' : '' ?>>
                                <?= audit_escape($action) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="filter_table_name" class="block text-[11px] font-bold text-slate-600 mb-2">DATABASE
                            TABLE</label>
                        <select id="filter_table_name" name="table_name" class="field">
                            <option value="">All tables</option>
                            <?php foreach ($tables as $table): ?>
                                <option value="<?= audit_escape($table) ?>"
                                <?= $tableFilter === (string) $table ? 'selected' : '' ?>>
                                <?= audit_escape($table) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="filter_user_id" class="block text-[11px] font-bold text-slate-600 mb-2">USER
                            ID</label>
                        <input id="filter_user_id" type="number" name="user_id" min="1" class="field"
                            placeholder="Search by user ID" value="<?= $userFilter ?? '' ?>">
                    </div>

                    <div>
                        <label for="filter_q" class="block text-[11px] font-bold text-slate-600 mb-2">KEYWORD
                            SEARCH</label>
                        <input id="filter_q" type="search" name="q" class="field" placeholder="Username, IP, record..."
                            value="<?= audit_escape($search) ?>">
                    </div>

                    <div>
                        <label for="filter_date_from" class="block text-[11px] font-bold text-slate-600 mb-2">DATE
                            FROM</label>
                        <input id="filter_date_from" type="date" name="date_from" class="field"
                            value="<?= audit_escape($dateFrom) ?>">
                    </div>

                    <div>
                        <label for="filter_date_to" class="block text-[11px] font-bold text-slate-600 mb-2">DATE
                            TO</label>
                        <input id="filter_date_to" type="date" name="date_to" class="field"
                            value="<?= audit_escape($dateTo) ?>">
                    </div>

                    <div>
                        <label for="filter_per" class="block text-[11px] font-bold text-slate-600 mb-2">ROWS PER
                            PAGE</label>
                        <select id="filter_per" name="per" class="field">
                            <?php foreach ([10, 25, 50, 100] as $size): ?>
                                <option value="<?= $size ?>"
                                <?= $per === $size ? 'selected' : '' ?>><?= $size ?> records</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="flex items-end gap-2">
                        <button type="submit" class="btn btn-primary flex-1">Apply filters</button>
                        <a href="audit-logs.php" class="btn btn-white">Reset</a>
                    </div>
                </form>
            </section>

            <section class="panel overflow-hidden">
                <div
                    class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 p-5 sm:px-6 border-b border-slate-100">
                    <div>
                        <h2 class="text-sm font-extrabold text-slate-800">Audit activity history</h2>
                        <p class="text-xs text-slate-400 mt-1">Detailed record of system operations</p>
                    </div>
                    <div class="flex items-center gap-2 text-xs text-slate-500">
                        <span class="w-2 h-2 rounded-full bg-emerald-500"></span> Latest events first
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[900px] text-left">
                        <thead class="bg-slate-50 border-b border-slate-100">
                            <tr class="text-[10px] uppercase tracking-wider text-slate-400">
                                <th class="px-5 py-4 font-extrabold">Activity time</th>
                                <th class="px-5 py-4 font-extrabold">Performed by</th>
                                <th class="px-5 py-4 font-extrabold">Operation</th>
                                <th class="px-5 py-4 font-extrabold">Target record</th>
                                <th class="px-5 py-4 font-extrabold">IP address</th>
                                <th class="px-5 py-4 font-extrabold">Details</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $action = (string) ($row['action_type'] ?? '');
                                $username = $row['username'] ?? null;
                                $displayUser = ($username !== null && $username !== '')
                                    ? $username
                                    : ($row['user_id'] !== null ? '#' . $row['user_id'] : 'System');
                                $oldValues = $row['old_values_json'] ?? null;
                                $newValues = $row['new_values_json'] ?? null;
                                $hasDetails = ($oldValues !== null && $oldValues !== '') || ($newValues !== null && $newValues !== '');
                                ?>
                                <tr class="audit-row">
                                    <td class="px-5 py-4 whitespace-nowrap">
                                        <div
                                            class="text-xs font-bold text-slate-700"><?= audit_escape($row['created_at'] ?? '') ?></div>
                                        <div class="text-[10px] text-slate-400 mt-1">Event #<?= (int) $row['id'] ?></div>
                                    </td>
                                    <td class="px-5 py-4">
                                        <div class="flex items-center gap-3">
                                            <div
                                                class="w-9 h-9 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center text-xs font-extrabold">
                                <?= audit_escape(strtoupper(substr((string) $displayUser, 0, 1))) ?>
                                            </div>
                                            <div>
                                                <div
                                                    class="text-xs font-bold text-slate-700"><?= audit_escape($displayUser) ?></div>
                                                <div
                                                    class="text-[10px] text-slate-400 mt-1"><?= audit_escape($row['role'] ?? 'System') ?></div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-5 py-4 whitespace-nowrap">
                                        <span
                                            class="action-badge <?= audit_action_class($action) ?>"><?= audit_escape($action) ?></span>
                                    </td>
                                    <td class="px-5 py-4">
                                        <div
                                            class="text-xs font-bold text-slate-700"><?= audit_escape($row['table_name'] ?? '') ?></div>
                                        <div class="text-[10px] text-slate-400 mt-1">Record:
                                <?= audit_escape($row['record_id'] ?? '—') ?></div>
                                    </td>
                                    <td class="px-5 py-4 whitespace-nowrap">
                                        <span
                                            class="text-[11px] font-mono text-slate-500"><?= audit_escape($row['ip_address'] ?? '—') ?></span>
                                    </td>
                                    <td class="px-5 py-4 relative">
                                <?php if ($hasDetails): ?>
                                    <details class="group">
                                        <summary class="text-xs font-bold text-teal-700 hover:text-teal-900">
                                            <span class="group-open:hidden">+ Inspect changes</span>
                                            <span class="hidden group-open:inline">&minus; Close details</span>
                                        </summary>
                                        <div
                                            class="absolute z-20 mt-3 right-2 left-2 sm:left-auto sm:right-4 sm:w-[560px] bg-white border border-slate-200 rounded-xl shadow-2xl p-4">
                                            <div class="flex items-center justify-between mb-4">
                                                <h3 class="font-extrabold text-slate-800 text-xs">Record change
                                                    details</h3>
                                                <span class="text-[10px] text-slate-400">#<?= (int) $row['id'] ?></span>
                                            </div>
                                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                <div class="border border-rose-100 rounded-lg overflow-hidden">
                                                    <div
                                                        class="px-3 py-2 bg-rose-50 text-rose-700 text-[10px] font-extrabold">OLD
                                                        VALUES</div>
                                                    <pre
                                                        class="json-box p-3 text-[10px] text-slate-700"><?= audit_escape(audit_pretty_json($oldValues !== null ? (string) $oldValues : null) ?: 'No previous values') ?></pre>
                                                </div>
                                                <div class="border border-emerald-100 rounded-lg overflow-hidden">
                                                    <div
                                                        class="px-3 py-2 bg-emerald-50 text-emerald-700 text-[10px] font-extrabold">NEW
                                                        VALUES</div>
                                                    <pre
                                                        class="json-box p-3 text-[10px] text-slate-700"><?= audit_escape(audit_pretty_json($newValues !== null ? (string) $newValues : null) ?: 'No new values') ?></pre>
                                                </div>
                                            </div>
                                        </div>
                                    </details>
                                <?php else: ?>
                                    <span class="text-xs text-slate-300">No details</span>
                                <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$rows): ?>
                                <tr>
                                    <td colspan="6" class="px-6 py-16 text-center">
                                        <h3 class="text-sm font-extrabold text-slate-700">No audit records found</h3>
                                        <p class="text-xs text-slate-400 mt-2">No records match the selected filters.</p>
                                        <a href="audit-logs.php"
                                            class="inline-block text-xs font-bold text-teal-700 mt-4 hover:underline">Clear
                                            all filters</a>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div
                    class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 px-5 sm:px-6 py-4 border-t border-slate-100 no-print">
                    <p class="text-[11px] text-slate-500">
                        <?php if ($total > 0): ?>
                            Showing <strong><?= number_format($offset + 1) ?></strong> &ndash;
                            <strong><?= number_format(min($offset + count($rows), $total)) ?></strong> of
                            <strong><?= number_format($total) ?></strong> records
                        <?php else: ?>
                            No records to display
                        <?php endif; ?>
                    </p>

                    <?php if ($pages > 1): ?>
                        <nav aria-label="Audit log pages" class="flex flex-wrap gap-1">
                        <?php if ($page > 1): ?>
                            <a class="pagination-link" href="<?= audit_escape(audit_page_url($page - 1)) ?>"
                                aria-label="Previous page">&larr;</a>
                        <?php endif; ?>
                        <?php for ($number = max(1, $page - 2); $number <= min($pages, $page + 2); $number++): ?>
                            <a class="pagination-link <?= $number === $page ? 'pagination-active' : '' ?>"
                                href="<?= audit_escape(audit_page_url($number)) ?>"
                            <?= $number === $page ? 'aria-current="page"' : '' ?>><?= $number ?></a>
                        <?php endfor; ?>
                        <?php if ($page < $pages): ?>
                            <a class="pagination-link" href="<?= audit_escape(audit_page_url($page + 1)) ?>"
                                aria-label="Next page">&rarr;</a>
                        <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            </section>

            <footer class="text-center text-[11px] text-slate-400 py-7">
                HPMRMS &middot; Hospital Patient and Medical Record Management System &middot; Audit &amp;
                Accountability
            </footer>
        </div>
    </main>

    <script>
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }

        const chartLabels = <?= json_encode($chartLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const chartValues = <?= json_encode($chartValues, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
        const createCount = <?= $summaryCreates ?>;
        const updateCount = <?= $summaryUpdates ?>;
        const deleteCount = <?= $summaryDeletes ?>;
        const otherCount = <?= $summaryOther ?>;

        if (typeof Chart !== 'undefined') {
            Chart.defaults.font.family = 'DM Sans, Inter, sans-serif';
            Chart.defaults.color = '#94a3b8';

            const activityCanvas = document.getElementById('activityChart');
            if (activityCanvas) {
                new Chart(activityCanvas, {
                    type: 'line',
                    data: {
                        labels: chartLabels,
                        datasets: [{
                            label: 'Audit events',
                            data: chartValues,
                            borderColor: '#0f9b8e',
                            backgroundColor: 'rgba(15,155,142,.10)',
                            fill: true,
                            tension: .38,
                            borderWidth: 3,
                            pointRadius: 4,
                            pointHoverRadius: 6,
                            pointBackgroundColor: '#0f9b8e',
                            pointBorderColor: '#ffffff',
                            pointBorderWidth: 2
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: { intersect: false, mode: 'index' },
                        plugins: { legend: { display: false }, tooltip: { backgroundColor: '#14243d', padding: 12, displayColors: false } },
                        scales: {
                            x: { grid: { display: false }, border: { display: false } },
                            y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#edf1f6' }, border: { display: false, dash: [4, 4] } }
                        }
                    }
                });
            }

            const distributionCanvas = document.getElementById('distributionChart');
            if (distributionCanvas) {
                new Chart(distributionCanvas, {
                    type: 'doughnut',
                    data: {
                        labels: ['Create', 'Update', 'Delete', 'Other'],
                        datasets: [{
                            data: [createCount, updateCount, deleteCount, otherCount],
                            backgroundColor: ['#10b981', '#3b82f6', '#f43f5e', '#94a3b8'],
                            borderWidth: 0,
                            hoverOffset: 5
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        cutout: '76%',
                        plugins: { legend: { display: false }, tooltip: { backgroundColor: '#14243d', padding: 10 } }
                    }
                });
            }
        }
    </script>
</body>

</html>