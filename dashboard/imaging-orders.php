<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

$imgRoles = ['ADMIN', 'DOCTOR', 'LAB', 'NURSE', 'MRO'];
require_roles($imgRoles, false);

$pdo = db();
$role = current_role();
$userId = (int) current_user_id();
$user = current_user();

function hpm_img_e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hpm_img_redirect(): never
{
    if (function_exists('redirect')) {
        redirect('./imaging-orders.php');
    }
    header('Location: ./imaging-orders.php');
    exit;
}

function hpm_img_flash(string $type, string $message): void
{
    if (function_exists('flash_add')) {
        flash_add($type, $message);
    }
}

function hpm_img_audit(PDO $pdo, string $action, int $orderId, mixed $oldData, array $newData): void
{
    if (function_exists('audit_log')) {
        audit_log($pdo, $action, 'imaging_orders', (string) $orderId, $oldData, $newData);
    }
}

$canOrder = in_array($role, ['ADMIN', 'DOCTOR'], true);
$canReportGlobally = in_array($role, ['ADMIN', 'LAB'], true);
$isDoctor = $role === 'DOCTOR';
$linkedDoctorId = (int) ($user['linked_doctor_id'] ?? 0);

if ($isDoctor && $linkedDoctorId <= 0) {
    http_response_code(403);
    exit('Your account is not linked to a doctor profile. Please contact the administrator.');
}

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS imaging_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        doctor_id INT NULL,
        imaging_type VARCHAR(40) NOT NULL DEFAULT 'X-ray',
        body_part VARCHAR(120) NOT NULL,
        clinical_notes TEXT NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'PENDING',
        report_findings TEXT NULL,
        ordered_by INT NULL,
        reported_by INT NULL,
        ordered_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reported_at DATETIME NULL,
        INDEX idx_patient_id (patient_id),
        INDEX idx_doctor_id (doctor_id),
        INDEX idx_status (status),
        INDEX idx_ordered_at (ordered_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);

$allowedTypes = ['X-ray', 'Ultrasound', 'CT Scan', 'MRI'];
$allowedStatuses = ['PENDING', 'IN_PROGRESS', 'COMPLETED'];

