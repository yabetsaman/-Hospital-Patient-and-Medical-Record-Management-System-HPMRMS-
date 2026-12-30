<?php
require_once __DIR__ . '/../config/rbac.php';
require_roles(['ADMIN'], false);
require_once __DIR__ . '/../database.php';
require_any_role([ROLE_ADMIN]);

$pdo = db();
$backupDir = __DIR__ . '/../backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0755, true);
}

function hpm_backup_safe_filename(string $name): ?string
{
    $base = basename($name);
    if (!preg_match('/^hpmrms_backup_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}\.sql$/', $base)) {
        return null;
    }
    return $base;
}

function hpm_backup_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $stmt->execute([':t' => $table]);
    return (int) $stmt->fetchColumn() > 0;
}

function hpm_record_backup_history(
    PDO $pdo,
    string $fileName,
    string $storagePath,
    int $sizeBytes,
    string $sha256,
    string $status,
    ?int $userId
): void {
    if (!hpm_backup_table_exists($pdo, 'backup_history')) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO backup_history
                (file_name, storage_path, file_size_bytes, sha256_checksum, status, initiated_by)
             VALUES
                (:file_name, :storage_path, :file_size_bytes, :sha256_checksum, :status, :initiated_by)'
        );
        $stmt->execute([
            ':file_name' => $fileName,
            ':storage_path' => $storagePath,
            ':file_size_bytes' => max(0, $sizeBytes),
            ':sha256_checksum' => strtolower($sha256),
            ':status' => in_array($status, ['SUCCESS', 'FAILED'], true) ? $status : 'SUCCESS',
            ':initiated_by' => ($userId && $userId > 0) ? $userId : (current_user_id() ?? 1),
        ]);
    } catch (Throwable $e) {
        error_log('backup_history insert failed: ' . $e->getMessage());
    }
}

function hpm_generate_sql_dump(PDO $pdo): string
{
    $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);

    $out = [];
    $out[] = '-- HPMRMS SQL Backup';
    $out[] = '-- Database: ' . $dbName;
    $out[] = '-- Generated at: ' . date('Y-m-d H:i:s');
    $out[] = 'SET NAMES utf8mb4;';
    $out[] = 'SET FOREIGN_KEY_CHECKS=0;';
    $out[] = '';

    foreach ($tables as $tRow) {
        $table = (string) ($tRow[0] ?? '');
        if ($table === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            continue;
        }

        $createStmt = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
        $createSql = $createStmt['Create Table'] ?? '';

        $out[] = "DROP TABLE IF EXISTS `{$table}`;";
        $out[] = $createSql . ';';
        $out[] = '';

        $stmt = $pdo->query("SELECT * FROM `{$table}`");
        $cols = null;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($cols === null) {
                $cols = array_map(fn($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row));
            }
            $vals = [];
            foreach ($row as $v) {
                if ($v === null) {
                    $vals[] = 'NULL';
                } elseif (is_int($v) || is_float($v)) {
                    $vals[] = (string) $v;
                } else {
                    $vals[] = $pdo->quote((string) $v);
                }
            }
            $out[] = 'INSERT INTO `' . $table . '` (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ');';
        }
        $out[] = '';
    }

    $out[] = 'SET FOREIGN_KEY_CHECKS=1;';
    return implode("\n", $out) . "\n";
}

function hpm_execute_sql_script(PDO $pdo, string $sql): void
{
    $lines = preg_split('/\R/', $sql);
    $buffer = '';

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0;');
    try {
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '/*')) {
                continue;
            }
            $buffer .= $line . "\n";
            if (substr(rtrim($buffer), -1) === ';') {
                $pdo->exec($buffer);
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $pdo->exec($buffer);
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1;');
    }
}

// Download existing backup file
if (isset($_GET['download'])) {
    $safe = hpm_backup_safe_filename((string) $_GET['download']);
    if (!$safe) {
        http_response_code(400);
        exit('Invalid backup filename.');
    }
    $full = realpath($backupDir . '/' . $safe);
    $baseReal = realpath($backupDir);
    if (!$full || !$baseReal || !str_starts_with($full, $baseReal . DIRECTORY_SEPARATOR) || !is_file($full)) {
        http_response_code(404);
        exit('Backup file not found.');
    }
    audit_log($pdo, 'DB_BACKUP_DOWNLOAD', 'backups', $safe, null, ['file' => $safe]);
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safe . '"');
    header('Content-Length: ' . (string) filesize($full));
    readfile($full);
    exit;
}

