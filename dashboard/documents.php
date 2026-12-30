<?php
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

$docRoles = ['ADMIN', 'STAFF', 'DOCTOR', 'NURSE', 'LAB', 'MRO'];
require_roles($docRoles, false);

$pdo = db();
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

$roleNorm = current_role();
$userId = current_user_id();
if (!function_exists('current_user')) {
    function current_user(): array
    {
        return is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : [];
    }
}
$user = current_user();

$uploadRoles = ['ADMIN', 'STAFF', 'DOCTOR', 'NURSE', 'LAB'];
$deleteRoles = ['ADMIN', 'MRO'];
$canUpload = in_array($roleNorm, $uploadRoles, true);
$canDelete = in_array($roleNorm, $deleteRoles, true);

$uploadDir = __DIR__ . '/../uploads/documents';
if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0755, true);
}

$patients = function_exists('patients_options') ? patients_options() : [];
$filterPatientId = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;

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
                $chk = $pdo->prepare('SELECT id FROM patients WHERE id = ? LIMIT 1');
                $chk->execute([$pid]);
                $patientExists = (bool) $chk->fetchColumn();
            }
        }

        if (!$patientExists) {
            if (function_exists('flash_add')) {
                flash_add('error', 'Please select a valid patient.');
            }
        } elseif ($title === '') {
            if (function_exists('flash_add')) {
                flash_add('error', 'Please enter a document title.');
            }
        } elseif (!isset($_FILES['document']) || ($_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            if (function_exists('flash_add')) {
                flash_add('error', 'Please choose a valid PDF, JPG, or PNG file.');
            }
        } else {
            $file = $_FILES['document'];
            $maxBytes = 10 * 1024 * 1024; // 10MB
            if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > $maxBytes) {
                if (function_exists('flash_add')) {
                    flash_add('error', 'File size must be between 1 byte and 10MB.');
                }
            } else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = (string) $finfo->file($file['tmp_name']);
                $allowed = [
                    'application/pdf' => 'pdf',
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                ];

                if (!isset($allowed[$mime])) {
                    if (function_exists('flash_add')) {
                        flash_add('error', 'Only PDF, JPG, and PNG files are allowed.');
                    }
                } else {
                    $ext = $allowed[$mime];
                    $storedName = 'doc_' . $pid . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    $dest = $uploadDir . '/' . $storedName;

                    if (!move_uploaded_file($file['tmp_name'], $dest)) {
                        if (function_exists('flash_add')) {
                            flash_add('error', 'Failed to store uploaded document.');
                        }
                    } else {
                        $origName = basename((string) ($file['name'] ?? ('document.' . $ext)));
                        $stmt = $pdo->prepare(
                            'INSERT INTO patient_documents
                                (patient_id, doc_type, title, stored_filename, original_filename, mime_type, file_size, uploaded_by)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                        );
                        $stmt->execute([
                            $pid,
                            $docType !== '' ? $docType : 'general',
                            $title,
                            $storedName,
                            $origName,
                            $mime,
                            (int) filesize($dest),
                            $userId,
                        ]);
                        $docId = (int) $pdo->lastInsertId();

                        if (function_exists('audit_log')) {
                            audit_log($pdo, 'DOCUMENT_UPLOAD', 'patient_documents', (string) $docId, null, [
                                'patient_id' => $pid,
                                'doc_type' => $docType,
                                'title' => $title,
                                'mime' => $mime,
                            ]);
                        }

                        if (function_exists('flash_add')) {
                            flash_add('success', 'Document uploaded securely.');
                        }
                    }
                }
            }
        }

        $target = './documents.php' . ($pid > 0 ? '?patient_id=' . $pid : '');
        if (function_exists('redirect')) {
            redirect($target);
        } else {
            header('Location: ' . $target);
        }
        exit;
    }

    if ($action === 'delete') {
        if (!$canDelete) {
            http_response_code(403);
            exit('Forbidden');
        }

        $docId = (int) ($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM patient_documents WHERE id = ? LIMIT 1');
        $stmt->execute([$docId]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($doc) {
            $baseReal = realpath($uploadDir);
            $full = $baseReal ? realpath($baseReal . DIRECTORY_SEPARATOR . basename((string) $doc['stored_filename'])) : false;
            if ($baseReal && $full && str_starts_with($full, $baseReal . DIRECTORY_SEPARATOR) && is_file($full)) {
                @unlink($full);
            }

            $del = $pdo->prepare('DELETE FROM patient_documents WHERE id = ?');
            $del->execute([$docId]);

            if (function_exists('audit_log')) {
                audit_log($pdo, 'DOCUMENT_DELETE', 'patient_documents', (string) $docId, $doc, null);
            }

            if (function_exists('flash_add')) {
                flash_add('success', 'Document deleted.');
            }
        }

        $target = './documents.php' . ($filterPatientId > 0 ? '?patient_id=' . $filterPatientId : '');
        if (function_exists('redirect')) {
            redirect($target);
        } else {
            header('Location: ' . $target);
        }
        exit;
    }
}

$sql = 'SELECT d.*, p.first_name, p.last_name, u.username AS uploaded_by_name
        FROM patient_documents d
        LEFT JOIN patients p ON p.id = d.patient_id
        LEFT JOIN users u ON u.id = d.uploaded_by';
$params = [];
if ($filterPatientId > 0) {
    $sql .= ' WHERE d.patient_id = ?';
    $params[] = $filterPatientId;
}
$sql .= ' ORDER BY d.uploaded_at DESC, d.id DESC LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$docs = $stmt->fetchAll(PDO::FETCH_ASSOC);
$csrf = function_exists('csrf_token') ? (string) csrf_token() : '';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Patient Documents</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50 text-slate-800">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="md:ml-64 max-w-6xl mx-auto p-6 space-y-6">
        <div class="flex items-center justify-between">
            <div>
                <a class="text-blue-600 hover:underline text-sm" href="index.php">&larr; Back to Dashboard</a>
                <h1 class="text-2xl font-bold text-slate-900 mt-1">Secure Patient Documents</h1>
            </div>
        </div>

        <?php if (function_exists('render_flash')) {
            render_flash();
        } ?>

        <?php if ($canUpload): ?>
            <form method="post" enctype="multipart/form-data"
                class="bg-white border rounded-lg p-5 grid sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
                <input type="hidden" name="action" value="upload">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

                <label class="block text-sm">
                    Patient
                    <select name="patient_id" required class="mt-1 w-full border rounded px-3 py-2 text-sm">
                        <option value="">-- Select --</option>
                        <?php foreach ($patients as $pt): ?>
                            <option value="<?= (int) $pt['id'] ?>" <?= (int) $pt['id'] === $filterPatientId ? 'selected' : '' ?>>
                                <?= htmlspecialchars($pt['first_name'] . ' ' . $pt['last_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label class="block text-sm">
                    Document Type
                    <select name="doc_type" class="mt-1 w-full border rounded px-3 py-2 text-sm">
                        <option value="referral">Referral Letter</option>
                        <option value="consent">Consent Form</option>
                        <option value="lab_report">Lab / External Report</option>
                        <option value="discharge">Discharge Summary</option>
                        <option value="general">General</option>
                    </select>
                </label>

                <label class="block text-sm">
                    Title
                    <input type="text" name="title" required placeholder="e.g. Referral Note"
                        class="mt-1 w-full border rounded px-3 py-2 text-sm">
                </label>

                <label class="block text-sm">
                    File (PDF, JPG, PNG — max 10MB)
                    <input type="file" name="document" accept=".pdf,image/jpeg,image/png" required
                        class="mt-1 block w-full text-sm">
                </label>

                <div class="sm:col-span-2 lg:col-span-4">
                    <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                        Upload Document
                    </button>
                </div>
            </form>
        <?php endif; ?>

        <form method="get" class="bg-white border rounded-lg p-4 flex flex-wrap gap-3 items-end">
            <label class="block text-sm flex-1 min-w-[220px]">
                Filter by Patient
                <select name="patient_id" class="mt-1 w-full border rounded px-3 py-2 text-sm">
                    <option value="0">All Patients</option>
                    <?php foreach ($patients as $pt): ?>
                        <option value="<?= (int) $pt['id'] ?>" <?= (int) $pt['id'] === $filterPatientId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($pt['first_name'] . ' ' . $pt['last_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="rounded bg-slate-800 text-white px-4 py-2 text-sm hover:bg-slate-900">Filter</button>
        </form>

        <div class="bg-white border rounded-lg overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 border-b">
                    <tr>
                        <th class="text-left px-4 py-2">Patient</th>
                        <th class="text-left px-4 py-2">Title</th>
                        <th class="text-left px-4 py-2">Type</th>
                        <th class="text-left px-4 py-2">Size</th>
                        <th class="text-left px-4 py-2">Uploaded By</th>
                        <th class="text-right px-4 py-2">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($docs as $d): ?>
                        <tr>
                            <td class="px-4 py-2">
                                <?= htmlspecialchars(trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? ''))) ?>
                            </td>
                            <td class="px-4 py-2 font-medium"><?= htmlspecialchars((string) $d['title']) ?></td>
                            <td class="px-4 py-2"><?= htmlspecialchars((string) $d['doc_type']) ?></td>
                            <td class="px-4 py-2"><?= number_format(((int) $d['file_size']) / 1024, 1) ?> KB</td>
                            <td class="px-4 py-2 text-xs text-slate-500">
                                <?= htmlspecialchars((string) ($d['uploaded_by_name'] ?? 'system')) ?>
                            </td>
                            <td class="px-4 py-2 text-right space-x-2 whitespace-nowrap">
                                <a class="inline-flex px-2.5 py-1 rounded border border-slate-300 text-slate-700 hover:bg-slate-50"
                                    target="_blank" href="download-document.php?id=<?= (int) $d['id'] ?>&inline=1">View</a>
                                <a class="inline-flex px-2.5 py-1 rounded border border-blue-600 text-blue-700 hover:bg-blue-50"
                                    href="download-document.php?id=<?= (int) $d['id'] ?>">Download</a>
                                <?php if ($canDelete): ?>
                                    <form method="post" class="inline" onsubmit="return confirm('Delete this document?');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
                                        <input type="hidden" name="csrf_token"
                                            value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                        <button type="submit"
                                            class="inline-flex px-2.5 py-1 rounded border border-red-300 text-red-700 hover:bg-red-50">
                                            Delete
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$docs): ?>
                        <tr>
                            <td colspan="6" class="px-4 py-4 text-slate-500">No documents uploaded yet.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</body>

</html>