$patients = function_exists('patients_options') ? patients_options() : [];
$doctors = function_exists('doctors_options') ? doctors_options() : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_die();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_order') {
            if (!$canOrder) {
                http_response_code(403);
                exit('You are not authorized to create imaging orders.');
            }

            $patientId = (int) ($_POST['patient_id'] ?? 0);
            $doctorId = (int) ($_POST['doctor_id'] ?? 0);
            $imagingType = trim((string) ($_POST['imaging_type'] ?? 'X-ray'));
            $bodyPart = trim((string) ($_POST['body_part'] ?? ''));
            $notes = trim((string) ($_POST['clinical_notes'] ?? ''));

            if ($isDoctor) {
                $doctorId = $linkedDoctorId;
            }

            if ($patientId <= 0 || $bodyPart === '') {
                throw new InvalidArgumentException('Please select a patient and enter the body part or region.');
            }
            if (!in_array($imagingType, $allowedTypes, true)) {
                throw new InvalidArgumentException('Invalid imaging type selected.');
            }
            if (strlen($bodyPart) > 120) {
                throw new InvalidArgumentException('Body part must not exceed 120 characters.');
            }
            if (strlen($notes) > 10000) {
                throw new InvalidArgumentException('Clinical notes are too long.');
            }

            $patientCheck = $pdo->prepare('SELECT id FROM patients WHERE id = ? LIMIT 1');
            $patientCheck->execute([$patientId]);
            if (!$patientCheck->fetchColumn()) {
                throw new InvalidArgumentException('Selected patient does not exist.');
            }

            if ($doctorId > 0) {
                $doctorCheck = $pdo->prepare('SELECT id FROM doctors WHERE id = ? LIMIT 1');
                $doctorCheck->execute([$doctorId]);
                if (!$doctorCheck->fetchColumn()) {
                    throw new InvalidArgumentException('Selected doctor does not exist.');
                }
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'INSERT INTO imaging_orders
                    (patient_id, doctor_id, imaging_type, body_part, clinical_notes, status, ordered_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $patientId,
                $doctorId > 0 ? $doctorId : null,
                $imagingType,
                $bodyPart,
                $notes !== '' ? $notes : null,
                'PENDING',
                $userId,
            ]);

            $orderId = (int) $pdo->lastInsertId();
            hpm_img_audit($pdo, 'IMAGING_ORDER_CREATE', $orderId, null, [
                'patient_id' => $patientId,
                'doctor_id' => $doctorId > 0 ? $doctorId : null,
                'imaging_type' => $imagingType,
                'body_part' => $bodyPart,
            ]);

            $pdo->commit();
            hpm_img_flash('success', 'Imaging order successfully submitted.');
            hpm_img_redirect();
        }

        if ($action === 'update_report') {
            $orderId = (int) ($_POST['order_id'] ?? 0);
            $status = strtoupper(trim((string) ($_POST['status'] ?? '')));
            $findings = trim((string) ($_POST['report_findings'] ?? ''));

            if ($orderId <= 0) {
                throw new InvalidArgumentException('Invalid imaging order.');
            }
            if (!in_array($status, $allowedStatuses, true)) {
                throw new InvalidArgumentException('Invalid report status.');
            }
            if (strlen($findings) > 20000) {
                throw new InvalidArgumentException('Report findings are too long.');
            }

            $pdo->beginTransaction();

            $chk = $pdo->prepare('SELECT * FROM imaging_orders WHERE id = ? LIMIT 1 FOR UPDATE');
            $chk->execute([$orderId]);
            $oldOrder = $chk->fetch(PDO::FETCH_ASSOC);

            if (!$oldOrder) {
                throw new InvalidArgumentException('Imaging order not found.');
            }

            $canEditThisOrder = $canReportGlobally
                || ($isDoctor && (int) ($oldOrder['doctor_id'] ?? 0) === $linkedDoctorId);

            if (!$canEditThisOrder) {
                $pdo->rollBack();
                http_response_code(403);
                exit('You are not authorized to update this imaging report.');
            }

            $reportedAt = $status === 'COMPLETED' ? date('Y-m-d H:i:s') : null;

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

            hpm_img_audit($pdo, 'IMAGING_REPORT_UPDATE', $orderId, $oldOrder, [
                'status' => $status,
                'report_findings' => $findings,
            ]);

            $pdo->commit();
            hpm_img_flash('success', 'Imaging report successfully updated.');
            hpm_img_redirect();
        }

        throw new InvalidArgumentException('Invalid request action.');
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        hpm_img_flash('error', $e->getMessage());
        hpm_img_redirect();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('HPMRMS imaging order error: ' . $e->getMessage());
        hpm_img_flash('error', 'The operation could not be completed. Please try again.');
        hpm_img_redirect();
    }
}

$filterStatus = strtoupper(trim((string) ($_GET['status'] ?? '')));
if (!in_array($filterStatus, $allowedStatuses, true)) {
    $filterStatus = '';
}

$where = [];
$params = [];

if ($filterStatus !== '') {
    $where[] = 'io.status = ?';
    $params[] = $filterStatus;
}
if ($isDoctor) {
    $where[] = 'io.doctor_id = ?';
    $params[] = $linkedDoctorId;
}

$sql = '
    SELECT io.*, p.first_name AS pf, p.last_name AS pl, d.first_name AS df, d.last_name AS dl,
           ou.username AS ordered_by_name, ru.username AS reported_by_name
    FROM imaging_orders io
    LEFT JOIN patients p ON p.id = io.patient_id
    LEFT JOIN doctors d ON d.id = io.doctor_id
    LEFT JOIN users ou ON ou.id = io.ordered_by
    LEFT JOIN users ru ON ru.id = io.reported_by
';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY io.ordered_at DESC, io.id DESC LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$statsSql = '
    SELECT COUNT(*) AS total,
           SUM(status = "PENDING") AS pending,
           SUM(status = "IN_PROGRESS") AS in_progress,
           SUM(status = "COMPLETED") AS completed
    FROM imaging_orders
