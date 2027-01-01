<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

$docRoles = ['ADMIN', 'STAFF', 'DOCTOR', 'NURSE', 'LAB', 'MRO'];
require_roles($docRoles, false);

$pdo = db();

if (!function_exists('current_user')) {
    function current_user(): array
    {
        return is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : [];
    }
}

$user = current_user();
$roleNorm = strtoupper((string) current_role());
$userId = (int) current_user_id();

$uploadRoles = ['ADMIN', 'STAFF', 'DOCTOR', 'NURSE', 'LAB'];
$deleteRoles = ['ADMIN', 'MRO'];

$canUpload = in_array($roleNorm, $uploadRoles, true);
$canDelete = in_array($roleNorm, $deleteRoles, true);

/* -------------------------------------------------------
   Configuration
------------------------------------------------------- */

$uploadDir = __DIR__ . '/../uploads/documents';
$maxBytes = 10 * 1024 * 1024;

$allowedTypes = [
    'referral' => 'Referral Letter',
    'consent' => 'Consent Form',
    'lab_report' => 'Lab / External Report',
    'discharge' => 'Discharge Summary',
    'general' => 'General',
];

$allowedMimeTypes = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
];

/* -------------------------------------------------------
   Helpers
------------------------------------------------------- */

if (!function_exists('hpm_doc_h')) {
    function hpm_doc_h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('hpm_doc_redirect')) {
    function hpm_doc_redirect(int $patientId = 0): never
    {
        $target = 'documents.php';
        if ($patientId > 0) {
            $target .= '?patient_id=' . $patientId;
        }

        if (function_exists('redirect')) {
            redirect($target);
        } else {
            header('Location: ' . $target);
        }
        exit;
    }
}

if (!function_exists('hpm_doc_flash')) {
    function hpm_doc_flash(string $type, string $message): void
    {
        if (function_exists('flash_add')) {
            flash_add($type, $message);
        }
    }
}

if (!function_exists('hpm_doc_format_size')) {
    function hpm_doc_format_size(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 2) . ' MB';
        }
        return number_format($bytes / 1024, 1) . ' KB';
    }
}

if (!function_exists('hpm_doc_safe_file_path')) {
    function hpm_doc_safe_file_path(string $directory, string $filename): string|false
    {
        $base = realpath($directory);
        if (!$base || $filename === '' || basename($filename) !== $filename) {
            return false;
        }

        $full = realpath($base . DIRECTORY_SEPARATOR . $filename);
        if (!$full || !is_file($full) || !str_starts_with($full, $base . DIRECTORY_SEPARATOR)) {
            return false;
        }

        return $full;
    }
}

/* -------------------------------------------------------
   Database table & secure upload directory
------------------------------------------------------- */

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS patient_documents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        doc_type VARCHAR(60) NOT NULL DEFAULT \'general\',
        title VARCHAR(200) NOT NULL,
        stored_filename VARCHAR(255) NOT NULL,
        original_filename VARCHAR(255) NOT NULL,
        mime_type VARCHAR(100) NOT NULL,
        file_size INT UNSIGNED NOT NULL DEFAULT 0,
        uploaded_by INT NULL,
        uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_patient_id (patient_id),
        INDEX idx_uploaded_at (uploaded_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

if (!is_dir($uploadDir)) {
    if (!mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        error_log('HPMRMS: Could not create patient documents directory.');
    }
}

if (is_dir($uploadDir) && is_writable($uploadDir)) {
    $htaccess = $uploadDir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        $protection = <<<'HTACCESS'
Options -Indexes

<IfModule mod_authz_core.c>
    Require all denied
</IfModule>

<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
HTACCESS;
        if (@file_put_contents($htaccess, $protection, LOCK_EX) === false) {
            error_log('HPMRMS: Could not create uploads/documents/.htaccess');
        }
    }
}

$patients = function_exists('patients_options') ? patients_options() : [];
$filterPatientId = max(0, (int) ($_GET['patient_id'] ?? 0));

