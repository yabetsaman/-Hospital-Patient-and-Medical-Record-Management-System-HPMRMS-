<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

require_roles(['ADMIN'], false);
require_any_role([ROLE_ADMIN]);

/* =========================================================
   HPMRMS — BACKUP & RECOVERY CENTER
   ========================================================= */

$pdo = db();

if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection is unavailable.');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$backupDir = __DIR__ . '/../backups';
$maxUploadBytes = 25 * 1024 * 1024;

$error = '';
$success = '';
$currentUid = current_user_id();

if (!is_dir($backupDir)) {
    if (!mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
        error_log('HPMRMS: Unable to create backup directory.');
        http_response_code(500);
        exit('Backup storage is currently unavailable.');
    }
}

/* =========================================================
   SECURITY AND HELPER FUNCTIONS
   ========================================================= */

function hpm_backup_escape(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function hpm_backup_safe_filename(string $name): ?string
{
    $base = basename($name);

    if (!preg_match('/^hpmrms_backup_[0-9]{8}_[0-9]{6}_[a-f0-9]{6}\.sql$/', $base)) {
        return null;
    }

    return $base;
}

function hpm_backup_file_path(string $name, string $directory): ?string
{
    $safe = hpm_backup_safe_filename($name);
    if ($safe === null) {
        return null;
    }

    $base = realpath($directory);
    $full = realpath($directory . DIRECTORY_SEPARATOR . $safe);

    if (
        $base === false ||
        $full === false ||
        !is_file($full) ||
        !str_starts_with($full, $base . DIRECTORY_SEPARATOR)
    ) {
        return null;
    }

    return $full;
}

function hpm_backup_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name = :table_name'
    );
    $stmt->execute([':table_name' => $table]);

    return (int) $stmt->fetchColumn() > 0;
}

function hpm_backup_format_size(int $bytes): string
{
    if ($bytes >= 1024 * 1024 * 1024) {
        return number_format($bytes / (1024 * 1024 * 1024), 2) . ' GB';
    }
    if ($bytes >= 1024 * 1024) {
        return number_format($bytes / (1024 * 1024), 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }

    return $bytes . ' B';
}

function hpm_backup_format_date(int $timestamp): string
{
    return date('M d, Y · H:i', $timestamp);
}

function hpm_backup_record_history(
    PDO $pdo,
    string $fileName,
    string $storagePath,
    int $sizeBytes,
    string $checksum,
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
            ':sha256_checksum' => strtolower($checksum),
            ':status' => in_array($status, ['SUCCESS', 'FAILED'], true) ? $status : 'FAILED',
            ':initiated_by' => ($userId !== null && $userId > 0) ? $userId : (current_user_id() ?? 1),
        ]);
    } catch (Throwable $e) {
        error_log('HPMRMS backup history error: ' . $e->getMessage());
    }
}

function hpm_backup_audit(PDO $pdo, string $action, string $file, array $details = []): void
{
    try {
        audit_log($pdo, $action, 'backup_history', $file, null, $details);
    } catch (Throwable $e) {
        error_log('HPMRMS backup audit error: ' . $e->getMessage());
    }
}

/* =========================================================
   SQL BACKUP GENERATION & EXECUTION
   ========================================================= */

function hpm_backup_generate_sql(PDO $pdo): string
{
    $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($dbName === '') {
        throw new RuntimeException('No active database selected.');
    }

    $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
    if (!$tables) {
        throw new RuntimeException('No database tables were found.');
    }

    $out = [
        '-- ======================================================',
        '-- HPMRMS DATABASE BACKUP',
        '-- ======================================================',
        '-- Database: ' . $dbName,
        '-- Generated: ' . date('Y-m-d H:i:s'),
        '-- Format: SQL',
        '',
        'SET NAMES utf8mb4;',
        'SET FOREIGN_KEY_CHECKS=0;',
        '',
    ];

    foreach ($tables as $tableRow) {
        $table = (string) ($tableRow[0] ?? '');
        if ($table === '' || !preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            continue;
        }

        $quotedTable = '`' . str_replace('`', '``', $table) . '`';
        $createRow = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_ASSOC);
        $createSql = $createRow['Create Table'] ?? '';

        if (!is_string($createSql) || $createSql === '') {
            throw new RuntimeException('Unable to read table structure: ' . $table);
        }

        $out[] = '';
        $out[] = '-- TABLE: ' . $table;
        $out[] = 'DROP TABLE IF EXISTS ' . $quotedTable . ';';
        $out[] = $createSql . ';';
        $out[] = '';

        $stmt = $pdo->query('SELECT * FROM ' . $quotedTable);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $columns = array_map(
                static fn(string $col): string => '`' . str_replace('`', '``', $col) . '`',
                array_keys($row)
            );
            $values = [];
            foreach ($row as $value) {
                if ($value === null) {
                    $values[] = 'NULL';
                } else {
                    $quoted = $pdo->quote((string) $value);
                    if ($quoted === false) {
                        throw new RuntimeException('Unable to encode a database value.');
                    }
                    $values[] = $quoted;
                }
            }
            $out[] = 'INSERT INTO ' . $quotedTable . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ');';
        }
        $out[] = '';
    }

    $out[] = 'SET FOREIGN_KEY_CHECKS=1;';
    $out[] = '-- END OF HPMRMS DATABASE BACKUP';

    return implode("\n", $out) . "\n";
}

