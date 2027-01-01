<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_roles(['ADMIN', 'RECEPTIONIST', 'MRO', 'NURSE', 'DOCTOR', 'STAFF'], false);
require_once __DIR__ . '/../database.php';

$pdo = db();
$hasPhotoCol = function_exists('db_has_column') ? db_has_column('patients', 'photo_path') : false;
$hasMrnCol = function_exists('db_has_column') ? db_has_column('patients', 'mrn') : false;

$patients = patients_options(false);
$patientId = isset($_GET['id'])
    ? (int) $_GET['id']
    : (int) ($patients[0]['id'] ?? 0);

$patient = $patientId > 0 ? patients_get($patientId) : null;

$error = '';
$success = '';

$h = static function ($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

$baseUrl = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '..';

/*
|--------------------------------------------------------------------------
| Helper: Safe delete old patient photo
|--------------------------------------------------------------------------
*/
$deletePhotoFile = static function (?string $relPath, string $uploadDir): void {
    $rel = ltrim((string) $relPath, '/');
    if ($rel === '' || !str_starts_with($rel, 'uploads/patients/')) {
        return;
    }

    $baseReal = realpath($uploadDir);
    $oldFull = realpath(__DIR__ . '/../' . $rel);

    if (
        $oldFull !== false
        && $baseReal !== false
        && str_starts_with($oldFull, $baseReal . DIRECTORY_SEPARATOR)
        && is_file($oldFull)
    ) {
        @unlink($oldFull);
    }
};

/*
|--------------------------------------------------------------------------
| Safe patient photo deletion
|--------------------------------------------------------------------------
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'delete_photo'
) {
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

        $deletePhotoFile($oldPath, $uploadDir);

        $stmt = $pdo->prepare('UPDATE patients SET photo_path = NULL WHERE id = ?');
        $stmt->execute([$pid]);

        if (function_exists('audit_log')) {
            audit_log(
                $pdo,
                'PATIENT_PHOTO_DELETE',
                'patients',
                (string) $pid,
                ['photo_path' => $oldPath],
                ['photo_path' => null]
            );
        }

        $success = 'Patient photo deleted successfully.';
        $patient = patients_get($pid);
        $patientId = $pid;
    }
}

/*
|--------------------------------------------------------------------------
| Patient photo upload / replacement
|--------------------------------------------------------------------------
*/
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'upload_photo'
) {
    verify_csrf_or_die();

    $pid = (int) ($_POST['patient_id'] ?? 0);
    $target = $pid > 0 ? patients_get($pid) : null;

    if (!$target) {
        $error = 'Patient not found.';
    } elseif (!$hasPhotoCol) {
        $error = 'Run the SQL migration to add photo_path column on patients.';
    } elseif (
        !isset($_FILES['photo'])
        || ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    ) {
        $error = 'Please choose a valid image file.';
    } else {
        $file = $_FILES['photo'];
        $tmpName = (string) ($file['tmp_name'] ?? '');

        if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
            $error = 'Image size must be 2MB or less.';
        } elseif (!is_uploaded_file($tmpName)) {
            $error = 'Invalid uploaded file.';
        } else {
            $mime = '';
            if (class_exists('finfo')) {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = (string) $finfo->file($tmpName);
            }

            $imgInfo = @getimagesize($tmpName);

            $allowed = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ];

            if (!isset($allowed[$mime]) || $imgInfo === false) {
                $error = 'Only JPG, PNG, or WEBP images are allowed.';
            } else {
                $uploadDir = __DIR__ . '/../uploads/patients';

                if (
                    !is_dir($uploadDir)
                    && !mkdir($uploadDir, 0755, true)
                    && !is_dir($uploadDir)
                ) {
                    $error = 'Could not create upload directory.';
                } else {
                    $ext = $allowed[$mime];
                    $filename = 'patient_' . $pid . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
                    $dest = $uploadDir . '/' . $filename;

                    if (!move_uploaded_file($tmpName, $dest)) {
                        $error = 'Failed to save uploaded photo.';
                    } else {
                        $relPath = 'uploads/patients/' . $filename;
                        $oldPath = (string) ($target['photo_path'] ?? '');

                        $stmt = $pdo->prepare('UPDATE patients SET photo_path = ? WHERE id = ?');
                        $stmt->execute([$relPath, $pid]);

                        $deletePhotoFile($oldPath, $uploadDir);

                        if (function_exists('audit_log')) {
                            audit_log(
                                $pdo,
                                'PATIENT_PHOTO_UPLOAD',
                                'patients',
                                (string) $pid,
                                ['photo_path' => $oldPath],
                                ['photo_path' => $relPath]
                            );
                        }

                        $success = 'Patient photo updated successfully.';
                        $patient = patients_get($pid);
                        $patientId = $pid;
                    }
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Patient ID data
|--------------------------------------------------------------------------
*/
$mrnValue = ($patient && $hasMrnCol && !empty($patient['mrn']))
    ? (string) $patient['mrn']
    : ($patient
        ? 'MRN-' . str_pad((string) $patient['id'], 6, '0', STR_PAD_LEFT)
        : '');

$fullName = $patient
    ? trim((string) ($patient['first_name'] ?? '') . ' ' . (string) ($patient['last_name'] ?? ''))
    : '';

$initials = '';
if ($fullName !== '') {
    $nameParts = preg_split('/\s+/u', trim($fullName)) ?: [];
    $firstChar = $nameParts[0] ?? '';
    $secondChar = $nameParts[1] ?? '';

    $part1 = function_exists('mb_substr') ? mb_substr($firstChar, 0, 1, 'UTF-8') : substr($firstChar, 0, 1);
    $part2 = function_exists('mb_substr') ? mb_substr($secondChar, 0, 1, 'UTF-8') : substr($secondChar, 0, 1);

    $initials = function_exists('mb_strtoupper')
        ? mb_strtoupper($part1 . $part2, 'UTF-8')
        : strtoupper($part1 . $part2);
}

$photoUrl = '';
if ($patient && $hasPhotoCol && !empty($patient['photo_path'])) {
    $rel = ltrim((string) $patient['photo_path'], '/');
    $fullFile = __DIR__ . '/../' . $rel;

    if (str_starts_with($rel, 'uploads/patients/') && is_file($fullFile)) {
        $ver = (string) @filemtime($fullFile);
        $photoUrl = $baseUrl . '/' . $rel . ($ver !== '' ? '?v=' . urlencode($ver) : '');
    }
}

$gender = (string) ($patient['gender'] ?? 'Not specified');
$birthdate = (string) ($patient['birthdate'] ?? 'Not specified');
$phone = (string) ($patient['phone'] ?? 'Not provided');
$address = (string) ($patient['address'] ?? 'Not provided');
$csrfToken = function_exists('csrf_token') ? (string) csrf_token() : '';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Patient ID Card | HPMRMS</title>

    <script src="https://cdn.tailwindcss.com"></script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
        rel="stylesheet">

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', 'Noto Sans Ethiopic', sans-serif;
            background: #f4f7fb;
        }

        .page-header {
            background: radial-gradient(circle at 90% 10%, rgba(255,255,255,.16), transparent 28%),
                linear-gradient(120deg, #0f766e 0%, #0f4c81 55%, #172554 100%);
        }

        .card-shadow {
            box-shadow: 0 12px 35px rgba(15, 23, 42, .07),
                0 2px 8px rgba(15, 23, 42, .03);
            transition: transform 0.24s cubic-bezier(0.22, 1, 0.36, 1),
                box-shadow 0.24s cubic-bezier(0.22, 1, 0.36, 1),
                border-color 0.24s ease;
        }

        .card-shadow:hover,
        .card-shadow:focus-within {
            transform: translate3d(0, -4px, 0);
            box-shadow: 0 20px 40px rgba(15, 23, 42, .11),
                0 4px 12px rgba(15, 23, 42, .05);
            border-color: #cbd5e1;
        }

        .id-card {
            position: relative;
            overflow: hidden;
            border-radius: 20px;
            background: #fff;
            border: 1px solid #e2e8f0;
        }

        .id-card::before {
            content: "";
            position: absolute;
            inset: 0 0 auto;
            height: 8px;
            background: linear-gradient(90deg, #0f766e, #2563eb, #38bdf8);
        }

        .patient-photo {
            width: 132px;
            height: 152px;
            object-fit: cover;
            border-radius: 14px;
            border: 3px solid #fff;
            box-shadow: 0 3px 15px rgba(15, 23, 42, .12);
        }

        .photo-placeholder {
            width: 132px;
            height: 152px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(145deg, #e0f2fe, #ccfbf1);
            color: #0f766e;
            font-size: 34px;
            font-weight: 800;
            border: 1px solid #bae6fd;
        }

        .detail-item {
            border-bottom: 1px solid #eef2f7;
            padding: 12px 0;
        }

        .detail-item:last-child {
            border-bottom: 0;
        }

        .field-label {
            color: #64748b;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .07em;
            text-transform: uppercase;
        }

        .field-value {
            color: #0f172a;
            font-size: 13px;
            font-weight: 600;
            margin-top: 5px;
            overflow-wrap: anywhere;
        }

        .form-control {
            width: 100%;
            border: 1px solid #cbd5e1;
            background: #fff;
            border-radius: 10px;
            padding: 11px 13px;
            font-size: 13px;
            color: #0f172a;
            outline: none;
            transition: border-color .2s, box-shadow .2s;
        }

        .form-control:focus {
            border-color: #0f766e;
            box-shadow: 0 0 0 3px rgba(15, 118, 110, .12);
        }

        .action-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border-radius: 10px;
            padding: 11px 16px;
            font-size: 13px;
            font-weight: 700;
            transition: .2s ease;
            cursor: pointer;
        }

        .action-button:hover {
            transform: translateY(-2px);
        }

        .action-button:active {
            transform: translateY(0) scale(0.98);
        }

        .upload-zone {
            border: 1.5px dashed #cbd5e1;
            border-radius: 14px;
            padding: 22px;
            background: #f8fafc;
            transition: .2s ease;
        }

        .upload-zone:hover {
            border-color: #0f766e;
            background: #f0fdfa;
        }

        @media print {
            @page {
                size: A4;
                margin: 15mm;
            }

            body {
                background: #fff !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            .no-print,
            aside,
            nav {
                display: none !important;
            }

            main {
                margin: 0 !important;
                padding: 0 !important;
                max-width: none !important;
                width: 100% !important;
            }

            .id-card {
                box-shadow: none !important;
                transform: none !important;
                border: 1px solid #94a3b8 !important;
                max-width: 560px !important;
                margin: 30px auto !important;
                break-inside: avoid;
            }

            .id-card::before {
                print-color-adjust: exact !important;
            }
        }

        @media (max-width: 520px) {
            .patient-photo,
            .photo-placeholder {
                width: 105px;
                height: 125px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .card-shadow,
            .action-button,
            .upload-zone {
                transition: none !important;
            }

            .card-shadow:hover,
            .card-shadow:focus-within,
            .action-button:hover,
            .action-button:active {
                transform: none !important;
            }
        }
    </style>
</head>

<body class="min-h-screen text-slate-800">

    <div class="no-print">
        <?php include __DIR__ . '/sidebar.php'; ?>
    </div>

    <main class="md:ml-64 min-h-screen">

        <!-- Page Header -->
        <section class="page-header text-white px-5 sm:px-8 py-8">
            <div class="max-w-6xl mx-auto">

                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-5">

                    <div>
                        <div
                            class="flex items-center gap-2 text-teal-100 text-xs font-semibold uppercase tracking-widest mb-3">
                            <span class="w-2 h-2 rounded-full bg-emerald-300"></span>
                            Hospital Patient Management
                        </div>

                        <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight">
                            Patient Identification Card
                        </h1>

                        <p class="text-blue-100 text-sm mt-2 max-w-xl leading-relaxed">
                            View patient identity information, manage profile photos,
                            and generate a printable hospital identification card.
                        </p>
                    </div>

                    <div class="flex gap-2 no-print">
                        <a href="manage-patients.php"
                            class="action-button bg-white/10 border border-white/20 text-white hover:bg-white/20">
                            <span aria-hidden="true">&larr;</span>
                            Back to Patients
                        </a>

                        <button type="button" onclick="window.print()"
                            class="action-button bg-white text-slate-900 hover:bg-blue-50">
                            <span aria-hidden="true">&#9635;</span>
                            Print Card
                        </button>
                    </div>

                </div>

            </div>
        </section>

        <div class="max-w-6xl mx-auto px-4 sm:px-6 py-7">

            <!-- Notifications -->
            <?php if ($error !== ''): ?>
                <div role="alert"
                    class="no-print mb-5 flex gap-3 rounded-xl border border-red-200 bg-red-50 p-4 text-red-800">
                    <span class="text-lg" aria-hidden="true">!</span>
                    <div>
                        <p class="font-bold text-sm">Operation unsuccessful</p>
                        <p class="text-sm mt-1"><?= $h($error) ?></p>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($success !== ''): ?>
                <div role="status"
                    class="no-print mb-5 flex gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-emerald-800">
                    <span class="text-lg" aria-hidden="true">&#10003;</span>
                    <div>
                        <p class="font-bold text-sm">Operation completed</p>
                        <p class="text-sm mt-1"><?= $h($success) ?></p>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Patient Selector -->
            <section class="no-print bg-white border border-slate-200 rounded-2xl p-5 card-shadow mb-6">

                <div class="flex items-center gap-3 mb-4">
                    <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center text-lg">
                        <span aria-hidden="true">&#8981;</span>
                    </div>

                    <div>
                        <h2 class="font-bold text-slate-900 text-sm">
                            Select Patient
                        </h2>

                        <p class="text-xs text-slate-500 mt-1">
                            Choose a patient to view or print their identification card.
                        </p>
                    </div>
                </div>

                <form method="get" class="flex flex-col sm:flex-row gap-3 items-end">

                    <label class="flex-1 w-full">
                        <span class="block text-xs font-bold text-slate-600 mb-2">
                            Patient Record
                        </span>

                        <select name="id" class="form-control" required>
                            <option value="">Select a patient</option>

                            <?php foreach ($patients as $opt): ?>
                                <option value="<?= (int) $opt['id'] ?>"
                                <?= (int) $opt['id'] === $patientId ? 'selected' : '' ?>>
                                <?= $h('#' . (int) $opt['id'] . ' — ' . ($opt['first_name'] ?? '') . ' ' . ($opt['last_name'] ?? '')) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </label>

                    <button type="submit"
                        class="action-button bg-blue-700 text-white hover:bg-blue-800 w-full sm:w-auto">
                        Load Patient Card
                        <span aria-hidden="true">&rarr;</span>
                    </button>

                </form>
            </section>

            <?php if ($patient): ?>

                <div class="grid grid-cols-1 xl:grid-cols-5 gap-6 items-start">

                    <!-- Patient ID Card -->
                    <section class="xl:col-span-3">

                        <div class="flex items-center justify-between mb-4">
                            <div>
                                <h2 class="text-base font-extrabold text-slate-900">
                                    Identification Preview
                                </h2>

                                <p class="text-xs text-slate-500 mt-1">
                                    Official patient identity information
                                </p>
                            </div>

                            <span
                                class="text-xs font-bold text-emerald-700 bg-emerald-50 border border-emerald-100 px-3 py-1.5 rounded-full">
                                Patient Record
                            </span>
                        </div>

                        <div class="id-card card-shadow p-5 sm:p-7">

                            <!-- Card Header -->
                            <div class="flex items-center justify-between gap-3 border-b border-slate-200 pb-5 mb-6">

                                <div class="flex items-center gap-3">
                                    <div
                                        class="w-12 h-12 rounded-xl bg-teal-50 border border-teal-100 flex items-center justify-center text-teal-700 font-extrabold text-xl">
                                        H
                                    </div>

                                    <div>
                                        <p class="text-sm font-extrabold text-slate-900 tracking-tight">
                                            HPMRMS
                                        </p>

                                        <p class="text-[10px] uppercase tracking-widest font-bold text-slate-500 mt-1">
                                            Hospital Management System
                                        </p>
                                    </div>
                                </div>

                                <div class="text-right">
                                    <p class="text-[10px] font-bold text-slate-400 uppercase tracking-widest">
                                        Patient ID
                                    </p>

                                    <p class="font-mono text-sm sm:text-base font-extrabold text-teal-800 mt-1">
                <?= $h($mrnValue) ?>
                                    </p>
                                </div>

                            </div>

                            <!-- Main Identity -->
                            <div class="flex flex-col sm:flex-row gap-5 sm:gap-7">

                                <div class="shrink-0 flex justify-center sm:block">
                <?php if ($photoUrl !== ''): ?>
                    <img src="<?= $h($photoUrl) ?>" alt="Patient photograph" class="patient-photo">
                <?php else: ?>
                    <div class="photo-placeholder">
                    <?= $h($initials !== '' ? $initials : 'P') ?>
                    </div>
                <?php endif; ?>
                                </div>

                                <div class="flex-1 min-w-0">

                                    <p class="field-label">
                                        Patient Full Name
                                    </p>

                                    <h3 class="text-xl sm:text-2xl font-extrabold text-slate-900 mt-1 break-words">
                <?= $h($fullName) ?>
                                    </h3>

                                    <p class="text-xs text-slate-500 mt-2">
                                        Registered Patient
                                    </p>

                                    <div class="mt-4 grid grid-cols-2 gap-x-5">

                                        <div class="detail-item">
                                            <p class="field-label">Gender</p>
                                            <p class="field-value"><?= $h($gender) ?></p>
                                        </div>

                                        <div class="detail-item">
                                            <p class="field-label">Date of Birth</p>
                                            <p class="field-value"><?= $h($birthdate) ?></p>
                                        </div>

                                        <div class="detail-item">
                                            <p class="field-label">Phone Number</p>
                                            <p class="field-value"><?= $h($phone) ?></p>
                                        </div>

                                        <div class="detail-item">
                                            <p class="field-label">Patient Database ID</p>
                                            <p class="field-value font-mono">
                                                #<?= (int) $patient['id'] ?>
                                            </p>
                                        </div>

                                    </div>

                                </div>

                            </div>

                            <!-- Address -->
                            <div class="mt-6 pt-5 border-t border-slate-200">
                                <p class="field-label">Registered Address</p>
                                <p class="text-sm font-semibold text-slate-800 mt-2 break-words">
                <?= $h($address) ?>
                                </p>
                            </div>

                            <!-- Card Footer -->
                            <div
                                class="mt-6 pt-4 border-t border-dashed border-slate-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">

                                <div>
                                    <p class="text-[10px] uppercase tracking-widest text-slate-400 font-bold">
                                        Patient Identification
                                    </p>

                                    <p class="text-[11px] text-slate-500 mt-1">
                                        Keep this card for hospital identification.
                                    </p>
                                </div>

                                <div class="text-left sm:text-right">
                                    <p class="text-[10px] font-bold text-teal-700 uppercase tracking-widest">
                                        HPMRMS
                                    </p>

                                    <p class="text-[10px] text-slate-400 mt-1">
                                        Patient Information System
                                    </p>
                                </div>

                            </div>

                        </div>

                        <div class="no-print mt-3 flex items-center gap-2 text-xs text-slate-500">
                            <span class="text-blue-600" aria-hidden="true">&#9432;</span>
                            <span>Use the Print Card button to generate a printable copy.</span>
                        </div>

                    </section>

                    <!-- Photo Management -->
                    <section class="no-print xl:col-span-2">

                        <div class="bg-white border border-slate-200 rounded-2xl p-5 card-shadow">

                            <div class="flex items-center gap-3 mb-5">
                                <div
                                    class="w-10 h-10 rounded-xl bg-violet-50 text-violet-700 flex items-center justify-center text-lg">
                                    <span aria-hidden="true">&#9640;</span>
                                </div>

                                <div>
                                    <h2 class="font-extrabold text-slate-900 text-sm">
                                        Patient Photo
                                    </h2>

                                    <p class="text-xs text-slate-500 mt-1">
                                        Manage profile photograph
                                    </p>
                                </div>
                            </div>

                            <!-- Current Photo -->
                            <div class="rounded-xl bg-slate-50 border border-slate-200 p-4 mb-5">

                                <div class="flex items-center justify-between mb-3">
                                    <span class="text-xs font-bold text-slate-600">
                                        Current Photo
                                    </span>

                <?php if ($photoUrl !== ''): ?>
                    <span
                        class="text-[10px] font-bold text-emerald-700 bg-emerald-50 px-2 py-1 rounded-full">
                        Uploaded
                    </span>
                <?php else: ?>
                    <span class="text-[10px] font-bold text-slate-500 bg-slate-200 px-2 py-1 rounded-full">
                        Not Available
                    </span>
                <?php endif; ?>
                                </div>

                                <div class="flex justify-center py-2">
                <?php if ($photoUrl !== ''): ?>
                    <img src="<?= $h($photoUrl) ?>" alt="Current patient photo"
                        class="w-28 h-32 object-cover rounded-xl border-2 border-white shadow-md">
                <?php else: ?>
                    <div
                        class="w-28 h-32 rounded-xl bg-gradient-to-br from-blue-100 to-teal-100 border border-blue-200 flex items-center justify-center text-3xl font-extrabold text-teal-700">
                    <?= $h($initials !== '' ? $initials : 'P') ?>
                    </div>
                <?php endif; ?>
                                </div>

                            </div>

                <?php if ($hasPhotoCol): ?>

                    <!-- Upload Form -->
                    <form method="post" enctype="multipart/form-data" class="space-y-4" id="photoUploadForm">
                        <input type="hidden" name="action" value="upload_photo">
                        <input type="hidden" name="patient_id" value="<?= (int) $patient['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">

                        <label class="block">
                            <span class="block text-xs font-bold text-slate-700 mb-2">
                                Upload / Replace Photo
                            </span>

                            <div class="upload-zone text-center">
                                <div class="text-3xl text-teal-600 mb-2" aria-hidden="true">&uarr;</div>
                                <p class="text-sm font-bold text-slate-800">Choose patient image</p>
                                <p class="text-xs text-slate-500 mt-1">JPG, PNG or WEBP</p>
                                <p class="text-[10px] text-slate-400 mt-1">Maximum file size: 2MB</p>

                                <input type="file" name="photo" id="photoInput"
                                    accept="image/jpeg,image/png,image/webp" required
                                    class="block w-full mt-4 text-xs text-slate-600
                                                            file:mr-3 file:rounded-lg file:border-0
                                                            file:bg-teal-50 file:px-4 file:py-2
                                                            file:text-xs file:font-bold file:text-teal-700
                                                            hover:file:bg-teal-100">
                            </div>
                        </label>

                        <p id="fileName" class="text-xs text-slate-500"></p>

                        <button type="submit" class="action-button bg-teal-700 text-white hover:bg-teal-800 w-full">
                            <span aria-hidden="true">&uarr;</span>
                            Save Patient Photo
                        </button>
                    </form>

                    <?php if ($photoUrl !== ''): ?>
                        <div class="border-t border-slate-200 mt-5 pt-5">
                            <form method="post"
                                onsubmit="return confirm('Are you sure you want to delete this patient photo?');">
                                <input type="hidden" name="action" value="delete_photo">
                                <input type="hidden" name="patient_id" value="<?= (int) $patient['id'] ?>">
                                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">

                                <button type="submit"
                                    class="action-button w-full border border-red-200 bg-red-50 text-red-700 hover:bg-red-100">
                                    <span aria-hidden="true">&times;</span>
                                    Delete Current Photo
                                </button>
                            </form>
                        </div>
                    <?php endif; ?>

                <?php else: ?>

                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-800">
                        <p class="text-sm font-bold">Photo Upload Unavailable</p>
                        <p class="text-xs mt-1 leading-relaxed">
                            The patients table does not currently have the
                            photo_path column. Apply the required database
                            migration to enable this feature.
                        </p>
                    </div>

                <?php endif; ?>

                        </div>

                        <!-- Photo Guidelines -->
                        <div class="mt-4 rounded-xl border border-blue-100 bg-blue-50 p-4">
                            <h3 class="text-xs font-extrabold text-blue-900">Photo Guidelines</h3>
                            <ul class="mt-2 space-y-2 text-xs text-blue-800">
                                <li class="flex gap-2"><span>&#10003;</span>Use a clear, recent patient photograph.</li>
                                <li class="flex gap-2"><span>&#10003;</span>Use JPG, PNG or WEBP format.</li>
                                <li class="flex gap-2"><span>&#10003;</span>Image size must not exceed 2MB.</li>
                                <li class="flex gap-2"><span>&#10003;</span>Confirm the correct patient before
                                    uploading.</li>
                            </ul>
                        </div>

                    </section>

                </div>

            <?php else: ?>

                <!-- Empty State -->
                <section class="bg-white border border-slate-200 rounded-2xl p-10 sm:p-14 text-center card-shadow">
                    <div
                        class="w-16 h-16 rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center mx-auto text-3xl">
                        &#9635;
                    </div>

                    <h2 class="text-lg font-extrabold text-slate-900 mt-5">No Patient Selected</h2>

                    <p class="text-sm text-slate-500 max-w-md mx-auto mt-2 leading-relaxed">
                        Select a patient from the list above to view their
                        identification information and manage their photo.
                    </p>

                <?php if (empty($patients)): ?>
                    <p class="text-xs text-amber-700 mt-4">
                        No patient records are currently available.
                    </p>
                <?php endif; ?>
                </section>

            <?php endif; ?>

            <!-- Footer -->
            <footer
                class="no-print mt-10 border-t border-slate-200 pt-5 pb-6 flex flex-col sm:flex-row justify-between gap-2 text-xs text-slate-400">
                <p>HPMRMS — Hospital Patient and Medical Record Management System</p>
                <p>Patient Identification Module</p>
            </footer>

        </div>
    </main>

    <script>
        const photoInput = document.getElementById('photoInput');
        const fileName = document.getElementById('fileName');

        if (photoInput && fileName) {
            photoInput.addEventListener('change', function () {
                const file = this.files && this.files[0];

                if (!file) {
                    fileName.textContent = '';
                    return;
                }

                const allowedTypes = [
                    'image/jpeg',
                    'image/png',
                    'image/webp'
                ];

                if (!allowedTypes.includes(file.type)) {
                    alert('Only JPG, PNG, or WEBP images are allowed.');
                    this.value = '';
                    fileName.textContent = '';
                    return;
                }

                if (file.size > 2 * 1024 * 1024) {
                    alert('Image size must be 2MB or less.');
                    this.value = '';
                    fileName.textContent = '';
                    return;
                }

                fileName.textContent = 'Selected file: ' + file.name;
            });
        }
    </script>

</body>
</html>