/* -------------------------------------------------------
   POST actions
------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('verify_csrf_or_die')) {
        verify_csrf_or_die();
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'upload') {
        if (!$canUpload) {
            http_response_code(403);
            exit('Forbidden');
        }

        $pid = (int) ($_POST['patient_id'] ?? 0);
        $docType = trim((string) ($_POST['doc_type'] ?? 'general'));
        $title = trim((string) ($_POST['title'] ?? ''));

        $patientExists = false;
        if ($pid > 0) {
            if (function_exists('patients_get')) {
                $patientExists = (bool) patients_get($pid);
            } else {
                $check = $pdo->prepare('SELECT id FROM patients WHERE id = ? LIMIT 1');
                $check->execute([$pid]);
                $patientExists = (bool) $check->fetchColumn();
            }
        }

        if (!$patientExists) {
            hpm_doc_flash('error', 'Please select a valid patient.');
            hpm_doc_redirect($filterPatientId);
        }

        if ($title === '' || mb_strlen($title) > 200) {
            hpm_doc_flash('error', 'Please enter a document title (maximum 200 characters).');
            hpm_doc_redirect($pid);
        }

        if (!isset($allowedTypes[$docType])) {
            hpm_doc_flash('error', 'Please select a valid document type.');
            hpm_doc_redirect($pid);
        }

        if (
            !isset($_FILES['document']) ||
            !is_array($_FILES['document']) ||
            (int) ($_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        ) {
            hpm_doc_flash('error', 'Please choose a valid PDF, JPG, or PNG file.');
            hpm_doc_redirect($pid);
        }

        $file = $_FILES['document'];
        $tmpFile = (string) ($file['tmp_name'] ?? '');
        $fileSize = (int) ($file['size'] ?? 0);

        if ($tmpFile === '' || !is_uploaded_file($tmpFile) || !is_file($tmpFile)) {
            hpm_doc_flash('error', 'The uploaded file could not be verified.');
            hpm_doc_redirect($pid);
        }

        if ($fileSize <= 0 || $fileSize > $maxBytes) {
            hpm_doc_flash('error', 'File size must be between 1 byte and 10MB.');
            hpm_doc_redirect($pid);
        }

        if (!class_exists('finfo')) {
            hpm_doc_flash('error', 'Server file validation is unavailable. Please contact the administrator.');
            hpm_doc_redirect($pid);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpFile);

        if (!isset($allowedMimeTypes[$mime])) {
            hpm_doc_flash('error', 'Only genuine PDF, JPG, and PNG files are allowed.');
            hpm_doc_redirect($pid);
        }

        if (!is_dir($uploadDir) || !is_writable($uploadDir)) {
            hpm_doc_flash('error', 'Document storage is unavailable. Please contact the administrator.');
            hpm_doc_redirect($pid);
        }

        $extension = $allowedMimeTypes[$mime];

        try {
            $storedName = 'doc_' . $pid . '_' . bin2hex(random_bytes(16)) . '.' . $extension;
        } catch (Throwable $e) {
            error_log('HPMRMS document filename generation failed: ' . $e->getMessage());
            hpm_doc_flash('error', 'Could not prepare the uploaded document.');
            hpm_doc_redirect($pid);
        }

        $destination = $uploadDir . DIRECTORY_SEPARATOR . $storedName;

        if (!move_uploaded_file($tmpFile, $destination)) {
            hpm_doc_flash('error', 'Failed to store the uploaded document.');
            hpm_doc_redirect($pid);
        }

        $originalName = mb_substr(basename((string) ($file['name'] ?? ('document.' . $extension))), 0, 255);

        try {
            $actualSize = (int) filesize($destination);
            $pdo->beginTransaction();

            $insert = $pdo->prepare(
                'INSERT INTO patient_documents
                    (patient_id, doc_type, title, stored_filename, original_filename, mime_type, file_size, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $pid,
                $docType,
                $title,
                $storedName,
                $originalName,
                $mime,
                $actualSize,
                $userId > 0 ? $userId : null,
            ]);

            $docId = (int) $pdo->lastInsertId();

            if (function_exists('audit_log')) {
                audit_log($pdo, 'DOCUMENT_UPLOAD', 'patient_documents', (string) $docId, null, [
                    'patient_id' => $pid,
                    'doc_type' => $docType,
                    'title' => $title,
                    'mime' => $mime,
                    'file_size' => $actualSize,
                ]);
            }

            $pdo->commit();
            hpm_doc_flash('success', 'Document uploaded successfully.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (is_file($destination)) {
                @unlink($destination);
            }
            error_log('HPMRMS document upload failed: ' . $e->getMessage());
            hpm_doc_flash('error', 'The document could not be saved. Please try again.');
        }

        hpm_doc_redirect($pid);
    }

    if ($action === 'delete') {
        if (!$canDelete) {
            http_response_code(403);
            exit('Forbidden');
        }

        $docId = (int) ($_POST['id'] ?? 0);
        $redirectPatientId = max(0, (int) ($_POST['patient_id'] ?? 0));

        if ($docId <= 0) {
            hpm_doc_flash('error', 'Invalid document selected.');
            hpm_doc_redirect($redirectPatientId);
        }

        $select = $pdo->prepare('SELECT * FROM patient_documents WHERE id = ? LIMIT 1');
        $select->execute([$docId]);
        $doc = $select->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            hpm_doc_flash('error', 'Document not found.');
            hpm_doc_redirect($redirectPatientId);
        }

        try {
            $pdo->beginTransaction();

            $delete = $pdo->prepare('DELETE FROM patient_documents WHERE id = ?');
            $delete->execute([$docId]);

            if (function_exists('audit_log')) {
                audit_log($pdo, 'DOCUMENT_DELETE', 'patient_documents', (string) $docId, $doc, null);
            }

            $pdo->commit();

            $fullPath = hpm_doc_safe_file_path($uploadDir, (string) $doc['stored_filename']);
            if ($fullPath !== false && !@unlink($fullPath)) {
                error_log('HPMRMS: Database document deleted but file cleanup failed. Document ID: ' . $docId);
            }

            hpm_doc_flash('success', 'Document deleted successfully.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('HPMRMS document deletion failed: ' . $e->getMessage());
            hpm_doc_flash('error', 'The document could not be deleted. Please try again.');
        }

        hpm_doc_redirect($redirectPatientId);
    }
}

/* -------------------------------------------------------
   Retrieve documents & statistics
------------------------------------------------------- */

