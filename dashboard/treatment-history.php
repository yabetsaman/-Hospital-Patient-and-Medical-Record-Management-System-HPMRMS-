<?php
require_once __DIR__ . '/../config/rbac.php';
require_roles(['ADMIN', 'DOCTOR', 'NURSE', 'MRO'], false);
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/treatment_versioning.php';
require_once __DIR__ . '/../services/treatment_versioning.php';

$pdo = db();
$user = current_user();
$userId = isset($user['id']) ? (int) $user['id'] : null;
$isDoctor = has_role('DOCTOR');
$doctorId = $isDoctor ? (int) ($user['linked_doctor_id'] ?? 0) : null;
$canAmend = has_role('ADMIN') || ($isDoctor && $doctorId > 0);

$treatmentId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$treatment = null;
$accessDenied = false;

if ($treatmentId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM treatments WHERE id = ? LIMIT 1');
    $stmt->execute([$treatmentId]);
    $treatment = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($treatment && $isDoctor && (int) ($treatment['doctor_id'] ?? 0) !== $doctorId) {
        $accessDenied = true;
        $treatment = null;
    }
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_amendment') {
    verify_csrf_or_die();

    if (!$canAmend) {
        http_response_code(403);
        exit('Forbidden');
    }

    $tid = (int) ($_POST['treatment_id'] ?? 0);
    $reason = trim((string) ($_POST['amendment_reason'] ?? ''));

    $stmt = $pdo->prepare('SELECT * FROM treatments WHERE id = ? LIMIT 1');
    $stmt->execute([$tid]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$current) {
        $error = 'Treatment record not found.';
    } elseif ($isDoctor && (int) ($current['doctor_id'] ?? 0) !== $doctorId) {
        http_response_code(403);
        exit('Forbidden: You can only amend your own treatments.');
    } elseif ($reason === '') {
        $error = 'Please enter an amendment reason.';
    } else {
        $updated = $current;
        $changed = false;

        if (array_key_exists('notes', $current) && isset($_POST['notes'])) {
            $newNotes = trim((string) $_POST['notes']);
            if ($newNotes !== (string) ($current['notes'] ?? '')) {
                $updated['notes'] = $newNotes;
                $changed = true;
            }
        }
        if (array_key_exists('diagnosis', $current) && isset($_POST['diagnosis'])) {
            $newDiag = trim((string) $_POST['diagnosis']);
            if ($newDiag !== (string) ($current['diagnosis'] ?? '')) {
                $updated['diagnosis'] = $newDiag;
                $changed = true;
            }
        }

        if ($changed) {
            $setParts = [];
            $params = [];
            if (array_key_exists('notes', $updated) && array_key_exists('notes', $current)) {
                $setParts[] = 'notes = ?';
                $params[] = $updated['notes'];
            }
            if (array_key_exists('diagnosis', $updated) && array_key_exists('diagnosis', $current)) {
                $setParts[] = 'diagnosis = ?';
                $params[] = $updated['diagnosis'];
            }
            if ($setParts) {
                $params[] = $tid;
                $pdo->prepare('UPDATE treatments SET ' . implode(', ', $setParts) . ' WHERE id = ?')->execute($params);
            }
        }

        if (function_exists('hpm_treatment_snapshot_version')) {
            hpm_treatment_snapshot_version($pdo, $tid, $updated, $userId, 'Amendment: ' . $reason);
        }
        hpm_record_treatment_amendment($pdo, $tid, $current, $updated, $reason, $userId);
        if (function_exists('audit_log')) {
            audit_log($pdo, 'TREATMENT_AMENDMENT', 'treatments', (string) $tid, $current, $updated);
        }

        $success = 'Amendment recorded in timeline and version snapshot saved.';
        $treatmentId = $tid;
        $treatment = $updated;
    }
}