$error = '';
$success = '';
$currentUid = current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_die();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create_backup') {
        $file = 'hpmrms_backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql';
        $dest = $backupDir . '/' . $file;
        try {
            $sql = hpm_generate_sql_dump($pdo);
            if (file_put_contents($dest, $sql) === false) {
                $error = 'Failed to write backup file.';
                hpm_record_backup_history($pdo, $file, $dest, 0, str_repeat('0', 64), 'FAILED', $currentUid);
            } else {
                $bytes = (int) filesize($dest);
                $sha256 = (string) hash_file('sha256', $dest);
                hpm_record_backup_history($pdo, $file, $dest, $bytes, $sha256, 'SUCCESS', $currentUid);
                audit_log($pdo, 'DB_BACKUP_CREATE', 'backup_history', $file, null, [
                    'file' => $file,
                    'bytes' => $bytes,
                    'sha256' => $sha256,
                ]);
                $success = 'Backup created: ' . $file;
            }
        } catch (Throwable $e) {
            hpm_record_backup_history($pdo, $file, $dest, 0, str_repeat('0', 64), 'FAILED', $currentUid);
            $error = 'Backup failed: ' . $e->getMessage();
        }
    } elseif ($action === 'delete_backup') {
        $safe = hpm_backup_safe_filename((string) ($_POST['file'] ?? ''));
        if (!$safe) {
            $error = 'Invalid backup filename.';
        } else {
            $full = realpath($backupDir . '/' . $safe);
            $baseReal = realpath($backupDir);
            if ($full && $baseReal && str_starts_with($full, $baseReal . DIRECTORY_SEPARATOR) && is_file($full) && @unlink($full)) {
                audit_log($pdo, 'DB_BACKUP_DELETE', 'backup_history', $safe, ['file' => $safe], null);
                $success = 'Backup deleted: ' . $safe;
            } else {
                $error = 'Could not delete backup file.';
            }
        }
    } elseif ($action === 'restore_file') {
        $safe = hpm_backup_safe_filename((string) ($_POST['file'] ?? ''));
        if (!$safe) {
            $error = 'Invalid backup filename.';
        } else {
            $full = realpath($backupDir . '/' . $safe);
            $baseReal = realpath($backupDir);
            if (!$full || !$baseReal || !str_starts_with($full, $baseReal . DIRECTORY_SEPARATOR) || !is_file($full)) {
                $error = 'Backup file not found.';
            } else {
                try {
                    $sql = (string) file_get_contents($full);
                    $sha256 = hash('sha256', $sql);
                    hpm_execute_sql_script($pdo, $sql);
                    audit_log($pdo, 'DB_BACKUP_RESTORE', 'backup_history', $safe, null, [
                        'source' => 'server_file',
                        'file' => $safe,
                        'sha256' => $sha256,
                    ]);
                    $success = 'Database restored from ' . $safe;
                } catch (Throwable $e) {
                    $error = 'Restore failed: ' . $e->getMessage();
                }
            }
        }
    } elseif ($action === 'restore_upload') {
        if (!isset($_FILES['sql_file']) || ($_FILES['sql_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'Please upload a valid .sql file.';
        } else {
            $f = $_FILES['sql_file'];
            $ext = strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
            if ($ext !== 'sql') {
                $error = 'Only .sql files are allowed.';
            } elseif (($f['size'] ?? 0) > 25 * 1024 * 1024) {
                $error = 'SQL file must be 25MB or smaller.';
            } else {
                try {
                    $sql = (string) file_get_contents($f['tmp_name']);
                    $sha256 = hash('sha256', $sql);
                    hpm_execute_sql_script($pdo, $sql);
                    audit_log($pdo, 'DB_BACKUP_RESTORE', 'backup_history', basename((string) $f['name']), null, [
                        'source' => 'upload',
                        'sha256' => $sha256,
                    ]);
                    $success = 'Database restored from uploaded SQL file.';
                } catch (Throwable $e) {
                    $error = 'Restore failed: ' . $e->getMessage();
                }
            }
        }
    }
}

$files = [];
$checksumByFile = [];
if (hpm_backup_table_exists($pdo, 'backup_history')) {
    $stmt = $pdo->query(
        'SELECT file_name, sha256_checksum, status, created_at
         FROM backup_history ORDER BY id DESC LIMIT 200'
    );
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $hRow) {
        $fn = (string) ($hRow['file_name'] ?? '');
        if ($fn !== '' && !isset($checksumByFile[$fn])) {
            $checksumByFile[$fn] = $hRow;
        }
    }
}