';
$statsParams = [];
if ($isDoctor) {
    $statsSql .= ' WHERE doctor_id = ?';
    $statsParams[] = $linkedDoctorId;
}
$statsStmt = $pdo->prepare($statsSql);
$statsStmt->execute($statsParams);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$totalOrders = (int) ($stats['total'] ?? 0);
$pendingOrders = (int) ($stats['pending'] ?? 0);
$progressOrders = (int) ($stats['in_progress'] ?? 0);
$completedOrders = (int) ($stats['completed'] ?? 0);
$csrf = (string) csrf_token();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#071b35">

    <title>Imaging Orders | HPMRMS</title>

    <script src="https://cdn.tailwindcss.com"></script>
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
            color: var(--hpm-text, #1e293b);
            margin: 0;
        }

        .img-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            transition: margin-left .25s ease;
        }

        @media (max-width: 768px) {
            .img-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .hero-gradient {
            background: linear-gradient(120deg, #071b35 0%, #104563 58%, #0f766e 140%);
        }

        .panel {
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 16px;
            box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
        }

        .form-control {
            width: 100%;
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 9px;
            padding: 10px 12px;
            font-size: 13px;
            background: #fff;
            color: #1e293b;
            outline: none;
        }

        .form-control:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, .12);
        }

        .btn-primary {
            background: #0f766e;
            color: #fff;
            border-radius: 9px;
            padding: 10px 16px;
            font-size: 13px;
            font-weight: 600;
        }

        .btn-primary:hover {
            background: #115e59;
        }

        .status-pending {
            background: #f1f5f9;
            color: #475569;
        }

        .status-progress {
            background: #fef3c7;
            color: #92400e;
        }

        .status-completed {
            background: #dcfce7;
            color: #166534;
        }

        @media print {
            .img-main {
                margin-left: 0 !important;
                padding-top: 0 !important;
            }

            .no-print {
                display: none !important;
            }

            .panel,
            .hero-gradient {
                box-shadow: none !important;
            }
        }
    </style>
</head>