$amendments = $treatment ? hpm_get_treatment_amendments($pdo, (int) $treatment['id']) : [];
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Treatment History &amp; Amendments</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50 text-slate-800">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="md:ml-64 max-w-5xl mx-auto p-6 space-y-6">
        <div class="flex items-center justify-between">
            <div>
                <a class="text-blue-600 hover:underline text-sm" href="manage-treatments.php">&larr; Back to
                    Treatments</a>
                <h1 class="text-2xl font-bold text-slate-900 mt-1">Medical Record History &amp; Amendments</h1>
            </div>
        </div>

        <?php if ($accessDenied): ?>
            <div class="rounded border border-red-200 bg-red-50 text-red-800 px-4 py-3 text-sm">
                Forbidden: You do not have permission to view another doctor's treatment history.
            </div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <div class="rounded border border-red-200 bg-red-50 text-red-800 px-4 py-3 text-sm">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="rounded border border-emerald-200 bg-emerald-50 text-emerald-800 px-4 py-3 text-sm">
                <?= htmlspecialchars($success) ?>
            </div>
        <?php endif; ?>

        <form method="get" class="bg-white border rounded-lg p-4 flex gap-3 items-end max-w-md">
            <label class="block text-sm flex-1">
                Treatment ID
                <input type="number" name="id" min="1" value="<?= $treatmentId > 0 ? $treatmentId : '' ?>"
                    class="mt-1 w-full border rounded px-3 py-2 text-sm" required>
            </label>
            <button class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">Load</button>
        </form>

        <?php if (!$treatment): ?>
            <div class="bg-white border rounded-lg p-5 text-sm text-slate-500">
                Select or enter a valid Treatment ID (e.g. <code>?id=1</code>) to view its amendment timeline.
            </div>
        <?php else: ?>
            <div class="bg-white border rounded-lg p-5">
                <h2 class="text-base font-semibold text-slate-900 mb-2">Current Treatment Snapshot
                    (#<?= (int) $treatment['id'] ?>)</h2>
                <pre
                    class="bg-slate-50 border rounded p-3 text-xs overflow-x-auto"><?= htmlspecialchars(json_encode($treatment, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
            </div>

            <?php if ($canAmend): ?>
                <form method="post" class="bg-white border rounded-lg p-5 space-y-3">
                    <h2 class="text-base font-semibold text-slate-900">Record Amendment</h2>
                    <input type="hidden" name="action" value="add_amendment">
                    <input type="hidden" name="treatment_id" value="<?= (int) $treatment['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">

                    <?php if (array_key_exists('diagnosis', $treatment)): ?>
                        <label class="block text-sm">
                            Updated Diagnosis
                            <textarea name="diagnosis" rows="2"
                                class="mt-1 w-full border rounded px-3 py-2 text-sm"><?= htmlspecialchars((string) ($treatment['diagnosis'] ?? '')) ?></textarea>
                        </label>
                    <?php endif; ?>

                    <?php if (array_key_exists('notes', $treatment)): ?>
                        <label class="block text-sm">
                            Updated Notes
                            <textarea name="notes" rows="3"
                                class="mt-1 w-full border rounded px-3 py-2 text-sm"><?= htmlspecialchars((string) ($treatment['notes'] ?? '')) ?></textarea>
                        </label>
                    <?php endif; ?>

                    <label class="block text-sm">
                        Reason for Amendment (Required)
                        <input type="text" name="amendment_reason" required
                            placeholder="e.g. Corrected dosage note after lab review"
                            class="mt-1 w-full border rounded px-3 py-2 text-sm">
                    </label>

                    <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                        Save Amendment
                    </button>
                </form>
            <?php endif; ?>

            <div class="bg-white border rounded-lg p-5 space-y-4">
                <h2 class="text-base font-semibold text-slate-900">Amendment Timeline</h2>
                <?php if (!$amendments): ?>
                    <p class="text-sm text-slate-500">No amendments recorded yet for this treatment.</p>
                <?php else: ?>
                    <ol class="relative border-l border-slate-200 ml-3 space-y-5">
                        <?php foreach ($amendments as $am): ?>
                            <li class="ml-5">
                                <div class="text-sm font-semibold text-slate-900">
                                    Version v<?= (int) $am['version_no'] ?> —
                                    <?= htmlspecialchars((string) $am['amendment_reason']) ?>
                                </div>
                                <div class="text-xs text-slate-500 mt-0.5">
                                    By:
                                    <?= htmlspecialchars((string) ($am['amended_by_name'] ?? ('User #' . ($am['amended_by'] ?? 'N/A')))) ?>
                                    <?= !empty($am['amended_by_role']) ? '(' . htmlspecialchars((string) $am['amended_by_role']) . ')' : '' ?>
                                    • At: <?= htmlspecialchars((string) $am['amended_at']) ?>
                                </div>
                                <details class="mt-2">
                                    <summary class="cursor-pointer text-xs text-blue-600 hover:underline">View Old / New Snapshot
                                    </summary>
                                    <div class="grid md:grid-cols-2 gap-3 mt-2">
                                        <pre
                                            class="bg-slate-50 border rounded p-2 text-xs overflow-x-auto"><?= htmlspecialchars((string) $am['old_snapshot']) ?></pre>
                                        <pre
                                            class="bg-slate-50 border rounded p-2 text-xs overflow-x-auto"><?= htmlspecialchars((string) $am['new_snapshot']) ?></pre>
                                    </div>
                                </details>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </main>
</body>

</html>