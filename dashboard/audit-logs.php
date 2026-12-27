<?php
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

require_roles(['ADMIN', 'MRO'], false);

function hpm_audit_pdo(): ?PDO
{
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
        return $GLOBALS['pdo'];
    }
    if (function_exists('db')) {
        $conn = db();
        if ($conn instanceof PDO) {
            return $conn;
        }
    }
    if (function_exists('hpm_db_pdo')) {
        $conn = hpm_db_pdo();
        if ($conn instanceof PDO) {
            return $conn;
        }
    }
    return null;
}

$pdo = hpm_audit_pdo();
if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection not available.');
}

$actionFilter = strtoupper(trim((string) ($_GET['action_type'] ?? '')));
$tableFilter = trim((string) ($_GET['table_name'] ?? ''));
$userFilter = isset($_GET['user_id']) && $_GET['user_id'] !== '' ? (int) $_GET['user_id'] : null;
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$per = max(10, min(100, (int) ($_GET['per'] ?? 25)));
$offset = ($page - 1) * $per;

$where = [];
$params = [];

if ($actionFilter !== '') {
    $where[] = 'UPPER(a.action_type) = :act';
    $params[':act'] = $actionFilter;
}
if ($tableFilter !== '') {
    $where[] = 'a.table_name = :tbl';
    $params[':tbl'] = $tableFilter;
}
if ($userFilter !== null && $userFilter > 0) {
    $where[] = 'a.user_id = :uid';
    $params[':uid'] = $userFilter;
}
if ($q !== '') {
    $where[] = '(a.record_id LIKE :q OR a.ip_address LIKE :q OR a.old_values_json LIKE :q OR a.new_values_json LIKE :q OR u.username LIKE :q)';
    $params[':q'] = '%' . $q . '%';
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// Optional CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_logs_' . date('Y-m-d_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Created At', 'User', 'Role', 'Action', 'Table', 'Record ID', 'IP Address', 'Old Values', 'New Values']);

    $sqlExport = "SELECT a.*, u.username, u.role
                  FROM audit_logs a
                  LEFT JOIN users u ON u.id = a.user_id
                  {$whereSql}
                  ORDER BY a.id DESC
                  LIMIT 5000";
    $stmt = $pdo->prepare($sqlExport);
    $stmt->execute($params);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [
            $row['id'],
            $row['created_at'],
            $row['username'] ?? ('#' . ($row['user_id'] ?? '')),
            $row['role'] ?? '',
            $row['action_type'],
            $row['table_name'],
            $row['record_id'] ?? '',
            $row['ip_address'] ?? '',
            $row['old_values_json'] ?? '',
            $row['new_values_json'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

$countSql = "SELECT COUNT(*)
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.user_id
             {$whereSql}";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$pages = (int) ceil(max(1, $total) / $per);

$sql = "SELECT a.*, u.username, u.role
        FROM audit_logs a
        LEFT JOIN users u ON u.id = a.user_id
        {$whereSql}
        ORDER BY a.id DESC
        LIMIT :lim OFFSET :off";
$stmt = $pdo->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindValue(':lim', $per, PDO::PARAM_INT);
$stmt->bindValue(':off', $offset, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

$actions = $pdo->query("SELECT DISTINCT action_type FROM audit_logs ORDER BY action_type")->fetchAll(PDO::FETCH_COLUMN) ?: [];
$tables = $pdo->query("SELECT DISTINCT table_name FROM audit_logs ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN) ?: [];
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Logs</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="md:ml-64 max-w-6xl mx-auto p-6">
        <div class="mb-6 flex items-center justify-between">
            <a class="text-blue-600 hover:underline" href="index.php">&larr; Back</a>
            <a class="inline-flex items-center rounded bg-emerald-600 text-white px-3 py-2 text-sm hover:bg-emerald-700"
                href="?<?= http_build_query(array_merge($_GET, ['export' => 'csv'])) ?>">
                Export CSV
            </a>
        </div>

        <h2 class="text-xl font-semibold text-slate-800 mb-4">Audit Logs (<?= $total ?>)</h2>

        <form method="get" class="bg-white border rounded p-4 mb-6 grid sm:grid-cols-2 lg:grid-cols-5 gap-3">
            <select name="action_type" class="border rounded px-3 py-2 text-sm">
                <option value="">All Actions</option>
                <?php foreach ($actions as $act): ?>
                    <option value="<?= htmlspecialchars((string) $act) ?>" <?= $actionFilter === strtoupper((string) $act) ? 'selected' : '' ?>>
                        <?= htmlspecialchars((string) $act) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="table_name" class="border rounded px-3 py-2 text-sm">
                <option value="">All Tables</option>
                <?php foreach ($tables as $tbl): ?>
                    <option value="<?= htmlspecialchars((string) $tbl) ?>" <?= $tableFilter === (string) $tbl ? 'selected' : '' ?>>
                        <?= htmlspecialchars((string) $tbl) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <input type="number" name="user_id" placeholder="User ID" value="<?= $userFilter ? (int) $userFilter : '' ?>"
                class="border rounded px-3 py-2 text-sm" />

            <input type="text" name="q" placeholder="Search record, IP, values..." value="<?= htmlspecialchars($q) ?>"
                class="border rounded px-3 py-2 text-sm" />

            <div class="flex gap-2">
                <button type="submit"
                    class="rounded bg-blue-600 text-white px-3 py-2 text-sm hover:bg-blue-700">Filter</button>
                <a href="./audit-logs.php"
                    class="rounded border px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">Reset</a>
            </div>
        </form>

        <div class="overflow-x-auto rounded border bg-white">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-700">
                    <tr>
                        <th class="text-left px-3 py-2">Time</th>
                        <th class="text-left px-3 py-2">User</th>
                        <th class="text-left px-3 py-2">Action</th>
                        <th class="text-left px-3 py-2">Table / ID</th>
                        <th class="text-left px-3 py-2">IP</th>
                        <th class="text-left px-3 py-2">Changes</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td class="px-3 py-2 whitespace-nowrap text-xs text-slate-600">
                                <?= htmlspecialchars((string) $r['created_at']) ?></td>
                            <td class="px-3 py-2 text-xs">
                                <?= htmlspecialchars((string) ($r['username'] ?? ('#' . ($r['user_id'] ?? 'system')))) ?>
                                <?php if (!empty($r['role'])): ?>
                                    <span class="text-slate-400">(<?= htmlspecialchars((string) $r['role']) ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-2">
                                <span class="inline-flex px-2 py-0.5 rounded border text-xs font-mono bg-slate-50">
                                    <?= htmlspecialchars((string) $r['action_type']) ?>
                                </span>
                            </td>
                            <td class="px-3 py-2 text-xs font-mono">
                                <?= htmlspecialchars((string) $r['table_name']) ?>
                                <?php if ($r['record_id'] !== null && $r['record_id'] !== ''): ?>
                                    #<?= htmlspecialchars((string) $r['record_id']) ?>
                                <?php endif; ?>
                            </td>
                            <td class="px-3 py-2 text-xs font-mono text-slate-500">
                                <?= htmlspecialchars((string) ($r['ip_address'] ?? '')) ?></td>
                            <td class="px-3 py-2 text-xs max-w-md">
                                <?php if (!empty($r['old_values_json']) || !empty($r['new_values_json'])): ?>
                                    <details>
                                        <summary class="cursor-pointer text-blue-600 hover:underline">View JSON</summary>
                                        <div
                                            class="mt-1 space-y-1 bg-slate-50 p-2 rounded border font-mono text-[11px] overflow-x-auto">
                                            <?php if (!empty($r['old_values_json'])): ?>
                                                <div><span class="text-red-700 font-semibold">OLD:</span>
                                                    <?= htmlspecialchars((string) $r['old_values_json']) ?></div>
                                            <?php endif; ?>
                                            <?php if (!empty($r['new_values_json'])): ?>
                                                <div><span class="text-emerald-700 font-semibold">NEW:</span>
                                                    <?= htmlspecialchars((string) $r['new_values_json']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </details>
                                <?php else: ?>
                                    <span class="text-slate-400">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?>
                        <tr>
                            <td class="px-4 py-4 text-slate-500" colspan="6">No audit log entries found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($pages > 1): ?>
            <nav aria-label="pagination" class="mt-4">
                <ul class="flex gap-2 flex-wrap">
                    <?php for ($i = 1; $i <= $pages; $i++): ?>
                        <li>
                            <a class="px-3 py-1 rounded border text-sm <?= $i === $page ? 'bg-blue-600 text-white border-blue-600' : 'hover:bg-slate-100' ?>"
                                href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>">
                                <?= $i ?>
                            </a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        <?php endif; ?>
    </main>
</body>

</html>