$sql = '
    SELECT d.*, p.first_name, p.last_name, u.username AS uploaded_by_name
    FROM patient_documents d
    LEFT JOIN patients p ON p.id = d.patient_id
    LEFT JOIN users u ON u.id = d.uploaded_by
';
$params = [];

if ($filterPatientId > 0) {
    $sql .= ' WHERE d.patient_id = ?';
    $params[] = $filterPatientId;
}

$sql .= ' ORDER BY d.uploaded_at DESC, d.id DESC LIMIT 200';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$docs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stats = $pdo->query(
    'SELECT
        COUNT(*) AS total_documents,
        COALESCE(SUM(file_size), 0) AS total_storage,
        COUNT(DISTINCT patient_id) AS patient_count,
        SUM(CASE WHEN DATE(uploaded_at) = CURRENT_DATE THEN 1 ELSE 0 END) AS today_count
     FROM patient_documents'
)->fetch(PDO::FETCH_ASSOC) ?: [];

$totalDocuments = (int) ($stats['total_documents'] ?? 0);
$totalStorage = (int) ($stats['total_storage'] ?? 0);
$patientCount = (int) ($stats['patient_count'] ?? 0);
$todayCount = (int) ($stats['today_count'] ?? 0);

$csrf = function_exists('csrf_token') ? (string) csrf_token() : '';

