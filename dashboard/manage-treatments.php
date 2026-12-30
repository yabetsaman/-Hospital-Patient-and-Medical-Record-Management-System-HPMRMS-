<?php
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../services/treatment_versioning.php';

require_any_role([ROLE_ADMIN, ROLE_RECEPTIONIST, ROLE_DOCTOR]);

$pdo = hpm_versioning_pdo();

$isDoctor = has_role(ROLE_DOCTOR);
$user = current_user();
$userId = (int) ($user['id'] ?? 0) ?: null;

$doctorId = $isDoctor
    ? (int) ($user['linked_doctor_id'] ?? 0)
    : null;

$doctorUnlinked = $isDoctor && !$doctorId;

$patients = patients_options();
$doctors = doctors_options();

$apptsParamId = isset($_GET['appointment_id'])
    ? (int) $_GET['appointment_id']
    : 0;

$appts = appointments_minimal_recent(300);

// CREATE TREATMENT - POST + CSRF
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'create'
) {
    verify_csrf_or_die();

    if ($doctorUnlinked) {
        http_response_code(403);
        exit('Forbidden: Doctor account is not linked.');
    }

    $payload = $_POST;
    if ($isDoctor) {
        $payload['doctor_id'] = $doctorId;
    }

    $newId = treatments_create($payload);

    if ($pdo instanceof PDO) {
        $createdId = is_numeric($newId) ? (int) $newId : (int) $pdo->lastInsertId();
        if ($createdId > 0) {
            $snapshot = treatments_get($createdId) ?: $payload;
            hpm_treatment_snapshot_version($pdo, $createdId, $snapshot, $userId, 'Initial version (v1)');
            if (function_exists('audit_log')) {
                audit_log($pdo, 'TREATMENT_CREATE', 'treatments', (string) $createdId, null, $snapshot);
            }
        }
    }

    flash_add('success', 'Treatment added (v1 recorded).');
    redirect('./manage-treatments.php');
    exit;
}

// UPDATE TREATMENT - POST + CSRF (snapshots previous version before updating)
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'update'
) {
    verify_csrf_or_die();

    if ($doctorUnlinked) {
        http_response_code(403);
        exit('Forbidden: Doctor account is not linked.');
    }

    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid treatment ID.');
    }

    $oldRow = treatments_get($id);
    if (!$oldRow) {
        http_response_code(404);
        exit('Treatment not found.');
    }

    if ($isDoctor && (int) ($oldRow['doctor_id'] ?? 0) !== $doctorId) {
        http_response_code(403);
        exit('Forbidden');
    }

    $reason = trim((string) ($_POST['change_reason'] ?? ''));
    if ($reason === '') {
        flash_add('error', 'Change reason is required when updating a treatment.');
        redirect('./manage-treatments.php?edit=' . $id);
        exit;
    }

    $payload = $_POST;
    if ($isDoctor) {
        $payload['doctor_id'] = $doctorId;
    }

    if ($pdo instanceof PDO) {
        // Ensure baseline v1 exists if this record predates versioning
        if (hpm_treatment_next_version($pdo, $id) === 1) {
            hpm_treatment_snapshot_version($pdo, $id, $oldRow, $userId, 'Baseline snapshot');
        }
    }

    treatments_update($id, $payload);

    if ($pdo instanceof PDO) {
        $newRow = treatments_get($id) ?: array_merge($oldRow, $payload);
        hpm_treatment_snapshot_version($pdo, $id, $newRow, $userId, $reason);

        if (function_exists('hpm_record_treatment_amendment')) {
            hpm_record_treatment_amendment($pdo, $id, $oldRow, $newRow, $reason, $userId);
        }
        if (function_exists('audit_log')) {
            audit_log($pdo, 'TREATMENT_UPDATE', 'treatments', (string) $id, $oldRow, $newRow);
        }
    }

    flash_add('success', 'Treatment updated, version history and amendment saved.');
    redirect('./manage-treatments.php?history=' . $id);
    exit;
}

