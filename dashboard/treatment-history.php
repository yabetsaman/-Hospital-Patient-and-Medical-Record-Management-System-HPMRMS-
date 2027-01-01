<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/rbac.php';
require_roles(['ADMIN', 'DOCTOR', 'NURSE', 'MRO'], false);
require_once __DIR__ . '/../database.php';
require_once __DIR__ . '/../config/treatment_versioning.php';
require_once __DIR__ . '/../services/treatment_versioning.php';

$pdo = db();
$user = function_exists('current_user') ? (current_user() ?: []) : [];
$userId = isset($user['id']) ? (int) $user['id'] : null;
$isDoctor = has_role('DOCTOR');
$doctorId = $isDoctor ? (int) ($user['linked_doctor_id'] ?? 0) : null;
$canAmend = has_role('ADMIN') || ($isDoctor && $doctorId > 0);

$treatmentId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$treatment = null;
$accessDenied = false;

if ($treatmentId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM treatments WHERE id = ? LIMIT 1');
    $stmt->execute([$treatmentId]);
    $treatment = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($treatment && $isDoctor && (int) ($treatment['doctor_id'] ?? 0) !== $doctorId) {
        $accessDenied = true;
        $treatment = null;
    }
}

$error = '';
$success = '';

$formatSnapshot = static function ($snap): string {
    if (is_array($snap)) {
        $encoded = json_encode($snap, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $encoded !== false ? $encoded : '';
    }
    return (string) ($snap ?? '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_amendment') {
    verify_csrf_or_die();

    if (!$canAmend) {
        http_response_code(403);
        exit('Forbidden');
    }

    $tid = (int) ($_POST['treatment_id'] ?? 0);
    $reason = trim((string) ($_POST['amendment_reason'] ?? ''));

    $stmt = $pdo->prepare('SELECT * FROM treatments WHERE id = ? LIMIT 1');
    $stmt->execute([$tid]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$current) {
        $error = 'Treatment record not found.';
    } elseif ($isDoctor && (int) ($current['doctor_id'] ?? 0) !== $doctorId) {
        http_response_code(403);
        exit('Forbidden: You can only amend your own treatments.');
    } elseif ($reason === '') {
        $error = 'Please enter an amendment reason.';
    } else {
        $updated = $current;
        $changed = false;

        if (array_key_exists('notes', $current) && isset($_POST['notes'])) {
            $newNotes = trim((string) $_POST['notes']);
            if ($newNotes !== (string) ($current['notes'] ?? '')) {
                $updated['notes'] = $newNotes;
                $changed = true;
            }
        }

        if (array_key_exists('diagnosis', $current) && isset($_POST['diagnosis'])) {
            $newDiag = trim((string) $_POST['diagnosis']);
            if ($newDiag !== (string) ($current['diagnosis'] ?? '')) {
                $updated['diagnosis'] = $newDiag;
                $changed = true;
            }
        }

        $startedTx = false;
        try {
            if ($pdo instanceof PDO && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }

            if ($changed) {
                $setParts = [];
                $params = [];

                if (array_key_exists('notes', $updated) && array_key_exists('notes', $current)) {
                    $setParts[] = 'notes = ?';
                    $params[] = $updated['notes'];
                }

                if (array_key_exists('diagnosis', $updated) && array_key_exists('diagnosis', $current)) {
                    $setParts[] = 'diagnosis = ?';
                    $params[] = $updated['diagnosis'];
                }

                if ($setParts) {
                    $params[] = $tid;
                    $pdo->prepare(
                        'UPDATE treatments SET ' . implode(', ', $setParts) . ' WHERE id = ?'
                    )->execute($params);
                }
            }

            if (function_exists('hpm_treatment_snapshot_version')) {
                hpm_treatment_snapshot_version(
                    $pdo,
                    $tid,
                    $updated,
                    $userId,
                    'Amendment: ' . $reason
                );
            }

            hpm_record_treatment_amendment(
                $pdo,
                $tid,
                $current,
                $updated,
                $reason,
                $userId
            );

            if ($startedTx && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->commit();
            }

            if (function_exists('audit_log')) {
                audit_log(
                    $pdo,
                    'TREATMENT_AMENDMENT',
                    'treatments',
                    (string) $tid,
                    $current,
                    $updated
                );
            }

            $success = 'Amendment recorded in timeline and version snapshot saved.';
            $treatmentId = $tid;
            $treatment = $updated;
        } catch (Throwable $e) {
            if ($startedTx && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to save amendment. Please try again.';
        }
    }
}

$amendments = $treatment
    ? hpm_get_treatment_amendments($pdo, (int) $treatment['id'])
    : [];

$h = static function ($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};

$diagnosis = (string) ($treatment['diagnosis'] ?? '');
$notes = (string) ($treatment['notes'] ?? '');

$versionCount = count($amendments);
$roleLabel = function_exists('current_role')
    ? (string) current_role()
    : (string) ($user['role'] ?? 'UNKNOWN');
$csrfToken = function_exists('csrf_token') ? (string) csrf_token() : '';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f766e">
    <title>Treatment History &amp; Amendments | HPMRMS</title>

    <script src="https://cdn.tailwindcss.com"></script>

    <style>
        :root {
            color-scheme: light;
        }

        body {
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            background: #f4f7fb;
        }

        .hero {
            background: linear-gradient(120deg, #0f766e 0%, #0e7490 55%, #164e63 100%);
        }

        .panel {
            background: #fff;
            border: 1px solid #e5eaf1;
            border-radius: 18px;
            box-shadow: 0 5px 20px rgba(15, 23, 42, .035);
            transition: transform .22s cubic-bezier(.22, 1, .36, 1),
                box-shadow .22s cubic-bezier(.22, 1, .36, 1),
                border-color .22s ease;
        }

        .panel:hover,
        .panel:focus-within {
            transform: translate3d(0, -3px, 0);
            box-shadow: 0 16px 32px rgba(15, 23, 42, .08);
            border-color: #cbd5e1;
        }

        .field {
            width: 100%;
            border: 1px solid #dbe3ec;
            border-radius: 10px;
            padding: 11px 13px;
            background: #fff;
            color: #1e293b;
            font-size: 14px;
            transition: border-color .2s, box-shadow .2s;
        }

        .field:focus {
            outline: none;
            border-color: #0d9488;
            box-shadow: 0 0 0 3px rgba(13, 148, 136, .12);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border-radius: 10px;
            padding: 10px 16px;
            font-size: 13px;
            font-weight: 650;
            transition: all .2s;
            cursor: pointer;
        }

        .btn:active {
            transform: scale(0.98);
        }

        .btn-primary {
            color: #fff;
            background: #0f766e;
        }

        .btn-primary:hover {
            background: #115e59;
            transform: translateY(-2px);
        }

        .btn-secondary {
            color: #334155;
            background: #f1f5f9;
            border: 1px solid #e2e8f0;
        }

        .btn-secondary:hover {
            background: #e2e8f0;
            transform: translateY(-1px);
        }

        .timeline-line {
            position: absolute;
            left: 17px;
            top: 38px;
            bottom: 0;
            width: 2px;
            background: #dbeafe;
        }

        .timeline-dot {
            position: absolute;
            left: 8px;
            top: 6px;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: #0f766e;
            border: 4px solid #ccfbf1;
            z-index: 1;
        }

        .snapshot {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow-wrap: anywhere;
            white-space: pre-wrap;
            word-break: break-word;
            max-height: 360px;
            overflow: auto;
        }

        .info-label {
            font-size: 10px;
            font-weight: 750;
            letter-spacing: .09em;
            text-transform: uppercase;
            color: #64748b;
        }

        .info-value {
            margin-top: 5px;
            font-size: 14px;
            font-weight: 650;
            color: #1e293b;
            overflow-wrap: anywhere;
        }

        @media print {
            body {
                background: #fff !important;
            }

            .no-print,
            aside,
            nav {
                display: none !important;
            }

            main {
                margin: 0 !important;
                padding: 0 !important;
                max-width: none !important;
            }

            .panel {
                box-shadow: none !important;
                transform: none !important;
                break-inside: avoid;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .panel,
            .btn,
            .field {
                transition: none !important;
            }

            .panel:hover,
            .panel:focus-within,
            .btn:hover,
            .btn:active {
                transform: none !important;
            }
        }
    </style>
</head>

<body class="text-slate-800">

    <?php include __DIR__ . '/sidebar.php'; ?>

    <main class="md:ml-64 max-w-7xl mx-auto p-4 sm:p-6 lg:p-8 space-y-6">

        <!-- Header -->
        <section class="hero rounded-2xl p-6 sm:p-8 text-white shadow-lg relative overflow-hidden">
            <div class="absolute -right-12 -top-16 w-64 h-64 rounded-full bg-white/5"></div>
            <div class="absolute right-28 -bottom-24 w-48 h-48 rounded-full bg-white/5"></div>

            <div class="relative z-10">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <div
                            class="flex items-center gap-2 text-teal-100 text-xs font-bold uppercase tracking-widest mb-3">
                            <span class="w-2 h-2 rounded-full bg-emerald-300"></span>
                            HPMRMS &middot; Clinical Documentation
                        </div>

                        <h1 class="text-2xl sm:text-3xl font-bold tracking-tight">
                            Treatment History
                        </h1>

                        <p class="text-teal-50 text-sm mt-2 max-w-xl leading-6">
                            Review medical treatment records, maintain amendment history,
                            and preserve clinical record accountability.
                        </p>
                    </div>

                    <div class="flex items-center gap-3 bg-white/10 border border-white/15 rounded-xl px-4 py-3">
                        <div class="w-10 h-10 rounded-xl bg-white/15 flex items-center justify-center text-xl">
                            <svg viewBox="0 0 24 24" width="23" height="23" fill="none" stroke="currentColor"
                                stroke-width="1.8">
                                <path d="M12 3v18M3 12h18" />
                                <path d="M5 5h14v14H5z" />
                            </svg>
                        </div>
                        <div>
                            <div class="text-xs text-teal-100">Access Level</div>
                            <div class="font-bold text-sm"><?= $h($roleLabel) ?></div>
                        </div>
                    </div>
                </div>

                <div class="mt-6 flex flex-wrap items-center gap-3">
                    <a href="manage-treatments.php"
                        class="inline-flex items-center gap-2 text-sm font-semibold text-white hover:text-teal-100 transition">
                        <span aria-hidden="true">&larr;</span> Back to Treatments
                    </a>

                    <?php if ($treatment): ?>
                        <span class="text-white/40">|</span>
                        <span class="text-xs text-teal-100">
                            Treatment #<?= (int) $treatment['id'] ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <!-- Alerts -->
        <?php if ($accessDenied): ?>
            <div class="rounded-xl border border-red-200 bg-red-50 p-4 flex gap-3 items-start">
                <div class="w-9 h-9 rounded-lg bg-red-100 text-red-700 flex items-center justify-center shrink-0">
                    <span class="font-bold">!</span>
                </div>
                <div>
                    <div class="font-semibold text-red-900 text-sm">Access Restricted</div>
                    <p class="text-sm text-red-700 mt-1">
                        You do not have permission to view another doctor's treatment history.
                    </p>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                <strong>Unable to complete the request.</strong>
                <p class="mt-1"><?= $h($error) ?></p>
            </div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 flex gap-3 items-center">
                <div class="w-9 h-9 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="m5 12 4 4L19 6" />
                    </svg>
                </div>
                <div>
                    <div class="text-sm font-bold text-emerald-900">Amendment Saved</div>
                    <p class="text-sm text-emerald-700 mt-0.5"><?= $h($success) ?></p>
                </div>
            </div>
        <?php endif; ?>

        <!-- Search -->
        <section class="panel p-5 sm:p-6">
            <div class="flex items-start gap-3 mb-5">
                <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center shrink-0">
                    <svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor"
                        stroke-width="1.8">
                        <circle cx="11" cy="11" r="7" />
                        <path d="m16 16 4 4" />
                    </svg>
                </div>
                <div>
                    <h2 class="font-bold text-slate-900">Find Treatment Record</h2>
                    <p class="text-xs text-slate-500 mt-1">
                        Enter the treatment record ID to view its clinical history and amendments.
                    </p>
                </div>
            </div>

            <form method="get" class="flex flex-col sm:flex-row gap-3 sm:items-end max-w-2xl">
                <label class="block flex-1">
                    <span class="text-xs font-bold text-slate-600">Treatment ID <span
                        class="text-red-500">*</span></span>
                    <input type="number" name="id" min="1" value="<?= $treatmentId > 0 ? $treatmentId : '' ?>"
                        placeholder="Enter treatment ID" class="field mt-2" required>
                </label>

                <button type="submit" class="btn btn-primary min-h-[42px]">
                    <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2">
                        <circle cx="11" cy="11" r="7" />
                        <path d="m16 16 4 4" />
                    </svg>
                    Load Record
                </button>

                <a href="treatment-history.php" class="btn btn-secondary min-h-[42px]">
                    Clear
                </a>
            </form>
        </section>

        <?php if (!$treatment): ?>

            <!-- Empty State -->
            <section class="panel p-10 sm:p-14 text-center">
                <div class="w-16 h-16 mx-auto rounded-2xl bg-teal-50 text-teal-700 flex items-center justify-center">
                    <svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.5">
                        <path d="M7 3h7l5 5v13H7z" />
                        <path d="M14 3v5h5M10 13h6M10 17h6" />
                    </svg>
                </div>

                <h2 class="text-lg font-bold text-slate-900 mt-5">
                    No Treatment Selected
                </h2>

                <p class="text-sm text-slate-500 mt-2 max-w-md mx-auto leading-6">
                    Select a treatment record using its ID above to review the current
                    clinical snapshot and its amendment timeline.
                </p>

                <div
                    class="mt-5 inline-flex items-center gap-2 rounded-lg bg-slate-50 border border-slate-200 px-3 py-2 text-xs text-slate-500">
                    <span class="text-teal-600 font-bold">TIP</span>
                    <span>Open a treatment from the Treatment Management page.</span>
                </div>
            </section>

        <?php else: ?>

            <!-- Summary -->
            <section class="grid grid-cols-1 sm:grid-cols-3 gap-4">

                <div class="panel p-5" tabindex="0">
                    <div class="flex items-center justify-between">
                        <span class="info-label">Treatment Record</span>
                        <div class="w-9 h-9 rounded-lg bg-blue-50 text-blue-700 flex items-center justify-center">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"
                                stroke-width="1.8">
                                <path d="M7 3h7l5 5v13H7z" />
                                <path d="M14 3v5h5M10 13h6M10 17h6" />
                            </svg>
                        </div>
                    </div>
                    <div class="text-2xl font-extrabold text-slate-900 mt-3">
                        #<?= (int) $treatment['id'] ?>
                    </div>
                    <p class="text-xs text-slate-500 mt-1">Unique treatment identifier</p>
                </div>

                <div class="panel p-5" tabindex="0">
                    <div class="flex items-center justify-between">
                        <span class="info-label">Amendments</span>
                        <div class="w-9 h-9 rounded-lg bg-violet-50 text-violet-700 flex items-center justify-center">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"
                                stroke-width="1.8">
                                <path d="M12 8v4l3 2" />
                                <circle cx="12" cy="12" r="9" />
                            </svg>
                        </div>
                    </div>
                    <div class="text-2xl font-extrabold text-slate-900 mt-3">
            <?= $versionCount ?>
                    </div>
                    <p class="text-xs text-slate-500 mt-1">Recorded amendment entries</p>
                </div>

                <div class="panel p-5" tabindex="0">
                    <div class="flex items-center justify-between">
                        <span class="info-label">Record Integrity</span>
                        <div class="w-9 h-9 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor"
                                stroke-width="1.8">
                                <path d="M12 3 20 6v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z" />
                                <path d="m8 12 2.5 2.5L16 9" />
                            </svg>
                        </div>
                    </div>
                    <div class="text-lg font-extrabold text-emerald-700 mt-3">
                        Versioned
                    </div>
                    <p class="text-xs text-slate-500 mt-1">Amendment history enabled</p>
                </div>

            </section>

            <!-- Current Snapshot -->
            <section class="panel overflow-hidden">
                <div class="px-5 sm:px-6 py-5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center">
                            <svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor"
                                stroke-width="1.8">
                                <path d="M4 5h16M4 10h16M4 15h10M4 20h10" />
                            </svg>
                        </div>
                        <div>
                            <h2 class="font-bold text-slate-900">Current Treatment Snapshot</h2>
                            <p class="text-xs text-slate-500 mt-1">Current clinical record information</p>
                        </div>
                    </div>

                    <span
                        class="text-xs font-bold text-blue-700 bg-blue-50 border border-blue-100 rounded-full px-3 py-1.5">
                        RECORD #<?= (int) $treatment['id'] ?>
                    </span>
                </div>

                <div class="p-5 sm:p-6">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">

                        <div class="rounded-xl bg-slate-50 border border-slate-100 p-4">
                            <div class="info-label">Treatment ID</div>
                            <div class="info-value">#<?= (int) $treatment['id'] ?></div>
                        </div>

            <?php if (array_key_exists('patient_id', $treatment)): ?>
                <div class="rounded-xl bg-slate-50 border border-slate-100 p-4">
                    <div class="info-label">Patient ID</div>
                    <div class="info-value"><?= $h($treatment['patient_id']) ?></div>
                </div>
            <?php endif; ?>

            <?php if (array_key_exists('doctor_id', $treatment)): ?>
                <div class="rounded-xl bg-slate-50 border border-slate-100 p-4">
                    <div class="info-label">Doctor ID</div>
                    <div class="info-value"><?= $h($treatment['doctor_id']) ?></div>
                </div>
            <?php endif; ?>

            <?php if (array_key_exists('diagnosis', $treatment)): ?>
                <div class="rounded-xl bg-slate-50 border border-slate-100 p-4 sm:col-span-2 lg:col-span-3">
                    <div class="info-label">Diagnosis</div>
                    <div
                        class="info-value leading-6 whitespace-pre-wrap"><?= $diagnosis !== '' ? $h($diagnosis) : 'Not specified' ?></div>
                </div>
            <?php endif; ?>

            <?php if (array_key_exists('notes', $treatment)): ?>
                <div class="rounded-xl bg-slate-50 border border-slate-100 p-4 sm:col-span-2 lg:col-span-3">
                    <div class="info-label">Clinical Notes</div>
                    <div
                        class="info-value leading-6 whitespace-pre-wrap"><?= $notes !== '' ? $h($notes) : 'No clinical notes' ?></div>
                </div>
            <?php endif; ?>

                    </div>

                    <details class="mt-5 group">
                        <summary
                            class="cursor-pointer flex items-center justify-between rounded-xl bg-slate-50 border border-slate-200 px-4 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-100 transition">
                            <span class="flex items-center gap-2">
                                <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor"
                                    stroke-width="1.8">
                                    <path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01" />
                                </svg>
                                View Complete Raw Record
                            </span>
                            <span class="text-slate-400 group-open:rotate-180 transition">&#8964;</span>
                        </summary>

                        <pre
                            class="snapshot mt-3 p-4 text-xs leading-6"><?= $h(json_encode($treatment, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                    </details>
                </div>
            </section>

            <!-- Amendment Form -->
            <?php if ($canAmend): ?>
                <section class="panel overflow-hidden">
                    <div class="px-5 sm:px-6 py-5 border-b border-slate-100">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center">
                                <svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor"
                                    stroke-width="1.8">
                                    <path d="M12 20h9" />
                                    <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4z" />
                                </svg>
                            </div>
                            <div>
                                <h2 class="font-bold text-slate-900">Record Clinical Amendment</h2>
                                <p class="text-xs text-slate-500 mt-1">
                                    Update the permitted fields and document the reason for the change.
                                </p>
                            </div>
                        </div>
                    </div>

                    <form method="post" class="p-5 sm:p-6 space-y-5">
                        <input type="hidden" name="action" value="add_amendment">
                        <input type="hidden" name="treatment_id" value="<?= (int) $treatment['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">

                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 flex gap-3">
                            <div class="text-amber-600 text-lg">&#9432;</div>
                            <div>
                                <div class="text-sm font-bold text-amber-900">Clinical Record Amendment Notice</div>
                                <p class="text-xs text-amber-800 mt-1 leading-5">
                                    Amendments are recorded in the treatment history. Provide an accurate reason
                                    for every change to maintain clinical accountability.
                                </p>
                            </div>
                        </div>

                <?php if (array_key_exists('diagnosis', $treatment)): ?>
                    <label class="block">
                        <span class="text-sm font-bold text-slate-700">Updated Diagnosis</span>
                        <span class="block text-xs text-slate-500 mt-1 mb-2">
                            Review and update the diagnosis where clinically justified.
                        </span>
                        <textarea name="diagnosis" rows="3" maxlength="5000" class="field resize-y"
                            placeholder="Enter updated diagnosis..."><?= $h($diagnosis) ?></textarea>
                    </label>
                <?php endif; ?>

                <?php if (array_key_exists('notes', $treatment)): ?>
                    <label class="block">
                        <span class="text-sm font-bold text-slate-700">Updated Clinical Notes</span>
                        <span class="block text-xs text-slate-500 mt-1 mb-2">
                            Add relevant clinical documentation or corrections.
                        </span>
                        <textarea name="notes" rows="4" maxlength="10000" class="field resize-y"
                            placeholder="Enter updated clinical notes..."><?= $h($notes) ?></textarea>
                    </label>
                <?php endif; ?>

                        <div class="border-t border-slate-100 pt-5">
                            <label class="block">
                                <span class="text-sm font-bold text-slate-700">
                                    Reason for Amendment <span class="text-red-500">*</span>
                                </span>
                                <span class="block text-xs text-slate-500 mt-1 mb-2">
                                    Explain why this medical record needs to be amended.
                                </span>
                                <textarea name="amendment_reason" rows="3" maxlength="1000" required class="field resize-y"
                                    placeholder="Example: Corrected clinical documentation following review..."></textarea>
                            </label>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
                            <p class="text-xs text-slate-500">
                                <span class="text-red-500">*</span> Required field
                            </p>

                            <button type="submit" class="btn btn-primary">
                                <svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor"
                                    stroke-width="2">
                                    <path d="M5 12h14M12 5l7 7-7 7" />
                                </svg>
                                Save Amendment
                            </button>
                        </div>
                    </form>
                </section>
            <?php else: ?>
                <section class="rounded-xl border border-blue-200 bg-blue-50 p-4 flex gap-3">
                    <div class="w-9 h-9 rounded-lg bg-blue-100 text-blue-700 flex items-center justify-center shrink-0">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8">
                            <rect x="4" y="10" width="16" height="11" rx="2" />
                            <path d="M8 10V7a4 4 0 0 1 8 0v3" />
                        </svg>
                    </div>
                    <div>
                        <div class="font-bold text-blue-900 text-sm">Read-Only Access</div>
                        <p class="text-xs text-blue-800 mt-1 leading-5">
                            Your current role can review this treatment history but cannot create clinical amendments.
                        </p>
                    </div>
                </section>
            <?php endif; ?>

            <!-- Timeline -->
            <section class="panel overflow-hidden">
                <div class="px-5 sm:px-6 py-5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-violet-50 text-violet-700 flex items-center justify-center">
                            <svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor"
                                stroke-width="1.8">
                                <circle cx="12" cy="12" r="9" />
                                <path d="M12 7v5l3 2" />
                            </svg>
                        </div>
                        <div>
                            <h2 class="font-bold text-slate-900">Amendment Timeline</h2>
                            <p class="text-xs text-slate-500 mt-1">
                                Chronological record of clinical changes and responsible users
                            </p>
                        </div>
                    </div>

                    <span
                        class="rounded-full bg-violet-50 text-violet-700 border border-violet-100 px-3 py-1.5 text-xs font-bold">
            <?= $versionCount ?> <?= $versionCount === 1 ? 'Amendment' : 'Amendments' ?>
                    </span>
                </div>

                <div class="p-5 sm:p-6">
            <?php if (!$amendments): ?>
                <div class="text-center py-10">
                    <div
                        class="w-14 h-14 mx-auto rounded-2xl bg-slate-100 text-slate-400 flex items-center justify-center">
                        <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor"
                            stroke-width="1.5">
                            <circle cx="12" cy="12" r="9" />
                            <path d="M12 7v5l3 2" />
                        </svg>
                    </div>
                    <h3 class="font-bold text-slate-800 mt-4">No Amendments Yet</h3>
                    <p class="text-sm text-slate-500 mt-1 max-w-sm mx-auto">
                        No amendment entries have been recorded for this treatment.
                        Future approved changes will appear here.
                    </p>
                </div>
            <?php else: ?>

                <ol class="relative space-y-6">
                <?php foreach ($amendments as $index => $am): ?>
                    <li class="relative pl-12">
                    <?php if ($index !== count($amendments) - 1): ?>
                        <div class="timeline-line"></div>
                    <?php endif; ?>

                        <div class="timeline-dot"></div>

                        <article
                            class="rounded-xl border border-slate-200 bg-white overflow-hidden hover:border-teal-200 hover:shadow-sm transition">
                            <div class="p-4 sm:p-5">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="text-sm font-extrabold text-slate-900">
                                                Version v<?= (int) ($am['version_no'] ?? 0) ?>
                                            </span>
                                            <span
                                                class="rounded-full bg-emerald-50 text-emerald-700 border border-emerald-100 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide">
                                                Recorded
                                            </span>
                                        </div>

                                        <p class="text-sm text-slate-700 font-medium mt-2 leading-6">
                    <?= $h($am['amendment_reason'] ?? 'No reason provided') ?>
                                        </p>
                                    </div>

                                    <div class="text-right shrink-0">
                                        <div class="text-[10px] uppercase tracking-wider text-slate-400 font-bold">
                                            Amendment Date
                                        </div>
                                        <div class="text-xs font-semibold text-slate-700 mt-1">
                    <?= $h($am['amended_at'] ?? '-') ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="mt-4 pt-4 border-t border-slate-100 flex flex-wrap gap-x-6 gap-y-3">
                                    <div>
                                        <div class="info-label">Amended By</div>
                                        <div class="text-xs font-semibold text-slate-700 mt-1">
                    <?= $h($am['amended_by_name'] ?? ('User #' . ($am['amended_by'] ?? 'N/A'))) ?>
                                        </div>
                                    </div>

                    <?php if (!empty($am['amended_by_role'])): ?>
                        <div>
                            <div class="info-label">User Role</div>
                            <div class="text-xs font-semibold text-slate-700 mt-1">
                        <?= $h($am['amended_by_role']) ?>
                            </div>
                        </div>
                    <?php endif; ?>

                                    <div>
                                        <div class="info-label">Version</div>
                                        <div class="text-xs font-semibold text-slate-700 mt-1">
                                            v<?= (int) ($am['version_no'] ?? 0) ?>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <details class="border-t border-slate-100 group">
                                <summary
                                    class="cursor-pointer list-none px-4 sm:px-5 py-3 bg-slate-50 hover:bg-slate-100 flex items-center justify-between gap-3 transition">
                                    <span class="flex items-center gap-2 text-xs font-bold text-slate-700">
                                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none"
                                            stroke="currentColor" stroke-width="1.8">
                                            <path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01" />
                                        </svg>
                                        Compare Old &amp; New Snapshots
                                    </span>
                                    <span class="text-slate-400 group-open:rotate-180 transition">&#8964;</span>
                                </summary>

                                <div class="p-4 sm:p-5 grid grid-cols-1 lg:grid-cols-2 gap-4">
                                    <div>
                                        <div class="flex items-center justify-between mb-2">
                                            <span class="text-xs font-bold text-slate-600">Previous Snapshot</span>
                                            <span
                                                class="text-[10px] font-bold text-slate-500 bg-slate-100 rounded-full px-2 py-1">OLD</span>
                                        </div>
                                        <pre
                                            class="snapshot p-3 text-xs leading-5"><?= $h($formatSnapshot($am['old_snapshot'] ?? '')) ?></pre>
                                    </div>

                                    <div>
                                        <div class="flex items-center justify-between mb-2">
                                            <span class="text-xs font-bold text-slate-600">Updated Snapshot</span>
                                            <span
                                                class="text-[10px] font-bold text-emerald-700 bg-emerald-50 rounded-full px-2 py-1">NEW</span>
                                        </div>
                                        <pre
                                            class="snapshot p-3 text-xs leading-5"><?= $h($formatSnapshot($am['new_snapshot'] ?? '')) ?></pre>
                                    </div>
                                </div>
                            </details>
                        </article>
                    </li>
                <?php endforeach; ?>
                </ol>

            <?php endif; ?>
                </div>
            </section>

        <?php endif; ?>

        <footer class="text-center text-xs text-slate-400 py-3">
            HPMRMS &middot; Hospital Patient &amp; Medical Record Management System
            <span class="mx-1">&middot;</span>
            Clinical Record Accountability
        </footer>

    </main>
</body>
</html>