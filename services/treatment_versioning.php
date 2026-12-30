<?php
declare(strict_types=1);

function hpm_versioning_pdo(): ?PDO
{
    if (function_exists('hpm_db_pdo')) {
        $pdo = hpm_db_pdo();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }

    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        return $GLOBALS['pdo'];
    }

    if (function_exists('db') && ($d = db()) instanceof PDO) {
        return $d;
    }

    if (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER')) {
        $pass = defined('DB_PASS') ? DB_PASS : '';
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
        $GLOBALS['pdo'] = $pdo;
        return $pdo;
    }

    return null;
}

function hpm_ensure_treatment_versions_table(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS treatment_versions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            treatment_id INT NOT NULL,
            version_number INT NOT NULL DEFAULT 1,
            patient_id INT NOT NULL DEFAULT 0,
            doctor_id INT NULL,
            appointment_id INT NULL,
            treatment_date DATE NULL,
            diagnosis TEXT NULL,
            change_reason VARCHAR(500) NULL,
            changed_by_user_id INT NULL,
            changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_treatment_id (treatment_id),
            INDEX idx_version_number (treatment_id, version_number)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

function hpm_ensure_treatment_amendments_table(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS treatment_amendments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            treatment_id INT NOT NULL,
            version_no INT NOT NULL DEFAULT 1,
            amendment_reason VARCHAR(500) NOT NULL,
            old_snapshot LONGTEXT NULL,
            new_snapshot LONGTEXT NULL,
            amended_by INT NULL,
            amended_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_amend_treatment (treatment_id, version_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

function hpm_treatment_next_version(PDO $pdo, int $treatmentId): int
{
    hpm_ensure_treatment_versions_table($pdo);

    $stmt = $pdo->prepare(
        'SELECT COALESCE(MAX(version_number), 0) + 1 FROM treatment_versions WHERE treatment_id = ?'
    );
    $stmt->execute([$treatmentId]);
    return (int) $stmt->fetchColumn();
}

function hpm_treatment_snapshot_version(
    PDO $pdo,
    int $treatmentId,
    array $row,
    ?int $userId = null,
    ?string $reason = null,
    ?array $oldRow = null,
    bool $writeAudit = false
): int {
    $nextVer = hpm_treatment_next_version($pdo, $treatmentId);
    $cleanReason = trim((string) ($reason ?? ''));
    if ($cleanReason === '') {
        $cleanReason = 'Treatment record update';
    }

    $stmt = $pdo->prepare(
        'INSERT INTO treatment_versions (
            treatment_id, version_number, patient_id, doctor_id, appointment_id,
            treatment_date, diagnosis, change_reason, changed_by_user_id
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $stmt->execute([
        $treatmentId,
        $nextVer,
        (int) ($row['patient_id'] ?? 0),
        isset($row['doctor_id']) && $row['doctor_id'] !== '' ? (int) $row['doctor_id'] : null,
        isset($row['appointment_id']) && $row['appointment_id'] !== '' ? (int) $row['appointment_id'] : null,
        !empty($row['treatment_date']) ? (string) $row['treatment_date'] : date('Y-m-d'),
        (string) ($row['diagnosis'] ?? ''),
        $cleanReason,
        $userId,
    ]);

    if ($writeAudit && function_exists('audit_log')) {
        audit_log(
            $pdo,
            'TREATMENT_VERSION_SNAPSHOT',
            'treatment_versions',
            (string) $treatmentId,
            $oldRow,
            [
                'version_number' => $nextVer,
                'change_reason' => $cleanReason,
                'diagnosis' => (string) ($row['diagnosis'] ?? ''),
            ]
        );
    }

    return $nextVer;
}

function hpm_record_treatment_amendment(
    PDO $pdo,
    int $treatmentId,
    array $oldRow,
    array $newRow,
    string $reason,
    ?int $userId = null
): int {
    hpm_ensure_treatment_amendments_table($pdo);

    $stmt = $pdo->prepare(
        'SELECT COALESCE(MAX(version_no), 0) + 1 FROM treatment_amendments WHERE treatment_id = ?'
    );
    $stmt->execute([$treatmentId]);
    $versionNo = (int) $stmt->fetchColumn();

    $oldJson = json_encode($oldRow, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $newJson = json_encode($newRow, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $ins = $pdo->prepare(
        'INSERT INTO treatment_amendments
            (treatment_id, version_no, amendment_reason, old_snapshot, new_snapshot, amended_by)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([
        $treatmentId,
        $versionNo,
        trim($reason),
        $oldJson !== false ? $oldJson : null,
        $newJson !== false ? $newJson : null,
        $userId,
    ]);

    return $versionNo;
}

function hpm_get_treatment_amendments(PDO $pdo, int $treatmentId): array
{
    hpm_ensure_treatment_amendments_table($pdo);

    $hasUsers = (bool) $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
    if ($hasUsers) {
        $stmt = $pdo->prepare(
            'SELECT ta.*, u.username AS amended_by_name, u.role AS amended_by_role
             FROM treatment_amendments ta
             LEFT JOIN users u ON u.id = ta.amended_by
             WHERE ta.treatment_id = ?
             ORDER BY ta.version_no DESC, ta.id DESC'
        );
    } else {
        $stmt = $pdo->prepare(
            'SELECT ta.*, NULL AS amended_by_name, NULL AS amended_by_role
             FROM treatment_amendments ta
             WHERE ta.treatment_id = ?
             ORDER BY ta.version_no DESC, ta.id DESC'
        );
    }
    $stmt->execute([$treatmentId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function hpm_treatment_versions_list(PDO $pdo, int $treatmentId): array
{
    hpm_ensure_treatment_versions_table($pdo);

    $hasUsers = (bool) $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
    if ($hasUsers) {
        $stmt = $pdo->prepare(
            'SELECT tv.*, u.username AS changed_by_username, u.role AS changed_by_role
             FROM treatment_versions tv
             LEFT JOIN users u ON u.id = tv.changed_by_user_id
             WHERE tv.treatment_id = ?
             ORDER BY tv.version_number DESC, tv.id DESC'
        );
    } else {
        $stmt = $pdo->prepare(
            'SELECT tv.*, NULL AS changed_by_username, NULL AS changed_by_role
             FROM treatment_versions tv
             WHERE tv.treatment_id = ?
             ORDER BY tv.version_number DESC, tv.id DESC'
        );
    }
    $stmt->execute([$treatmentId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function hpm_treatment_timeline(PDO $pdo, int $treatmentId): array
{
    $rows = hpm_treatment_versions_list($pdo, $treatmentId);
    $timeline = [];

    foreach ($rows as $r) {
        $timeline[] = [
            'version' => 'v' . (int) ($r['version_number'] ?? 1),
            'who' => (string) ($r['changed_by_username'] ?? ('User #' . ($r['changed_by_user_id'] ?? 'N/A'))),
            'role' => (string) ($r['changed_by_role'] ?? ''),
            'when' => (string) ($r['changed_at'] ?? ''),
            'reason' => (string) ($r['change_reason'] ?? 'Clinical amendment'),
            'diagnosis' => (string) ($r['diagnosis'] ?? ''),
            'treatment_date' => (string) ($r['treatment_date'] ?? ''),
        ];
    }

    return $timeline;
}