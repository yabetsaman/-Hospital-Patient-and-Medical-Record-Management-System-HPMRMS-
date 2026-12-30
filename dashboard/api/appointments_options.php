<?php
require_once __DIR__ . '/../../config/rbac.php';
require_once __DIR__ . '/../../database.php';

header('Content-Type: application/json; charset=utf-8');

if (!function_exists('current_user') || !current_user()) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}

require_any_role([ROLE_ADMIN, ROLE_STAFF, ROLE_DOCTOR, 'RECEPTIONIST', 'NURSE', 'MRO']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$patientId = isset($_GET['patient_id']) ? (int) $_GET['patient_id'] : 0;
if ($patientId <= 0) {
    echo json_encode([]);
    exit;
}

$statusFilter = strtoupper(trim((string) ($_GET['status'] ?? '')));
$dateFilter = trim((string) ($_GET['date'] ?? ''));
if ($dateFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_date']);
    exit;
}

$user = current_user();
$isDoctor = has_role(ROLE_DOCTOR);
$doctorId = $isDoctor ? (int) ($user['linked_doctor_id'] ?? 0) : 0;

if ($isDoctor && $doctorId <= 0) {
    http_response_code(403);
    echo json_encode(['error' => 'doctor_not_linked']);
    exit;
}

$pdo = $GLOBALS['pdo'] ?? (function_exists('db') ? db() : null);
if (!($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['error' => 'db_unavailable']);
    exit;
}

try {
    // Check patient lifecycle status (FR-012)
    $pStmt = $pdo->prepare('SELECT id, record_status FROM patients WHERE id = :pid LIMIT 1');
    $pStmt->execute([':pid' => $patientId]);
    $patient = $pStmt->fetch(PDO::FETCH_ASSOC);
    if (!$patient) {
        http_response_code(404);
        echo json_encode(['error' => 'patient_not_found']);
        exit;
    }

    $recordStatus = strtoupper((string) ($patient['record_status'] ?? 'ACTIVE'));
    $bookingBlocked = in_array($recordStatus, ['MERGED', 'DECEASED', 'ARCHIVED'], true);

    if ($isDoctor && $doctorId > 0 && function_exists('appointments_options_for_patient_and_doctor')) {
        $rows = appointments_options_for_patient_and_doctor($patientId, $doctorId, 200);
    } elseif (function_exists('appointments_options_for_patient')) {
        $rows = appointments_options_for_patient($patientId, 200);
    } else {
        $sql = 'SELECT id, patient_id, doctor_id, appointment_date, status
                FROM appointments
                WHERE patient_id = :pid';
        $params = [':pid' => $patientId];
        if ($isDoctor && $doctorId > 0) {
            $sql .= ' AND doctor_id = :did';
            $params[':did'] = $doctorId;
        }
        $sql .= ' ORDER BY appointment_date DESC LIMIT 200';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    $out = [];
    foreach ($rows as $r) {
        $rowStatus = strtoupper((string) ($r['status'] ?? 'SCHEDULED'));
        $rowDate = (string) ($r['appointment_date'] ?? '');

        if ($statusFilter !== '' && $rowStatus !== $statusFilter) {
            continue;
        }
        if ($dateFilter !== '' && !str_starts_with($rowDate, $dateFilter)) {
            continue;
        }

        $out[] = [
            'id' => (int) $r['id'],
            'appointment_date' => $rowDate,
            'status' => $rowStatus,
            'patient_id' => isset($r['patient_id']) ? (int) $r['patient_id'] : $patientId,
            'doctor_id' => isset($r['doctor_id']) ? (int) $r['doctor_id'] : null,
            'booking_blocked' => $bookingBlocked,
            'patient_record_status' => $recordStatus,
        ];
    }

    echo json_encode($out);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
}