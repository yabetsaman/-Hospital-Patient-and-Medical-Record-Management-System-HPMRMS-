<?php
require_once __DIR__ . '/../../config/rbac.php';
require_once __DIR__ . '/../../database.php';

header('Content-Type: application/json; charset=utf-8');

if (!function_exists('current_user') || !current_user()) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}

require_any_role([ROLE_ADMIN, ROLE_STAFF, ROLE_DOCTOR, 'RECEPTIONIST', 'NURSE']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

try {
    verify_csrf_or_die();
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['error' => 'bad_csrf']);
    exit;
}

$id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
$newStatus = strtoupper(trim((string) ($_POST['status'] ?? '')));
$reason = trim((string) ($_POST['cancellation_reason'] ?? ''));

$allowedStatuses = [
    'SCHEDULED',
    'CHECKED_IN',
    'IN_CONSULTATION',
    'COMPLETED',
    'CANCELLED',
    'NO_SHOW',
];

if ($id <= 0 || !in_array($newStatus, $allowedStatuses, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'bad_request']);
    exit;
}

if ($newStatus === 'CANCELLED' && $reason === '') {
    http_response_code(422);
    echo json_encode(['error' => 'cancellation_reason_required']);
    exit;
}

$row = appointments_get($id);
if (!$row) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    exit;
}

$user = current_user();
$userId = (int) ($user['id'] ?? 0);
$isDoctor = has_role(ROLE_DOCTOR);
$doctorId = $isDoctor ? (int) ($user['linked_doctor_id'] ?? 0) : 0;

if ($isDoctor) {
    if (!$doctorId || (int) $row['doctor_id'] !== $doctorId) {
        http_response_code(403);
        echo json_encode(['error' => 'forbidden']);
        exit;
    }
}

$currentStatus = strtoupper((string) ($row['status'] ?? 'SCHEDULED'));

// Valid SRS workflow transitions (FR-022)
$transitions = [
    'SCHEDULED' => ['CHECKED_IN', 'IN_CONSULTATION', 'COMPLETED', 'CANCELLED', 'NO_SHOW'],
    'CHECKED_IN' => ['IN_CONSULTATION', 'COMPLETED', 'CANCELLED'],
    'IN_CONSULTATION' => ['COMPLETED', 'CANCELLED'],
    'COMPLETED' => [],
    'CANCELLED' => [],
    'NO_SHOW' => ['SCHEDULED', 'CANCELLED'],
];

if ($currentStatus !== $newStatus && !in_array($newStatus, $transitions[$currentStatus] ?? [], true)) {
    http_response_code(409);
    echo json_encode([
        'error' => 'invalid_transition',
        'from' => $currentStatus,
        'to' => $newStatus,
    ]);
    exit;
}

$pdo = $GLOBALS['pdo'] ?? (function_exists('db') ? db() : null);
if (!($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['error' => 'db_unavailable']);
    exit;
}

try {
    $pdo->beginTransaction();

    $cancellationReason = $newStatus === 'CANCELLED' ? $reason : ($row['cancellation_reason'] ?? null);
    $cancelledBy = $newStatus === 'CANCELLED' ? $userId : ($row['cancelled_by'] ?? null);
    $cancelledAt = $newStatus === 'CANCELLED' ? date('Y-m-d H:i:s') : ($row['cancelled_at'] ?? null);

    // Direct PDO update so cancellation columns are guaranteed to persist even if
    // appointments_update() in database.php has not been updated yet.
    $upd = $pdo->prepare(
        'UPDATE appointments
         SET status = :status,
             cancellation_reason = :cancellation_reason,
             cancelled_by = :cancelled_by,
             cancelled_at = :cancelled_at
         WHERE id = :id'
    );
    $upd->execute([
        ':status' => $newStatus,
        ':cancellation_reason' => $cancellationReason,
        ':cancelled_by' => $cancelledBy,
        ':cancelled_at' => $cancelledAt,
        ':id' => $id,
    ]);

    // Auto-create linked outpatient visit on CHECKED_IN if none exists (FR-023)
    if ($newStatus === 'CHECKED_IN') {
        $checkStmt = $pdo->prepare('SELECT id FROM visits WHERE appointment_id = :appt_id LIMIT 1');
        $checkStmt->execute([':appt_id' => $id]);
        if (!$checkStmt->fetchColumn()) {
            $insVisit = $pdo->prepare(
                'INSERT INTO visits (patient_id, appointment_id, doctor_id, visit_type, visit_status, check_in_time)
                 VALUES (:patient_id, :appointment_id, :doctor_id, :visit_type, :visit_status, NOW())'
            );
            $insVisit->execute([
                ':patient_id' => (int) $row['patient_id'],
                ':appointment_id' => $id,
                ':doctor_id' => (int) $row['doctor_id'],
                ':visit_type' => 'OUTPATIENT',
                ':visit_status' => 'OPEN',
            ]);
        }
    }

    if (function_exists('audit_log')) {
        audit_log(
            $pdo,
            'APPOINTMENT_STATUS',
            'appointments',
            (string) $id,
            ['status' => $currentStatus],
            [
                'status' => $newStatus,
                'cancellation_reason' => $newStatus === 'CANCELLED' ? $reason : null,
            ]
        );
    }

    $pdo->commit();
    echo json_encode(['ok' => true, 'status' => $newStatus]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
}