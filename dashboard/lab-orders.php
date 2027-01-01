<?php
declare(strict_types=1);

require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

require_roles(['ADMIN', 'DOCTOR', 'LAB', 'MRO'], true);

function hpm_lab_pdo(): ?PDO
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

function hpm_lab_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $stmt->execute([':t' => $table]);
    return (int) $stmt->fetchColumn() > 0;
}

function hpm_lab_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function hpm_lab_pk_column(PDO $pdo, string $table): ?string
{
    foreach (['id', 'order_id', 'lab_order_id'] as $cand) {
        if (hpm_lab_column_exists($pdo, $table, $cand)) {
            return $cand;
        }
    }
    return null;
}

function hpm_lab_current_user(): array
{
    if (function_exists('current_user')) {
        $u = current_user();
        if (is_array($u)) {
            return $u;
        }
    }
    return is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : [];
}

$pdo = hpm_lab_pdo();
if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection not available.');
}

$hasLabOrders = hpm_lab_table_exists($pdo, 'lab_orders');
$hasPatients = hpm_lab_table_exists($pdo, 'patients');
$pkCol = $hasLabOrders ? hpm_lab_pk_column($pdo, 'lab_orders') : null;

$role = strtoupper((string) current_role());
$uid = (int) current_user_id();
$currentUser = hpm_lab_current_user();

$canOrder = in_array($role, ['ADMIN', 'DOCTOR'], true);
$canEnter = in_array($role, ['ADMIN', 'LAB'], true);
$canVerify = in_array($role, ['ADMIN', 'LAB', 'MRO'], true);