if (is_dir($backupDir)) {
    foreach (scandir($backupDir) as $entry) {
        $safe = hpm_backup_safe_filename($entry);
        if ($safe !== null) {
            $path = $backupDir . '/' . $safe;
            $files[] = [
                'name' => $safe,
                'size' => (int) filesize($path),
                'mtime' => (int) filemtime($path),
                'sha256' => $checksumByFile[$safe]['sha256_checksum'] ?? hash_file('sha256', $path),
                'status' => $checksumByFile[$safe]['status'] ?? 'FILE_ONLY',
            ];
        }
    }
    usort($files, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup &amp; Recovery</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50 text-slate-800">
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="md:ml-64 max-w-5xl mx-auto p-6 space-y-6">
        <div class="flex items-center justify-between">
            <div>
                <a class="text-blue-600 hover:underline text-sm" href="index.php">&larr; Back to Dashboard</a>
                <h1 class="text-2xl font-bold text-slate-900 mt-1">Backup &amp; Recovery</h1>
            </div>

            <form method="post">
                <input type="hidden" name="action" value="create_backup">
                <input type="hidden" name="csrf_token"
                    value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="rounded bg-blue-600 text-white px-4 py-2 text-sm hover:bg-blue-700">
                    Create SQL Backup Now
                </button>
            </form>
        </div>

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

        <div class="bg-white border rounded-lg p-5">
            <h2 class="text-base font-semibold text-slate-900 mb-3">Saved Backups</h2>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600 border-b">
                        <tr>
                            <th class="text-left px-3 py-2">File</th>
                            <th class="text-left px-3 py-2">SHA-256</th>
                            <th class="text-left px-3 py-2">Size</th>
                            <th class="text-left px-3 py-2">Created</th>
                            <th class="text-right px-3 py-2">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <?php foreach ($files as $f): ?>
                            <tr>
                                <td class="px-3 py-2 font-mono text-xs">
                                    <?= htmlspecialchars($f['name']) ?>
                                </td>
                                <td class="px-3 py-2 font-mono text-xs text-slate-500"
                                    title="<?= htmlspecialchars((string) $f['sha256']) ?>">
                                    <?= htmlspecialchars(substr((string) $f['sha256'], 0, 12)) ?>&hellip;
                                </td>
                                <td class="px-3 py-2">
                                    <?= number_format($f['size'] / 1024, 1) ?> KB
                                </td>
                                <td class="px-3 py-2">
                                    <?= date('Y-m-d H:i:s', $f['mtime']) ?>
                                </td>
                                <td class="px-3 py-2 text-right space-x-2 whitespace-nowrap">
                                    <a class="inline-flex px-2.5 py-1 rounded border border-slate-300 text-slate-700 hover:bg-slate-50"
                                        href="?download=<?= urlencode($f['name']) ?>">Download</a>

                                    <form method="post" class="inline"
                                        onsubmit="return confirm('Restore database from this backup? Current data will be overwritten.');">
                                        <input type="hidden" name="action" value="restore_file">
                                        <input type="hidden" name="file" value="<?= htmlspecialchars($f['name']) ?>">
                                        <input type="hidden" name="csrf_token"
                                            value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <button type="submit"
                                            class="inline-flex px-2.5 py-1 rounded border border-amber-300 text-amber-800 hover:bg-amber-50">
                                            Restore
                                        </button>
                                    </form>

                                    <form method="post" class="inline"
                                        onsubmit="return confirm('Delete this backup file?');">
                                        <input type="hidden" name="action" value="delete_backup">
                                        <input type="hidden" name="file" value="<?= htmlspecialchars($f['name']) ?>">
                                        <input type="hidden" name="csrf_token"
                                            value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <button type="submit"
                                            class="inline-flex px-2.5 py-1 rounded border border-red-300 text-red-700 hover:bg-red-50">
                                            Delete
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$files): ?>
                            <tr>
                                <td colspan="5" class="px-3 py-4 text-slate-500">No backup files yet.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="bg-white border rounded-lg p-5">
            <h2 class="text-base font-semibold text-slate-900 mb-2">Restore from Uploaded .sql File</h2>
            <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded px-3 py-2 mb-3">
                Warning: Restoring overwrites existing tables/data. Create a backup first.
            </p>
            <form method="post" enctype="multipart/form-data" class="flex flex-wrap items-center gap-3"
                onsubmit="return confirm('Are you sure you want to restore from this uploaded SQL file?');">
                <input type="hidden" name="action" value="restore_upload">
                <input type="hidden" name="csrf_token"
                    value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="file" name="sql_file" accept=".sql" required class="text-sm">
                <button type="submit" class="rounded bg-amber-600 text-white px-4 py-2 text-sm hover:bg-amber-700">
                    Upload &amp; Restore
                </button>
            </form>
        </div>
    </main>
</body>

</html>