function hpm_backup_split_sql(string $sql): array
{
    $statements = [];
    $buffer = '';
    $length = strlen($sql);
    $quote = null;
    $escaped = false;
    $lineComment = false;
    $blockComment = false;

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        if ($lineComment) {
            if ($char === "\n") {
                $lineComment = false;
                $buffer .= "\n";
            }
            continue;
        }

        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }

        if ($quote !== null) {
            $buffer .= $char;
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($char === '\\') {
                $escaped = true;
                continue;
            }
            if ($char === $quote) {
                if ($next === $quote) {
                    $buffer .= $next;
                    $i++;
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if (($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2]))) || $char === '#') {
            $lineComment = true;
            if ($char === '-') {
                $i++;
            }
            continue;
        }

        if ($char === '/' && $next === '*') {
            $blockComment = true;
            $i++;
            continue;
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            $buffer .= $char;
            continue;
        }

        if ($char === ';') {
            $statement = trim($buffer);
            if ($statement !== '') {
                $statements[] = $statement;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $char;
    }

    if ($quote !== null || $blockComment) {
        throw new RuntimeException('The SQL file contains an incomplete quoted value or comment.');
    }

    $remaining = trim($buffer);
    if ($remaining !== '') {
        $statements[] = $remaining;
    }

    return $statements;
}

function hpm_backup_execute_sql(PDO $pdo, string $sql): int
{
    if (trim($sql) === '') {
        throw new RuntimeException('The SQL file is empty.');
    }

    $statements = hpm_backup_split_sql($sql);
    if (!$statements) {
        throw new RuntimeException('No valid SQL statements were found.');
    }

    $executed = 0;
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

    try {
        foreach ($statements as $statement) {
            $trimmed = trim($statement);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^\s*(CREATE\s+DATABASE|DROP\s+DATABASE|USE\s+|GRANT\s+|REVOKE\s+|LOAD\s+DATA|SOURCE\s+)/i', $trimmed)) {
                throw new RuntimeException('The SQL file contains an unsupported database-level command.');
            }
            $pdo->exec($trimmed);
            $executed++;
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    return $executed;
}

/* =========================================================
   DIRECTORY PROTECTION & DOWNLOAD
   ========================================================= */

$htaccess = $backupDir . DIRECTORY_SEPARATOR . '.htaccess';
if (!file_exists($htaccess)) {
    @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
}

if (isset($_GET['download'])) {
    $safe = hpm_backup_safe_filename((string) $_GET['download']);
    $full = $safe !== null ? hpm_backup_file_path($safe, $backupDir) : null;

    if ($full === null) {
        http_response_code(404);
        exit('Backup file not found.');
    }

    $checksum = hash_file('sha256', $full);
    hpm_backup_audit($pdo, 'DB_BACKUP_DOWNLOAD', $safe, ['file' => $safe, 'sha256' => $checksum]);

    header('Content-Type: application/sql; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Content-Disposition: attachment; filename="' . $safe . '"');
    header('Content-Length: ' . (string) filesize($full));

    readfile($full);
    exit;
}

/* =========================================================
   POST ACTIONS
   ========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_or_die();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create_backup') {
        $file = 'hpmrms_backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql';
        $destination = $backupDir . DIRECTORY_SEPARATOR . $file;
        $temporary = $destination . '.tmp';

        try {
            $sql = hpm_backup_generate_sql($pdo);
            $written = file_put_contents($temporary, $sql, LOCK_EX);
            if ($written === false || $written !== strlen($sql)) {
                throw new RuntimeException('Unable to write the complete backup file.');
            }
            @chmod($temporary, 0600);
            if (!rename($temporary, $destination)) {
                throw new RuntimeException('Unable to finalize the backup file.');
            }

            $bytes = (int) filesize($destination);
            $checksum = (string) hash_file('sha256', $destination);
            hpm_backup_record_history($pdo, $file, $destination, $bytes, $checksum, 'SUCCESS', $currentUid);
            hpm_backup_audit($pdo, 'DB_BACKUP_CREATE', $file, ['file' => $file, 'bytes' => $bytes, 'sha256' => $checksum]);
            $success = 'Database backup created successfully.';
        } catch (Throwable $e) {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
            error_log('HPMRMS backup creation error: ' . $e->getMessage());
            hpm_backup_record_history($pdo, $file, $destination, 0, str_repeat('0', 64), 'FAILED', $currentUid);
            $error = 'Backup creation failed. Check the application error log.';
        }
    } elseif ($action === 'delete_backup') {
        $safe = hpm_backup_safe_filename((string) ($_POST['file'] ?? ''));
        $full = $safe !== null ? hpm_backup_file_path($safe, $backupDir) : null;

        if ($full === null) {
            $error = 'The selected backup file is invalid or unavailable.';
        } elseif (!@unlink($full)) {
            $error = 'Unable to delete the selected backup.';
        } else {
            hpm_backup_audit($pdo, 'DB_BACKUP_DELETE', $safe, ['file' => $safe]);
            $success = 'Backup file deleted successfully.';
        }
    } elseif ($action === 'restore_file') {
        $safe = hpm_backup_safe_filename((string) ($_POST['file'] ?? ''));
        $full = $safe !== null ? hpm_backup_file_path($safe, $backupDir) : null;

        if ($full === null) {
            $error = 'The selected backup file is invalid or unavailable.';
        } else {
            try {
                $sql = file_get_contents($full);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException('The backup file is empty or unreadable.');
                }
                $actualChecksum = hash('sha256', $sql);

                if (hpm_backup_table_exists($pdo, 'backup_history')) {
                    $historyStmt = $pdo->prepare(
                        'SELECT sha256_checksum
                         FROM backup_history
                         WHERE file_name = :file_name AND status = "SUCCESS"
                         ORDER BY id DESC LIMIT 1'
                    );
                    $historyStmt->execute([':file_name' => $safe]);
                    $expectedChecksum = $historyStmt->fetchColumn();

                    if (
                        $expectedChecksum !== false &&
                        is_string($expectedChecksum) &&
                        preg_match('/^[a-f0-9]{64}$/i', $expectedChecksum) &&
                        !hash_equals(strtolower($expectedChecksum), strtolower($actualChecksum))
                    ) {
                        throw new RuntimeException('Backup integrity verification failed.');
                    }
                }

                $executed = hpm_backup_execute_sql($pdo, $sql);
                hpm_backup_audit($pdo, 'DB_BACKUP_RESTORE', $safe, [
                    'source' => 'server_file',
                    'file' => $safe,
                    'sha256' => $actualChecksum,
                    'statements' => $executed,
                ]);
                $success = 'Database restoration completed successfully.';
            } catch (Throwable $e) {
                error_log('HPMRMS backup restore error: ' . $e->getMessage());
                $error = 'Restore failed. Verify the backup file and database error log.';
            }
        }
    } elseif ($action === 'restore_upload') {
        $upload = $_FILES['sql_file'] ?? null;

        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'Please select a valid SQL backup file.';
        } elseif (!isset($upload['tmp_name']) || !is_uploaded_file((string) $upload['tmp_name'])) {
            $error = 'The uploaded file could not be verified.';
        } elseif (strtolower(pathinfo((string) ($upload['name'] ?? ''), PATHINFO_EXTENSION)) !== 'sql') {
            $error = 'Only .sql files are allowed.';
        } elseif ((int) ($upload['size'] ?? 0) <= 0 || (int) ($upload['size'] ?? 0) > $maxUploadBytes) {
            $error = 'The SQL file must be between 1 byte and 25 MB.';
        } else {
            try {
                $sql = file_get_contents((string) $upload['tmp_name']);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException('The uploaded SQL file is empty.');
                }
                $checksum = hash('sha256', $sql);
                $executed = hpm_backup_execute_sql($pdo, $sql);
                hpm_backup_audit($pdo, 'DB_BACKUP_RESTORE', 'uploaded_sql_file', [
                    'source' => 'upload',
                    'sha256' => $checksum,
                    'statements' => $executed,
                ]);
                $success = 'Uploaded SQL database restoration completed successfully.';
            } catch (Throwable $e) {
                error_log('HPMRMS uploaded restore error: ' . $e->getMessage());
                $error = 'Uploaded restore failed. Check the SQL file and application error log.';
            }
        }
    }
}

/* =========================================================
   LOAD HISTORY & SCAN BACKUPS
   ========================================================= */

$historyByFile = [];
if (hpm_backup_table_exists($pdo, 'backup_history')) {
    try {
        $historyStmt = $pdo->query(
            'SELECT file_name, sha256_checksum, status, created_at, initiated_by
             FROM backup_history ORDER BY id DESC LIMIT 500'
        );
        foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $historyRow) {
            $name = (string) ($historyRow['file_name'] ?? '');
            if (hpm_backup_safe_filename($name) !== null && !isset($historyByFile[$name])) {
                $historyByFile[$name] = $historyRow;
            }
        }
    } catch (Throwable $e) {
        error_log('HPMRMS backup history read error: ' . $e->getMessage());
    }
}