// DELETE TREATMENT - POST + CSRF
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'delete'
) {
    verify_csrf_or_die();

    if ($isDoctor) {
        http_response_code(403);
        exit('Forbidden');
    }

    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        exit('Invalid treatment ID.');
    }

    $row = treatments_get($id);
    if (!$row) {
        http_response_code(404);
        exit('Treatment not found.');
    }

    treatments_delete($id);

    if ($pdo instanceof PDO && function_exists('audit_log')) {
        audit_log($pdo, 'TREATMENT_DELETE', 'treatments', (string) $id, $row, null);
    }

    flash_add('success', 'Treatment deleted.');
    redirect('./manage-treatments.php');
    exit;
}

// EDIT / HISTORY
$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$historyId = isset($_GET['history']) ? (int) $_GET['history'] : 0;

$editRow = $editId ? treatments_get($editId) : null;

if ($isDoctor && $editId) {
    if (!$editRow || (int) ($editRow['doctor_id'] ?? 0) !== (int) $doctorId) {
        http_response_code(403);
        exit('Forbidden');
    }
}

$activeHistoryId = $editId ?: $historyId;
$versions = ($pdo instanceof PDO && $activeHistoryId > 0)
    ? hpm_treatment_versions_list($pdo, $activeHistoryId)
    : [];

// PAGINATION AND LIST
$p = get_pagination_params(10);

