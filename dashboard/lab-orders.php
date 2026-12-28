<?php
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

require_roles(['DOCTOR', 'LAB', 'MRO'], true);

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

$pdo = hpm_lab_pdo();
if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection not available.');
}

$hasLabOrders = hpm_lab_table_exists($pdo, 'lab_orders');
$hasPatients = hpm_lab_table_exists($pdo, 'patients');
$pkCol = $hasLabOrders ? hpm_lab_pk_column($pdo, 'lab_orders') : null;
$role = current_role();
$uid = current_user_id();

$canOrder = ($role === 'DOCTOR');
$canEnter = ($role === 'LAB');
$canVerify = in_array($role, ['LAB', 'MRO'], true);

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
                throw new RuntimeException('Only doctors can create lab orders.');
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
                $params[':oby'] = $uid;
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
                throw new RuntimeException('Only lab personnel can enter results.');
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
                $params[':eby'] = $uid;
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
            if ($enteredById > 0 && $uid !== null && $enteredById === $uid) {
                throw new RuntimeException('Two-person verification violation: you cannot verify a result you entered.');
            }

            $sets = ["status = 'VERIFIED'"];
            $params = [':id' => $orderId];
            if ($hasVerifiedBy) {
                $sets[] = 'verified_by = :vby';
                $params[':vby'] = $uid;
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
    <title>Lab Orders &amp; Verification</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="md:ml-64 max-w-6xl mx-auto p-6">
        <div class="mb-6 flex items-center justify-between">
            <a class="text-blue-600 hover:underline" href="index.php">&larr; Back</a>
            <span class="text-xs text-slate-500">Role: <?= htmlspecialchars($role) ?></span>
        </div>

        <h2 class="text-xl font-semibold text-slate-800 mb-4">Lab Orders &amp; Two-Person Verification</h2>

        <?php if (function_exists('render_flash')) {
            render_flash();
        } ?>

        <?php if (!$hasLabOrders): ?>
            <div class="p-4 rounded border border-amber-300 bg-amber-50 text-amber-900 text-sm mb-6">
                <code>lab_orders</code> table not found. Run your database migration first.
            </div>
        <?php endif; ?>

        <?php if ($canOrder && $hasLabOrders): ?>
            <form method="post" class="bg-white border rounded p-5 space-y-4 mb-6">
                <input type="hidden" name="action" value="create_order">
                <?php if (function_exists('csrf_token')): ?>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) csrf_token()) ?>">
                <?php endif; ?>
                <div class="grid sm:grid-cols-3 gap-3">
                    <label class="block text-sm">
                        Patient
                        <select name="patient_id" required class="mt-1 w-full border rounded px-3 py-2">
                            <option value="">-- Select Patient --</option>
                            <?php foreach ($patients as $p): ?>
                                <option value="<?= (int) $p['id'] ?>">
                                    #<?= (int) $p['id'] ?> —
                                    <?= htmlspecialchars((string) $p['first_name'] . ' ' . (string) $p['last_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="block text-sm">
                        Test Name
                        <input type="text" name="test_name" required placeholder="e.g. CBC, Urinalysis, Lipid Panel"
                            class="mt-1 w-full border rounded px-3 py-2">
                    </label>
                    <label class="block text-sm">
                        Clinical Notes
                        <input type="text" name="notes" placeholder="Optional notes"
                            class="mt-1 w-full border rounded px-3 py-2">
                    </label>
                </div>
                <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                    Order Lab Test
                </button>
            </form>
        <?php endif; ?>

        <form method="get" class="flex gap-2 mb-4">
            <select name="status" class="border rounded px-3 py-2 text-sm bg-white">
                <option value="">All Statuses</option>
                <?php foreach (['ORDERED', 'RESULT_ENTERED', 'VERIFIED'] as $st): ?>
                    <option value="<?= $st ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= $st ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="rounded bg-slate-800 text-white px-3 py-2 text-sm">Filter</button>
            <a href="./lab-orders.php" class="rounded border px-3 py-2 text-sm bg-white text-slate-700">Reset</a>
        </form>

        <div class="overflow-x-auto rounded border bg-white">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-700">
                    <tr>
                        <th class="text-left px-3 py-2">ID</th>
                        <th class="text-left px-3 py-2">Patient</th>
                        <th class="text-left px-3 py-2">Test</th>
                        <th class="text-left px-3 py-2">Status</th>
                        <th class="text-left px-3 py-2">Result</th>
                        <th class="text-left px-3 py-2">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($orders as $o): ?>
                        <?php
                        $rowId = $pkCol !== null ? (int) ($o[$pkCol] ?? 0) : (int) ($o['id'] ?? $o['order_id'] ?? 0);
                        $stRaw = trim((string) ($o['status'] ?? ''));
                        $st = $stRaw !== '' ? strtoupper($stRaw) : 'ORDERED';
                        $badgeCls = match ($st) {
                            'VERIFIED' => 'border-emerald-300 bg-emerald-50 text-emerald-800',
                            'RESULT_ENTERED' => 'border-amber-300 bg-amber-50 text-amber-800',
                            default => 'border-slate-300 bg-slate-100 text-slate-800',
                        };
                        $enteredById = $hasEnteredBy ? (int) ($o['entered_by'] ?? 0) : 0;
                        $samePerson = ($enteredById > 0 && $uid !== null && $enteredById === $uid);
                        ?>
                        <tr>
                            <td class="px-3 py-2 font-mono text-xs">#<?= $rowId ?></td>
                            <td class="px-3 py-2">
                                <?= htmlspecialchars(trim(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? ''))) ?>
                            </td>
                            <td class="px-3 py-2 font-medium"><?= htmlspecialchars((string) ($o['test_name'] ?? '')) ?></td>
                            <td class="px-3 py-2">
                                <span class="inline-block px-2 py-0.5 rounded border text-xs font-mono <?= $badgeCls ?>">
                                    <?= htmlspecialchars($st) ?>
                                </span>
                            </td>
                            <td class="px-3 py-2 text-xs max-w-xs">
                                <?= htmlspecialchars((string) ($o['result_text'] ?? '-')) ?>
                            </td>
                            <td class="px-3 py-2 text-xs space-y-2">
                                <?php if ($canEnter && in_array($st, ['ORDERED', 'RESULT_ENTERED'], true)): ?>
                                    <form method="post" class="flex gap-1">
                                        <input type="hidden" name="action" value="enter_result">
                                        <input type="hidden" name="order_id" value="<?= $rowId ?>">
                                        <?php if (function_exists('csrf_token')): ?>
                                            <input type="hidden" name="csrf_token"
                                                value="<?= htmlspecialchars((string) csrf_token()) ?>">
                                        <?php endif; ?>
                                        <input type="text" name="result_text" required placeholder="Enter result..."
                                            value="<?= htmlspecialchars((string) ($o['result_text'] ?? '')) ?>"
                                            class="border rounded px-2 py-1 w-36">
                                        <button type="submit" class="rounded bg-blue-600 text-white px-2.5 py-1">Save
                                            Result</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($canVerify && $st === 'RESULT_ENTERED'): ?>
                                    <?php if ($samePerson): ?>
                                        <span class="text-amber-700 block">Cannot self-verify</span>
                                    <?php else: ?>
                                        <form method="post" class="inline">
                                            <input type="hidden" name="action" value="verify_result">
                                            <input type="hidden" name="order_id" value="<?= $rowId ?>">
                                            <?php if (function_exists('csrf_token')): ?>
                                                <input type="hidden" name="csrf_token"
                                                    value="<?= htmlspecialchars((string) csrf_token()) ?>">
                                            <?php endif; ?>
                                            <button type="submit"
                                                class="rounded bg-emerald-600 text-white px-2.5 py-1 hover:bg-emerald-700">
                                                Verify
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$orders): ?>
                        <tr>
                            <td class="px-4 py-3 text-slate-500" colspan="6">No lab orders found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</body>

</html>