$selectedPatientName = '';
if ($filterPatientId > 0) {
    foreach ($patients as $patient) {
        if ((int) ($patient['id'] ?? 0) === $filterPatientId) {
            $selectedPatientName = trim((string) ($patient['first_name'] ?? '') . ' ' . (string) ($patient['last_name'] ?? ''));
            break;
        }
    }
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#071b35">

    <title>Patient Documents | HPMRMS</title>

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

        .docs-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            transition: margin-left .25s ease;
        }

        @media (max-width: 768px) {
            .docs-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .hero-bg {
            background: linear-gradient(120deg, #071b35 0%, #104563 58%, #0f766e 140%);
        }

        .panel,
        .stat-card {
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 16px;
            box-shadow: 0 4px 18px rgba(15, 23, 42, .035);
        }

        .stat-card {
            padding: 18px;
        }

        .field {
            width: 100%;
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 13px;
            background: #fff;
            color: #1e293b;
            transition: border-color .2s, box-shadow .2s;
        }

        .field:focus {
            outline: none;
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, .12);
        }

        .btn-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border-radius: 10px;
            background: #0f766e;
            color: #fff;
            padding: 10px 16px;
            font-size: 13px;
            font-weight: 600;
            transition: background .2s, transform .2s;
        }

        .btn-primary:hover {
            background: #115e59;
            transform: translateY(-1px);
        }

        .btn-secondary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 1px solid #dbe2ea;
            border-radius: 9px;
            padding: 7px 11px;
            color: #475569;
            font-size: 12px;
            font-weight: 600;
            transition: background .2s;
        }

        .btn-secondary:hover {
            background: #f8fafc;
        }

        .upload-zone {
            border: 1.5px dashed #cbd5e1;
            border-radius: 12px;
            background: #f8fafc;
            transition: border-color .2s, background .2s;
        }

        .upload-zone:hover,
        .upload-zone.drag-over {
            border-color: #0d9488;
            background: #f0fdfa;
        }

        .table-row:hover {
            background: #f8fafc;
        }

        .type-badge {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            background: #f1f5f9;
            color: #475569;
            padding: 4px 9px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .02em;
            white-space: nowrap;
        }

        .icon-box {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 42px;
            height: 42px;
            border-radius: 12px;
            flex-shrink: 0;
        }

        @media print {
            .docs-main {
                margin-left: 0 !important;
                padding-top: 0 !important;
            }

            .no-print {
                display: none !important;
            }

            .panel,
            .stat-card,
            .hero-bg {
                box-shadow: none !important;
            }
        }
    </style>
</head>