if ($doctorUnlinked) {
    flash_add(
        'error',
        'Your account is not linked to a doctor profile. Please contact an administrator.'
    );
    $rows = [];
    $pages = 1;
} elseif ($isDoctor && $doctorId) {
    $data = treatments_list_for_doctor($doctorId, $p['q'], $p['limit'], $p['offset']);
    $rows = $data['rows'];
    $pages = (int) ceil(max(1, (int) $data['total']) / $p['per']);
} else {
    $data = treatments_list($p['q'], $p['limit'], $p['offset']);
    $rows = $data['rows'];
    $pages = (int) ceil(max(1, (int) $data['total']) / $p['per']);
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Treatments</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="md:ml-64 max-w-6xl mx-auto p-6">

        <div class="mb-6">
            <a class="text-blue-600 hover:underline" href="index.php">&larr; Back</a>
        </div>

        <div class="flex items-center justify-between mb-4">
            <h2 class="text-xl font-semibold text-slate-800">
                <?= $editRow ? 'Edit Treatment' : 'Treatments' ?>
            </h2>

            <?php if (!$doctorUnlinked && !$editRow): ?>
                <a href="#treatment-form"
                    class="inline-flex items-center rounded bg-blue-600 px-3 py-2 text-white hover:bg-blue-700">
                    New Treatment
                </a>
            <?php endif; ?>
        </div>

        <?php render_flash(); ?>

        <!-- SEARCH -->
        <form method="get" class="mb-4 flex gap-2">
            <input class="border rounded px-3 py-2 w-full max-w-sm" name="q"
                placeholder="Search by patient, doctor, diagnosis..." value="<?= htmlspecialchars($p['q']) ?>" />
            <button type="submit"
                class="inline-flex items-center rounded bg-blue-600 text-white px-3 py-2 hover:bg-blue-700">
                Search
            </button>
        </form>

        <!-- TREATMENT FORM -->
        <form id="treatment-form" method="post" class="bg-white border rounded p-4 space-y-4">
            <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>" />
            <?php if ($editRow): ?>
                <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>" />
            <?php endif; ?>

            <?php
            $lockedAppointmentId = 0;
            $defaultPatientId = 0;
            $defaultDoctorId = 0;

            if ($apptsParamId > 0) {
                foreach ($appts as $a) {
                    if ((int) $a['id'] === $apptsParamId) {
                        $lockedAppointmentId = (int) $a['id'];
                        $defaultPatientId = (int) $a['patient_id'];
                        $defaultDoctorId = (int) $a['doctor_id'];
                        break;
                    }
                }
            }

            if ($isDoctor && $doctorId && !$defaultDoctorId) {
                $defaultDoctorId = $doctorId;
            }
            ?>

            <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <label class="block text-sm">
                    Patient
                    <select name="patient_id" id="patient_id" required class="border rounded px-3 py-2 w-full">
                        <?php foreach ($patients as $pt): ?>
                            <?php
                            $sel = $editRow
                                ? (int) $editRow['patient_id'] === (int) $pt['id']
                                : ($defaultPatientId && (int) $pt['id'] === $defaultPatientId);
                            ?>
                            <option value="<?= (int) $pt['id'] ?>" <?= $sel ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pt['first_name'] . ' ' . $pt['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="block text-sm">
                    Doctor
                    <select name="doctor_id" class="border rounded px-3 py-2 w-full" <?= $isDoctor ? 'disabled' : '' ?>>
                        <option value="">-- None --</option>
                        <?php foreach ($doctors as $d): ?>
                            <?php
                            $docSel = $editRow
                                ? (int) ($editRow['doctor_id'] ?? 0) === (int) $d['id']
                                : (
                                    ($defaultDoctorId && (int) $d['id'] === $defaultDoctorId) ||
                                    ($isDoctor && $doctorId === (int) $d['id'])
                                );
                            ?>
                            <option value="<?= (int) $d['id'] ?>" <?= $docSel ? 'selected' : '' ?>>
                                <?= htmlspecialchars($d['first_name'] . ' ' . $d['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($isDoctor && $doctorId): ?>
                        <input type="hidden" name="doctor_id" value="<?= (int) $doctorId ?>" />
                    <?php endif; ?>
                </label>

                <label class="block text-sm">
                    Appointment
                    <select name="appointment_id" id="appointment_id" class="border rounded px-3 py-2 w-full"
                        <?= $lockedAppointmentId ? 'disabled' : '' ?>>
                        <option value="">-- None --</option>
                        <?php foreach ($appts as $a): ?>
                            <?php
                            $keep = true;
                            if (!$editRow) {
                                if ($defaultPatientId && (int) $a['patient_id'] !== $defaultPatientId)
                                    $keep = false;
                                if ($defaultDoctorId && (int) $a['doctor_id'] !== $defaultDoctorId)
                                    $keep = false;
                            }
                            if ($keep):
                                $selected = $editRow
                                    ? ((int) ($editRow['appointment_id'] ?? 0) === (int) $a['id'])
                                    : ($lockedAppointmentId && (int) $a['id'] === $lockedAppointmentId);
                                ?>
                                <option value="<?= (int) $a['id'] ?>" <?= $selected ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($a['appointment_date']) ?>
                                </option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($lockedAppointmentId): ?>
                        <input type="hidden" name="appointment_id" value="<?= (int) $lockedAppointmentId ?>" />
                    <?php endif; ?>
                </label>

                <label class="block text-sm">
                    Treatment Date
                    <input class="w-full border rounded px-3 py-2" type="date" name="treatment_date"
                        value="<?= htmlspecialchars($editRow['treatment_date'] ?? date('Y-m-d')) ?>" required />
                </label>

                <?php if ($editRow): ?>
                    <label class="block text-sm sm:col-span-2">
                        Change Reason (Required for Version History)
                        <input class="w-full border rounded px-3 py-2" type="text" name="change_reason" required
                            placeholder="e.g. Updated diagnosis after lab result" />
                    </label>
                <?php endif; ?>
            </div>

            <label class="block text-sm">
                Diagnosis
                <textarea class="w-full border rounded px-3 py-2"
                    name="diagnosis"><?= htmlspecialchars($editRow['diagnosis'] ?? '') ?></textarea>
            </label>

            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">

            <div class="flex flex-wrap items-center gap-2">
                <button type="submit" class="rounded bg-blue-600 text-white px-3 py-2">
                    <?= $editRow ? 'Update & Save Version' : 'Add' ?>
                </button>

                <?php if ($editRow): ?>
                    <a class="text-slate-600 hover:underline" href="./manage-treatments.php">Cancel</a>
                    <a class="inline-flex items-center px-3 py-2 rounded border border-amber-500 text-amber-800 hover:bg-amber-50"
                        href="treatment-history.php?id=<?= (int) $editRow['id'] ?>">
                        Amendments Timeline
                    </a>
                    <a class="inline-flex items-center px-3 py-2 rounded border border-emerald-600 text-emerald-700 hover:bg-emerald-50"
                        href="manage-prescriptions.php?treatment_id=<?= (int) $editRow['id'] ?>">
                        Add Prescription
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <!-- VERSION HISTORY PANEL -->
        <?php if ($activeHistoryId > 0): ?>
            <div class="mt-6 bg-white border rounded p-4">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="font-semibold text-slate-800">
                        Treatment Version History (#<?= (int) $activeHistoryId ?>)
                    </h3>
                    <div class="flex items-center gap-4">
                        <a class="text-sm text-blue-600 hover:underline"
                            href="treatment-history.php?id=<?= (int) $activeHistoryId ?>">Full Amendment Timeline</a>
                        <a class="text-sm text-slate-600 hover:underline" href="./manage-treatments.php">Close History</a>
                    </div>
                </div>

                <?php if ($versions): ?>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm divide-y">
                            <thead class="bg-slate-50 text-slate-700">
                                <tr>
                                    <th class="text-left px-3 py-2">Version</th>
                                    <th class="text-left px-3 py-2">Date</th>
                                    <th class="text-left px-3 py-2">Diagnosis</th>
                                    <th class="text-left px-3 py-2">Reason</th>
                                    <th class="text-left px-3 py-2">By</th>
                                    <th class="text-left px-3 py-2">Saved At</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <?php foreach ($versions as $v): ?>
                                    <tr>
                                        <td class="px-3 py-2 font-medium">v<?= (int) $v['version_number'] ?></td>
                                        <td class="px-3 py-2"><?= htmlspecialchars((string) $v['treatment_date']) ?></td>
                                        <td class="px-3 py-2"><?= htmlspecialchars((string) ($v['diagnosis'] ?? '')) ?></td>
                                        <td class="px-3 py-2"><?= htmlspecialchars((string) ($v['change_reason'] ?? '')) ?></td>
                                        <td class="px-3 py-2">
                                            <?= htmlspecialchars((string) ($v['changed_by_username'] ?? 'system')) ?>
                                        </td>
                                        <td class="px-3 py-2"><?= htmlspecialchars((string) $v['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="text-sm text-slate-500">No version snapshots recorded for this treatment yet.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- TREATMENTS TABLE -->
        <h2 class="text-lg font-semibold text-slate-800 mt-8">Treatments</h2>

        <div class="overflow-x-auto rounded border bg-white mt-4">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-700">
                    <tr>
                        <th class="text-left px-4 py-2">Date</th>
                        <th class="text-left px-4 py-2">Patient</th>
                        <?php if (!$isDoctor): ?>
                            <th class="text-left px-4 py-2">Doctor</th>
                        <?php endif; ?>
                        <th class="text-left px-4 py-2">Diagnosis</th>
                        <th class="text-right px-4 py-2">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="px-4 py-2"><?= htmlspecialchars($r['treatment_date']) ?></td>
                            <td class="px-4 py-2"><?= htmlspecialchars($r['pf'] . ' ' . $r['pl']) ?></td>
                            <?php if (!$isDoctor): ?>
                                <td class="px-4 py-2"><?= htmlspecialchars(($r['df'] ?? '') . ' ' . ($r['dl'] ?? '')) ?></td>
                            <?php endif; ?>
                            <td class="px-4 py-2"><?= htmlspecialchars($r['diagnosis'] ?? '') ?></td>
                            <td class="px-4 py-2 text-right space-x-2">
                                <?php
                                $own = ($isDoctor && $doctorId && (int) ($r['doctor_id'] ?? 0) === (int) $doctorId);
                                ?>
                                <a class="inline-flex items-center px-3 py-1.5 rounded border border-slate-300 text-slate-700 hover:bg-slate-50"
                                    href="?history=<?= (int) $r['id'] ?>">History</a>
                                <a class="inline-flex items-center px-3 py-1.5 rounded border border-amber-400 text-amber-800 hover:bg-amber-50"
                                    href="treatment-history.php?id=<?= (int) $r['id'] ?>">Amendments</a>
                                <?php if (!$isDoctor || $own): ?>
                                    <a class="inline-flex items-center px-3 py-1.5 rounded border border-blue-600 text-blue-700 hover:bg-blue-50"
                                        href="?edit=<?= (int) $r['id'] ?>">Edit</a>
                                    <a class="inline-flex items-center px-3 py-1.5 rounded border border-emerald-600 text-emerald-700 hover:bg-emerald-50"
                                        href="manage-prescriptions.php?treatment_id=<?= (int) $r['id'] ?>">
                                        Add Prescription
                                    </a>
                                <?php endif; ?>

                                <?php if (!$isDoctor): ?>
                                    <form method="post" class="inline" onsubmit="return confirm('Delete this treatment?')">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                        <button type="submit"
                                            class="inline-flex items-center px-3 py-1.5 rounded border border-red-600 text-red-600 hover:bg-red-50">
                                            Delete
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$rows): ?>
                        <tr>
                            <td class="px-4 py-3" colspan="<?= $isDoctor ? 4 : 5 ?>">No rows</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- PAGINATION -->
        <?php if ($pages > 1): ?>
            <nav aria-label="pagination" class="mt-4">
                <ul class="flex gap-2">
                    <?php for ($i = 1; $i <= $pages; $i++): ?>
                        <li>
                            <a class="px-3 py-1 rounded border <?= $i === $p['page'] ? 'bg-blue-600 text-white border-blue-600' : 'hover:bg-slate-100' ?>"
                                href="?page=<?= $i ?>&per=<?= $p['per'] ?>&q=<?= urlencode($p['q']) ?>">
                                <?= $i ?>
                            </a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        <?php endif; ?>

        <!-- APPOINTMENT AJAX -->
        <script>
            (function () {
                const patientSelect = document.getElementById('patient_id');
                const apptSelect = document.getElementById('appointment_id');

                if (!patientSelect || !apptSelect) return;
                if (apptSelect.hasAttribute('disabled')) return;

                const baseUrl = 'api/appointments_options.php';

                async function refreshAppointments() {
                    const pid = patientSelect.value || '';
                    if (!pid) {
                        apptSelect.innerHTML = '<option value="">-- None --</option>';
                        return;
                    }

                    apptSelect.innerHTML = '<option>Loading…</option>';

                    try {
                        const res = await fetch(baseUrl + '?patient_id=' + encodeURIComponent(pid), {
                            credentials: 'same-origin'
                        });
                        if (!res.ok) throw new Error('Network error');
                        const data = await res.json();

                        const opts = ['<option value="">-- None --</option>'];
                        for (const a of data) {
                            const label = a.appointment_date || ('Appointment #' + a.id);
                            opts.push(`<option value="${a.id}">${label}</option>`);
                        }
                        apptSelect.innerHTML = opts.join('');
                    } catch (e) {
                        apptSelect.innerHTML = '<option value="">-- None --</option>';
                    }
                }

                patientSelect.addEventListener('change', refreshAppointments);
            })();
        </script>

    </main>
</body>

</html>