<?php
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

$imgRoles = ['ADMIN', 'DOCTOR', 'LAB', 'NURSE', 'MRO'];
require_roles($imgRoles, false);

$pdo = db();
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS imaging_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        doctor_id INT NULL,
        imaging_type VARCHAR(40) NOT NULL DEFAULT \'X-ray\',
        body_part VARCHAR(120) NOT NULL,
        clinical_notes TEXT NULL,
        status VARCHAR(30) NOT NULL DEFAULT \'PENDING\',
        report_findings TEXT NULL,
        ordered_by INT NULL,
        reported_by INT NULL,
        ordered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reported_at DATETIME NULL,
        INDEX idx_patient_id (patient_id),
        INDEX idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$roleNorm = current_role();
$userId = current_user_id();

$canOrder = in_array($roleNorm, ['ADMIN', 'DOCTOR'], true);
$canReport = in_array($roleNorm, ['ADMIN', 'LAB', 'DOCTOR'], true);

$patients = function_exists('patients_options') ? patients_options() : [];
$doctors = function_exists('doctors_options') ? doctors_options() : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('verify_csrf_or_die')) {
        verify_csrf_or_die();
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create_order') {
        if (!$canOrder) {
            http_response_code(403);
            exit('Forbidden');
        }

        $patientId = (int) ($_POST['patient_id'] ?? 0);
        $doctorId = (int) ($_POST['doctor_id'] ?? 0);
        $imagingType = trim((string) ($_POST['imaging_type'] ?? 'X-ray'));
        $bodyPart = trim((string) ($_POST['body_part'] ?? ''));
        $notes = trim((string) ($_POST['clinical_notes'] ?? ''));

        if ($patientId <= 0 || $bodyPart === '') {
            if (function_exists('flash_add')) {
                flash_add('error', 'Please select a patient and enter the body part/region.');
            }
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO imaging_orders
                    (patient_id, doctor_id, imaging_type, body_part, clinical_notes, status, ordered_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $patientId,
                $doctorId > 0 ? $doctorId : null,
                $imagingType !== '' ? $imagingType : 'X-ray',
                $bodyPart,
                $notes !== '' ? $notes : null,
                'PENDING',
                $userId,
            ]);
            $orderId = (int) $pdo->lastInsertId();

            if (function_exists('audit_log')) {
                audit_log($pdo, 'IMAGING_ORDER_CREATE', 'imaging_orders', (string) $orderId, null, [
                    'patient_id' => $patientId,
                    'imaging_type' => $imagingType,
                    'body_part' => $bodyPart,
                ]);
            }

            if (function_exists('flash_add')) {
                flash_add('success', 'Imaging order submitted.');
            }
        }

        $target = './imaging-orders.php';
        if (function_exists('redirect')) {
            redirect($target);
        } else {
            header('Location: ' . $target);
        }
        exit;
    }

    if ($action === 'update_report') {
        if (!$canReport) {
            http_response_code(403);
            exit('Forbidden');
        }

        $orderId = (int) ($_POST['order_id'] ?? 0);
        $status = strtoupper(trim((string) ($_POST['status'] ?? 'IN_PROGRESS')));
        $allowedStatus = ['PENDING', 'IN_PROGRESS', 'COMPLETED'];
        if (!in_array($status, $allowedStatus, true)) {
            $status = 'IN_PROGRESS';
        }
        $findings = trim((string) ($_POST['report_findings'] ?? ''));

        $chk = $pdo->prepare('SELECT * FROM imaging_orders WHERE id = ? LIMIT 1');
        $chk->execute([$orderId]);
        $oldOrder = $chk->fetch(PDO::FETCH_ASSOC);

        if ($oldOrder) {
            $reportedAt = ($status === 'COMPLETED') ? date('Y-m-d H:i:s') : $oldOrder['reported_at'];
            $upd = $pdo->prepare(
                'UPDATE imaging_orders
                 SET status = ?, report_findings = ?, reported_by = ?, reported_at = ?
                 WHERE id = ?'
            );
            $upd->execute([
                $status,
                $findings !== '' ? $findings : null,
                $userId,
                $reportedAt,
                $orderId,
            ]);

            if (function_exists('audit_log')) {
                audit_log($pdo, 'IMAGING_REPORT_UPDATE', 'imaging_orders', (string) $orderId, $oldOrder, [
                    'status' => $status,
                    'report_findings' => $findings,
                ]);
            }

            if (function_exists('flash_add')) {
                flash_add('success', 'Imaging report updated.');
            }
        }

        $target = './imaging-orders.php';
        if (function_exists('redirect')) {
            redirect($target);
        } else {
            header('Location: ' . $target);
        }
        exit;
    }
}

