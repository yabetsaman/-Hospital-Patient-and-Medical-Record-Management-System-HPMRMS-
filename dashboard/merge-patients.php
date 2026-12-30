<?php
require_once __DIR__ . '/../config/rbac.php';
require_roles(['RECEPTIONIST', 'DOCTOR', 'NURSE', 'MRO', 'LAB', 'STAFF', 'ADMIN']);
require_once __DIR__ . '/../database.php';
require_any_role([ROLE_ADMIN, ROLE_STAFF, ROLE_DOCTOR, ROLE_LAB, ROLE_NURSE, ROLE_RECEPTIONIST, ROLE_MRO]);
$isDoctor = has_role(ROLE_DOCTOR);

function hpm_db_pdo(): ?PDO
{
    global $pdo;
    if (isset($pdo) && $pdo instanceof PDO) {
        return $pdo;
    }
    if (function_exists('db')) {
        $conn = db();
        if ($conn instanceof PDO) {
            return $conn;
        }
    }
    return null;
}

function hpm_norm_phone(?string $phone): string
{
    return preg_replace('/\D+/', '', (string) $phone);
}

function hpm_has_mrn_column(?PDO $conn): bool
{
    if (!$conn) {
        return false;
    }
    try {
        $stmt = $conn->query("SHOW COLUMNS FROM patients LIKE 'mrn'");
        return (bool) $stmt->fetch();
    } catch (Throwable $e) {
        return false;
    }
}

function hpm_find_duplicates(?PDO $conn, array $input, bool $hasMrn): array
{
    if (!$conn) {
        return [];
    }
    $phone = hpm_norm_phone($input['phone'] ?? '');
    $fn = trim((string) ($input['first_name'] ?? ''));
    $ln = trim((string) ($input['last_name'] ?? ''));
    $dob = trim((string) ($input['birthdate'] ?? ''));

    $mrnSelect = $hasMrn ? 'mrn' : 'NULL AS mrn';
    $sql = "SELECT id, {$mrnSelect}, first_name, last_name, birthdate, phone
          FROM patients
          WHERE (:phone <> '' AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '+', ''), '(', '') LIKE :phone_like)
             OR (:fn <> '' AND :ln <> '' AND :dob <> '' AND LOWER(first_name) = LOWER(:fn) AND LOWER(last_name) = LOWER(:ln) AND birthdate = :dob)
          LIMIT 5";
    $stmt = $conn->prepare($sql);
    $stmt->execute([
        ':phone' => $phone,
        ':phone_like' => '%' . $phone . '%',
        ':fn' => $fn,
        ':ln' => $ln,
        ':dob' => $dob,
    ]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function hpm_next_mrn(?PDO $conn, bool $hasMrn): string
{
    $prefix = 'HPM-' . date('Y') . '-';
    if (!$conn || !$hasMrn) {
        return $prefix . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
    }
    $stmt = $conn->prepare('SELECT mrn FROM patients WHERE mrn LIKE :p ORDER BY id DESC LIMIT 1');
    $stmt->execute([':p' => $prefix . '%']);
    $last = $stmt->fetchColumn();
    $num = ($last && preg_match('/(\d+)$/', (string) $last, $m)) ? ((int) $m[1] + 1) : 1;
    return $prefix . str_pad((string) $num, 6, '0', STR_PAD_LEFT);
}

$conn = hpm_db_pdo();
$hasMrn = hpm_has_mrn_column($conn);
$duplicates = [];
$draftInput = null;

// Create patient
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
    if ($isDoctor) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    verify_csrf_or_die();

    $confirmed = ($_POST['confirm_duplicate'] ?? '') === '1';
    $duplicates = hpm_find_duplicates($conn, $_POST, $hasMrn);

    if ($duplicates && !$confirmed) {
        $draftInput = $_POST;
        flash_add('warning', 'Possible duplicate patient found. Confirm to save anyway.');
    } else {
        if (empty($_POST['mrn'])) {
            $_POST['mrn'] = hpm_next_mrn($conn, $hasMrn);
        }
        $newId = patients_create($_POST);
        if ($conn && function_exists('audit_log')) {
            audit_log($conn, 'PATIENT_CREATE', 'patients', (string) $newId, null, ['mrn' => $_POST['mrn']]);
        }
        flash_add('success', 'Patient added.');
        redirect('./manage-patients.php');
        exit;
    }
}

// Update patient
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
    if ($isDoctor) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    verify_csrf_or_die();

    $id = (int) ($_POST['id'] ?? 0);

    if ($id > 0) {
        $existing = patients_get($id);
        if (!empty($existing['mrn'])) {
            $_POST['mrn'] = $existing['mrn'];
        } else {
            unset($_POST['mrn']);
        }
        patients_update($id, $_POST);
        if ($conn && function_exists('audit_log')) {
            audit_log($conn, 'PATIENT_UPDATE', 'patients', (string) $id, $existing, $_POST);
        }
        flash_add('success', 'Patient updated.');
    }

    redirect('./manage-patients.php');
    exit;
}

