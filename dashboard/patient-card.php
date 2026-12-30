<?php
require_once __DIR__ . '/../config/rbac.php';
require_roles(['ADMIN', 'RECEPTIONIST', 'MRO', 'NURSE', 'DOCTOR', 'STAFF'], false);
require_once __DIR__ . '/../database.php';

$pdo = db();
$hasPhotoCol = db_has_column('patients', 'photo_path');
$hasMrnCol = db_has_column('patients', 'mrn');

$patients = patients_options(false);
$patientId = isset($_GET['id']) ? (int) $_GET['id'] : (int) ($patients[0]['id'] ?? 0);
$patient = $patientId > 0 ? patients_get($patientId) : null;

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_photo') {
    verify_csrf_or_die();

    $pid = (int) ($_POST['patient_id'] ?? 0);
    $target = $pid > 0 ? patients_get($pid) : null;

    if (!$target) {
        $error = 'Patient not found.';
    } elseif (!$hasPhotoCol) {
        $error = 'Run the SQL migration to add photo_path column on patients.';
    } else {
        $oldPath = (string) ($target['photo_path'] ?? '');
        $uploadDir = __DIR__ . '/../uploads/patients';

        if ($oldPath !== '' && str_starts_with($oldPath, 'uploads/patients/')) {
            $oldFull = realpath(__DIR__ . '/../' . $oldPath);
            $baseReal = realpath($uploadDir);
            if ($oldFull && $baseReal && str_starts_with($oldFull, $baseReal . DIRECTORY_SEPARATOR) && is_file($oldFull)) {
                @unlink($oldFull);
            }
        }

        $stmt = $pdo->prepare('UPDATE patients SET photo_path = NULL WHERE id = ?');
        $stmt->execute([$pid]);

        audit_log($pdo, 'PATIENT_PHOTO_DELETE', 'patients', (string) $pid, ['photo_path' => $oldPath], ['photo_path' => null]);
        $success = 'Patient photo deleted.';
        $patient = patients_get($pid);
        $patientId = $pid;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_photo') {
    verify_csrf_or_die();

    $pid = (int) ($_POST['patient_id'] ?? 0);
    $target = $pid > 0 ? patients_get($pid) : null;

    if (!$target) {
        $error = 'Patient not found.';
    } elseif (!$hasPhotoCol) {
        $error = 'Run the SQL migration to add photo_path column on patients.';
    } elseif (!isset($_FILES['photo']) || ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = 'Please choose a valid image file.';
    } else {
        $file = $_FILES['photo'];
        if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
            $error = 'Image size must be 2MB or less.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = (string) $finfo->file($file['tmp_name']);
            $allowed = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ];

            if (!isset($allowed[$mime])) {
                $error = 'Only JPG, PNG, or WEBP images are allowed.';
            } else {
                $uploadDir = __DIR__ . '/../uploads/patients';
                if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                    $error = 'Could not create upload directory.';
                } else {
                    $ext = $allowed[$mime];
                    $filename = 'patient_' . $pid . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
                    $dest = $uploadDir . '/' . $filename;

                    if (!move_uploaded_file($file['tmp_name'], $dest)) {
                        $error = 'Failed to save uploaded photo.';
                    } else {
                        $relPath = 'uploads/patients/' . $filename;
                        $oldPath = (string) ($target['photo_path'] ?? '');

                        $stmt = $pdo->prepare('UPDATE patients SET photo_path = ? WHERE id = ?');
                        $stmt->execute([$relPath, $pid]);

                        if ($oldPath !== '' && str_starts_with($oldPath, 'uploads/patients/')) {
                            $oldFull = realpath(__DIR__ . '/../' . $oldPath);
                            $baseReal = realpath($uploadDir);
                            if ($oldFull && $baseReal && str_starts_with($oldFull, $baseReal . DIRECTORY_SEPARATOR) && is_file($oldFull)) {
                                @unlink($oldFull);
                            }
                        }

                        audit_log($pdo, 'PATIENT_PHOTO_UPLOAD', 'patients', (string) $pid, ['photo_path' => $oldPath], ['photo_path' => $relPath]);
                        $success = 'Patient photo updated.';
                        $patient = patients_get($pid);
                        $patientId = $pid;
                    }
                }
            }
        }
    }
}

$mrnValue = ($patient && $hasMrnCol && !empty($patient['mrn']))
    ? (string) $patient['mrn']
    : ($patient ? ('MRN-' . str_pad((string) $patient['id'], 6, '0', STR_PAD_LEFT)) : '');

