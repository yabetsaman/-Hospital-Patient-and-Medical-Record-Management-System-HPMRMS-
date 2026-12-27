<?php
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
         WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c'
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

// Record vital signs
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
        $sql = "INSERT INTO `{$vitalsTable}` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $newId = (string) $pdo->lastInsertId();

        if (function_exists('audit_log')) {
            audit_log($pdo, 'CREATE', $vitalsTable, $newId, null, $candidateData);
        }

        if (function_exists('flash_add')) {
            flash_add('success', 'Vital signs recorded.');
        }
    } catch (Throwable $e) {
        if (function_exists('flash_add')) {
            flash_add('error', 'Failed to save vital signs: ' . $e->getMessage());
        }
    }

    header('Location: ./nursing-vitals.php?patient_id=' . $patientId);
    exit;
}

$selectedPatientId = (int) ($_GET['patient_id'] ?? 0);
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$per = 15;
$offset = ($page - 1) * $per;

$patients = $pdo->query('SELECT id, first_name, last_name, phone FROM patients ORDER BY first_name, last_name LIMIT 500')
    ->fetchAll(PDO::FETCH_ASSOC) ?: [];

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

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM `{$vitalsTable}` v LEFT JOIN patients p ON p.id = v.patient_id {$whereSql}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();
    $pages = (int) ceil(max(1, $total) / $per);

    $sql = "SELECT v.*, p.first_name, p.last_name, u.username AS recorded_by_name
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
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nursing Vitals & Triage</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="md:ml-64 max-w-6xl mx-auto p-6">
        <div class="mb-6 flex items-center justify-between">
            <a class="text-blue-600 hover:underline" href="index.php">&larr; Back</a>
            <span class="text-xs text-slate-500">Role: <?= htmlspecialchars(current_role()) ?></span>
        </div>

        <h2 class="text-xl font-semibold text-slate-800 mb-4">Nursing Vitals &amp; Triage</h2>

        <?php if (function_exists('render_flash')) {
            render_flash();
        } ?>

        <?php if ($vitalsTable === null): ?>
            <div class="p-4 rounded border border-amber-300 bg-amber-50 text-amber-900 text-sm mb-6">
                No <code>vital_signs</code> or <code>nursing_vitals</code> table found yet. Run your DB migration to enable
                recording vitals.
            </div>
        <?php endif; ?>

        <?php if ($canWrite && $vitalsTable !== null): ?>
            <form method="post" class="bg-white border rounded p-5 space-y-4 mb-6">
                <input type="hidden" name="action" value="record_vitals">
                <?php if (function_exists('csrf_token')): ?>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) csrf_token()) ?>">
                <?php endif; ?>

                <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <label class="block text-sm sm:col-span-2">
                        Patient
                        <select name="patient_id" required class="mt-1 w-full border rounded px-3 py-2">
                            <option value="">-- Select Patient --</option>
                            <?php foreach ($patients as $p): ?>
                                <option value="<?= (int) $p['id'] ?>" <?= $selectedPatientId === (int) $p['id'] ? 'selected' : '' ?>>
                                    #<?= (int) $p['id'] ?> —
                                    <?= htmlspecialchars((string) $p['first_name'] . ' ' . (string) $p['last_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="block text-sm">
                        BP Systolic (mmHg)
                        <input type="number" name="bp_systolic" min="50" max="260"
                            class="mt-1 w-full border rounded px-3 py-2" placeholder="120">
                    </label>

                    <label class="block text-sm">
                        BP Diastolic (mmHg)
                        <input type="number" name="bp_diastolic" min="30" max="180"
                            class="mt-1 w-full border rounded px-3 py-2" placeholder="80">
                    </label>

                    <label class="block text-sm">
                        Heart Rate (bpm)
                        <input type="number" name="heart_rate" min="25" max="240"
                            class="mt-1 w-full border rounded px-3 py-2" placeholder="72">
                    </label>

                    <label class="block text-sm">
                        Temperature (°C)
                        <input type="number" step="0.1" name="temperature_c" min="30" max="44"
                            class="mt-1 w-full border rounded px-3 py-2" placeholder="36.8">
                    </label>

                    <label class="block text-sm">
                        Resp. Rate (/min)
                        <input type="number" name="respiratory_rate" min="6" max="60"
                            class="mt-1 w-full border rounded px-3 py-2" placeholder="16">
                    </label>

                    <label class="block text-sm">
                        SpO2 (%)
                        <input type="number" name="spo2" min="50" max="100" class="mt-1 w-full border rounded px-3 py-2"
                            placeholder="98">
                    </label>
                </div>

                <div class="grid sm:grid-cols-2 gap-3">
                    <label class="block text-sm">
                        Allergies
                        <input type="text" name="allergies" class="mt-1 w-full border rounded px-3 py-2"
                            placeholder="e.g. Penicillin, NKDA">
                    </label>

                    <label class="block text-sm">
                        Nursing Notes
                        <input type="text" name="notes" class="mt-1 w-full border rounded px-3 py-2"
                            placeholder="Triage observations...">
                    </label>
                </div>

                <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                    Save Vital Signs
                </button>
            </form>
        <?php endif; ?>

        <form method="get" class="flex flex-wrap gap-2 mb-4">
            <select name="patient_id" class="border rounded px-3 py-2 text-sm bg-white">
                <option value="">All Patients</option>
                <?php foreach ($patients as $p): ?>
                    <option value="<?= (int) $p['id'] ?>" <?= $selectedPatientId === (int) $p['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars((string) $p['first_name'] . ' ' . (string) $p['last_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="text" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Search patient or notes..."
                class="border rounded px-3 py-2 text-sm bg-white">
            <button type="submit" class="rounded bg-slate-800 text-white px-3 py-2 text-sm">Filter</button>
            <a href="./nursing-vitals.php" class="rounded border px-3 py-2 text-sm bg-white text-slate-700">Reset</a>
        </form>

        <div class="overflow-x-auto rounded border bg-white">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-700">
                    <tr>
                        <th class="text-left px-3 py-2">Patient</th>
                        <th class="text-left px-3 py-2">BP</th>
                        <th class="text-left px-3 py-2">HR</th>
                        <th class="text-left px-3 py-2">Temp</th>
                        <th class="text-left px-3 py-2">SpO2</th>
                        <th class="text-left px-3 py-2">Allergies / Notes</th>
                        <th class="text-left px-3 py-2">Recorded By</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="px-3 py-2 font-medium">
                                <?= htmlspecialchars(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''))) ?></td>
                            <td class="px-3 py-2 font-mono text-xs">
                                <?= htmlspecialchars((string) ($r['bp_systolic'] ?? '-')) ?>/<?= htmlspecialchars((string) ($r['bp_diastolic'] ?? '-')) ?>
                            </td>
                            <td class="px-3 py-2 font-mono text-xs">
                                <?= htmlspecialchars((string) ($r['heart_rate'] ?? '-')) ?></td>
                            <td class="px-3 py-2 font-mono text-xs">
                                <?= htmlspecialchars((string) ($r['temperature_c'] ?? '-')) ?></td>
                            <td class="px-3 py-2 font-mono text-xs"><?= htmlspecialchars((string) ($r['spo2'] ?? '-')) ?>
                            </td>
                            <td class="px-3 py-2 text-xs">
                                <?php if (!empty($r['allergies'])): ?>
                                    <span class="text-red-700 font-medium">Allergy:
                                        <?= htmlspecialchars((string) $r['allergies']) ?>.</span>
                                <?php endif; ?>
                                <?= htmlspecialchars((string) ($r['notes'] ?? '')) ?>
                            </td>
                            <td class="px-3 py-2 text-xs text-slate-600">
                                <?= htmlspecialchars((string) ($r['recorded_by_name'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?>
                        <tr>
                            <td class="px-4 py-3 text-slate-500" colspan="7">No vital sign records found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($pages > 1): ?>
            <nav aria-label="pagination" class="mt-4">
                <ul class="flex gap-2 flex-wrap">
                    <?php for ($i = 1; $i <= $pages; $i++): ?>
                        <li>
                            <a class="px-3 py-1 rounded border text-sm <?= $i === $page ? 'bg-blue-600 text-white border-blue-600' : 'hover:bg-slate-100' ?>"
                                href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>">
                                <?= $i ?>
                            </a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        <?php endif; ?>
    </main>
</body>

</html>