// Delete patient (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if ($isDoctor) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }

    verify_csrf_or_die();

    $id = (int) ($_POST['id'] ?? 0);

    if ($id > 0) {
        $existing = patients_get($id);
        patients_delete($id);
        if ($conn && function_exists('audit_log')) {
            audit_log($conn, 'PATIENT_DELETE', 'patients', (string) $id, $existing, null);
        }
        flash_add('success', 'Patient deleted.');
    }

    redirect('./manage-patients.php');
    exit;
}

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId ? patients_get($editId) : null;
$formRow = $editRow ?: $draftInput;
$isEditing = (bool) $editRow;

$p = get_pagination_params(10);
$data = patients_list($p['q'], $p['limit'], $p['offset']);
$rows = $data['rows'];
$pages = (int) ceil(max(1, (int) $data['total']) / $p['per']);
?>
<!doctype html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Patients</title>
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
                <?= $isDoctor ? 'Patients' : ($isEditing ? 'Edit Patient' : 'Patients') ?>
            </h2>

            <?php if (!$isDoctor && !$isEditing): ?>
                <a href="#patient-form"
                    class="inline-flex items-center rounded bg-blue-600 px-3 py-2 text-white hover:bg-blue-700">
                    New Patient
                </a>
            <?php endif; ?>
        </div>

        <?php render_flash(); ?>

        <?php if ($duplicates): ?>
            <div class="mb-4 rounded border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
                <div class="font-semibold mb-1">Possible duplicate patient records</div>
                <ul class="list-disc ml-5 space-y-1">
                    <?php foreach ($duplicates as $d): ?>
                        <li>
                            <?= htmlspecialchars(
                                ($d['mrn'] ?? 'No MRN') . ' — ' .
                                ($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? '') .
                                (!empty($d['birthdate']) ? ' (DOB: ' . $d['birthdate'] . ')' : '') .
                                (!empty($d['phone']) ? ' (Phone: ' . $d['phone'] . ')' : '')
                            ) ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="get" class="mb-4 flex gap-2">
            <input class="border rounded px-3 py-2 w-full max-w-sm" name="q"
                placeholder="Search patients by name, MRN, phone, email..." value="<?= htmlspecialchars($p['q']) ?>" />

            <button type="submit"
                class="inline-flex items-center rounded bg-blue-600 text-white px-3 py-2 hover:bg-blue-700">
                Search
            </button>
        </form>

        <?php if (!$isDoctor): ?>
            <form id="patient-form" method="post" class="bg-white border rounded p-4 space-y-4">

                <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'create' ?>" />

                <?php if ($isEditing): ?>
                    <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>" />
                <?php endif; ?>

                <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">

                    <label class="block text-sm">
                        MRN
                        <input class="w-full border rounded px-3 py-2 bg-slate-100 font-mono text-xs" name="mrn" readonly
                            value="<?= htmlspecialchars($formRow['mrn'] ?? 'Auto-generated') ?>" />
                    </label>

                    <label class="block text-sm">
                        First Name
                        <input class="w-full border rounded px-3 py-2" name="first_name"
                            value="<?= htmlspecialchars($formRow['first_name'] ?? '') ?>" required />
                    </label>

                    <label class="block text-sm">
                        Last Name
                        <input class="w-full border rounded px-3 py-2" name="last_name"
                            value="<?= htmlspecialchars($formRow['last_name'] ?? '') ?>" required />
                    </label>

                    <label class="block text-sm">
                        Gender
                        <select class="w-full border rounded px-3 py-2" name="gender">
                            <option value="">--</option>
                            <?php foreach (['male', 'female', 'other'] as $g): ?>
                                <option value="<?= $g ?>" <?= ($formRow['gender'] ?? '') === $g ? 'selected' : '' ?>>
                                    <?= ucfirst($g) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="block text-sm">
                        Birthdate
                        <input class="w-full border rounded px-3 py-2" name="birthdate" type="date"
                            value="<?= htmlspecialchars($formRow['birthdate'] ?? '') ?>" />
                    </label>

                    <label class="block text-sm">
                        Phone
                        <input class="w-full border rounded px-3 py-2" name="phone"
                            value="<?= htmlspecialchars($formRow['phone'] ?? '') ?>" />
                    </label>

                    <label class="block text-sm">
                        Email
                        <input class="w-full border rounded px-3 py-2" name="email" type="email"
                            value="<?= htmlspecialchars($formRow['email'] ?? '') ?>" />
                    </label>

                </div>

                <label class="block text-sm">
                    Address
                    <textarea class="w-full border rounded px-3 py-2"
                        name="address"><?= htmlspecialchars($formRow['address'] ?? '') ?></textarea>
                </label>

                <?php if ($duplicates): ?>
                    <label class="inline-flex items-center gap-2 text-sm text-amber-900">
                        <input type="checkbox" name="confirm_duplicate" value="1" required>
                        Confirm saving despite possible duplicate MRN/record.
                    </label>
                <?php endif; ?>

                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">

                <div class="flex items-center gap-2">
                    <button class="rounded bg-blue-600 text-white px-3 py-2">
                        <?= $isEditing ? 'Update' : 'Add' ?>
                    </button>

                    <?php if ($isEditing || $draftInput): ?>
                        <a class="text-slate-600 hover:underline" href="./manage-patients.php">Cancel</a>
                    <?php endif; ?>
                </div>

            </form>
        <?php endif; ?>

        <h2 class="text-lg font-semibold text-slate-800 mt-8">
            Recent Patients
        </h2>

        <div class="overflow-x-auto rounded border bg-white mt-4">
            <table class="min-w-full text-sm">

                <thead class="bg-slate-50 text-slate-700">
                    <tr>
                        <th class="text-left px-4 py-2">ID</th>
                        <th class="text-left px-4 py-2">MRN</th>
                        <th class="text-left px-4 py-2">Name</th>
                        <th class="text-left px-4 py-2">Gender</th>
                        <th class="text-left px-4 py-2">Phone</th>
                        <th class="text-left px-4 py-2">Email</th>

                        <?php if (!$isDoctor): ?>
                            <th class="px-4 py-2 text-right">Actions</th>
                        <?php endif; ?>
                    </tr>
                </thead>

                <tbody class="divide-y">

                    <?php foreach ($rows as $r): ?>
                        <tr>

                            <td class="px-4 py-2">
                                <?= (int) $r['id'] ?>
                            </td>

                            <td class="px-4 py-2 font-mono text-xs">
                                <?= htmlspecialchars($r['mrn'] ?? '-') ?>
                            </td>

                            <td class="px-4 py-2">
                                <?= htmlspecialchars($r['first_name'] . ' ' . $r['last_name']) ?>
                            </td>

                            <td class="px-4 py-2">
                                <?php
                                $g = strtolower($r['gender'] ?? '');
                                $gbg = $g === 'male'
                                    ? 'bg-blue-50 text-blue-700 border-blue-200'
                                    : ($g === 'female'
                                        ? 'bg-pink-50 text-pink-700 border-pink-200'
                                        : 'bg-slate-50 text-slate-700 border-slate-200');
                                ?>

                                <span class="inline-flex items-center px-2 py-0.5 rounded border text-xs <?= $gbg ?>">
                                    <?= $g ? ucfirst($g) : '-' ?>
                                </span>
                            </td>

                            <td class="px-4 py-2">
                                <?= htmlspecialchars($r['phone'] ?? '') ?>
                            </td>

                            <td class="px-4 py-2">
                                <?= htmlspecialchars($r['email'] ?? '') ?>
                            </td>

                            <?php if (!$isDoctor): ?>
                                <td class="px-4 py-2 text-right space-x-2 whitespace-nowrap">

                                    <a class="inline-flex items-center px-3 py-1.5 rounded border border-blue-600 text-blue-700 hover:bg-blue-50"
                                        href="?edit=<?= (int) $r['id'] ?>">
                                        Edit
                                    </a>

                                    <form method="post" action="./manage-patients.php" class="inline"
                                        onsubmit="return confirm('Delete this patient?')">

                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">

                                        <input type="hidden" name="action" value="delete">

                                        <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">

                                        <button type="submit"
                                            class="inline-flex items-center px-3 py-1.5 rounded border border-red-600 text-red-600 hover:bg-red-50">
                                            Delete
                                        </button>

                                    </form>

                                    <a class="inline-flex items-center px-3 py-1.5 rounded border border-emerald-600 text-emerald-700 hover:bg-emerald-50"
                                        href="manage-rooms.php?patient_id=<?= (int) $r['id'] ?>">
                                        Admit
                                    </a>

                                    <a class="inline-flex items-center px-2.5 py-1.5 rounded border border-slate-200 text-slate-700 hover:bg-slate-50"
                                        href="patient-card.php?id=<?= (int) $r['id'] ?>">
                                        ID Card
                                    </a>

                                </td>
                            <?php endif; ?>

                        </tr>
                    <?php endforeach; ?>

                    <?php if (!$rows): ?>
                        <tr>
                            <td class="px-4 py-3" colspan="<?= $isDoctor ? 6 : 7 ?>">No rows</td>
                        </tr>
                    <?php endif; ?>

                </tbody>
            </table>
        </div>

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

    </main>
</body>

</html>