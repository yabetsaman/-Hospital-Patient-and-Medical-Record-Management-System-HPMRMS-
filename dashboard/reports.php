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

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hpmrms_' . preg_replace('/[^a-z0-9_-]/', '', $reportType) . '_' . $fromDate . '_to_' . $toDate . '.csv"');
    $out = fopen('php://output', 'w');

    if ($reportType === 'patients' && hpm_reports_table_exists($pdo, 'patients')) {
        fputcsv($out, ['ID', 'First Name', 'Last Name', 'Phone', 'DOB']);
        $stmt = $pdo->prepare('SELECT id, first_name, last_name, phone, dob FROM patients ORDER BY id DESC LIMIT 5000');
        $stmt->execute();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [$row['id'], $row['first_name'], $row['last_name'], $row['phone'] ?? '', $row['dob'] ?? '']);
        }
    } elseif ($reportType === 'lab_orders' && hpm_reports_table_exists($pdo, 'lab_orders')) {
        fputcsv($out, ['ID', 'Patient ID', 'Test Name', 'Status', 'Result']);
        $stmt = $pdo->prepare('SELECT id, patient_id, test_name, status, result_text FROM lab_orders ORDER BY id DESC LIMIT 5000');
        $stmt->execute();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, [$row['id'], $row['patient_id'], $row['test_name'], $row['status'], $row['result_text'] ?? '']);
        }
    } else {
        fputcsv($out, ['ID', 'Patient ID', 'Doctor ID', 'Status', 'Date/Time']);
        if (hpm_reports_table_exists($pdo, 'appointments')) {
            $stmt = $pdo->query('SELECT * FROM appointments ORDER BY id DESC LIMIT 5000');
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $dt = $row['appointment_date'] ?? $row['scheduled_at'] ?? $row['created_at'] ?? '';
                fputcsv($out, [
                    $row['id'] ?? '',
                    $row['patient_id'] ?? '',
                    $row['doctor_id'] ?? '',
                    $row['status'] ?? '',
                    $dt,
                ]);
            }
        }
    }

    fclose($out);
    exit;
}

// Summary KPIs
$tablesToCount = ['patients', 'doctors', 'appointments', 'treatments', 'admissions', 'lab_orders', 'audit_logs'];
$counts = [];
foreach ($tablesToCount as $tbl) {
    if (hpm_reports_table_exists($pdo, $tbl)) {
        $counts[$tbl] = (int) $pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
    } else {
        $counts[$tbl] = null;
    }
}

// Appointment status breakdown
$apptStatusRows = [];
if (hpm_reports_table_exists($pdo, 'appointments')) {
    $apptStatusRows = $pdo->query(
        'SELECT COALESCE(status, "UNKNOWN") AS status_label, COUNT(*) AS total
         FROM appointments GROUP BY status_label ORDER BY total DESC'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// Lab status breakdown
$labStatusRows = [];
if (hpm_reports_table_exists($pdo, 'lab_orders')) {
    $labStatusRows = $pdo->query(
        'SELECT COALESCE(status, "UNKNOWN") AS status_label, COUNT(*) AS total
         FROM lab_orders GROUP BY status_label ORDER BY total DESC'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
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
                        <?= htmlspecialchars(str_replace('_', ' ', $tbl)) ?></div>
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
                <h3 class="text-sm font-semibold text-slate-700 mb-3">Appointments by Status</h3>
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
                                    <?= htmlspecialchars((string) $row['status_label']) ?></td>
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
                <h3 class="text-sm font-semibold text-slate-700 mb-3">Lab Orders by Status</h3>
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
                                    <?= htmlspecialchars((string) $row['status_label']) ?></td>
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