$hasEnteredBy = $hasLabOrders && hpm_lab_column_exists($pdo, 'lab_orders', 'entered_by');
$hasVerifiedBy = $hasLabOrders && hpm_lab_column_exists($pdo, 'lab_orders', 'verified_by');
$hasVerifiedAt = $hasLabOrders && hpm_lab_column_exists($pdo, 'lab_orders', 'verified_at');
$hasResultText = $hasLabOrders && hpm_lab_column_exists($pdo, 'lab_orders', 'result_text');
$hasOrderedBy = $hasLabOrders && hpm_lab_column_exists($pdo, 'lab_orders', 'ordered_by');

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $hasLabOrders) {
    if (function_exists('verify_csrf_or_die')) {
        verify_csrf_or_die();
    }

    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'create_order') {
            if (!$canOrder) {
                throw new RuntimeException('Only doctors or administrators can create lab orders.');
            }
            $patientId = (int) ($_POST['patient_id'] ?? 0);
            $testName = trim((string) ($_POST['test_name'] ?? ''));
            $notes = trim((string) ($_POST['notes'] ?? ''));

            if ($patientId <= 0 || $testName === '') {
                throw new RuntimeException('Patient and test name are required.');
            }

            $cols = ['patient_id', 'test_name', 'status'];
            $vals = [':pid', ':tname', ':status'];
            $params = [
                ':pid' => $patientId,
                ':tname' => $testName,
                ':status' => 'ORDERED',
            ];

            if ($hasOrderedBy) {
                $cols[] = 'ordered_by';
                $vals[] = ':oby';
                $params[':oby'] = $uid > 0 ? $uid : null;
            }
            if (hpm_lab_column_exists($pdo, 'lab_orders', 'notes')) {
                $cols[] = 'notes';
                $vals[] = ':notes';
                $params[':notes'] = $notes !== '' ? $notes : null;
            }

            $stmt = $pdo->prepare('INSERT INTO lab_orders (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')');
            $stmt->execute($params);
            $newId = (string) $pdo->lastInsertId();

            if (function_exists('audit_log')) {
                audit_log($pdo, 'CREATE', 'lab_orders', $newId, null, $params);
            }
            if (function_exists('flash_add')) {
                flash_add('success', 'Lab order created.');
            }
        } elseif ($action === 'enter_result') {
            if (!$canEnter) {
                throw new RuntimeException('Only authorized lab or admin personnel can enter results.');
            }
            if ($pkCol === null) {
                throw new RuntimeException('No primary key column found on lab_orders.');
            }
            $orderId = (int) ($_POST['order_id'] ?? 0);
            $resultText = trim((string) ($_POST['result_text'] ?? ''));

            if ($orderId <= 0 || $resultText === '') {
                throw new RuntimeException('Valid order and result text are required.');
            }

            $curStmt = $pdo->prepare("SELECT * FROM lab_orders WHERE `{$pkCol}` = :id");
            $curStmt->execute([':id' => $orderId]);
            $oldRow = $curStmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldRow) {
                throw new RuntimeException('Lab order not found.');
            }

            $sets = ["status = 'RESULT_ENTERED'"];
            $params = [':id' => $orderId];

            if ($hasResultText) {
                $sets[] = 'result_text = :rtxt';
                $params[':rtxt'] = $resultText;
            }
            if ($hasEnteredBy) {
                $sets[] = 'entered_by = :eby';
                $params[':eby'] = $uid > 0 ? $uid : null;
            }

            $stmt = $pdo->prepare("UPDATE lab_orders SET " . implode(', ', $sets) . " WHERE `{$pkCol}` = :id");
            $stmt->execute($params);

            if (function_exists('audit_log')) {
                audit_log($pdo, 'UPDATE', 'lab_orders', (string) $orderId, $oldRow, ['status' => 'RESULT_ENTERED', 'result_text' => $resultText]);
            }
            if (function_exists('flash_add')) {
                flash_add('success', 'Lab result recorded. Pending verification by another authorized staff member.');
            }
        } elseif ($action === 'verify_result') {
            if (!$canVerify) {
                throw new RuntimeException('Not authorized to verify lab results.');
            }
            if ($pkCol === null) {
                throw new RuntimeException('No primary key column found on lab_orders.');
            }
            $orderId = (int) ($_POST['order_id'] ?? 0);
            if ($orderId <= 0) {
                throw new RuntimeException('Invalid order ID.');
            }

            $curStmt = $pdo->prepare("SELECT * FROM lab_orders WHERE `{$pkCol}` = :id");
            $curStmt->execute([':id' => $orderId]);
            $oldRow = $curStmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldRow) {
                throw new RuntimeException('Lab order not found.');
            }

            if (strtoupper((string) ($oldRow['status'] ?? '')) !== 'RESULT_ENTERED') {
                throw new RuntimeException('Only RESULT_ENTERED orders can be verified.');
            }

            $enteredById = $hasEnteredBy ? (int) ($oldRow['entered_by'] ?? 0) : 0;
            if ($enteredById > 0 && $uid > 0 && $enteredById === $uid) {
                throw new RuntimeException('Two-person verification violation: you cannot verify a result you entered.');
            }

            $sets = ["status = 'VERIFIED'"];
            $params = [':id' => $orderId];
            if ($hasVerifiedBy) {
                $sets[] = 'verified_by = :vby';
                $params[':vby'] = $uid > 0 ? $uid : null;
            }
            if ($hasVerifiedAt) {
                $sets[] = 'verified_at = NOW()';
            }

            $stmt = $pdo->prepare("UPDATE lab_orders SET " . implode(', ', $sets) . " WHERE `{$pkCol}` = :id");
            $stmt->execute($params);

            if (function_exists('audit_log')) {
                audit_log($pdo, 'VERIFY', 'lab_orders', (string) $orderId, $oldRow, ['status' => 'VERIFIED', 'verified_by' => $uid]);
            }
            if (function_exists('flash_add')) {
                flash_add('success', 'Lab result verified.');
            }
        }
    } catch (Throwable $e) {
        if (function_exists('flash_add')) {
            flash_add('error', $e->getMessage());
        }
    }

    if (function_exists('redirect')) {
        redirect('./lab-orders.php');
    }
    header('Location: ./lab-orders.php');
    exit;
}

$statusFilter = strtoupper(trim((string) ($_GET['status'] ?? '')));
$patients = $hasPatients
    ? ($pdo->query('SELECT id, first_name, last_name FROM patients ORDER BY first_name, last_name LIMIT 500')
        ->fetchAll(PDO::FETCH_ASSOC) ?: [])
    : [];

