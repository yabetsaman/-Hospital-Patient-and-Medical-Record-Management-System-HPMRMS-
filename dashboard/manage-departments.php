<?php
declare(strict_types=1);

require_once __DIR__ . '/../database.php';

require_any_role([ROLE_ADMIN]);

/*
|--------------------------------------------------------------------------
| POST Actions
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf_or_die();

  $action = (string) ($_POST['action'] ?? '');

  if ($action === 'create') {
    $name = trim((string) ($_POST['name'] ?? ''));
    $desc = trim((string) ($_POST['description'] ?? ''));

    if ($name !== '') {
      try {
        departments_create($name, $desc);
        flash_add('success', 'Department added successfully.');
      } catch (Throwable $e) {
        flash_add('error', 'Could not add department. It may already exist.');
      }
    } else {
      flash_add('error', 'Department name is required.');
    }

    redirect('./manage-departments.php');
    exit;
  }

  if ($action === 'update') {
    $id = (int) ($_POST['id'] ?? 0);

    if ($id > 0) {
      departments_update($id, $_POST);
      flash_add('success', 'Department updated successfully.');
    }

    redirect('./manage-departments.php');
    exit;
  }

  if ($action === 'delete') {
    $id = (int) ($_POST['id'] ?? 0);

    if ($id > 0) {
      departments_delete($id);
      flash_add('success', 'Department deleted successfully.');
    }

    redirect('./manage-departments.php');
    exit;
  }
}

/*
|--------------------------------------------------------------------------
| Data
|--------------------------------------------------------------------------
*/

$p = get_pagination_params(10);
$perPage = max(1, (int) ($p['per'] ?? $p['limit'] ?? 10));
$currentPage = max(1, (int) ($p['page'] ?? 1));
$offset = max(0, (int) ($p['offset'] ?? 0));
$query = (string) ($p['q'] ?? '');

$data = departments_list(
  $query,
  (int) ($p['limit'] ?? $perPage),
  $offset
);

$rows = $data['rows'] ?? [];
$totalDepartments = (int) ($data['total'] ?? 0);
$pages = (int) ceil(max(1, $totalDepartments) / $perPage);

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId > 0 ? departments_get($editId) : null;

$displayedCount = count($rows);
$withDescription = 0;

foreach ($rows as $row) {
  if (trim((string) ($row['description'] ?? '')) !== '') {
    $withDescription++;
  }
}

$withoutDescription = $displayedCount - $withDescription;

$departmentName = (string) ($editRow['name'] ?? '');
$departmentDescription = (string) ($editRow['description'] ?? '');

$startRecord = $totalDepartments > 0 ? $offset + 1 : 0;
$endRecord = min($offset + $displayedCount, $totalDepartments);

function department_h($value): string
{
  return htmlspecialchars(
    (string) $value,
    ENT_QUOTES,
    'UTF-8'
  );
}

