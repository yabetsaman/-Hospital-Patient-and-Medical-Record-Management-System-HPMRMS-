<?php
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
         WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function hpm_csv_safe(string $value): string
{
    $trimmed = ltrim($value);
    if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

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

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (function_exists('audit_log')) {
        audit_log($pdo, 'REPORT_EXPORT_CSV', $reportType, null, null, [
            'from' => $fromDate,
            'to' => $toDate,
        ]);
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hpmrms_' . preg_replace('/[^a-z0-9_-]/', '', $reportType) . '_' . $fromDate . '_to_' . $toDate . '.csv"');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");

    if ($reportType === 'patients' && hpm_reports_table_exists($pdo, 'patients')) {
        $hasMrn = hpm_reports_column_exists($pdo, 'patients', 'mrn');
        $hasBirthdate = hpm_reports_column_exists($pdo, 'patients', 'birthdate');
        $hasDob = hpm_reports_column_exists($pdo, 'patients', 'dob');
        $hasStatus = hpm_reports_column_exists($pdo, 'patients', 'record_status');

        $mrnExpr = $hasMrn ? 'mrn' : '"" AS mrn';
        $birthExpr = $hasBirthdate ? 'birthdate' : ($hasDob ? 'dob' : '""');
        $statusExpr = $hasStatus ? 'record_status' : '"ACTIVE"';

        fputcsv($out, ['ID', 'MRN', 'First Name', 'Last Name', 'Phone', 'Birthdate', 'Status']);
        $stmt = $pdo->prepare(
            "SELECT id, {$mrnExpr} AS mrn, first_name, last_name, phone, {$birthExpr} AS birth_val, {$statusExpr} AS status_val
             FROM patients ORDER BY id DESC LIMIT 5000"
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
    } elseif ($reportType === 'lab_orders' && hpm_reports_table_exists($pdo, 'lab_orders')) {
        $idCol = hpm_reports_column_exists($pdo, 'lab_orders', 'order_id') ? 'order_id' : 'id';
        $hasVerifiedBy = hpm_reports_column_exists($pdo, 'lab_orders', 'verified_by');
        $verExpr = $hasVerifiedBy ? 'verified_by' : '""';

        fputcsv($out, ['Order ID', 'Patient ID', 'Test Name', 'Priority', 'Status', 'Verified By', 'Ordered At']);
        $stmt = $pdo->prepare(
            "SELECT {$idCol} AS oid, patient_id, test_name, priority, status, {$verExpr} AS verified_by, ordered_at
             FROM lab_orders
             WHERE ordered_at BETWEEN :from_dt AND :to_dt
             ORDER BY {$idCol} DESC LIMIT 5000"
        );
        $stmt->execute([':from_dt' => $fromDt, ':to_dt' => $toDt]);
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
    } elseif ($reportType === 'audit_logs' && hpm_reports_table_exists($pdo, 'audit_logs')) {
        fputcsv($out, ['ID', 'User ID', 'Action Type', 'Table Name', 'Record ID', 'IP Address', 'Created At']);
        $stmt = $pdo->prepare(
            'SELECT id, user_id, action_type, table_name, record_id, ip_address, created_at
             FROM audit_logs
             WHERE created_at BETWEEN :from_dt AND :to_dt
             ORDER BY id DESC LIMIT 5000'
        );
        $stmt->execute([':from_dt' => $fromDt, ':to_dt' => $toDt]);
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
        fputcsv($out, ['ID', 'Patient ID', 'Doctor ID', 'Status', 'Appointment Date', 'Cancellation Reason']);
        if (hpm_reports_table_exists($pdo, 'appointments')) {
            $hasReason = hpm_reports_column_exists($pdo, 'appointments', 'cancellation_reason');
            $reasonExpr = $hasReason ? 'cancellation_reason' : '""';
            $stmt = $pdo->prepare(
                "SELECT id, patient_id, doctor_id, status, appointment_date, {$reasonExpr} AS reason_val
                 FROM appointments
                 WHERE appointment_date BETWEEN :from_dt AND :to_dt
                 ORDER BY id DESC LIMIT 5000"
            );
            $stmt->execute([':from_dt' => $fromDt, ':to_dt' => $toDt]);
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

// Summary KPIs
$tablesToCount = ['patients', 'doctors', 'appointments', 'treatments', 'admissions', 'lab_orders', 'audit_logs', 'backup_history'];
$counts = [];
foreach ($tablesToCount as $tbl) {
    if (hpm_reports_table_exists($pdo, $tbl)) {
        $counts[$tbl] = (int) $pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
    } else {
        $counts[$tbl] = null;
    }
}

// Appointment status breakdown (date-filtered)
$apptStatusRows = [];
if (hpm_reports_table_exists($pdo, 'appointments')) {
    $stmt = $pdo->prepare(
        'SELECT COALESCE(status, "UNKNOWN") AS status_label, COUNT(*) AS total
         FROM appointments
         WHERE appointment_date BETWEEN :from_dt AND :to_dt
         GROUP BY status_label ORDER BY total DESC'
    );
    $stmt->execute([':from_dt' => $fromDt, ':to_dt' => $toDt]);
    $apptStatusRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// Lab status breakdown (date-filtered)
$labStatusRows = [];
if (hpm_reports_table_exists($pdo, 'lab_orders')) {
    $stmt = $pdo->prepare(
        'SELECT COALESCE(status, "UNKNOWN") AS status_label, COUNT(*) AS total
         FROM lab_orders
         WHERE ordered_at BETWEEN :from_dt AND :to_dt
         GROUP BY status_label ORDER BY total DESC'
    );
    $stmt->execute([':from_dt' => $fromDt, ':to_dt' => $toDt]);
    $labStatusRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports &amp; Analytics</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="md:ml-64 max-w-6xl mx-auto p-6">
        <div class="mb-6 flex items-center justify-between">
            <a class="text-blue-600 hover:underline" href="index.php">&larr; Back</a>
            <span class="text-xs text-slate-500">Role: <?= htmlspecialchars(current_role()) ?></span>
        </div>

        <h2 class="text-xl font-semibold text-slate-800 mb-4">Operational &amp; Compliance Reports</h2>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-6">
            <?php foreach ($counts as $tbl => $cnt): ?>
                <div class="bg-white border rounded p-4">
                    <div class="text-xs uppercase tracking-wide text-slate-500">
                        <?= htmlspecialchars(str_replace('_', ' ', $tbl)) ?>
                    </div>
                    <div class="text-2xl font-semibold text-slate-800 mt-1">
                        <?= $cnt !== null ? (int) $cnt : '<span class="text-sm text-amber-600">N/A</span>' ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <form method="get" class="bg-white border rounded p-4 mb-6 flex flex-wrap gap-3 items-end">
            <label class="text-sm">
                Report Type
                <select name="report" class="block mt-1 border rounded px-3 py-2">
                    <option value="appointments" <?= $reportType === 'appointments' ? 'selected' : '' ?>>Appointments
                    </option>
                    <option value="patients" <?= $reportType === 'patients' ? 'selected' : '' ?>>Patients</option>
                    <option value="lab_orders" <?= $reportType === 'lab_orders' ? 'selected' : '' ?>>Lab Orders</option>
                    <option value="audit_logs" <?= $reportType === 'audit_logs' ? 'selected' : '' ?>>Audit Logs</option>
                </select>
            </label>

            <label class="text-sm">
                From
                <input type="date" name="from" value="<?= htmlspecialchars($fromDate) ?>"
                    class="block mt-1 border rounded px-3 py-2">
            </label>

            <label class="text-sm">
                To
                <input type="date" name="to" value="<?= htmlspecialchars($toDate) ?>"
                    class="block mt-1 border rounded px-3 py-2">
            </label>

            <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                Update View
            </button>

            <a href="?<?= http_build_query(['report' => $reportType, 'from' => $fromDate, 'to' => $toDate, 'export' => 'csv']) ?>"
                class="rounded bg-emerald-600 text-white px-4 py-2 text-sm hover:bg-emerald-700">
                Export CSV
            </a>
        </form>

        <div class="grid md:grid-cols-2 gap-6">
            <div class="bg-white border rounded p-4">
                <h3 class="text-sm font-semibold text-slate-700 mb-3">Appointments by Status
                    (<?= htmlspecialchars($fromDate) ?> &ndash; <?= htmlspecialchars($toDate) ?>)</h3>
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th class="text-left px-3 py-2">Status</th>
                            <th class="text-right px-3 py-2">Count</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($apptStatusRows as $row): ?>
                            <tr>
                                <td class="px-3 py-2 font-mono text-xs">
                                    <?= htmlspecialchars((string) $row['status_label']) ?>
                                </td>
                                <td class="px-3 py-2 text-right font-semibold"><?= (int) $row['total'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$apptStatusRows): ?>
                            <tr>
                                <td class="px-3 py-2 text-slate-500" colspan="2">No data</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="bg-white border rounded p-4">
                <h3 class="text-sm font-semibold text-slate-700 mb-3">Lab Orders by Status
                    (<?= htmlspecialchars($fromDate) ?> &ndash; <?= htmlspecialchars($toDate) ?>)</h3>
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th class="text-left px-3 py-2">Status</th>
                            <th class="text-right px-3 py-2">Count</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($labStatusRows as $row): ?>
                            <tr>
                                <td class="px-3 py-2 font-mono text-xs">
                                    <?= htmlspecialchars((string) $row['status_label']) ?>
                                </td>
                                <td class="px-3 py-2 text-right font-semibold"><?= (int) $row['total'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$labStatusRows): ?>
                            <tr>
                                <td class="px-3 py-2 text-slate-500" colspan="2">No data</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>
</body>

</html>