<body>
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="img-main p-4 sm:p-6 lg:p-8">
        <div class="max-w-7xl mx-auto space-y-6">

            <section class="hero-gradient rounded-2xl p-6 sm:p-8 text-white shadow-lg">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-5">
                    <div>
                        <a href="index.php" class="text-teal-100 text-sm hover:text-white no-print">&larr; Back to
                            Dashboard</a>
                        <p class="text-teal-200 text-xs font-semibold uppercase tracking-widest mt-5">Diagnostic
                            Services</p>
                        <h1 class="text-2xl sm:text-3xl font-extrabold mt-2">Imaging Orders &amp; Reports</h1>
                        <p class="text-slate-200 text-sm mt-2 max-w-2xl">
                            Manage diagnostic imaging requests, monitor examination progress, and record imaging
                            findings.
                        </p>
                    </div>

                    <div class="bg-white/10 border border-white/15 rounded-xl px-5 py-4 min-w-36">
                        <p class="text-xs text-teal-100">Total Orders</p>
                        <p class="text-3xl font-bold mt-1"><?= $totalOrders ?></p>
                        <p class="text-xs text-slate-200 mt-1">Available records</p>
                    </div>
                </div>
            </section>

            <?php if (function_exists('render_flash')): ?>
                <?php render_flash(); ?>
            <?php endif; ?>

            <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                <div class="panel p-5"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Total
                    Orders</p><p class="text-3xl font-bold text-slate-900 mt-2"><?= $totalOrders ?></p><p
                        class="text-xs text-slate-500 mt-1">All imaging requests</p></div>
                <div class="panel p-5"><p
                    class="text-xs font-semibold uppercase tracking-wide text-slate-500">Pending</p><p
                        class="text-3xl font-bold text-slate-600 mt-2"><?= $pendingOrders ?></p><p
                            class="text-xs text-slate-500 mt-1">Awaiting examination</p></div>
                <div class="panel p-5"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">In
                    Progress</p><p class="text-3xl font-bold text-amber-600 mt-2"><?= $progressOrders ?></p><p
                        class="text-xs text-slate-500 mt-1">Currently being processed</p></div>
                <div class="panel p-5"><p
                    class="text-xs font-semibold uppercase tracking-wide text-slate-500">Completed</p><p
                        class="text-3xl font-bold text-emerald-600 mt-2"><?= $completedOrders ?></p><p
                            class="text-xs text-slate-500 mt-1">Reports completed</p></div>
            </section>

            <?php if ($canOrder): ?>
                <section class="panel overflow-hidden no-print">
                    <div class="border-b border-slate-100 px-5 py-4">
                        <h2 class="font-bold text-slate-900">Create Imaging Request</h2>
                        <p class="text-xs text-slate-500 mt-1">Enter patient and examination details to submit a new
                            request.</p>
                    </div>

                    <form method="post" class="p-5">
                        <input type="hidden" name="action" value="create_order">
                        <input type="hidden" name="csrf_token" value="<?= hpm_img_e($csrf) ?>">

                        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                            <label class="text-xs font-semibold text-slate-600">
                                Patient <span class="text-red-500">*</span>
                                <select name="patient_id" required class="form-control mt-2">
                                    <option value="">Select patient</option>
                <?php foreach ($patients as $pt): ?>
                    <option
                        value="<?= (int) $pt['id'] ?>"><?= hpm_img_e(trim(($pt['first_name'] ?? '') . ' ' . ($pt['last_name'] ?? ''))) ?></option>
                <?php endforeach; ?>
                                </select>
                            </label>

                <?php if ($isDoctor): ?>
                    <div class="text-xs font-semibold text-slate-600">
                        Ordering Doctor
                        <div class="form-control mt-2 bg-slate-50 text-slate-500">Your linked doctor profile</div>
                        <input type="hidden" name="doctor_id" value="<?= $linkedDoctorId ?>">
                    </div>
                <?php else: ?>
                    <label class="text-xs font-semibold text-slate-600">
                        Assigned Doctor
                        <select name="doctor_id" class="form-control mt-2">
                            <option value="">Not assigned</option>
                    <?php foreach ($doctors as $doc): ?>
                        <option
                            value="<?= (int) $doc['id'] ?>"><?= hpm_img_e(trim(($doc['first_name'] ?? '') . ' ' . ($doc['last_name'] ?? ''))) ?></option>
                    <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>

                            <label class="text-xs font-semibold text-slate-600">
                                Imaging Type
                                <select name="imaging_type" required class="form-control mt-2">
                <?php foreach ($allowedTypes as $type): ?>
                    <option value="<?= hpm_img_e($type) ?>"><?= hpm_img_e($type) ?></option>
                <?php endforeach; ?>
                                </select>
                            </label>

                            <label class="text-xs font-semibold text-slate-600">
                                Body Part / Region <span class="text-red-500">*</span>
                                <input type="text" name="body_part" required maxlength="120"
                                    placeholder="e.g. Chest PA, Abdomen" class="form-control mt-2">
                            </label>

                            <label class="text-xs font-semibold text-slate-600 sm:col-span-2 xl:col-span-4">
                                Clinical Notes / Indication
                                <textarea name="clinical_notes" rows="3" maxlength="10000"
                                    placeholder="Enter clinical indication or relevant notes..."
                                    class="form-control mt-2 resize-y"></textarea>
                            </label>
                        </div>

                        <div class="mt-5 flex justify-end">
                            <button type="submit" class="btn-primary">+ Submit Imaging Request</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <section class="panel p-5 no-print">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h2 class="font-bold text-slate-900">Imaging Records</h2>
                        <p class="text-xs text-slate-500 mt-1">Review requests and their reporting status.</p>
                    </div>

                    <form method="get" class="flex flex-wrap items-center gap-2">
                        <select name="status" class="form-control sm:w-48" aria-label="Filter by status">
                            <option value="">All statuses</option>
                            <?php foreach ($allowedStatuses as $status): ?>
                                <option value="<?= hpm_img_e($status) ?>"
                                <?= $filterStatus === $status ? 'selected' : '' ?>><?= hpm_img_e(str_replace('_', ' ', $status)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn-primary">Apply Filter</button>
                        <?php if ($filterStatus !== ''): ?>
                            <a href="imaging-orders.php"
                                class="text-xs font-semibold text-slate-500 hover:text-slate-900 px-2">Clear</a>
                        <?php endif; ?>
                    </form>
                </div>
            </section>

            <section class="space-y-4">
                <?php foreach ($orders as $o): ?>
                    <?php
                    $status = (string) $o['status'];
                    $statusClass = match ($status) {
                        'COMPLETED' => 'status-completed',
                        'IN_PROGRESS' => 'status-progress',
                        default => 'status-pending',
                    };
                    $canEditThisOrder = $canReportGlobally || ($isDoctor && (int) ($o['doctor_id'] ?? 0) === $linkedDoctorId);
                    ?>
                    <article class="panel overflow-hidden">
                        <div class="p-5">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="text-xs font-bold text-teal-700 bg-teal-50 px-2.5 py-1 rounded-lg">IMG-<?= (int) $o['id'] ?></span>
                                <span
                                    class="text-xs font-semibold px-2.5 py-1 rounded-lg <?= $statusClass ?>"><?= hpm_img_e(str_replace('_', ' ', $status)) ?></span>
                            </div>

                            <h3 class="text-lg font-bold text-slate-900 mt-3">
                    <?= hpm_img_e($o['imaging_type']) ?> <span class="text-slate-400 font-normal">&mdash;</span>
                    <?= hpm_img_e($o['body_part']) ?>
                            </h3>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 mt-3 text-xs text-slate-500">
                                <p><span class="font-semibold text-slate-700">Patient:</span>
                    <?= hpm_img_e(trim(($o['pf'] ?? '') . ' ' . ($o['pl'] ?? ''))) ?></p>
                                <p><span class="font-semibold text-slate-700">Doctor:</span>
                    <?= hpm_img_e(trim(($o['df'] ?? '') . ' ' . ($o['dl'] ?? '')) ?: 'Not assigned') ?></p>
                                <p><span class="font-semibold text-slate-700">Ordered:</span>
                    <?= hpm_img_e($o['ordered_at']) ?></p>
                                <p><span class="font-semibold text-slate-700">Ordered By:</span>
                    <?= hpm_img_e($o['ordered_by_name'] ?? 'N/A') ?></p>
                            </div>

                    <?php if (!empty($o['clinical_notes'])): ?>
                        <div class="mt-4 rounded-xl bg-slate-50 border border-slate-100 p-4">
                            <p class="text-xs font-bold text-slate-600 mb-1">Clinical Indication / Notes</p>
                            <p
                                class="text-sm text-slate-700 whitespace-pre-wrap break-words"><?= hpm_img_e($o['clinical_notes']) ?></p>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($o['report_findings'])): ?>
                        <div class="mt-4 rounded-xl bg-teal-50/70 border border-teal-100 p-4">
                            <div class="flex flex-wrap justify-between gap-2">
                                <p class="text-xs font-bold text-teal-900">Imaging Report / Findings</p>
                        <?php if (!empty($o['reported_at'])): ?>
                            <p class="text-xs text-teal-700"><?= hpm_img_e($o['reported_at']) ?></p>
                        <?php endif; ?>
                            </div>
                            <p
                                class="text-sm text-slate-700 whitespace-pre-wrap break-words mt-2"><?= hpm_img_e($o['report_findings']) ?></p>
                        <?php if (!empty($o['reported_by_name'])): ?>
                            <p class="text-xs text-slate-500 mt-3">Reported by:
                            <?= hpm_img_e($o['reported_by_name']) ?></p>
                        <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($canEditThisOrder): ?>
                        <div class="mt-5 border-t border-slate-100 pt-4 no-print">
                            <form method="post" class="space-y-3">
                                <input type="hidden" name="action" value="update_report">
                                <input type="hidden" name="order_id" value="<?= (int) $o['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= hpm_img_e($csrf) ?>">

                                <div class="grid grid-cols-1 lg:grid-cols-4 gap-3">
                                    <label class="text-xs font-semibold text-slate-600">
                                        Report Status
                                        <select name="status" required class="form-control mt-2">
                        <?php foreach ($allowedStatuses as $s): ?>
                            <option value="<?= hpm_img_e($s) ?>"
                            <?= $status === $s ? 'selected' : '' ?>><?= hpm_img_e(str_replace('_', ' ', $s)) ?></option>
                        <?php endforeach; ?>
                                        </select>
                                    </label>

                                    <label class="text-xs font-semibold text-slate-600 lg:col-span-3">
                                        Radiology / Imaging Findings
                                        <textarea name="report_findings" rows="3" maxlength="20000"
                                            placeholder="Enter examination findings and impression..."
                                            class="form-control mt-2 resize-y"><?= hpm_img_e($o['report_findings'] ?? '') ?></textarea>
                                    </label>
                                </div>

                                <div class="flex justify-end">
                                    <button type="submit" class="btn-primary">Save Report</button>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>

                <?php if (!$orders): ?>
                    <div class="panel p-10 text-center">
                        <h3 class="font-bold text-slate-800">No Imaging Orders Found</h3>
                        <p class="text-sm text-slate-500 mt-1">No records match the selected status or available access
                            scope.</p>
                    </div>
                <?php endif; ?>
            </section>

            <footer class="text-center text-xs text-slate-400 py-4">
                HPMRMS &middot; Imaging Orders &amp; Reports
            </footer>
        </div>
    </main>
</body>

</html>