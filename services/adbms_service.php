<?php

require_once __DIR__ . '/../config/rbac.php';

function hpm_tx_audit(
    PDO $pdo,
    string $action,
    string $table,
    string $recordId,
    ?array $oldValue,
    ?array $newValue
): void {
    if (function_exists('audit_log')) {
        audit_log($pdo, $action, $table, $recordId, $oldValue, $newValue);
    }
}

function generate_mrn(PDO $pdo, ?int $year = null): string
{
    $year = $year ?? (int) date('Y');
    if ($year < 1900 || $year > 2999) {
        throw new InvalidArgumentException('Invalid MRN sequence year.');
    }

    $startedTx = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        $stmt = $pdo->prepare(
            'SELECT last_seq
             FROM mrn_sequences
             WHERE seq_year = :yr
             FOR UPDATE'
        );
        $stmt->execute([':yr' => $year]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $ins = $pdo->prepare(
                'INSERT INTO mrn_sequences (seq_year, last_seq)
                 VALUES (:yr, 1)
                 ON DUPLICATE KEY UPDATE last_seq = last_seq + 1'
            );
            $ins->execute([':yr' => $year]);

            $read = $pdo->prepare(
                'SELECT last_seq
                 FROM mrn_sequences
                 WHERE seq_year = :yr'
            );
            $read->execute([':yr' => $year]);
            $next = (int) $read->fetchColumn();
        } else {
            $next = (int) $row['last_seq'] + 1;
            $upd = $pdo->prepare(
                'UPDATE mrn_sequences
                 SET last_seq = :seq
                 WHERE seq_year = :yr'
            );
            $upd->execute([':seq' => $next, ':yr' => $year]);
        }

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return sprintf('BHU-%04d-%05d', $year, $next);
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function verify_lab_result(PDO $pdo, int $orderId, int $verifierUserId): void
{
    if ($orderId <= 0 || $verifierUserId <= 0) {
        throw new InvalidArgumentException('Invalid order or verifier user ID.');
    }

    $startedTx = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        $stmt = $pdo->prepare(
            'SELECT result_id, entered_by, verified_by
             FROM lab_results
             WHERE order_id = :oid
             FOR UPDATE'
        );
        $stmt->execute([':oid' => $orderId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$res) {
            throw new RuntimeException('Lab result not found for order.');
        }

        if ((int) $res['entered_by'] === $verifierUserId) {
            throw new RuntimeException(
                'Two-person rule violation: verifier cannot be the same user who entered the result.'
            );
        }

        if (!empty($res['verified_by'])) {
            throw new RuntimeException('Lab result is already verified.');
        }

        $updRes = $pdo->prepare(
            'UPDATE lab_results
             SET verified_by = :vid, verified_at = NOW()
             WHERE order_id = :oid'
        );
        $updRes->execute([':vid' => $verifierUserId, ':oid' => $orderId]);

        $updOrd = $pdo->prepare(
            'UPDATE lab_orders
             SET status = :status
             WHERE order_id = :oid'
        );
        $updOrd->execute([':status' => 'VERIFIED', ':oid' => $orderId]);

        hpm_tx_audit($pdo, 'VERIFY', 'lab_results', (string) $res['result_id'], null, [
            'order_id' => $orderId,
            'verified_by' => $verifierUserId,
        ]);

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function merge_patients_atomic(PDO $pdo, int $sourceId, int $targetId, int $mergedBy): void
{
    if ($sourceId <= 0 || $targetId <= 0 || $mergedBy <= 0) {
        throw new InvalidArgumentException('Invalid patient or user IDs.');
    }

    if ($sourceId === $targetId) {
        throw new InvalidArgumentException('Cannot merge a patient record into itself.');
    }

    $allowedTables = [
        'appointments',
        'treatments',
        'admissions',
        'vital_signs',
        'patient_allergies',
        'clinical_notes',
        'diagnoses',
        'lab_orders',
        'record_amendments',
    ];

    $startedTx = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        // Lock both patient records in deterministic order to avoid deadlocks.
        $firstId = min($sourceId, $targetId);
        $secondId = max($sourceId, $targetId);
        $lockStmt = $pdo->prepare(
            'SELECT id, record_status
             FROM patients
             WHERE id IN (:a, :b)
             ORDER BY id ASC
             FOR UPDATE'
        );
        $lockStmt->execute([':a' => $firstId, ':b' => $secondId]);
        $lockedRows = $lockStmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($lockedRows) < 2) {
            throw new RuntimeException('Source or target patient record not found.');
        }

        foreach ($allowedTables as $tbl) {
            if (!in_array($tbl, $allowedTables, true)) {
                continue;
            }
            $stmt = $pdo->prepare("UPDATE `{$tbl}` SET patient_id = :tgt WHERE patient_id = :src");
            $stmt->execute([':tgt' => $targetId, ':src' => $sourceId]);
        }

        $updSrc = $pdo->prepare(
            'UPDATE patients
             SET record_status = :status, merged_into_patient_id = :tgt
             WHERE id = :src'
        );
        $updSrc->execute([
            ':status' => 'MERGED',
            ':tgt' => $targetId,
            ':src' => $sourceId,
        ]);

        $insMerge = $pdo->prepare(
            'INSERT INTO patient_merges (source_patient_id, target_patient_id, merged_by)
             VALUES (:src, :tgt, :uid)'
        );
        $insMerge->execute([
            ':src' => $sourceId,
            ':tgt' => $targetId,
            ':uid' => $mergedBy,
        ]);

        hpm_tx_audit(
            $pdo,
            'MERGE',
            'patients',
            (string) $sourceId,
            ['record_status' => 'ACTIVE'],
            ['record_status' => 'MERGED', 'merged_into_patient_id' => $targetId]
        );

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}