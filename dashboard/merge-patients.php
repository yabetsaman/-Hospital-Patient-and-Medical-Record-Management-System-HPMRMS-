<?php
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/rbac.php';

require_roles(['ADMIN', 'MRO'], false);

function hpm_merge_pdo(): ?PDO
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

function hpm_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $stmt->execute([':t' => $table]);
    return (int) $stmt->fetchColumn() > 0;
}

function hpm_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function hpm_find_column(PDO $pdo, string $table, array $candidates): ?string
{
    foreach ($candidates as $cand) {
        if (hpm_column_exists($pdo, $table, $cand)) {
            return $cand;
        }
    }
    return null;
}

$pdo = hpm_merge_pdo();
if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection not available.');
}

$hasPatients = hpm_table_exists($pdo, 'patients');
$hasRecordStatus = $hasPatients && hpm_column_exists($pdo, 'patients', 'record_status');
$hasMergedInto = $hasPatients && hpm_column_exists($pdo, 'patients', 'merged_into_patient_id');
$hasDob = $hasPatients && hpm_column_exists($pdo, 'patients', 'dob');
$hasPatientMerges = hpm_table_exists($pdo, 'patient_merges');

// Handle merge submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'merge_patients' && $hasPatients) {
    if (function_exists('verify_csrf_or_die')) {
        verify_csrf_or_die();
    }

    $sourceId = (int) ($_POST['source_patient_id'] ?? 0);
    $targetId = (int) ($_POST['target_patient_id'] ?? 0);
    $reason = trim((string) ($_POST['reason'] ?? 'Duplicate patient record merge'));

    if ($sourceId <= 0 || $targetId <= 0 || $sourceId === $targetId) {
        if (function_exists('flash_add')) {
            flash_add('error', 'Please select two different valid patients (Source and Target).');
        }
        header('Location: ./merge-patients.php');
        exit;
    }

    try {
        $pdo->beginTransaction();

        $pStmt = $pdo->prepare('SELECT * FROM patients WHERE id IN (:s, :t) FOR UPDATE');
        $pStmt->execute([':s' => $sourceId, ':t' => $targetId]);
        $found = [];
        while ($r = $pStmt->fetch(PDO::FETCH_ASSOC)) {
            $found[(int) $r['id']] = $r;
        }

        if (!isset($found[$sourceId]) || !isset($found[$targetId])) {
            throw new RuntimeException('One or both selected patients were not found.');
        }

        $sourceRow = $found[$sourceId];
        if ($hasRecordStatus && strtolower((string) ($sourceRow['record_status'] ?? '')) === 'merged') {
            throw new RuntimeException('Source patient is already merged.');
        }

        $fkTables = [
            'appointments' => 'patient_id',
            'treatments' => 'patient_id',
            'prescriptions' => 'patient_id',
            'admissions' => 'patient_id',
            'lab_orders' => 'patient_id',
            'vital_signs' => 'patient_id',
        ];

        $movedCounts = [];
        foreach ($fkTables as $tbl => $col) {
            if (hpm_table_exists($pdo, $tbl) && hpm_column_exists($pdo, $tbl, $col)) {
                $upd = $pdo->prepare("UPDATE `{$tbl}` SET `{$col}` = :target WHERE `{$col}` = :source");
                $upd->execute([':target' => $targetId, ':source' => $sourceId]);
                $movedCounts[$tbl] = $upd->rowCount();
            }
        }

        $sets = [];
        $params = [':sid' => $sourceId];
        if ($hasRecordStatus) {
            $sets[] = "record_status = 'merged'";
        }
        if ($hasMergedInto) {
            $sets[] = 'merged_into_patient_id = :tid';
            $params[':tid'] = $targetId;
        }
        if ($sets) {
            $sqlSrc = 'UPDATE patients SET ' . implode(', ', $sets) . ' WHERE id = :sid';
            $pdo->prepare($sqlSrc)->execute($params);
        }

        if ($hasPatientMerges) {
            $cols = ['source_patient_id', 'target_patient_id', 'reason', 'merged_by'];
            $vals = [':src', ':tgt', ':rsn', ':uid'];
            $mParams = [
                ':src' => $sourceId,
                ':tgt' => $targetId,
                ':rsn' => $reason,
                ':uid' => function_exists('current_user_id') ? current_user_id() : null,
            ];

            if (hpm_column_exists($pdo, 'patient_merges', 'moved_summary_json')) {
                $cols[] = 'moved_summary_json';
                $vals[] = ':summary';
                $mParams[':summary'] = json_encode($movedCounts, JSON_UNESCAPED_UNICODE);
            }

            $ins = $pdo->prepare(
                'INSERT INTO patient_merges (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')'
            );
            $ins->execute($mParams);
        }

        if (function_exists('audit_log')) {
            audit_log(
                $pdo,
                'PATIENT_MERGE',
                'patients',
                (string) $sourceId,
                ['source_patient_id' => $sourceId, 'target_patient_id' => $targetId],
                ['merged_into' => $targetId, 'moved_counts' => $movedCounts, 'reason' => $reason]
            );
        }

        $pdo->commit();

        if (function_exists('flash_add')) {
            flash_add('success', "Patient #{$sourceId} merged into #{$targetId}.");
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (function_exists('flash_add')) {
            flash_add('error', 'Merge failed: ' . $e->getMessage());
        }
    }

    header('Location: ./merge-patients.php');
    exit;
}