$filterStatus = strtoupper(trim((string) ($_GET['status'] ?? '')));
$sql = 'SELECT io.*, p.first_name AS pf, p.last_name AS pl,
               d.first_name AS df, d.last_name AS dl,
               u.username AS ordered_by_name
        FROM imaging_orders io
        LEFT JOIN patients p ON p.id = io.patient_id
        LEFT JOIN doctors d ON d.id = io.doctor_id
        LEFT JOIN users u ON u.id = io.ordered_by';
$params = [];
if (in_array($filterStatus, ['PENDING', 'IN_PROGRESS', 'COMPLETED'], true)) {
    $sql .= ' WHERE io.status = ?';
    $params[] = $filterStatus;
}
$sql .= ' ORDER BY io.ordered_at DESC, io.id DESC LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
$csrf = function_exists('csrf_token') ? (string) csrf_token() : '';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Imaging Orders &amp; Reports</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50 text-slate-800">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="md:ml-64 max-w-6xl mx-auto p-6 space-y-6">
        <div class="flex items-center justify-between">
            <div>
                <a class="text-blue-600 hover:underline text-sm" href="index.php">&larr; Back to Dashboard</a>
                <h1 class="text-2xl font-bold text-slate-900 mt-1">Imaging Orders &amp; Reports</h1>
            </div>
        </div>

        <?php if (function_exists('render_flash')) {
            render_flash();
        } ?>

        <?php if ($canOrder): ?>
            <form method="post" class="bg-white border rounded-lg p-5 grid sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
                <input type="hidden" name="action" value="create_order">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

                <label class="block text-sm">
                    Patient
                    <select name="patient_id" required class="mt-1 w-full border rounded px-3 py-2 text-sm">
                        <option value="">-- Select --</option>
                        <?php foreach ($patients as $pt): ?>
                            <option value="<?= (int) $pt['id'] ?>">
                                <?= htmlspecialchars($pt['first_name'] . ' ' . $pt['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="block text-sm">
                    Doctor
                    <select name="doctor_id" class="mt-1 w-full border rounded px-3 py-2 text-sm">
                        <option value="">-- None --</option>
                        <?php foreach ($doctors as $doc): ?>
                            <option value="<?= (int) $doc['id'] ?>">
                                <?= htmlspecialchars($doc['first_name'] . ' ' . $doc['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="block text-sm">
                    Imaging Type
                    <select name="imaging_type" class="mt-1 w-full border rounded px-3 py-2 text-sm">
                        <option value="X-ray">X-ray</option>
                        <option value="Ultrasound">Ultrasound</option>
                        <option value="CT Scan">CT Scan</option>
                        <option value="MRI">MRI</option>
                    </select>
                </label>

                <label class="block text-sm">
                    Body Part / Region
                    <input type="text" name="body_part" required placeholder="e.g. Chest PA, Abdomen"
                        class="mt-1 w-full border rounded px-3 py-2 text-sm">
                </label>

                <label class="block text-sm sm:col-span-2 lg:col-span-4">
                    Clinical Notes / Indication
                    <input type="text" name="clinical_notes" placeholder="e.g. Persistent cough, rule out effusion"
                        class="mt-1 w-full border rounded px-3 py-2 text-sm">
                </label>

                <div class="sm:col-span-2 lg:col-span-4">
                    <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                        Request Imaging
                    </button>
                </div>
            </form>
        <?php endif; ?>

        <form method="get" class="bg-white border rounded-lg p-4 flex flex-wrap gap-3 items-end">
            <label class="block text-sm">
                Status Filter
                <select name="status" class="mt-1 border rounded px-3 py-2 text-sm">
                    <option value="">All Statuses</option>
                    <option value="PENDING" <?= $filterStatus === 'PENDING' ? 'selected' : '' ?>>PENDING</option>
                    <option value="IN_PROGRESS" <?= $filterStatus === 'IN_PROGRESS' ? 'selected' : '' ?>>IN_PROGRESS
                    </option>
                    <option value="COMPLETED" <?= $filterStatus === 'COMPLETED' ? 'selected' : '' ?>>COMPLETED</option>
                </select>
            </label>
            <button class="rounded bg-slate-800 text-white px-4 py-2 text-sm hover:bg-slate-900">Filter</button>
        </form>

        <div class="space-y-3">
            <?php foreach ($orders as $o): ?>
                <div class="bg-white border rounded-lg p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <div class="font-semibold text-slate-900">
                                #
                                <?= (int) $o['id'] ?> —
                                <?= htmlspecialchars((string) $o['imaging_type']) ?> (
                                <?= htmlspecialchars((string) $o['body_part']) ?>)
                            </div>
                            <div class="text-xs text-slate-500">
                                Patient:
                                <?= htmlspecialchars(trim(($o['pf'] ?? '') . ' ' . ($o['pl'] ?? ''))) ?>
                                • Doctor:
                                <?= htmlspecialchars(trim(($o['df'] ?? '') . ' ' . ($o['dl'] ?? '')) ?: 'N/A') ?>
                                • Ordered:
                                <?= htmlspecialchars((string) $o['ordered_at']) ?>
                            </div>
                        </div>
                        <span
                            class="px-2.5 py-1 rounded text-xs font-medium
                            <?= $o['status'] === 'COMPLETED' ? 'bg-emerald-100 text-emerald-800' : ($o['status'] === 'IN_PROGRESS' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700') ?>">
                            <?= htmlspecialchars((string) $o['status']) ?>
                        </span>
                    </div>

                    <?php if (!empty($o['clinical_notes'])): ?>
                        <div class="text-sm text-slate-700">
                            <span class="font-medium">Notes:</span>
                            <?= htmlspecialchars((string) $o['clinical_notes']) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($canReport): ?>
                        <form method="post" class="grid sm:grid-cols-4 gap-2 items-end pt-2 border-t">
                            <input type="hidden" name="action" value="update_report">
                            <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

                            <label class="block text-xs">
                                Status
                                <select name="status" class="mt-1 w-full border rounded px-2 py-1.5 text-sm">
                                    <option value="PENDING" <?= $o['status'] === 'PENDING' ? 'selected' : '' ?>>PENDING</option>
                                    <option value="IN_PROGRESS" <?= $o['status'] === 'IN_PROGRESS' ? 'selected' : '' ?>>IN_PROGRESS
                                    </option>
                                    <option value="COMPLETED" <?= $o['status'] === 'COMPLETED' ? 'selected' : '' ?>>COMPLETED
                                    </option>
                                </select>
                            </label>

                            <label class="block text-xs sm:col-span-2">
                                Radiology / Imaging Report
                                <input type="text" name="report_findings"
                                    value="<?= htmlspecialchars((string) ($o['report_findings'] ?? '')) ?>"
                                    placeholder="Enter findings or impression..."
                                    class="mt-1 w-full border rounded px-2 py-1.5 text-sm">
                            </label>

                            <button type="submit"
                                class="rounded bg-emerald-600 text-white px-3 py-1.5 text-sm hover:bg-emerald-700">
                                Save Report
                            </button>
                        </form>
                    <?php elseif (!empty($o['report_findings'])): ?>
                        <div class="text-sm bg-slate-50 border rounded p-2.5">
                            <span class="font-medium">Report:</span>
                            <?= htmlspecialchars((string) $o['report_findings']) ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <?php if (!$orders): ?>
                <div class="bg-white border rounded-lg p-5 text-sm text-slate-500">No imaging orders found.</div>
            <?php endif; ?>
        </div>
    </main>
</body>

</html>