$files = [];
$totalStorage = 0;
$verifiedCount = 0;
$entries = scandir($backupDir);

if ($entries !== false) {
    foreach ($entries as $entry) {
        $safe = hpm_backup_safe_filename($entry);
        if ($safe === null) {
            continue;
        }
        $full = hpm_backup_file_path($safe, $backupDir);
        if ($full === null) {
            continue;
        }

        $size = (int) filesize($full);
        $mtime = (int) filemtime($full);
        $checksum = (string) hash_file('sha256', $full);
        $history = $historyByFile[$safe] ?? null;
        $expected = (string) ($history['sha256_checksum'] ?? '');

        $status = 'FILE ONLY';
        if ($history !== null && strtoupper((string) ($history['status'] ?? '')) === 'SUCCESS') {
            $status = (preg_match('/^[a-f0-9]{64}$/i', $expected) && hash_equals(strtolower($expected), strtolower($checksum)))
                ? 'VERIFIED'
                : 'CHECKSUM MISMATCH';
        }
        if ($status === 'VERIFIED') {
            $verifiedCount++;
        }

        $files[] = [
            'name' => $safe,
            'size' => $size,
            'mtime' => $mtime,
            'sha256' => $checksum,
            'status' => $status,
        ];
        $totalStorage += $size;
    }
}

usort($files, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);

$backupCount = count($files);
$latestBackup = $files[0] ?? null;
$latestSize = $latestBackup['size'] ?? 0;
$latestStatus = $latestBackup['status'] ?? 'NO BACKUP';

$failedCount = 0;
foreach ($historyByFile as $history) {
    if (strtoupper((string) ($history['status'] ?? '')) === 'FAILED') {
        $failedCount++;
    }
}

