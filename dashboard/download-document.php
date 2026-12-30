<?php
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

$docRoles = ['ADMIN', 'STAFF', 'DOCTOR', 'NURSE', 'LAB', 'MRO'];
require_roles($docRoles, false);

$pdo = db();
$docId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($docId <= 0) {
    http_response_code(400);
    exit('Invalid document ID.');
}

$stmt = $pdo->prepare('SELECT * FROM patient_documents WHERE id = ? LIMIT 1');
$stmt->execute([$docId]);
$doc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    http_response_code(404);
    exit('Document not found.');
}

$baseDir = realpath(__DIR__ . '/../uploads/documents');
$storedName = basename((string) $doc['stored_filename']);
$fullPath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . $storedName) : false;

if (!$baseDir || !$fullPath || !str_starts_with($fullPath, $baseDir . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
    http_response_code(404);
    exit('Stored file is missing.');
}

$mime = (string) ($doc['mime_type'] ?? 'application/octet-stream');
$allowedMimes = ['application/pdf', 'image/jpeg', 'image/png'];
if (!in_array($mime, $allowedMimes, true)) {
    $mime = 'application/octet-stream';
}

$downloadName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string) ($doc['original_filename'] ?? 'document'));
$inline = isset($_GET['inline']) && $_GET['inline'] === '1' && in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true);

if (function_exists('audit_log')) {
    audit_log(
        $pdo,
        'DOCUMENT_DOWNLOAD',
        'patient_documents',
        (string) $docId,
        null,
        ['patient_id' => (int) $doc['patient_id'], 'file' => $downloadName]
    );
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $downloadName . '"');
header('Content-Length: ' . (string) filesize($fullPath));
readfile($fullPath);
exit;