$photoUrl = '';
if ($patient && $hasPhotoCol && !empty($patient['photo_path'])) {
    $rel = ltrim((string) $patient['photo_path'], '/');
    if (str_starts_with($rel, 'uploads/patients/') && is_file(__DIR__ . '/../' . $rel)) {
        $base = rtrim((string) BASE_URL, '/');
        $photoUrl = ($base !== '' ? $base : '') . '/' . $rel;
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Patient ID Card</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @media print {
            .no-print {
                display: none !important;
            }

            body {
                background: #fff !important;
            }

            .print-area {
                margin: 0 !important;
                padding: 0 !important;
            }

            .id-card {
                box-shadow: none !important;
                border: 1px solid #334155 !important;
            }
        }
    </style>
</head>

<body class="bg-gray-50 text-slate-800">
    <div class="no-print">
        <?php include __DIR__ . '/sidebar.php'; ?>
    </div>

    <main class="print-area md:ml-64 max-w-4xl mx-auto p-6">
        <div class="no-print mb-4 flex items-center justify-between">
            <a class="text-blue-600 hover:underline text-sm" href="manage-patients.php">&larr; Back to Patients</a>
            <button type="button" onclick="window.print()"
                class="rounded bg-slate-800 text-white px-4 py-2 text-sm hover:bg-slate-900">
                Print ID Card
            </button>
        </div>

        <?php if ($error !== ''): ?>
            <div class="no-print mb-4 rounded border border-red-200 bg-red-50 text-red-800 px-3 py-2 text-sm">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="no-print mb-4 rounded border border-emerald-200 bg-emerald-50 text-emerald-800 px-3 py-2 text-sm">
                <?= htmlspecialchars($success) ?>
            </div>
        <?php endif; ?>

        <form method="get" class="no-print bg-white border rounded p-4 mb-5 flex flex-wrap gap-3 items-end">
            <label class="block text-sm flex-1 min-w-[220px]">
                Select Patient
                <select name="id" class="mt-1 w-full border rounded px-3 py-2 text-sm">
                    <?php foreach ($patients as $opt): ?>
                        <option value="<?= (int) $opt['id'] ?>" <?= (int) $opt['id'] === $patientId ? 'selected' : '' ?>>
                            #<?= (int) $opt['id'] ?> — <?= htmlspecialchars($opt['first_name'] . ' ' . $opt['last_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">Load Card</button>
        </form>

        <?php if ($patient): ?>
            <div class="id-card bg-white border rounded-xl shadow-sm p-6 max-w-xl">
                <div class="flex items-center justify-between border-b pb-3 mb-4">
                    <div>
                        <div class="text-xs uppercase tracking-wider text-blue-700 font-semibold">HPMRMS Patient ID</div>
                        <div class="text-lg font-bold text-slate-900">Hospital Patient Card</div>
                    </div>
                    <div class="text-right font-mono text-sm font-semibold bg-slate-100 px-3 py-1 rounded">
                        <?= htmlspecialchars($mrnValue) ?>
                    </div>
                </div>

                <div class="flex gap-5 items-start">
                    <div
                        class="w-28 h-32 rounded border bg-slate-100 overflow-hidden flex items-center justify-center shrink-0">
                        <?php if ($photoUrl !== ''): ?>
                            <img src="<?= htmlspecialchars($photoUrl) ?>" alt="Patient Photo"
                                class="w-full h-full object-cover">
                        <?php else: ?>
                            <span class="text-xs text-slate-400 text-center px-2">No Photo</span>
                        <?php endif; ?>
                    </div>

                    <div class="space-y-1.5 text-sm">
                        <div><span class="text-slate-500">Full Name:</span> <strong
                                class="text-slate-900"><?= htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name']) ?></strong>
                        </div>
                        <div><span class="text-slate-500">Gender:</span>
                            <?= htmlspecialchars((string) ($patient['gender'] ?? '-')) ?></div>
                        <div><span class="text-slate-500">Birthdate:</span>
                            <?= htmlspecialchars((string) ($patient['birthdate'] ?? '-')) ?></div>
                        <div><span class="text-slate-500">Phone:</span>
                            <?= htmlspecialchars((string) ($patient['phone'] ?? '-')) ?></div>
                        <div><span class="text-slate-500">Address:</span>
                            <?= htmlspecialchars((string) ($patient['address'] ?? '-')) ?></div>
                    </div>
                </div>
            </div>

            <div class="no-print bg-white border rounded p-4 mt-5 max-w-xl space-y-3">
                <form method="post" enctype="multipart/form-data" class="space-y-3">
                    <input type="hidden" name="action" value="upload_photo">
                    <input type="hidden" name="patient_id" value="<?= (int) $patient['id'] ?>">
                    <input type="hidden" name="csrf_token"
                        value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <label class="block text-sm font-medium text-slate-700">
                        Upload / Replace Patient Photo (JPG, PNG, WEBP — max 2MB)
                        <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required
                            class="mt-1 block w-full text-sm">
                    </label>
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="submit"
                            class="rounded bg-emerald-600 text-white px-4 py-2 text-sm hover:bg-emerald-700">
                            Save Photo
                        </button>
                    </div>
                </form>

                <?php if ($photoUrl !== ''): ?>
                    <form method="post" onsubmit="return confirm('Delete this patient photo?');" class="pt-2 border-t">
                        <input type="hidden" name="action" value="delete_photo">
                        <input type="hidden" name="patient_id" value="<?= (int) $patient['id'] ?>">
                        <input type="hidden" name="csrf_token"
                            value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit"
                            class="rounded border border-red-300 text-red-700 px-4 py-2 text-sm hover:bg-red-50">
                            Delete Photo
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="bg-white border rounded p-4 text-sm text-slate-500">No patient record selected.</div>
        <?php endif; ?>
    </main>
</body>

</html>