$orders = [];
if ($hasLabOrders) {
    $orderCol = $pkCol;
    if ($orderCol === null) {
        foreach (['created_at', 'ordered_at'] as $cand) {
            if (hpm_lab_column_exists($pdo, 'lab_orders', $cand)) {
                $orderCol = $cand;
                break;
            }
        }
    }

    $where = '';
    $params = [];
    if ($statusFilter !== '') {
        $where = 'WHERE UPPER(o.status) = :st';
        $params[':st'] = $statusFilter;
    }

    $orderSql = $orderCol !== null ? "ORDER BY o.`{$orderCol}` DESC" : '';
    $joinSql = $hasPatients ? 'LEFT JOIN patients p ON p.id = o.patient_id' : '';
    $selectSql = $hasPatients ? 'o.*, p.first_name, p.last_name' : 'o.*';

    $stmt = $pdo->prepare(
        "SELECT {$selectSql}
         FROM lab_orders o
         {$joinSql}
         {$where}
         {$orderSql} LIMIT 200"
    );
    $stmt->execute($params);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#062834">
    <title>Laboratory Orders | HPMRMS</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
        rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
            font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', sans-serif);
        }

        body {
            background: var(--hpm-bg, #f4f7fb);
            color: #172033;
            margin: 0;
        }

        .lab-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            padding: 24px 16px;
            transition: margin-left .25s ease;
        }

        @media (min-width: 768px) {
            .lab-main {
                padding: 32px 28px;
            }
        }

        @media (max-width: 768px) {
            .lab-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .page-shell {
            max-width: 1440px;
            margin: 0 auto;
        }

        /* Dark navy -> teal hero matching reference image */
        .hero {
            position: relative;
            overflow: hidden;
            background: linear-gradient(115deg, #061b29 0%, #0a3c4a 52%, #0e7c7b 100%);
            border-radius: 22px;
            padding: 32px;
            color: #fff;
            box-shadow: 0 18px 40px rgba(6, 27, 41, .18);
        }

        .hero::after {
            content: "";
            position: absolute;
            width: 300px;
            height: 300px;
            border: 1px solid rgba(153, 246, 228, .20);
            border-radius: 50%;
            right: -95px;
            top: -130px;
            box-shadow: 0 0 0 34px rgba(45, 212, 191, .06), 0 0 0 74px rgba(45, 212, 191, .035);
        }

        .hero-content {
            position: relative;
            z-index: 1;
        }

        .eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 6px 12px;
            border: 1px solid rgba(153, 246, 228, .28);
            background: rgba(13, 148, 136, .28);
            color: #99f6e4;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
        }

        .workspace-badge {
            border-radius: 14px;
            border: 1px solid rgba(153, 246, 228, .24);
            background: rgba(6, 27, 41, .34);
            padding: 12px 16px;
            min-width: 170px;
        }

        .stat-card,
        .panel {
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #e2ecee);
            border-radius: 18px;
            box-shadow: 0 6px 20px rgba(6, 27, 41, .04);
        }

        .stat-card {
            padding: 19px;
            transition: transform .2s ease, box-shadow .2s ease;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 14px 28px rgba(6, 27, 41, .08);
        }

        .stat-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 42px;
            height: 42px;
            border-radius: 13px;
            font-size: 19px;
        }

        .panel-heading {
            padding: 20px 22px;
            border-bottom: 1px solid #e6eff1;
        }

        .panel-body {
            padding: 22px;
        }

        .field-label {
            display: block;
            margin-bottom: 7px;
            color: #334e58;
            font-size: 12px;
            font-weight: 700;
        }

        .field-control {
            width: 100%;
            min-height: 43px;
            border: 1px solid #cfe0e3;
            border-radius: 10px;
            background: #fff;
            padding: 10px 12px;
            color: #0f2933;
            font-size: 13px;
            outline: none;
        }

        .field-control:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(20, 184, 166, .16);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 40px;
            border-radius: 10px;
            padding: 9px 15px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            border: 1px solid transparent;
            transition: all .2s ease;
        }

        .btn-primary {
            background: linear-gradient(135deg, #0d9488 0%, #0f766e 100%);
            color: #ecfdf5;
            box-shadow: 0 6px 16px rgba(13, 148, 136, .22);
        }

        .btn-primary:hover {
            background: linear-gradient(135deg, #0f766e 0%, #115e59 100%);
        }

        .btn-success {
            background: #087f65;
            color: #fff;
        }

        .btn-success:hover {
            background: #066b55;
        }

        .btn-light {
            background: #f4f9f9;
            color: #0f3b46;
            border-color: #cfe0e3;
        }

        .btn-light:hover {
            background: #e6f2f3;
            border-color: #99c2c7;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 6px 10px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .035em;
            white-space: nowrap;
        }

        .status-badge::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .status-verified {
            background: #dff7ee;
            color: #076c4e;
        }

        .status-entered {
            background: #fff3d6;
            color: #9c5b05;
        }

        .status-ordered {
            background: #dff3f4;
            color: #0c5d6b;
        }

        .status-other {
            background: #eef3f5;
            color: #526873;
        }

        .table-wrap {
            overflow-x: auto;
        }

        .orders-table {
            width: 100%;
            min-width: 850px;
            border-collapse: separate;
            border-spacing: 0;
        }

        .orders-table thead th {
            background: #f2f8f9;
            color: #3e5c66;
            padding: 14px 16px;
            text-align: left;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .065em;
            border-bottom: 1px solid #dce9ec;
        }

        .orders-table tbody td {
            padding: 15px 16px;
            border-bottom: 1px solid #eaf1f3;
            color: #39525c;
            font-size: 12px;
            vertical-align: middle;
        }

        .orders-table tbody tr:hover {
            background: #f6fbfc;
        }

        .order-id {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 45px;
            padding: 6px 8px;
            border-radius: 8px;
            background: #e6f2f3;
            color: #0b4956;
            font-family: monospace;
            font-size: 11px;
            font-weight: 700;
        }

        .patient-name {
            color: #0f2933;
            font-weight: 700;
        }

        .result-box {
            max-width: 240px;
            color: #526873;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .empty-state {
            padding: 55px 20px;
            text-align: center;
        }

        .section-caption {
            color: #7e96a0;
            font-size: 11px;
            margin-top: 4px;
        }

        .action-stack {
            display: flex;
            flex-direction: column;
            gap: 9px;
            min-width: 235px;
        }

        @media print {
            .lab-main {
                margin-left: 0 !important;
                padding-top: 0 !important;
            }

            .no-print {
                display: none !important;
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

    <main class="lab-main">
        <div class="page-shell">

            <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
                <div>
                    <a href="index.php"
                        class="inline-flex items-center gap-2 text-sm font-semibold text-slate-600 hover:text-teal-700 transition no-print">
                        <span>&larr;</span> Back to Dashboard
                    </a>
                    <p class="text-xs text-slate-400 mt-1">Hospital Patient &amp; Medical Record Management System</p>
                </div>
            </div>

            <section class="hero mb-6">
                <div class="hero-content">
                    <div class="eyebrow mb-4"><span>&#10022;</span> Laboratory Management</div>
                    <div class="flex flex-col md:flex-row md:items-end md:justify-between gap-5">
                        <div>
                            <h1 class="text-2xl md:text-3xl font-extrabold tracking-tight">Lab Orders &amp; Results</h1>
                            <p class="text-sm text-teal-100/90 mt-2 max-w-xl leading-relaxed">
                                Manage laboratory test requests, record diagnostic results, and review verification
                                status in one workspace.
                            </p>
                        </div>
                        <div class="workspace-badge">
                            <p class="text-[10px] uppercase tracking-widest text-teal-200 font-bold">Your workspace</p>
                            <p class="text-sm font-bold mt-1 text-white">Laboratory Services</p>
                        </div>
                    </div>
                </div>
            </section>

            <?php if (function_exists('render_flash')): ?>
                <?php render_flash(); ?>
            <?php endif; ?>

            <section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
                <div class="stat-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500">Total Orders Loaded</p>
                            <p
                                class="text-2xl font-extrabold text-slate-900 mt-2"><?= number_format(count($orders)) ?></p>
                            <p class="text-[11px] text-slate-400 mt-1">Current result set</p>
                        </div>
                        <div class="stat-icon bg-teal-50 text-teal-700">&#9783;</div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500">Awaiting Results</p>
                            <p class="text-2xl font-extrabold text-amber-600 mt-2">
                                <?= number_format(count(array_filter($orders, static fn($o) => strtoupper((string) ($o['status'] ?? '')) === 'ORDERED'))) ?>
                            </p>
                            <p class="text-[11px] text-slate-400 mt-1">Ordered tests</p>
                        </div>
                        <div class="stat-icon bg-amber-50 text-amber-600">&#9719;</div>
                    </div>
                </div>

                <div class="stat-card">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold text-slate-500">Verified Results</p>
                            <p class="text-2xl font-extrabold text-emerald-600 mt-2">
                                <?= number_format(count(array_filter($orders, static fn($o) => strtoupper((string) ($o['status'] ?? '')) === 'VERIFIED'))) ?>
                            </p>
                            <p class="text-[11px] text-slate-400 mt-1">Verified in current result set</p>
                        </div>
                        <div class="stat-icon bg-emerald-50 text-emerald-600">&#10003;</div>
                    </div>
                </div>
            </section>

            <?php if (!$hasLabOrders): ?>
                <div class="panel p-5 mb-6 border-amber-200 bg-amber-50">
                    <h3 class="font-bold text-amber-900 text-sm">Laboratory table unavailable</h3>
                    <p class="text-xs text-amber-800 mt-1">The <code>lab_orders</code> table was not found. Run your
                        database migration first.</p>
                </div>
            <?php endif; ?>

            <?php if ($canOrder && $hasLabOrders): ?>
                <section class="panel mb-6 no-print">
                    <div class="panel-heading flex items-center gap-3">
                        <div class="stat-icon bg-teal-50 text-teal-700">+</div>
                        <div>
                            <h2 class="text-sm font-extrabold text-slate-800">Create Laboratory Request</h2>
                            <p class="section-caption">Submit a new diagnostic test request for a patient.</p>
                        </div>
                    </div>
                    <div class="panel-body">
                        <form method="post" class="space-y-4">
                            <input type="hidden" name="action" value="create_order">
                <?php if (function_exists('csrf_token')): ?>
                    <input type="hidden" name="csrf_token"
                        value="<?= htmlspecialchars((string) csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <?php endif; ?>

                            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                <label>
                                    <span class="field-label">Patient <span class="text-red-500">*</span></span>
                                    <select name="patient_id" required class="field-control">
                                        <option value="">Select a patient</option>
                <?php foreach ($patients as $p): ?>
                    <option value="<?= (int) $p['id'] ?>">
                        #<?= (int) $p['id'] ?> &mdash;
                    <?= htmlspecialchars((string) $p['first_name'] . ' ' . (string) $p['last_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>
                                    <span class="field-label">Laboratory Test <span class="text-red-500">*</span></span>
                                    <input type="text" name="test_name" required
                                        placeholder="e.g. CBC, Urinalysis, Lipid Panel" class="field-control">
                                </label>
                                <label>
                                    <span class="field-label">Clinical Notes <span
                                        class="text-slate-400 font-normal">(Optional)</span></span>
                                    <input type="text" name="notes" placeholder="Additional clinical information"
                                        class="field-control">
                                </label>
                            </div>

                            <div class="flex justify-end pt-2">
                                <button type="submit" class="btn btn-primary">+ Submit Lab Request</button>
                            </div>
                        </form>
                    </div>
                </section>
            <?php endif; ?>

            <section class="panel">
                <div class="panel-heading flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h2 class="text-sm font-extrabold text-slate-800">Laboratory Orders</h2>
                        <p class="section-caption">Review requests, results and verification records.</p>
                    </div>
                    <span class="text-xs font-semibold text-slate-400">Showing
                        <?= number_format(count($orders)) ?> record(s)</span>
                </div>

                <div class="panel-body border-b border-slate-100 no-print">
                    <form method="get" class="flex flex-col sm:flex-row gap-3 sm:items-end">
                        <label class="w-full sm:max-w-xs">
                            <span class="field-label">Filter by status</span>
                            <select name="status" class="field-control">
                                <option value="">All Statuses</option>
                                <?php foreach (['ORDERED', 'RESULT_ENTERED', 'VERIFIED'] as $st): ?>
                                    <option value="<?= $st ?>"
                                    <?= $statusFilter === $st ? 'selected' : '' ?>><?= str_replace('_', ' ', $st) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <div class="flex gap-2">
                            <button type="submit" class="btn btn-primary">Apply Filter</button>
                            <a href="./lab-orders.php" class="btn btn-light">Reset</a>
                        </div>
                    </form>
                </div>

                <div class="table-wrap">
                    <table class="orders-table">
                        <thead>
                            <tr>
                                <th>Order ID</th>
                                <th>Patient</th>
                                <th>Test Name</th>
                                <th>Status</th>
                                <th>Result</th>
                                <th class="no-print">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orders as $o): ?>
                                <?php
                                $rowId = $pkCol !== null ? (int) ($o[$pkCol] ?? 0) : (int) ($o['id'] ?? $o['order_id'] ?? 0);
                                $stRaw = trim((string) ($o['status'] ?? ''));
                                $st = $stRaw !== '' ? strtoupper($stRaw) : 'ORDERED';
                                $badgeCls = match ($st) {
                                    'VERIFIED' => 'status-verified',
                                    'RESULT_ENTERED' => 'status-entered',
                                    'ORDERED' => 'status-ordered',
                                    default => 'status-other',
                                };
                                $enteredById = $hasEnteredBy ? (int) ($o['entered_by'] ?? 0) : 0;
                                $samePerson = ($enteredById > 0 && $uid > 0 && $enteredById === $uid);
                                ?>
                                <tr>
                                    <td><span class="order-id">#<?= $rowId ?></span></td>
                                    <td>
                                        <div
                                            class="patient-name"><?= htmlspecialchars(trim(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?: 'Unknown Patient' ?></div>
                                        <div class="text-[10px] text-slate-400 mt-1">Patient record</div>
                                    </td>
                                    <td><span
                                        class="font-bold text-slate-700"><?= htmlspecialchars((string) ($o['test_name'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><span
                                        class="status-badge <?= $badgeCls ?>"><?= htmlspecialchars(str_replace('_', ' ', $st), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><div
                                        class="result-box"><?= htmlspecialchars((string) ($o['result_text'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></div></td>
                                    <td class="no-print">
                                        <div class="action-stack">
                                <?php if ($canEnter && in_array($st, ['ORDERED', 'RESULT_ENTERED'], true)): ?>
                                    <form method="post" class="flex flex-col sm:flex-row gap-2">
                                        <input type="hidden" name="action" value="enter_result">
                                        <input type="hidden" name="order_id" value="<?= $rowId ?>">
                                    <?php if (function_exists('csrf_token')): ?>
                                        <input type="hidden" name="csrf_token"
                                            value="<?= htmlspecialchars((string) csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                    <?php endif; ?>
                                        <input type="text" name="result_text" required placeholder="Enter result..."
                                            value="<?= htmlspecialchars((string) ($o['result_text'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            class="field-control min-w-0 sm:max-w-40">
                                        <button type="submit" class="btn btn-primary">Save Result</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($canVerify && $st === 'RESULT_ENTERED'): ?>
                                    <?php if ($samePerson): ?>
                                        <span class="text-xs font-semibold text-amber-700">Cannot self-verify</span>
                                    <?php else: ?>
                                        <form method="post">
                                            <input type="hidden" name="action" value="verify_result">
                                            <input type="hidden" name="order_id" value="<?= $rowId ?>">
                                        <?php if (function_exists('csrf_token')): ?>
                                            <input type="hidden" name="csrf_token"
                                                value="<?= htmlspecialchars((string) csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <?php endif; ?>
                                            <button type="submit" class="btn btn-success">&#10003; Verify
                                                Result</button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$orders): ?>
                                <tr>
                                    <td colspan="6">
                                        <div class="empty-state">
                                            <h3 class="text-sm font-extrabold text-slate-700">No laboratory orders
                                                found</h3>
                                            <p class="text-xs text-slate-400 mt-2">No records match the selected status
                                                filter.</p>
                                <?php if ($statusFilter !== ''): ?>
                                    <a href="./lab-orders.php" class="btn btn-light mt-4">Clear Filter</a>
                                <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div
                    class="px-5 py-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                    <p class="text-[11px] text-slate-400">Laboratory workflow: Ordered &rarr; Result Entered &rarr;
                        Verified</p>
                    <p class="text-[11px] text-slate-400">HPMRMS &middot; Laboratory Services</p>
                </div>
            </section>

            <footer class="text-center py-6 text-[11px] text-slate-400">Hospital Patient &amp; Medical Record Management
                System</footer>
        </div>
    </main>
</body>
</html>