$storageLabel = hpm_backup_format_size($totalStorage);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#071b35">

    <title>Backup &amp; Recovery Center | HPMRMS</title>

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
            color: var(--hpm-text, #172033);
            margin: 0;
        }

        .backup-main {
            min-height: 100vh;
            margin-left: var(--hpm-sidebar-width, 270px);
            transition: margin-left .25s ease;
        }

        @media (max-width: 768px) {
            .backup-main {
                margin-left: 0 !important;
                padding-top: 86px !important;
            }
        }

        .page-wrap {
            max-width: 1500px;
        }

        .hero {
            background: linear-gradient(120deg, #071b35 0%, #104563 60%, #0f766e 145%);
            border-radius: 22px;
            position: relative;
            overflow: hidden;
            box-shadow: 0 16px 38px rgba(7, 27, 53, .13);
        }

        .hero::after {
            content: "";
            position: absolute;
            width: 260px;
            height: 260px;
            right: -90px;
            top: -120px;
            border-radius: 50%;
            border: 1px solid rgba(255, 255, 255, .12);
            pointer-events: none;
        }

        .panel,
        .stat-card {
            background: var(--hpm-surface, #fff);
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 18px;
            box-shadow: 0 4px 15px rgba(15, 23, 42, .03);
        }

        .stat-card {
            padding: 20px;
            transition: .2s ease;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 25px rgba(15, 23, 42, .07);
        }

        .stat-icon {
            width: 44px;
            height: 44px;
            display: grid;
            place-items: center;
            border-radius: 13px;
            font-size: 19px;
            font-weight: 800;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 10px 15px;
            border-radius: 9px;
            font-size: 12px;
            font-weight: 700;
            transition: .2s;
            white-space: nowrap;
            cursor: pointer;
        }

        .btn-primary {
            background: #0f766e;
            color: #fff;
        }

        .btn-primary:hover {
            background: #115e59;
        }

        .btn-white {
            background: #fff;
            color: #334155;
            border: 1px solid #e2e8f0;
        }

        .btn-white:hover {
            background: #f8fafc;
        }

        .btn-danger {
            background: #fff1f2;
            color: #be123c;
            border: 1px solid #fecdd3;
        }

        .btn-danger:hover {
            background: #ffe4e6;
        }

        .btn-warning {
            background: #fffbeb;
            color: #92400e;
            border: 1px solid #fde68a;
        }

        .btn-warning:hover {
            background: #fef3c7;
        }

        .field {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid var(--hpm-border, #dce4ec);
            border-radius: 9px;
            background: #fff;
            color: #334155;
            font-size: 12px;
            outline: none;
            transition: .2s;
        }

        .field:focus {
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, .12);
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 9px;
            border: 1px solid;
            border-radius: 7px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .03em;
        }

        .status-verified {
            background: #ecfdf5;
            border-color: #a7f3d0;
            color: #047857;
        }

        .status-file {
            background: #eff6ff;
            border-color: #bfdbfe;
            color: #1d4ed8;
        }

        .status-mismatch {
            background: #fff1f2;
            border-color: #fecdd3;
            color: #be123c;
        }

        .status-failed {
            background: #fffbeb;
            border-color: #fde68a;
            color: #b45309;
        }

        .backup-row:hover {
            background: #f8fafc;
        }

        .drop-zone {
            border: 2px dashed #cbd5e1;
            border-radius: 14px;
            transition: .2s;
        }

        .drop-zone:hover,
        .drop-zone.dragover {
            border-color: #0d9488;
            background: #f0fdfa;
        }

        .progress-track {
            height: 7px;
            border-radius: 99px;
            background: #e2e8f0;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: #0f766e;
            border-radius: 99px;
        }

        @media (max-width: 640px) {
            .hero {
                border-radius: 16px;
            }
        }

        @media print {
            .backup-main {
                margin-left: 0 !important;
                padding-top: 0 !important;
            }

            .no-print {
                display: none !important;
            }

            .panel,
            .stat-card,
            .hero {
                box-shadow: none !important;
            }
        }
    </style>
</head>

<body>
    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="backup-main">
        <div class="page-wrap mx-auto px-4 sm:px-6 lg:px-8 py-6 sm:py-8">

            <header class="hero text-white p-6 sm:p-8 mb-7">
                <div class="relative z-10">
                    <div class="flex flex-wrap items-center gap-2 text-xs text-slate-300 mb-5">
                        <a href="index.php" class="hover:text-white">Dashboard</a>
                        <span>/</span>
                        <span class="text-teal-300">System Administration</span>
                        <span>/</span>
                        <span class="text-white">Backup &amp; Recovery</span>
                    </div>

                    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-5">
                        <div>
                            <div
                                class="inline-flex items-center gap-2 bg-white/10 border border-white/10 rounded-full px-3 py-1.5 text-[10px] font-bold tracking-wider uppercase mb-4">
                                <span class="w-2 h-2 rounded-full bg-emerald-400"></span> Database protection center
                            </div>
                            <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight">Backup &amp; Recovery
                                Center</h1>
                            <p class="text-sm text-slate-300 mt-2 max-w-xl leading-relaxed">
                                Manage database backups, verify file integrity and recover hospital system data through
                                controlled administrative operations.
                            </p>
                        </div>

                        <div class="flex flex-wrap gap-2 no-print">
                            <a href="index.php"
                                class="btn bg-white/10 border border-white/20 text-white hover:bg-white/20">&larr;
                                Dashboard</a>
                            <form method="post" onsubmit="return confirm('Create a new database backup now?');">
                                <input type="hidden" name="action" value="create_backup">
                                <input type="hidden" name="csrf_token" value="<?= hpm_backup_escape(csrf_token()) ?>">
                                <button type="submit" class="btn bg-teal-500 text-white hover:bg-teal-400">+ Create
                                    Backup</button>
                            </form>
                        </div>
                    </div>

                    <div
                        class="flex flex-wrap gap-x-6 gap-y-2 mt-7 pt-5 border-t border-white/10 text-xs text-slate-300">
                        <span><span class="text-slate-400">Storage:</span> <strong
                            class="text-white"><?= hpm_backup_escape($storageLabel) ?></strong></span>
                        <span><span class="text-slate-400">Backup files:</span> <strong
                            class="text-white"><?= number_format($backupCount) ?></strong></span>
                        <span><span class="text-slate-400">Verified:</span> <strong
                            class="text-white"><?= number_format($verifiedCount) ?></strong></span>
                    </div>
                </div>
            </header>

            <?php if ($error !== ''): ?>
                <div role="alert"
                    class="rounded-xl border border-rose-200 bg-rose-50 text-rose-800 px-5 py-4 mb-6 flex gap-3">
                    <span class="text-lg">!</span>
                    <div><p class="font-extrabold text-sm">Operation unsuccessful</p><p
                        class="text-xs mt-1"><?= hpm_backup_escape($error) ?></p></div>
                </div>
            <?php endif; ?>

            <?php if ($success !== ''): ?>
                <div role="status"
                    class="rounded-xl border border-emerald-200 bg-emerald-50 text-emerald-800 px-5 py-4 mb-6 flex gap-3">
                    <span class="text-lg">&#10003;</span>
                    <div><p class="font-extrabold text-sm">Operation completed</p><p
                        class="text-xs mt-1"><?= hpm_backup_escape($success) ?></p></div>
                </div>
            <?php endif; ?>

            <section class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div><p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Total backup
                            files</p><h2
                                class="text-2xl font-extrabold text-slate-900 mt-2"><?= number_format($backupCount) ?></h2></div>
                        <div class="stat-icon bg-blue-50 text-blue-700">&#9780;</div>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-4">Available SQL backup files</p>
                </article>
                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div><p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Storage
                            used</p><h2
                                class="text-2xl font-extrabold text-teal-700 mt-2"><?= hpm_backup_escape($storageLabel) ?></h2></div>
                        <div class="stat-icon bg-teal-50 text-teal-700">&#9635;</div>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-4">Total local backup storage</p>
                </article>
                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div><p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Integrity
                            verified</p><h2
                                class="text-2xl font-extrabold text-emerald-700 mt-2"><?= number_format($verifiedCount) ?></h2></div>
                        <div class="stat-icon bg-emerald-50 text-emerald-700">&#10003;</div>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-4">Matching SHA-256 checksums</p>
                </article>
                <article class="stat-card">
                    <div class="flex justify-between items-start">
                        <div>
                            <p class="text-[10px] uppercase tracking-wider font-bold text-slate-400">Latest backup</p>
                            <h2
                                class="text-xl font-extrabold text-slate-900 mt-2"><?= $latestBackup !== null ? hpm_backup_escape(date('M d, Y', $latestBackup['mtime'])) : 'Not available' ?></h2>
                        </div>
                        <div class="stat-icon bg-amber-50 text-amber-700">&#9719;</div>
                    </div>
                    <p
                        class="text-[11px] text-slate-400 mt-4"><?= $latestBackup !== null ? hpm_backup_escape(hpm_backup_format_size($latestSize)) : 'Create your first backup' ?></p>
                </article>
            </section>

            <section class="grid grid-cols-1 xl:grid-cols-3 gap-5 mb-6">
                <div class="panel xl:col-span-2 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
                        <div><h2 class="font-extrabold text-slate-800 text-sm">Backup storage overview</h2><p
                            class="text-xs text-slate-400 mt-1">Current local database backup storage usage</p></div>
                        <span class="rounded-lg bg-teal-50 text-teal-700 px-3 py-1.5 text-[10px] font-bold">LOCAL
                            STORAGE</span>
                    </div>
                    <div class="flex items-end justify-between gap-3 mb-3">
                        <div><p
                            class="text-3xl font-extrabold text-slate-900"><?= hpm_backup_escape($storageLabel) ?></p><p
                                class="text-xs text-slate-400 mt-1">Total backup file size</p></div>
                        <div class="text-right"><p
                            class="text-sm font-extrabold text-slate-700"><?= number_format($backupCount) ?></p><p
                                class="text-[10px] text-slate-400">Backup files</p></div>
                    </div>
                    <div class="progress-track"><div class="progress-fill"
                        style="width: <?= $backupCount > 0 ? '100' : '0' ?>%"></div></div>
                    <div class="flex justify-between text-[10px] text-slate-400 mt-3"><span>Backup storage
                        directory</span><span>backups/</span></div>
                </div>

                <div class="panel p-5 sm:p-6">
                    <h2 class="font-extrabold text-slate-800 text-sm">Latest backup status</h2>
                    <p class="text-xs text-slate-400 mt-1 mb-5">Most recently created backup file</p>
                    <?php
                    $latestClass = match ($latestStatus) {
                        'VERIFIED' => 'status-verified',
                        'CHECKSUM MISMATCH' => 'status-mismatch',
                        'FILE ONLY' => 'status-file',
                        default => 'status-failed',
                    };
                    ?>
                    <div class="mb-4"><span
                        class="status <?= $latestClass ?>"><?= hpm_backup_escape($latestStatus) ?></span></div>
                    <?php if ($latestBackup !== null): ?>
                        <p
                            class="text-xs font-bold text-slate-700 break-all"><?= hpm_backup_escape($latestBackup['name']) ?></p>
                        <p
                            class="text-[11px] text-slate-400 mt-2"><?= hpm_backup_escape(hpm_backup_format_date($latestBackup['mtime'])) ?></p>
                    <?php else: ?>
                        <p class="text-sm text-slate-500">No backup has been created yet.</p>
                    <?php endif; ?>
                </div>
            </section>

            <section class="panel overflow-hidden mb-6">
                <div
                    class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 p-5 sm:px-6 border-b border-slate-100">
                    <div><h2 class="text-sm font-extrabold text-slate-800">Saved database backups</h2><p
                        class="text-xs text-slate-400 mt-1">Manage, download and recover available SQL backup
                        files.</p></div>
                    <div class="flex items-center gap-2 text-xs text-slate-500"><span
                        class="w-2 h-2 rounded-full bg-emerald-500"></span> Latest backups first</div>
                </div>

                <div class="p-4 sm:px-6 border-b border-slate-100 no-print">
                    <div class="relative max-w-md">
                        <input type="search" id="backupSearch" class="field pl-10"
                            placeholder="Search backup filename..." aria-label="Search backup files">
                        <span class="absolute left-3 top-2.5 text-slate-400">&#8981;</span>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[950px] text-left">
                        <thead class="bg-slate-50 border-b border-slate-100">
                            <tr class="text-[10px] uppercase tracking-wider text-slate-400">
                                <th class="px-5 py-4 font-extrabold">Backup file</th>
                                <th class="px-5 py-4 font-extrabold">Integrity</th>
                                <th class="px-5 py-4 font-extrabold">File size</th>
                                <th class="px-5 py-4 font-extrabold">Created date</th>
                                <th class="px-5 py-4 font-extrabold">SHA-256</th>
                                <th class="px-5 py-4 font-extrabold text-right no-print">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="backupTableBody" class="divide-y divide-slate-100">
                            <?php foreach ($files as $file): ?>
                                <?php
                                $statusClass = match ($file['status']) {
                                    'VERIFIED' => 'status-verified',
                                    'CHECKSUM MISMATCH' => 'status-mismatch',
                                    'FILE ONLY' => 'status-file',
                                    default => 'status-failed',
                                };
                                ?>
                                <tr class="backup-row" data-filename="<?= hpm_backup_escape(strtolower($file['name'])) ?>">
                                    <td class="px-5 py-4">
                                        <div class="flex items-center gap-3">
                                            <div
                                                class="w-10 h-10 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center text-lg">&#9780;</div>
                                            <div>
                                                <div
                                                    class="text-xs font-bold text-slate-700 break-all"><?= hpm_backup_escape($file['name']) ?></div>
                                                <div class="text-[10px] text-slate-400 mt-1">SQL database backup</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="px-5 py-4 whitespace-nowrap"><span
                                        class="status <?= $statusClass ?>"><?= hpm_backup_escape($file['status']) ?></span></td>
                                    <td class="px-5 py-4 whitespace-nowrap"><span
                                        class="text-xs font-bold text-slate-700"><?= hpm_backup_escape(hpm_backup_format_size($file['size'])) ?></span></td>
                                    <td class="px-5 py-4 whitespace-nowrap"><span
                                        class="text-xs text-slate-600"><?= hpm_backup_escape(hpm_backup_format_date($file['mtime'])) ?></span></td>
                                    <td class="px-5 py-4">
                                        <button type="button"
                                            class="copy-checksum-btn text-left font-mono text-[10px] text-slate-500 hover:text-teal-700"
                                            data-checksum="<?= hpm_backup_escape($file['sha256']) ?>"
                                            title="Copy SHA-256 checksum">
                                <?= hpm_backup_escape(substr($file['sha256'], 0, 16)) ?>&hellip; <span
                                                class="text-teal-600">Copy</span>
                                        </button>
                                    </td>
                                    <td class="px-5 py-4 text-right whitespace-nowrap no-print">
                                        <div class="flex justify-end items-center gap-2">
                                            <a href="?download=<?= rawurlencode($file['name']) ?>"
                                                class="btn btn-white">&darr; Download</a>
                                            <form method="post"
                                                onsubmit="return confirm('Restore the database from this backup? Existing database tables and data may be replaced. Create a separate backup first.');">
                                                <input type="hidden" name="action" value="restore_file">
                                                <input type="hidden" name="file"
                                                    value="<?= hpm_backup_escape($file['name']) ?>">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?= hpm_backup_escape(csrf_token()) ?>">
                                                <button type="submit" class="btn btn-warning">&#8635; Restore</button>
                                            </form>
                                            <form method="post"
                                                onsubmit="return confirm('Permanently delete this backup file?');">
                                                <input type="hidden" name="action" value="delete_backup">
                                                <input type="hidden" name="file"
                                                    value="<?= hpm_backup_escape($file['name']) ?>">
                                                <input type="hidden" name="csrf_token"
                                                    value="<?= hpm_backup_escape(csrf_token()) ?>">
                                                <button type="submit" class="btn btn-danger">&times; Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <?php if (!$files): ?>
                                <tr id="emptyBackupRow">
                                    <td colspan="6" class="px-6 py-16 text-center">
                                        <h3 class="text-sm font-extrabold text-slate-700">No backup files available</h3>
                                        <p class="text-xs text-slate-400 mt-2">Create your first database backup to protect
                                            system data.</p>
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <tr id="noSearchResults" class="hidden">
                                <td colspan="6" class="px-6 py-10 text-center text-sm text-slate-400">No backup files
                                    match your search.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="px-5 sm:px-6 py-4 border-t border-slate-100 flex flex-wrap justify-between gap-2">
                    <p class="text-[11px] text-slate-500">Showing <strong><?= number_format($backupCount) ?></strong>
                        backup files</p>
                    <p class="text-[11px] text-slate-400">SHA-256 integrity information</p>
                </div>
            </section>

            <section class="grid grid-cols-1 xl:grid-cols-2 gap-5 mb-6 no-print">
                <div class="panel p-5 sm:p-6">
                    <div class="flex items-start gap-3 mb-5">
                        <div class="stat-icon bg-amber-50 text-amber-700">&uarr;</div>
                        <div><h2 class="font-extrabold text-slate-800 text-sm">Restore from SQL file</h2><p
                            class="text-xs text-slate-400 mt-1">Upload an existing SQL backup from your
                            computer.</p></div>
                    </div>

                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 mb-5 flex gap-3">
                        <span class="text-amber-700 text-lg">!</span>
                        <div>
                            <p class="text-xs font-extrabold text-amber-900">Important recovery warning</p>
                            <p class="text-[11px] leading-relaxed text-amber-800 mt-1">Restoring an SQL file can replace
                                existing database tables and data. Always create and download a separate backup before
                                proceeding.</p>
                        </div>
                    </div>

                    <form method="post" enctype="multipart/form-data" id="uploadRestoreForm">
                        <input type="hidden" name="action" value="restore_upload">
                        <input type="hidden" name="csrf_token" value="<?= hpm_backup_escape(csrf_token()) ?>">

                        <label for="sqlFile" id="dropZone"
                            class="drop-zone flex flex-col items-center justify-center text-center p-7 cursor-pointer">
                            <div
                                class="w-12 h-12 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center text-2xl mb-3">&uarr;</div>
                            <span class="text-sm font-extrabold text-slate-700">Choose an SQL backup file</span>
                            <span class="text-xs text-slate-400 mt-2">Click to browse or drag and drop</span>
                            <span class="text-[10px] text-slate-400 mt-3">SQL files only &middot; Maximum 25 MB</span>
                            <input type="file" name="sql_file" id="sqlFile" accept=".sql" required class="hidden">
                        </label>

                        <div id="selectedFile"
                            class="hidden mt-3 rounded-lg bg-slate-50 border border-slate-200 px-3 py-3">
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p id="selectedFileName" class="text-xs font-bold text-slate-700 break-all"></p>
                                    <p id="selectedFileSize" class="text-[10px] text-slate-400 mt-1"></p>
                                </div>
                                <span class="text-emerald-600 font-bold">&#10003;</span>
                            </div>
                        </div>

                        <button type="submit" id="restoreUploadButton" class="btn btn-primary w-full mt-5">&uarr; Upload
                            &amp; Restore Database</button>
                    </form>
                </div>

                <div class="panel p-5 sm:p-6">
                    <div class="flex items-start gap-3 mb-5">
                        <div class="stat-icon bg-blue-50 text-blue-700">&#9672;</div>
                        <div><h2 class="font-extrabold text-slate-800 text-sm">Recovery guidelines</h2><p
                            class="text-xs text-slate-400 mt-1">Recommended procedures for database
                            protection.</p></div>
                    </div>

                    <div class="space-y-4">
                        <div class="flex gap-3"><span
                            class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center text-xs font-extrabold shrink-0">1</span><div><p
                                class="text-xs font-extrabold text-slate-700">Create a backup</p><p
                                    class="text-[11px] text-slate-500 mt-1 leading-relaxed">Generate an SQL backup
                                    before making major database changes.</p></div></div>
                        <div class="flex gap-3"><span
                            class="w-7 h-7 rounded-lg bg-blue-50 text-blue-700 flex items-center justify-center text-xs font-extrabold shrink-0">2</span><div><p
                                class="text-xs font-extrabold text-slate-700">Download a separate copy</p><p
                                    class="text-[11px] text-slate-500 mt-1 leading-relaxed">Keep another copy outside
                                    the application server and backup directory.</p></div></div>
                        <div class="flex gap-3"><span
                            class="w-7 h-7 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center text-xs font-extrabold shrink-0">3</span><div><p
                                class="text-xs font-extrabold text-slate-700">Verify file integrity</p><p
                                    class="text-[11px] text-slate-500 mt-1 leading-relaxed">Check the SHA-256 checksum
                                    to identify unexpected file modifications.</p></div></div>
                        <div class="flex gap-3"><span
                            class="w-7 h-7 rounded-lg bg-violet-50 text-violet-700 flex items-center justify-center text-xs font-extrabold shrink-0">4</span><div><p
                                class="text-xs font-extrabold text-slate-700">Perform a controlled restore</p><p
                                    class="text-[11px] text-slate-500 mt-1 leading-relaxed">Test recovery using a
                                    separate test database before relying on a backup.</p></div></div>
                    </div>

                    <div class="mt-6 pt-5 border-t border-slate-100">
                        <div class="flex items-center justify-between gap-3"><span class="text-xs text-slate-500">Failed
                            backup history entries</span><strong
                                class="text-sm text-amber-700"><?= number_format($failedCount) ?></strong></div>
                        <div class="flex items-center justify-between gap-3 mt-3"><span
                            class="text-xs text-slate-500">Verified available backups</span><strong
                                class="text-sm text-emerald-700"><?= number_format($verifiedCount) ?></strong></div>
                    </div>
                </div>
            </section>

            <footer class="text-center text-[11px] text-slate-400 py-7">
                HPMRMS &middot; Hospital Patient and Medical Record Management System &middot; Database Backup &amp;
                Recovery
            </footer>
        </div>
    </main>

    <script>
        (function () {
            'use strict';

            const backupSearch = document.getElementById('backupSearch');
            const backupRows = document.querySelectorAll('.backup-row');
            const noSearchResults = document.getElementById('noSearchResults');

            if (backupSearch) {
                backupSearch.addEventListener('input', function () {
                    const query = this.value.trim().toLowerCase();
                    let visible = 0;

                    backupRows.forEach(function (row) {
                        const matches = (row.dataset.filename || '').includes(query);
                        row.classList.toggle('hidden', !matches);
                        if (matches) visible++;
                    });

                    if (noSearchResults) {
                        noSearchResults.classList.toggle('hidden', visible !== 0 || backupRows.length === 0);
                    }
                });
            }

            document.querySelectorAll('.copy-checksum-btn').forEach(function (button) {
                button.addEventListener('click', async function () {
                    const checksum = button.dataset.checksum || '';
                    if (!checksum) return;
                    try {
                        await navigator.clipboard.writeText(checksum);
                        const original = button.innerHTML;
                        button.textContent = 'Copied ✓';
                        setTimeout(function () { button.innerHTML = original; }, 1500);
                    } catch (e) {
                        window.prompt('Copy SHA-256 checksum:', checksum);
                    }
                });
            });

            const sqlFile = document.getElementById('sqlFile');
            const dropZone = document.getElementById('dropZone');
            const selectedFile = document.getElementById('selectedFile');
            const selectedFileName = document.getElementById('selectedFileName');
            const selectedFileSize = document.getElementById('selectedFileSize');
            const maxUploadBytes = 25 * 1024 * 1024;

            function formatFileSize(bytes) {
                return bytes >= 1024 * 1024
                    ? (bytes / (1024 * 1024)).toFixed(2) + ' MB'
                    : (bytes / 1024).toFixed(1) + ' KB';
            }

            function validateSelectedFile(file) {
                if (!file) return false;
                const ext = (file.name.split('.').pop() || '').toLowerCase();
                if (ext !== 'sql') {
                    alert('Only .sql files are allowed.');
                    sqlFile.value = '';
                    selectedFile?.classList.add('hidden');
                    return false;
                }
                if (file.size <= 0 || file.size > maxUploadBytes) {
                    alert('The SQL file must be between 1 byte and 25 MB.');
                    sqlFile.value = '';
                    selectedFile?.classList.add('hidden');
                    return false;
                }
                if (selectedFileName) selectedFileName.textContent = file.name;
                if (selectedFileSize) selectedFileSize.textContent = formatFileSize(file.size);
                selectedFile?.classList.remove('hidden');
                return true;
            }

            sqlFile?.addEventListener('change', function () {
                if (this.files[0]) validateSelectedFile(this.files[0]);
            });

            if (dropZone && sqlFile) {
                ['dragenter', 'dragover'].forEach(function (ev) {
                    dropZone.addEventListener(ev, function (e) { e.preventDefault(); dropZone.classList.add('dragover'); });
                });
                ['dragleave', 'drop'].forEach(function (ev) {
                    dropZone.addEventListener(ev, function (e) { e.preventDefault(); dropZone.classList.remove('dragover'); });
                });
                dropZone.addEventListener('drop', function (e) {
                    const files = e.dataTransfer?.files;
                    if (!files || !files.length) return;
                    try {
                        const transfer = new DataTransfer();
                        transfer.items.add(files[0]);
                        sqlFile.files = transfer.files;
                        validateSelectedFile(files[0]);
                    } catch (err) {
                        alert('Unable to process the dropped file. Please browse for it instead.');
                    }
                });
            }

            const uploadForm = document.getElementById('uploadRestoreForm');
            const restoreButton = document.getElementById('restoreUploadButton');

            uploadForm?.addEventListener('submit', function (event) {
                const file = sqlFile?.files?.[0];
                if (!validateSelectedFile(file)) {
                    event.preventDefault();
                    return;
                }
                if (!window.confirm('Are you sure you want to restore the database from this uploaded SQL file? Existing data may be overwritten.')) {
                    event.preventDefault();
                    return;
                }
                if (restoreButton) {
                    restoreButton.disabled = true;
                    restoreButton.textContent = 'Processing restore...';
                    restoreButton.classList.add('opacity-60', 'cursor-not-allowed');
                }
            });
        })();
    </script>
</body>

</html>