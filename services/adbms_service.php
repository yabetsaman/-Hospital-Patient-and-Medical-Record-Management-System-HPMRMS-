<?php
require_once __DIR__ . '/../config/rbac.php';

function generate_mrn(PDO $pdo, int $year = null): string {
    $year = $year ?? (int)date('Y');
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT last_seq FROM mrn_sequences WHERE seq_year = :yr FOR UPDATE');
        $stmt->execute([':yr' => $year]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $ins = $pdo->prepare('INSERT INTO mrn_sequences (seq_year, last_seq) VALUES (:yr, 1)');
            $ins->execute([':yr' => $year]);
            $next = 1;
        } else {
            $next = (int)$row['last_seq'] + 1;
            $upd = $pdo->prepare('UPDATE mrn_sequences SET last_seq = :seq WHERE seq_year = :yr');
            $upd->execute([':seq' => $next, ':yr' => $year]);
        }

        $pdo->commit();
        return sprintf('BHU-%04d-%05d', $year, $next);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function verify_lab_result(PDO $pdo, int $orderId, int $verifierUserId): void {
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT result_id, entered_by, verified_by
             FROM lab_results
             WHERE order_id = :oid FOR UPDATE'
        );
        $stmt->execute([':oid' => $orderId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$res) {
            throw new RuntimeException('Lab result not found for order.');
        }
        if ((int)$res['entered_by'] === $verifierUserId) {
            throw new RuntimeException('Two-person rule violation: verifier cannot be the same user who entered the result.');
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
             SET status = "VERIFIED"
             WHERE order_id = :oid'
        );
        $updOrd->execute([':oid' => $orderId]);

        audit_log($pdo, 'VERIFY', 'lab_results', (string)$res['result_id'], null, [
            'order_id' => $orderId,
            'verified_by' => $verifierUserId,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function merge_patients_atomic(PDO $pdo, int $sourceId, int $targetId, int $mergedBy): void {
    if ($sourceId === $targetId) {
        throw new InvalidArgumentException('Cannot merge a patient record into itself.');
    }

    $pdo->beginTransaction();
    try {
        $tables = [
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

        foreach ($tables as $tbl) {
            $stmt = $pdo->prepare("UPDATE {$tbl} SET patient_id = :tgt WHERE patient_id = :src");
            $stmt->execute([':tgt' => $targetId, ':src' => $sourceId]);
        }

        $updSrc = $pdo->prepare(
            'UPDATE patients
             SET record_status = "MERGED", merged_into_patient_id = :tgt
             WHERE id = :src'
        );
        $updSrc->execute([':tgt' => $targetId, ':src' => $sourceId]);

        $insMerge = $pdo->prepare(
            'INSERT INTO patient_merges (source_patient_id, target_patient_id, merged_by)
             VALUES (:src, :tgt, :uid)'
        );
        $insMerge->execute([':src' => $sourceId, ':tgt' => $targetId, ':uid' => $mergedBy]);

        audit_log($pdo, 'MERGE', 'patients', (string)$sourceId, [
            'record_status' => 'ACTIVE',
        ], [
            'record_status' => 'MERGED',
            'merged_into_patient_id' => $targetId,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
