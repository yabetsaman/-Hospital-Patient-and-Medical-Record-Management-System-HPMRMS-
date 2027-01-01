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

    if (function_exists('db')) {
        $d = db();
        if ($d instanceof PDO) {
            return $d;
        }
    }

    if (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER')) {
        $pass = defined('DB_PASS') ? (string) DB_PASS : '';
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            (string) DB_USER,
            $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
            ]
        );
        $GLOBALS['pdo'] = $pdo;
        return $pdo;
    }

    return null;
}

function hpm_versioning_table_exists(PDO $pdo, string $tableName): bool
{
    static $cache = [];

    $key = spl_object_id($pdo) . ':' . $tableName;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $stmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :tbl'
    );
    $stmt->execute([':tbl' => $tableName]);
    $exists = (int) $stmt->fetchColumn() > 0;

    $cache[$key] = $exists;
    return $exists;
}

function hpm_ensure_treatment_versions_table(PDO $pdo): void
{
    static $ensured = [];
    $key = spl_object_id($pdo);
    if (!empty($ensured[$key])) {
        return;
    }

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

    $ensured[$key] = true;
}

function hpm_ensure_treatment_amendments_table(PDO $pdo): void
{
    static $ensured = [];
    $key = spl_object_id($pdo);
    if (!empty($ensured[$key])) {
        return;
    }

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

    $ensured[$key] = true;
}

function hpm_treatment_next_version(PDO $pdo, int $treatmentId): int
{
    hpm_ensure_treatment_versions_table($pdo);

    $sql = 'SELECT COALESCE(MAX(version_number), 0) + 1 FROM treatment_versions WHERE treatment_id = ?';
    if ($pdo->inTransaction()) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$treatmentId]);
    return max(1, (int) $stmt->fetchColumn());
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
    if ($treatmentId <= 0) {
        throw new InvalidArgumentException('Invalid treatment ID.');
    }

    $nextVer = hpm_treatment_next_version($pdo, $treatmentId);
    $cleanReason = trim((string) ($reason ?? ''));
    if ($cleanReason === '') {
        $cleanReason = 'Treatment record update';
    } elseif (mb_strlen($cleanReason) > 500) {
        $cleanReason = mb_substr($cleanReason, 0, 500);
    }

    $treatmentDate = !empty($row['treatment_date'])
        ? (string) $row['treatment_date']
        : date('Y-m-d');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $treatmentDate)) {
        $treatmentDate = date('Y-m-d');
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
        $treatmentDate,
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

function hpm_encode_snapshot(array $row): ?string
{
    try {
        return json_encode(
            $row,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    } catch (Throwable $e) {
        $fallback = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return $fallback !== false ? $fallback : null;
    }
}

function hpm_record_treatment_amendment(
    PDO $pdo,
    int $treatmentId,
    array $oldRow,
    array $newRow,
    string $reason,
    ?int $userId = null
): int {
    if ($treatmentId <= 0) {
        throw new InvalidArgumentException('Invalid treatment ID.');
    }

    hpm_ensure_treatment_amendments_table($pdo);

    $sql = 'SELECT COALESCE(MAX(version_no), 0) + 1 FROM treatment_amendments WHERE treatment_id = ?';
    if ($pdo->inTransaction()) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$treatmentId]);
    $versionNo = max(1, (int) $stmt->fetchColumn());

    $cleanReason = trim($reason);
    if ($cleanReason === '') {
        $cleanReason = 'Clinical amendment';
    } elseif (mb_strlen($cleanReason) > 500) {
        $cleanReason = mb_substr($cleanReason, 0, 500);
    }

    $oldJson = hpm_encode_snapshot($oldRow);
    $newJson = hpm_encode_snapshot($newRow);

    $ins = $pdo->prepare(
        'INSERT INTO treatment_amendments
            (treatment_id, version_no, amendment_reason, old_snapshot, new_snapshot, amended_by)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([
        $treatmentId,
        $versionNo,
        $cleanReason,
        $oldJson,
        $newJson,
        $userId,
    ]);

    return $versionNo;
}

function hpm_get_treatment_amendments(PDO $pdo, int $treatmentId): array
{
    hpm_ensure_treatment_amendments_table($pdo);

    if (hpm_versioning_table_exists($pdo, 'users')) {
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

    if (hpm_versioning_table_exists($pdo, 'users')) {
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