$csrf = department_h(function_exists('csrf_token') ? (string) csrf_token() : '');
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#062835">

  <title>Manage Departments | HPMRMS</title>

  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link
    href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;600;700&display=swap"
    rel="stylesheet">

  <style>
    * {
      box-sizing: border-box;
      font-family: var(--hpm-font, 'DM Sans', 'Inter', 'Noto Sans Ethiopic', system-ui, -apple-system, sans-serif);
    }

    body {
      background: var(--hpm-bg, #f3f6f9);
      color: #0f172a;
      margin: 0;
    }

    .dept-main {
      min-height: 100vh;
      margin-left: var(--hpm-sidebar-width, 270px);
      padding: 24px 16px;
      transition: margin-left .25s ease;
    }

    @media (min-width: 768px) {
      .dept-main {
        padding: 30px 28px;
      }
    }

    @media (max-width: 768px) {
      .dept-main {
        margin-left: 0 !important;
        padding-top: 86px !important;
      }
    }

    .page-shell {
      max-width: 1280px;
      margin: 0 auto;
    }

    /* Audit & Activity Center inspired Hero Banner */
    .hero-banner {
      position: relative;
      overflow: hidden;
      border-radius: 20px;
      padding: 28px 30px;
      color: #f8fafc;
      background: radial-gradient(circle at 92% 28%, rgba(45, 212, 191, .22), transparent 42%),
        linear-gradient(125deg, #052633 0%, #093d4d 54%, #0d5d6b 100%);
      box-shadow: 0 16px 36px rgba(5, 38, 51, .16);
    }

    .hero-banner::after {
      content: "";
      position: absolute;
      width: 320px;
      height: 320px;
      right: -95px;
      bottom: -140px;
      border-radius: 50%;
      border: 1px solid rgba(255, 255, 255, .11);
      pointer-events: none;
    }

    .hero-content {
      position: relative;
      z-index: 1;
    }

    .hero-crumb {
      font-size: 12px;
      color: rgba(226, 232, 240, .72);
      margin-bottom: 12px;
      font-weight: 500;
    }

    .hero-pill {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 5px 11px;
      border-radius: 999px;
      background: rgba(15, 118, 110, .42);
      border: 1px solid rgba(94, 234, 212, .28);
      color: #99f6e4;
      font-size: 10.5px;
      font-weight: 800;
      letter-spacing: .08em;
      text-transform: uppercase;
      margin-bottom: 12px;
    }

    .hero-pill-dot {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: #2dd4bf;
    }

    .hero-btn-ghost {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 10px 15px;
      border-radius: 10px;
      font-size: 12.5px;
      font-weight: 700;
      color: #e2e8f0;
      background: rgba(255, 255, 255, .08);
      border: 1px solid rgba(255, 255, 255, .18);
      text-decoration: none;
      transition: background .2s ease;
    }

    .hero-btn-ghost:hover {
      background: rgba(255, 255, 255, .16);
    }

    .hero-btn-teal {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 10px 16px;
      border-radius: 10px;
      font-size: 12.5px;
      font-weight: 700;
      color: #042f2e;
      background: #5eead4;
      border: 1px solid rgba(255, 255, 255, .25);
      text-decoration: none;
      transition: background .2s ease, transform .15s ease;
    }

    .hero-btn-teal:hover {
      background: #99f6e4;
      transform: translateY(-1px);
    }

    .hero-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 18px;
      margin-top: 20px;
      padding-top: 14px;
      border-top: 1px solid rgba(255, 255, 255, .12);
      font-size: 12px;
      color: rgba(226, 232, 240, .82);
    }

    .hero-meta strong {
      color: #ffffff;
      font-weight: 700;
    }

    .page-card {
      background: var(--hpm-surface, #fff);
      border: 1px solid var(--hpm-border, #e2e8f0);
      border-radius: 15px;
      box-shadow: 0 4px 20px rgba(15, 23, 42, .04);
    }

    .form-control {
      width: 100%;
      border: 1px solid #cbd5e1;
      border-radius: 9px;
      padding: 10px 13px;
      background: #fff;
      color: #0f172a;
      outline: none;
      transition: border-color .2s, box-shadow .2s;
    }

    .form-control:focus {
      border-color: #0d9488;
      box-shadow: 0 0 0 3px rgba(13, 148, 136, .14);
    }

    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 7px;
      border-radius: 9px;
      padding: 9px 14px;
      font-size: 13px;
      font-weight: 600;
      transition: .2s;
      cursor: pointer;
      text-decoration: none;
    }

    .btn-primary {
      background: #0f766e;
      color: #fff;
    }

    .btn-primary:hover {
      background: #115e59;
    }

    .btn-secondary {
      border: 1px solid #cbd5e1;
      color: #475569;
      background: #fff;
    }

    .btn-secondary:hover {
      background: #f8fafc;
    }

    .btn-danger {
      border: 1px solid #fecaca;
      color: #dc2626;
      background: #fff;
    }

    .btn-danger:hover {
      background: #fef2f2;
    }

    .stat-card {
      border: 1px solid var(--hpm-border, #e2e8f0);
      border-radius: 14px;
      background: #fff;
      padding: 18px;
      box-shadow: 0 4px 20px rgba(15, 23, 42, .035);
      transition: transform .2s ease, box-shadow .2s ease;
    }

    .stat-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 10px 22px rgba(15, 23, 42, .06);
    }

    .table-row:hover {
      background: #f8fafc;
    }

    .department-avatar {
      width: 38px;
      height: 38px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      background: #f0fdfa;
      color: #0f766e;
      border: 1px solid #ccfbf1;
      font-weight: 700;
      flex-shrink: 0;
    }

    .pagination-link {
      min-width: 36px;
      height: 36px;
      padding: 0 10px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      color: #475569;
      font-size: 13px;
      font-weight: 600;
      text-decoration: none;
    }

    .pagination-link:hover {
      background: #f1f5f9;
    }

    .pagination-active {
      background: #0f766e;
      border-color: #0f766e;
      color: #fff;
    }

    .pagination-active:hover {
      background: #115e59;
    }
  </style>
</head>

<body class="bg-slate-50 text-slate-800">

  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="dept-main">
    <div class="page-shell">

      <!-- Hero Banner (Audit & Activity Center style) -->
      <section class="hero-banner mb-7">
        <div class="hero-content">
          <div class="hero-crumb">Dashboard / Administration</div>
          <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
            <div>
              <div class="hero-pill">
                <span class="hero-pill-dot"></span>
                <span>Organization Structure</span>
              </div>
              <h1 class="text-2xl md:text-3xl font-extrabold tracking-tight text-white">
                Department Management
              </h1>
              <p class="text-sm text-slate-200/90 mt-2 max-w-2xl leading-relaxed">
                Manage hospital departments, clinical units, and organizational descriptions.
              </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
              <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
              <?php if (!$editRow): ?>
                <a href="#department-form" class="hero-btn-teal">+ Add Department</a>
              <?php endif; ?>
            </div>
          </div>

          <div class="hero-meta">
            <span>Total: <strong><?= number_format($totalDepartments) ?></strong></span>
            <span>Showing: <strong><?= $startRecord ?>&ndash;<?= $endRecord ?></strong></span>
            <span>Page: <strong><?= $currentPage ?> / <?= $pages ?></strong></span>
          </div>
        </div>
      </section>

      <?php render_flash(); ?>

      <!-- Statistics -->
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 mb-7">
        <div class="stat-card">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-sm text-slate-500">Total Departments</p>
              <p class="text-3xl font-bold text-slate-900 mt-2"><?= number_format($totalDepartments) ?></p>
              <p class="text-xs text-slate-400 mt-1">Matching search results</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                  d="M3 21h18M5 21V7l8-4v18M19 21V11l-6-4" />
              </svg>
            </div>
          </div>
        </div>

        <div class="stat-card">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-sm text-slate-500">With Description</p>
              <p class="text-3xl font-bold text-emerald-600 mt-2"><?= number_format($withDescription) ?></p>
              <p class="text-xs text-slate-400 mt-1">On this page</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
              </svg>
            </div>
          </div>
        </div>

        <div class="stat-card">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-sm text-slate-500">Without Description</p>
              <p class="text-3xl font-bold text-amber-600 mt-2"><?= number_format($withoutDescription) ?></p>
              <p class="text-xs text-slate-400 mt-1">On this page</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center">
              <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8"
                  d="M12 9v4m0 4h.01M10.3 3.9L2.5 17.4A2 2 0 004.2 20h15.6a2 2 0 001.7-2.6L13.7 3.9a2 2 0 00-3.4 0z" />
              </svg>
            </div>
          </div>
        </div>
      </div>

      <!-- Department Form -->
      <section id="department-form" class="page-card mb-7">
        <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
          <div>
            <h2 class="font-bold text-slate-900">
              <?= $editRow ? 'Edit Department' : 'Create New Department' ?>
            </h2>
            <p class="text-xs text-slate-500 mt-1">
              <?= $editRow ? 'Update the selected department information.' : 'Enter the department details below.' ?>
            </p>
          </div>

          <?php if ($editRow): ?>
            <span class="text-xs font-semibold px-3 py-1.5 rounded-full bg-amber-50 text-amber-700">
              Editing #<?= (int) $editRow['id'] ?>
            </span>
          <?php else: ?>
            <span class="text-xs font-semibold px-3 py-1.5 rounded-full bg-teal-50 text-teal-800">
              New Record
            </span>
          <?php endif; ?>
        </div>

        <form method="post" class="p-5">
          <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>">
          <?php if ($editRow): ?>
            <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
          <?php endif; ?>
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

          <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
            <div>
              <label for="department-name" class="block text-sm font-semibold text-slate-700 mb-2">
                Department Name <span class="text-red-500">*</span>
              </label>
              <input id="department-name" class="form-control" type="text" name="name"
                value="<?= department_h($departmentName) ?>" placeholder="e.g. Cardiology" maxlength="150" required>
              <p class="text-xs text-slate-400 mt-2">Enter the official hospital department name.</p>
            </div>

            <div>
              <label for="department-description" class="block text-sm font-semibold text-slate-700 mb-2">
                Description
              </label>
              <textarea id="department-description" class="form-control resize-y" name="description" rows="3"
                maxlength="1000"
                placeholder="Describe the department's responsibilities..."><?= department_h($departmentDescription) ?></textarea>
              <p class="text-xs text-slate-400 mt-2">Optional information about the department.</p>
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-3 mt-6 pt-5 border-t border-slate-100">
            <button type="submit" class="btn btn-primary">
              <?= $editRow ? 'Save Changes' : 'Create Department' ?>
            </button>

            <?php if ($editRow): ?>
              <a href="./manage-departments.php" class="btn btn-secondary">Cancel</a>
            <?php else: ?>
              <button type="reset" class="btn btn-secondary">Clear Form</button>
            <?php endif; ?>
          </div>
        </form>
      </section>

      <!-- Department List -->
      <section class="page-card overflow-hidden">
        <div class="p-5 border-b border-slate-100">
          <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
              <h2 class="font-bold text-slate-900">Department Directory</h2>
              <p class="text-xs text-slate-500 mt-1">View and manage registered hospital departments.</p>
            </div>

            <form method="get" class="flex flex-col sm:flex-row gap-2">
              <div class="relative">
                <input type="search" name="q" value="<?= department_h($query) ?>" placeholder="Search departments..."
                  class="form-control sm:w-64">
              </div>
              <button type="submit" class="btn btn-primary">Search</button>
              <?php if ($query !== ''): ?>
                <a href="./manage-departments.php" class="btn btn-secondary">Reset</a>
              <?php endif; ?>
            </form>
          </div>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-sm text-left">
            <thead class="bg-slate-50 text-slate-500 uppercase text-xs tracking-wide">
              <tr>
                <th class="px-5 py-4 font-semibold">Department</th>
                <th class="px-5 py-4 font-semibold">Description</th>
                <th class="px-5 py-4 font-semibold">Department ID</th>
                <th class="px-5 py-4 font-semibold text-right">Actions</th>
              </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">
              <?php foreach ($rows as $r): ?>
                <?php
                $nameStr = trim((string) ($r['name'] ?? ''));
                $initialChar = function_exists('mb_substr')
                  ? mb_strtoupper(mb_substr($nameStr, 0, 1, 'UTF-8'), 'UTF-8')
                  : strtoupper(substr($nameStr, 0, 1));
                $descStr = trim((string) ($r['description'] ?? ''));
                ?>
                <tr class="table-row">
                  <td class="px-5 py-4">
                    <div class="flex items-center gap-3">
                      <div class="department-avatar"><?= department_h($initialChar !== '' ? $initialChar : 'D') ?></div>
                      <div>
                        <p class="font-semibold text-slate-800"><?= department_h($nameStr) ?></p>
                        <p class="text-xs text-slate-400 mt-1">Hospital Department</p>
                      </div>
                    </div>
                  </td>

                  <td class="px-5 py-4 max-w-md">
                <?php if ($descStr !== ''): ?>
                  <p class="text-slate-600 leading-5"><?= department_h($descStr) ?></p>
                <?php else: ?>
                  <span class="text-xs text-slate-400 italic">No description provided</span>
                <?php endif; ?>
                  </td>

                  <td class="px-5 py-4">
                    <span
                      class="inline-flex items-center px-2.5 py-1 rounded-md bg-slate-100 text-slate-600 text-xs font-semibold">
                      #<?= (int) ($r['id'] ?? 0) ?>
                    </span>
                  </td>

                  <td class="px-5 py-4">
                    <div class="flex items-center justify-end gap-2">
                      <a href="?edit=<?= (int) ($r['id'] ?? 0) ?>" class="btn btn-secondary">Edit</a>

                      <form method="post" action="./manage-departments.php"
                        onsubmit="return confirm('Are you sure you want to delete this department? This action may affect related records.');">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                        <button type="submit" class="btn btn-danger">Delete</button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>

              <?php if (!$rows): ?>
                <tr>
                  <td colspan="4" class="px-5 py-16 text-center">
                    <h3 class="font-semibold text-slate-700">No departments found</h3>
                    <p class="text-sm text-slate-400 mt-1">Try another search or create a new department.</p>
                <?php if ($query === ''): ?>
                  <a href="#department-form" class="btn btn-primary mt-4">Add First Department</a>
                <?php endif; ?>
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div
          class="px-5 py-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <p class="text-xs text-slate-500">
            Showing <strong class="text-slate-700"><?= $startRecord ?></strong> to
            <strong class="text-slate-700"><?= $endRecord ?></strong> of
            <strong class="text-slate-700"><?= $totalDepartments ?></strong> departments
          </p>

          <?php if ($pages > 1): ?>
            <nav aria-label="Department pagination" class="flex items-center flex-wrap gap-1">
            <?php if ($currentPage > 1): ?>
              <a class="pagination-link"
                href="?page=<?= $currentPage - 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($query) ?>">&larr;</a>
            <?php endif; ?>

            <?php for ($i = 1; $i <= $pages; $i++): ?>
              <a class="pagination-link <?= $i === $currentPage ? 'pagination-active' : '' ?>"
                href="?page=<?= $i ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($query) ?>"
              <?= $i === $currentPage ? 'aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor; ?>

            <?php if ($currentPage < $pages): ?>
              <a class="pagination-link"
                href="?page=<?= $currentPage + 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($query) ?>">&rarr;</a>
            <?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
      </section>

      <footer class="mt-7 text-center text-xs text-slate-400">
        HPMRMS &middot; Hospital Management System | Department Administration
      </footer>
    </div>
  </main>

</body>
</html>