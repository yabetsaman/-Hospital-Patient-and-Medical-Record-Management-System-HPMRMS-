<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

/*
 * HPMRMS - Secure Patient Document Delivery
 * Supports PDF, JPEG and PNG files.
 */

$docRoles = ['ADMIN', 'STAFF', 'DOCTOR', 'NURSE', 'LAB', 'MRO'];
require_roles($docRoles, false);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Method not allowed.');
}

$docId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$docId || $docId <= 0) {
    http_response_code(400);
    exit('Invalid document ID.');
}

try {
    $pdo = db();

    $stmt = $pdo->prepare(
        'SELECT id, patient_id, stored_filename, original_filename, mime_type
         FROM patient_documents
         WHERE id = ?
         LIMIT 1'
    );
    $stmt->execute([$docId]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) {
        http_response_code(404);
        exit('Document not found.');
    }

    $baseDir = realpath(__DIR__ . '/../uploads/documents');
    if ($baseDir === false || !is_dir($baseDir)) {
        http_response_code(404);
        exit('Document storage is unavailable.');
    }

    $storedName = (string) ($doc['stored_filename'] ?? '');
    if (
        $storedName === '' ||
        $storedName !== basename($storedName) ||
        str_contains($storedName, '/') ||
        str_contains($storedName, '\\')
    ) {
        http_response_code(404);
        exit('Invalid stored document.');
    }

    $fullPath = realpath($baseDir . DIRECTORY_SEPARATOR . $storedName);
    $basePrefix = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

    $pathIsInside = $fullPath !== false
        && (
            DIRECTORY_SEPARATOR === '\\'
                ? strncasecmp($fullPath, $basePrefix, strlen($basePrefix)) === 0
                : str_starts_with($fullPath, $basePrefix)
        );

    if (!$pathIsInside || !is_file($fullPath) || !is_readable($fullPath)) {
        http_response_code(404);
        exit('Stored document is missing or unavailable.');
    }

    if (!class_exists('finfo')) {
        http_response_code(500);
        exit('File validation is unavailable.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $actualMime = $finfo->file($fullPath);

    $allowedMimes = [
        'application/pdf',
        'image/jpeg',
        'image/png',
    ];

    if (!is_string($actualMime) || !in_array($actualMime, $allowedMimes, true)) {
        http_response_code(415);
        exit('Unsupported or invalid document type.');
    }

    $fileHandle = fopen($fullPath, 'rb');
    if ($fileHandle === false) {
        http_response_code(404);
        exit('Unable to open document.');
    }

    $fileSize = filesize($fullPath);
    if ($fileSize === false) {
        fclose($fileHandle);
        http_response_code(500);
        exit('Unable to determine document size.');
    }

    $originalName = basename(str_replace('\\', '/', (string) ($doc['original_filename'] ?? 'document')));
    $safeName = preg_replace('/[\x00-\x1F\x7F"\\\\\/]/u', '_', $originalName);
    if (!is_string($safeName) || trim($safeName) === '') {
        $safeName = 'document';
    }

    $asciiName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $safeName);
    if (!is_string($asciiName) || trim($asciiName, '._-') === '') {
        $asciiName = 'document';
    }

    $inline = isset($_GET['inline']) && $_GET['inline'] === '1';

    if (function_exists('audit_log')) {
        try {
            audit_log(
                $pdo,
                'DOCUMENT_DOWNLOAD',
                'patient_documents',
                (string) $docId,
                null,
                [
                    'patient_id' => (int) $doc['patient_id'],
                    'filename' => $safeName,
                    'mime_type' => $actualMime,
                    'delivery' => $inline ? 'inline' : 'attachment',
                ]
            );
        } catch (Throwable $auditError) {
            error_log('HPMRMS document download audit failed: ' . $auditError->getMessage());
        }
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $disposition = $inline ? 'inline' : 'attachment';

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: no-referrer');
    header('X-Permitted-Cross-Domain-Policies: none');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Content-Type: ' . $actualMime);
    header(
        'Content-Disposition: ' . $disposition .
            '; filename="' . $asciiName . '"' .
            "; filename*=UTF-8''" . rawurlencode($safeName)
    );
    header('Content-Length: ' . (string) $fileSize);

    fpassthru($fileHandle);
    fclose($fileHandle);
    exit;
} catch (PDOException $e) {
    error_log('HPMRMS document database error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to retrieve the document.');
} catch (Throwable $e) {
    error_log('HPMRMS document delivery error: ' . $e->getMessage());
    http_response_code(500);
    exit('An unexpected error occurred.');
}