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

function hpm_treatment_next_version(PDO $pdo, int $treatmentId): int
{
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
    ?string $reason = null
): void {
    $nextVer = hpm_treatment_next_version($pdo, $treatmentId);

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
        (string) ($row['treatment_date'] ?? date('Y-m-d')),
        (string) ($row['diagnosis'] ?? ''),
        $reason,
        $userId,
    ]);
}

function hpm_treatment_versions_list(PDO $pdo, int $treatmentId): array
{
    $stmt = $pdo->prepare(
        'SELECT tv.*, u.username AS changed_by_username
         FROM treatment_versions tv
         LEFT JOIN users u ON u.id = tv.changed_by_user_id
         WHERE tv.treatment_id = ?
         ORDER BY tv.version_number DESC'
    );
    $stmt->execute([$treatmentId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}