// Fetch patients list (schema-safe)
$patients = [];
if ($hasPatients) {
    $selectCols = ['id'];
    foreach (['first_name', 'last_name', 'phone'] as $col) {
        if (hpm_column_exists($pdo, 'patients', $col)) {
            $selectCols[] = $col;
        }
    }
    if ($hasDob) {
        $selectCols[] = 'dob';
    }
    if ($hasRecordStatus) {
        $selectCols[] = 'record_status';
    }
    if ($hasMergedInto) {
        $selectCols[] = 'merged_into_patient_id';
    }

    $patients = $pdo->query(
        'SELECT ' . implode(', ', $selectCols) . ' FROM patients ORDER BY id DESC LIMIT 500'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

// Preview counts for selected pair
$previewSource = (int) ($_GET['source_id'] ?? 0);
$previewTarget = (int) ($_GET['target_id'] ?? 0);
$previewCounts = [];
if ($previewSource > 0) {
    foreach (['appointments', 'treatments', 'prescriptions', 'admissions', 'lab_orders', 'vital_signs'] as $tbl) {
        if (hpm_table_exists($pdo, $tbl) && hpm_column_exists($pdo, $tbl, 'patient_id')) {
            $cStmt = $pdo->prepare("SELECT COUNT(*) FROM `{$tbl}` WHERE patient_id = :id");
            $cStmt->execute([':id' => $previewSource]);
            $previewCounts[$tbl] = (int) $cStmt->fetchColumn();
        }
    }
}

// Recent merges (schema-safe ordering)
$recentMerges = [];
$mergePkCol = null;
if ($hasPatientMerges) {
    $mergePkCol = hpm_find_column($pdo, 'patient_merges', ['id', 'merge_id', 'patient_merge_id']);
    $mergeOrderCol = $mergePkCol ?? hpm_find_column($pdo, 'patient_merges', ['created_at', 'merged_at']);
    $orderSql = $mergeOrderCol !== null ? "ORDER BY pm.`{$mergeOrderCol}` DESC" : '';

    $recentMerges = $pdo->query(
        "SELECT pm.*, u.username AS merged_by_name
         FROM patient_merges pm
         LEFT JOIN users u ON u.id = pm.merged_by
         {$orderSql} LIMIT 25"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Merge Patients</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="md:ml-64 max-w-6xl mx-auto p-6">
        <div class="mb-6 flex items-center justify-between">
            <a class="text-blue-600 hover:underline" href="index.php">&larr; Back</a>
            <a class="text-sm text-slate-600 hover:underline" href="audit-logs.php?table_name=patients">View Patient
                Audit Logs</a>
        </div>

        <h2 class="text-xl font-semibold text-slate-800 mb-4">Merge Duplicate Patients</h2>

        <?php if (function_exists('render_flash')) {
            render_flash();
        } ?>

        <?php if (!$hasRecordStatus || !$hasMergedInto || !$hasPatientMerges): ?>
            <div class="mb-4 p-3 rounded border border-amber-300 bg-amber-50 text-amber-900 text-sm">
                Schema check:
                <?php if (!$hasRecordStatus): ?> <code>patients.record_status</code> missing;
                <?php endif; ?>
                <?php if (!$hasMergedInto): ?> <code>patients.merged_into_patient_id</code> missing;
                <?php endif; ?>
                <?php if (!$hasPatientMerges): ?> <code>patient_merges</code> table missing;
                <?php endif; ?>
                Foreign-key transfers still run safely inside a transaction.
            </div>
        <?php endif; ?>

        <form method="post" class="bg-white border rounded p-5 space-y-4 mb-6"
            onsubmit="return confirm('Are you sure you want to merge the Source patient into the Target patient? This transfers records.');">
            <input type="hidden" name="action" value="merge_patients">
            <?php if (function_exists('csrf_token')): ?>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) csrf_token()) ?>">
            <?php endif; ?>

            <div class="grid sm:grid-cols-2 gap-4">
                <label class="block text-sm">
                    <span class="font-medium text-slate-700">Source Patient (Duplicate — will be marked merged)</span>
                    <select name="source_patient_id" required class="mt-1 w-full border rounded px-3 py-2">
                        <option value="">-- Select Source --</option>
                        <?php foreach ($patients as $p): ?>
                            <?php $isMerged = $hasRecordStatus && strtolower((string) ($p['record_status'] ?? '')) === 'merged'; ?>
                            <option value="<?= (int) $p['id'] ?>" <?= $previewSource === (int) $p['id'] ? 'selected' : '' ?>
                                <?= $isMerged ? 'disabled' : '' ?>>
                                #<?= (int) $p['id'] ?> —
                                <?= htmlspecialchars(trim((string) ($p['first_name'] ?? '') . ' ' . (string) ($p['last_name'] ?? ''))) ?>
                                <?= !empty($p['phone']) ? ' (' . htmlspecialchars((string) $p['phone']) . ')' : '' ?>
                                <?= $isMerged ? ' [MERGED]' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="block text-sm">
                    <span class="font-medium text-slate-700">Target Patient (Master — keeps records)</span>
                    <select name="target_patient_id" required class="mt-1 w-full border rounded px-3 py-2">
                        <option value="">-- Select Target --</option>
                        <?php foreach ($patients as $p): ?>
                            <?php $isMerged = $hasRecordStatus && strtolower((string) ($p['record_status'] ?? '')) === 'merged'; ?>
                            <option value="<?= (int) $p['id'] ?>" <?= $previewTarget === (int) $p['id'] ? 'selected' : '' ?>
                                <?= $isMerged ? 'disabled' : '' ?>>
                                #<?= (int) $p['id'] ?> —
                                <?= htmlspecialchars(trim((string) ($p['first_name'] ?? '') . ' ' . (string) ($p['last_name'] ?? ''))) ?>
                                <?= !empty($p['phone']) ? ' (' . htmlspecialchars((string) $p['phone']) . ')' : '' ?>
                                <?= $isMerged ? ' [MERGED]' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <label class="block text-sm">
                <span class="font-medium text-slate-700">Reason / Notes</span>
                <input type="text" name="reason" required placeholder="e.g. Same full name, DOB, and phone number"
                    class="mt-1 w-full border rounded px-3 py-2">
            </label>

            <div class="flex items-center gap-3">
                <button type="submit" class="rounded bg-red-600 text-white px-4 py-2 text-sm hover:bg-red-700">
                    Merge Patients
                </button>
            </div>
        </form>

        <?php if ($previewSource > 0 && $previewCounts): ?>
            <div class="bg-white border rounded p-4 mb-6">
                <h3 class="text-sm font-semibold text-slate-700 mb-2">Records on Source Patient #<?= (int) $previewSource ?>
                </h3>
                <div class="flex flex-wrap gap-3 text-xs">
                    <?php foreach ($previewCounts as $tbl => $cnt): ?>
                        <span class="px-2.5 py-1 rounded border bg-slate-50 font-mono">
                            <?= htmlspecialchars($tbl) ?>: <?= (int) $cnt ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($hasPatientMerges): ?>
            <h3 class="text-lg font-semibold text-slate-800 mb-3">Recent Merges</h3>
            <div class="overflow-x-auto rounded border bg-white">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-700">
                        <tr>
                            <th class="text-left px-3 py-2">ID</th>
                            <th class="text-left px-3 py-2">Source</th>
                            <th class="text-left px-3 py-2">Target</th>
                            <th class="text-left px-3 py-2">Reason</th>
                            <th class="text-left px-3 py-2">By</th>
                            <th class="text-left px-3 py-2">Date</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($recentMerges as $idx => $m): ?>
                            <?php
                            $mergeId = $mergePkCol !== null
                                ? (int) ($m[$mergePkCol] ?? 0)
                                : (int) ($m['id'] ?? $m['merge_id'] ?? $m['patient_merge_id'] ?? ($idx + 1));
                            ?>
                            <tr>
                                <td class="px-3 py-2 font-mono text-xs">#<?= $mergeId ?></td>
                                <td class="px-3 py-2 font-mono text-xs">#<?= (int) ($m['source_patient_id'] ?? 0) ?></td>
                                <td class="px-3 py-2 font-mono text-xs">#<?= (int) ($m['target_patient_id'] ?? 0) ?></td>
                                <td class="px-3 py-2 text-xs"><?= htmlspecialchars((string) ($m['reason'] ?? '')) ?></td>
                                <td class="px-3 py-2 text-xs">
                                    <?= htmlspecialchars((string) ($m['merged_by_name'] ?? ('#' . ($m['merged_by'] ?? '')))) ?>
                                </td>
                                <td class="px-3 py-2 text-xs text-slate-500">
                                    <?= htmlspecialchars((string) ($m['created_at'] ?? $m['merged_at'] ?? '')) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$recentMerges): ?>
                            <tr>
                                <td class="px-4 py-3 text-slate-500" colspan="6">No merges recorded yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</body>

</html>