<body class="min-h-screen">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="docs-main">
        <div class="mx-auto max-w-7xl space-y-6 p-4 sm:p-6 lg:p-8">

            <section class="hero-bg relative overflow-hidden rounded-2xl p-6 text-white shadow-lg sm:p-8">
                <div
                    class="pointer-events-none absolute -right-12 -top-20 h-64 w-64 rounded-full border-[35px] border-white/5"></div>
                <div
                    class="pointer-events-none absolute -bottom-28 right-40 h-64 w-64 rounded-full bg-teal-400/10 blur-2xl"></div>

                <div class="relative z-10">
                    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-2 text-xs text-slate-300">
                            <a href="index.php" class="hover:text-white">Dashboard</a>
                            <span>/</span>
                            <span class="text-teal-200">Patient Documents</span>
                        </div>

                        <span
                            class="rounded-full border border-white/15 bg-white/10 px-3 py-1.5 text-[10px] font-bold uppercase tracking-wider text-teal-100">
                            <span class="mr-1.5 inline-block h-1.5 w-1.5 rounded-full bg-emerald-400"></span> Secure
                            Document Center
                        </span>
                    </div>

                    <div class="flex flex-col justify-between gap-5 sm:flex-row sm:items-end">
                        <div>
                            <h1 class="text-2xl font-extrabold tracking-tight sm:text-3xl">Patient Documents</h1>
                            <p class="mt-2 max-w-xl text-sm leading-6 text-slate-300">
                                Securely manage patient files, referral letters, consent forms, laboratory reports and
                                discharge documents.
                            </p>
                        </div>

                        <?php if ($canUpload): ?>
                            <a href="#upload-section"
                                class="no-print inline-flex items-center justify-center gap-2 rounded-xl bg-white px-4 py-3 text-sm font-bold text-slate-900 shadow-sm transition hover:bg-teal-50">
                                + Upload Document
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </section>

            <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="stat-card flex items-center gap-4">
                    <div class="icon-box bg-teal-50 text-teal-700 font-extrabold">&#9780;</div>
                    <div><p class="text-xs font-semibold text-slate-500">Total Documents</p><p
                        class="mt-1 text-2xl font-extrabold text-slate-900"><?= number_format($totalDocuments) ?></p></div>
                </div>
                <div class="stat-card flex items-center gap-4">
                    <div class="icon-box bg-blue-50 text-blue-700 font-extrabold">&#9786;</div>
                    <div><p class="text-xs font-semibold text-slate-500">Patients with Files</p><p
                        class="mt-1 text-2xl font-extrabold text-slate-900"><?= number_format($patientCount) ?></p></div>
                </div>
                <div class="stat-card flex items-center gap-4">
                    <div class="icon-box bg-violet-50 text-violet-700 font-extrabold">+</div>
                    <div><p class="text-xs font-semibold text-slate-500">Uploaded Today</p><p
                        class="mt-1 text-2xl font-extrabold text-slate-900"><?= number_format($todayCount) ?></p></div>
                </div>
                <div class="stat-card flex items-center gap-4">
                    <div class="icon-box bg-amber-50 text-amber-700 font-extrabold">&#9635;</div>
                    <div><p class="text-xs font-semibold text-slate-500">Storage Used</p><p
                        class="mt-1 text-2xl font-extrabold text-slate-900"><?= hpm_doc_h(hpm_doc_format_size($totalStorage)) ?></p></div>
                </div>
            </section>

            <?php if (function_exists('render_flash')): ?>
                <div><?php render_flash(); ?></div>
            <?php endif; ?>

            <?php if ($canUpload): ?>
                <section id="upload-section" class="panel overflow-hidden no-print">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4 sm:px-6">
                        <div>
                            <h2 class="text-base font-bold text-slate-900">Upload Patient Document</h2>
                            <p class="mt-1 text-xs text-slate-500">Add a new file to a patient's document record.</p>
                        </div>
                        <span
                            class="rounded-full bg-emerald-50 px-3 py-1 text-[10px] font-bold uppercase tracking-wider text-emerald-700">Authorized
                            upload</span>
                    </div>

                    <form method="post" enctype="multipart/form-data" class="space-y-5 p-5 sm:p-6">
                        <input type="hidden" name="action" value="upload">
                        <input type="hidden" name="csrf_token" value="<?= hpm_doc_h($csrf) ?>">

                        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                            <label class="block">
                                <span class="mb-2 block text-xs font-bold text-slate-700">Patient <span
                                    class="text-red-500">*</span></span>
                                <select name="patient_id" required class="field">
                                    <option value="">Select a patient</option>
                <?php foreach ($patients as $pt): ?>
                    <option value="<?= (int) $pt['id'] ?>"
                    <?= (int) $pt['id'] === $filterPatientId ? 'selected' : '' ?>>
                    <?= hpm_doc_h(trim(($pt['first_name'] ?? '') . ' ' . ($pt['last_name'] ?? ''))) ?>
                    </option>
                <?php endforeach; ?>
                                </select>
                            </label>

                            <label class="block">
                                <span class="mb-2 block text-xs font-bold text-slate-700">Document Type</span>
                                <select name="doc_type" class="field">
                <?php foreach ($allowedTypes as $type => $label): ?>
                    <option value="<?= hpm_doc_h($type) ?>"><?= hpm_doc_h($label) ?></option>
                <?php endforeach; ?>
                                </select>
                            </label>

                            <label class="block">
                                <span class="mb-2 block text-xs font-bold text-slate-700">Document Title <span
                                    class="text-red-500">*</span></span>
                                <input type="text" name="title" maxlength="200" required placeholder="e.g. Referral Note"
                                    class="field">
                            </label>
                        </div>

                        <div>
                            <label for="document-file" class="mb-2 block text-xs font-bold text-slate-700">Select Document
                                <span class="text-red-500">*</span></label>
                            <div id="upload-zone" class="upload-zone p-5 sm:p-7">
                                <input id="document-file" type="file" name="document"
                                    accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required
                                    class="hidden">
                                <label for="document-file" class="flex cursor-pointer flex-col items-center text-center">
                                    <div
                                        class="mb-3 flex h-12 w-12 items-center justify-center rounded-xl bg-teal-50 text-teal-700 text-xl font-bold">&uarr;</div>
                                    <span class="text-sm font-bold text-slate-700">Choose a file to upload</span>
                                    <span class="mt-1 text-xs text-slate-500">PDF, JPG or PNG &middot; Maximum size
                                        10MB</span>
                                    <span id="selected-file-name"
                                        class="mt-3 hidden max-w-full break-all rounded-lg bg-teal-50 px-3 py-2 text-xs font-semibold text-teal-800"></span>
                                </label>
                            </div>
                        </div>

                        <div
                            class="flex flex-col justify-between gap-3 border-t border-slate-100 pt-4 sm:flex-row sm:items-center">
                            <p class="text-xs leading-5 text-slate-500">Only approved document formats are accepted.</p>
                            <button type="submit" class="btn-primary">+ Upload Document</button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <section class="panel overflow-hidden">
                <div
                    class="flex flex-col justify-between gap-4 border-b border-slate-100 px-5 py-5 sm:flex-row sm:items-center sm:px-6">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-base font-bold text-slate-900">Document Library</h2>
                            <span
                                class="rounded-full bg-slate-100 px-2.5 py-1 text-[10px] font-bold text-slate-600"><?= number_format(count($docs)) ?> shown</span>
                        </div>
                        <p class="mt-1 text-xs text-slate-500">
                            <?= $filterPatientId > 0
                                ? 'Showing documents for ' . hpm_doc_h($selectedPatientName !== '' ? $selectedPatientName : 'selected patient') . '.'
                                : 'Browse and manage uploaded patient documents.' ?>
                        </p>
                    </div>

                    <form method="get" class="flex flex-col gap-2 sm:flex-row no-print">
                        <select name="patient_id" class="field min-w-[190px]" aria-label="Filter by patient">
                            <option value="0">All Patients</option>
                            <?php foreach ($patients as $pt): ?>
                                <option value="<?= (int) $pt['id'] ?>"
                                <?= (int) $pt['id'] === $filterPatientId ? 'selected' : '' ?>>
                                <?= hpm_doc_h(trim(($pt['first_name'] ?? '') . ' ' . ($pt['last_name'] ?? ''))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn-primary">Filter</button>
                        <?php if ($filterPatientId > 0): ?>
                            <a href="documents.php" class="btn-secondary">Clear</a>
                        <?php endif; ?>
                    </form>
                </div>

                <?php if ($docs): ?>
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[850px] text-left text-sm">
                            <thead class="border-b border-slate-100 bg-slate-50/80">
                                <tr class="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                                    <th class="px-5 py-4 sm:px-6">Patient</th>
                                    <th class="px-5 py-4">Document</th>
                                    <th class="px-5 py-4">Type</th>
                                    <th class="px-5 py-4">File Size</th>
                                    <th class="px-5 py-4">Uploaded By</th>
                                    <th class="px-5 py-4">Date</th>
                                    <th class="px-5 py-4 text-right no-print">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                    <?php foreach ($docs as $d): ?>
                        <?php
                        $patientName = trim((string) ($d['first_name'] ?? '') . ' ' . (string) ($d['last_name'] ?? ''));
                        $isPdf = (string) ($d['mime_type'] ?? '') === 'application/pdf';
                        $typeLabel = $allowedTypes[$d['doc_type'] ?? ''] ?? (string) ($d['doc_type'] ?? 'General');
                        ?>
                        <tr class="table-row transition">
                            <td class="px-5 py-4 sm:px-6">
                                <div class="flex items-center gap-3">
                                    <div
                                        class="flex h-9 w-9 items-center justify-center rounded-full bg-blue-50 text-xs font-extrabold text-blue-700">
                        <?= hpm_doc_h(strtoupper(substr($patientName !== '' ? $patientName : 'P', 0, 1))) ?>
                                    </div>
                                    <div>
                                        <p
                                            class="font-semibold text-slate-800"><?= hpm_doc_h($patientName !== '' ? $patientName : 'Unknown patient') ?></p>
                                        <p class="mt-0.5 text-[10px] text-slate-400">Patient ID:
                                            #<?= (int) $d['patient_id'] ?></p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-4">
                                <div class="flex items-center gap-2.5">
                                    <div
                                        class="flex h-9 w-9 items-center justify-center rounded-lg text-[10px] font-extrabold <?= $isPdf ? 'bg-red-50 text-red-600' : 'bg-blue-50 text-blue-600' ?>">
                        <?= $isPdf ? 'PDF' : 'IMG' ?>
                                    </div>
                                    <div class="max-w-[190px]">
                                        <p class="truncate font-semibold text-slate-800"
                                            title="<?= hpm_doc_h($d['title']) ?>"><?= hpm_doc_h($d['title']) ?></p>
                                        <p
                                            class="mt-0.5 text-[10px] text-slate-400"><?= hpm_doc_h(strtoupper(pathinfo((string) $d['stored_filename'], PATHINFO_EXTENSION))) ?> file</p>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-4"><span class="type-badge"><?= hpm_doc_h($typeLabel) ?></span></td>
                            <td
                                class="px-5 py-4 whitespace-nowrap text-xs font-medium text-slate-600"><?= hpm_doc_h(hpm_doc_format_size((int) $d['file_size'])) ?></td>
                            <td
                                class="px-5 py-4 text-xs text-slate-600"><?= hpm_doc_h($d['uploaded_by_name'] ?? 'System') ?></td>
                            <td class="px-5 py-4 whitespace-nowrap">
                                <p
                                    class="text-xs font-medium text-slate-700"><?= hpm_doc_h(date('M d, Y', strtotime((string) $d['uploaded_at']))) ?></p>
                                <p
                                    class="mt-0.5 text-[10px] text-slate-400"><?= hpm_doc_h(date('h:i A', strtotime((string) $d['uploaded_at']))) ?></p>
                            </td>
                            <td class="px-5 py-4 no-print">
                                <div class="flex items-center justify-end gap-1.5">
                                    <a href="download-document.php?id=<?= (int) $d['id'] ?>&amp;inline=1"
                                        target="_blank" rel="noopener noreferrer" class="btn-secondary">View</a>
                                    <a href="download-document.php?id=<?= (int) $d['id'] ?>"
                                        class="inline-flex items-center justify-center rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-semibold text-blue-700 transition hover:bg-blue-100">Download</a>
                        <?php if ($canDelete): ?>
                            <form method="post"
                                onsubmit="return confirm('Are you sure you want to permanently delete this document?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                                <input type="hidden" name="patient_id" value="<?= $filterPatientId ?>">
                                <input type="hidden" name="csrf_token" value="<?= hpm_doc_h($csrf) ?>">
                                <button type="submit"
                                    class="inline-flex items-center justify-center rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-700 transition hover:bg-red-100">Delete</button>
                            </form>
                        <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div
                        class="flex flex-col justify-between gap-2 border-t border-slate-100 bg-slate-50/50 px-5 py-3 text-xs text-slate-500 sm:flex-row sm:items-center sm:px-6">
                        <span>Showing <?= number_format(count($docs)) ?> document(s).</span>
                        <span>Maximum display: 200 recent records.</span>
                    </div>
                <?php else: ?>
                    <div class="flex flex-col items-center justify-center px-5 py-16 text-center">
                        <h3 class="text-base font-bold text-slate-800">No documents found</h3>
                        <p class="mt-2 max-w-sm text-xs leading-5 text-slate-500">
                    <?= $filterPatientId > 0
                        ? 'There are no documents associated with this patient yet.'
                        : 'No patient documents have been uploaded yet. Uploaded files will appear here.' ?>
                        </p>
                    <?php if ($canUpload): ?>
                        <a href="#upload-section" class="btn-primary mt-5 no-print">Upload First Document</a>
                    <?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>

            <section
                class="flex flex-col gap-3 rounded-xl border border-teal-100 bg-teal-50/70 p-4 sm:flex-row sm:items-start">
                <div>
                    <h3 class="text-xs font-bold text-teal-900">Document Security</h3>
                    <p class="mt-1 text-xs leading-5 text-teal-800/80">
                        Files are validated by their actual MIME type and stored using generated filenames. Direct web
                        access to the document storage directory is restricted where Apache protection is enabled.
                    </p>
                </div>
            </section>

            <footer class="pb-3 text-center text-[10px] text-slate-400">HPMRMS &middot; Patient Document
                Management</footer>
        </div>
    </main>

    <script>
        (function () {
            'use strict';

            const fileInput = document.getElementById('document-file');
            const fileNameLabel = document.getElementById('selected-file-name');
            const uploadZone = document.getElementById('upload-zone');

            if (fileInput && fileNameLabel) {
                fileInput.addEventListener('change', function () {
                    const file = this.files && this.files.length ? this.files[0] : null;
                    if (!file) {
                        fileNameLabel.textContent = '';
                        fileNameLabel.classList.add('hidden');
                        return;
                    }

                    const maxSize = 10 * 1024 * 1024;
                    const allowed = ['application/pdf', 'image/jpeg', 'image/png'];

                    if (!allowed.includes(file.type)) {
                        alert('Only PDF, JPG, and PNG files are allowed.');
                        this.value = '';
                        fileNameLabel.classList.add('hidden');
                        return;
                    }

                    if (file.size <= 0 || file.size > maxSize) {
                        alert('File size must be between 1 byte and 10MB.');
                        this.value = '';
                        fileNameLabel.classList.add('hidden');
                        return;
                    }

                    fileNameLabel.textContent = file.name + ' · ' + (file.size / (1024 * 1024)).toFixed(2) + ' MB';
                    fileNameLabel.classList.remove('hidden');
                });
            }

            if (uploadZone && fileInput) {
                ['dragenter', 'dragover'].forEach(function (ev) {
                    uploadZone.addEventListener(ev, function (e) { e.preventDefault(); uploadZone.classList.add('drag-over'); });
                });
                ['dragleave', 'drop'].forEach(function (ev) {
                    uploadZone.addEventListener(ev, function (e) { e.preventDefault(); uploadZone.classList.remove('drag-over'); });
                });
                uploadZone.addEventListener('drop', function (e) {
                    const files = e.dataTransfer && e.dataTransfer.files;
                    if (!files || !files.length) return;
                    try {
                        fileInput.files = files;
                        fileInput.dispatchEvent(new Event('change', { bubbles: true }));
                    } catch (err) {
                        console.warn('Could not attach dropped file to upload input.');
                    }
                });
            }
        })();
    </script>
</body>

</html>