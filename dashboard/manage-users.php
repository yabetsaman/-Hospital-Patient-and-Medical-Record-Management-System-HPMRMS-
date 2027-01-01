<?php

require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';

require_any_role([ROLE_ADMIN]);

$doctors = doctors_options();

$allowedRoles = [
  'ADMIN',
  'RECEPTIONIST',
  'DOCTOR',
  'NURSE',
  'LAB_TECH',
  'MRO'
];

$hasIsActive = db_has_column('users', 'is_active');
$hasMustChangePwd = db_has_column('users', 'must_change_password');
$hasLockedUntil = db_has_column('users', 'locked_until');

/* =========================================================
   HELPERS
========================================================= */

function hpm_user_escape($value): string
{
  return htmlspecialchars(
    (string) ($value ?? ''),
    ENT_QUOTES,
    'UTF-8'
  );
}

function hpm_normalize_user_role(string $role, array $allowedRoles): string
{
  $normalized = normalize_role_code($role);

  if ($normalized === 'STAFF') {
    $normalized = 'RECEPTIONIST';
  }

  return in_array($normalized, $allowedRoles, true)
    ? $normalized
    : 'RECEPTIONIST';
}

function hpm_is_locked(?string $lockedUntil): bool
{
  if (!$lockedUntil) {
    return false;
  }

  $ts = strtotime($lockedUntil);

  return $ts !== false && $ts > time();
}

function hpm_role_classes(string $role): string
{
  $classes = [
    'ADMIN' => 'bg-violet-50 text-violet-700 border-violet-200',
    'RECEPTIONIST' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
    'DOCTOR' => 'bg-sky-50 text-sky-700 border-sky-200',
    'NURSE' => 'bg-teal-50 text-teal-800 border-teal-200',
    'LAB_TECH' => 'bg-amber-50 text-amber-700 border-amber-200',
    'MRO' => 'bg-cyan-50 text-cyan-800 border-cyan-200',
  ];

  return $classes[$role] ?? 'bg-slate-50 text-slate-700 border-slate-200';
}

/* =========================================================
   CREATE USER
========================================================= */

if (
  $_SERVER['REQUEST_METHOD'] === 'POST' &&
  ($_POST['action'] ?? '') === 'create'
) {
  verify_csrf_or_die();

  $username = trim((string) ($_POST['username'] ?? ''));
  $email = trim((string) ($_POST['email'] ?? ''));
  $password = (string) ($_POST['password'] ?? '');

  $role = hpm_normalize_user_role(
    (string) ($_POST['role'] ?? 'RECEPTIONIST'),
    $allowedRoles
  );

  $linkDoc = ($_POST['linked_doctor_id'] ?? '') !== ''
    ? (int) $_POST['linked_doctor_id']
    : null;

  $isActive = isset($_POST['is_active']) ? 1 : 0;
  $mustChangePwd = 1;

  $pwdErrors = function_exists('validate_password_policy')
    ? validate_password_policy($password)
    : [];

  if ($username === '' || $email === '' || $password === '') {
    flash_add('error', 'Username, email, and password are required.');
  } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flash_add('error', 'Please enter a valid email address.');
  } elseif (!empty($pwdErrors)) {
    flash_add('error', implode(' ', $pwdErrors));
  } else {
    try {
      $newId = create_user(
        $username,
        $email,
        $password,
        $role,
        $linkDoc
      );

      $pdo = db();

      $sets = [];
      $params = [];

      if ($hasIsActive) {
        $sets[] = 'is_active = ?';
        $params[] = $isActive;
      }

      if ($hasMustChangePwd) {
        $sets[] = 'must_change_password = ?';
        $params[] = $mustChangePwd;
      }

      if ($sets) {
        $params[] = $newId;

        $pdo->prepare(
          'UPDATE users SET ' .
            implode(', ', $sets) .
            ' WHERE id = ?'
        )->execute($params);
      }

      audit_log(
        $pdo,
        'USER_CREATE',
        'users',
        (string) $newId,
        null,
        [
          'username' => $username,
          'role' => $role,
          'is_active' => $isActive,
          'must_change_password' => $mustChangePwd,
        ]
      );

      flash_add('success', 'User created successfully.');
    } catch (Throwable $e) {
      flash_add(
        'error',
        'Could not create user. Username or email may already exist.'
      );
    }
  }

  redirect('./manage-users.php');
  exit;
}

/* =========================================================
   UPDATE USER
========================================================= */

if (
  $_SERVER['REQUEST_METHOD'] === 'POST' &&
  ($_POST['action'] ?? '') === 'update'
) {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);
  $username = trim((string) ($_POST['username'] ?? ''));
  $email = trim((string) ($_POST['email'] ?? ''));
  $newPassword = (string) ($_POST['password'] ?? '');

  if ($id > 0) {
    try {
      $oldRow = users_get($id);

      if (!$oldRow) {
        flash_add('error', 'User not found.');
        redirect('./manage-users.php');
        exit;
      }

      if ($username !== '' && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash_add('error', 'Please enter a valid email address.');
        redirect('./manage-users.php?edit=' . $id);
        exit;
      }

      if (
        $newPassword !== '' &&
        function_exists('validate_password_policy')
      ) {
        $pwdErrors = validate_password_policy($newPassword);

        if (!empty($pwdErrors)) {
          flash_add('error', implode(' ', $pwdErrors));
          redirect('./manage-users.php?edit=' . $id);
          exit;
        }
      }

      $role = hpm_normalize_user_role(
        (string) ($_POST['role'] ?? ($oldRow['role'] ?? 'RECEPTIONIST')),
        $allowedRoles
      );

      $linkDoc = ($_POST['linked_doctor_id'] ?? '') !== ''
        ? (int) $_POST['linked_doctor_id']
        : null;

      $isActive = isset($_POST['is_active']) ? 1 : 0;
      $mustChangePwd = isset($_POST['must_change_password']) ? 1 : 0;

      $payload = $_POST;
      $payload['username'] = $username !== '' ? $username : $oldRow['username'];
      $payload['email'] = $email !== '' ? $email : $oldRow['email'];
      $payload['role'] = $role;
      $payload['linked_doctor_id'] = $linkDoc;

      if ($hasIsActive) {
        $payload['is_active'] = $isActive;
      }

      users_update($id, $payload);

      $pdo = db();

      $sets = [];
      $params = [];

      if ($newPassword !== '') {
        $sets[] = 'password_hash = ?';
        $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
        $sets[] = 'password_changed_at = NOW()';
      }

      if ($hasMustChangePwd) {
        $sets[] = 'must_change_password = ?';
        $params[] = $mustChangePwd;
      }

      if ($sets) {
        $params[] = $id;
        $pdo->prepare(
          'UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?'
        )->execute($params);
      }

      audit_log(
        $pdo,
        'USER_UPDATE',
        'users',
        (string) $id,
        [
          'username' => $oldRow['username'] ?? null,
          'role' => $oldRow['role'] ?? null,
          'is_active' => $oldRow['is_active'] ?? null,
        ],
        [
          'username' => $payload['username'],
          'role' => $role,
          'is_active' => $isActive,
          'password_rotated' => $newPassword !== '',
        ]
      );

      flash_add('success', 'User updated successfully.');
    } catch (Throwable $e) {
      flash_add('error', 'Could not update user.');
    }
  }

  redirect('./manage-users.php');
  exit;
}

/* =========================================================
   TOGGLE USER STATUS
========================================================= */

if (
  $_SERVER['REQUEST_METHOD'] === 'POST' &&
  ($_POST['action'] ?? '') === 'toggle_status'
) {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);
  $currentId = (int) (current_user_id() ?? 0);

  if (!$hasIsActive) {
    flash_add('error', 'is_active column is missing in users table.');
    redirect('./manage-users.php');
    exit;
  }

  if ($id > 0 && $id === $currentId) {
    flash_add('error', 'You cannot deactivate your own account.');
    redirect('./manage-users.php');
    exit;
  }

  if ($id > 0) {
    try {
      $row = users_get($id);

      if ($row) {
        $oldActive = (int) ($row['is_active'] ?? 1);
        $nextStatus = $oldActive === 1 ? 0 : 1;

        $pdo = db();
        $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$nextStatus, $id]);

        audit_log(
          $pdo,
          'USER_STATUS_TOGGLE',
          'users',
          (string) $id,
          ['is_active' => $oldActive],
          ['is_active' => $nextStatus]
        );

        flash_add(
          'success',
          $nextStatus === 1 ? 'User activated successfully.' : 'User deactivated successfully.'
        );
      }
    } catch (Throwable $e) {
      flash_add('error', 'Could not change user status.');
    }
  }

  redirect('./manage-users.php');
  exit;
}

/* =========================================================
   UNLOCK ACCOUNT
========================================================= */

if (
  $_SERVER['REQUEST_METHOD'] === 'POST' &&
  ($_POST['action'] ?? '') === 'unlock'
) {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);

  if ($id > 0) {
    try {
      $pdo = db();
      $sql = 'UPDATE users SET locked_until = NULL';

      if (db_has_column('users', 'failed_login_attempts')) {
        $sql .= ', failed_login_attempts = 0';
      }

      if (db_has_column('users', 'failed_attempts')) {
        $sql .= ', failed_attempts = 0';
      }

      $sql .= ' WHERE id = ?';
      $pdo->prepare($sql)->execute([$id]);

      audit_log(
        $pdo,
        'USER_UNLOCK',
        'users',
        (string) $id,
        ['locked' => true],
        ['locked' => false]
      );

      flash_add('success', 'User account unlocked successfully.');
    } catch (Throwable $e) {
      flash_add('error', 'Could not unlock account.');
    }
  }

  redirect('./manage-users.php');
  exit;
}

/* =========================================================
   DELETE USER
========================================================= */

if (
  $_SERVER['REQUEST_METHOD'] === 'POST' &&
  ($_POST['action'] ?? '') === 'delete'
) {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);
  $currentId = (int) (current_user_id() ?? 0);

  if ($id > 0 && $id === $currentId) {
    flash_add('error', 'You cannot delete your own account.');
    redirect('./manage-users.php');
    exit;
  }

  if ($id > 0) {
    try {
      $oldRow = users_get($id);

      if (!$oldRow) {
        flash_add('error', 'User not found.');
        redirect('./manage-users.php');
        exit;
      }

      users_delete($id);

      audit_log(
        db(),
        'USER_DELETE',
        'users',
        (string) $id,
        $oldRow,
        null
      );

      flash_add('success', 'User deleted successfully.');
    } catch (Throwable $e) {
      flash_add(
        'error',
        'Could not delete user. The account may be referenced by other records.'
      );
    }
  }

  redirect('./manage-users.php');
  exit;
}

/* =========================================================
   PAGINATION AND DATA
========================================================= */

$p = get_pagination_params(10);
$perPage = max(1, (int) ($p['per'] ?? 10));
$currentPage = max(1, (int) ($p['page'] ?? 1));
$searchQuery = (string) ($p['q'] ?? '');

$data = users_list(
  $searchQuery,
  (int) ($p['limit'] ?? $perPage),
  (int) ($p['offset'] ?? 0)
);

$rows = $data['rows'] ?? [];
$totalUsers = (int) ($data['total'] ?? 0);
$pages = (int) ceil(max(1, $totalUsers) / $perPage);

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId ? users_get($editId) : null;

$selectedRole = hpm_normalize_user_role(
  (string) ($editRow['role'] ?? 'RECEPTIONIST'),
  $allowedRoles
);

$editActive = $editRow
  ? ((int) ($editRow['is_active'] ?? 1) === 1)
  : true;

$editMustChangePwd = $editRow
  ? ((int) ($editRow['must_change_password'] ?? 0) === 1)
  : true;

$currentUserId = (int) (current_user_id() ?? 0);
$csrf = hpm_user_escape(function_exists('csrf_token') ? (string) csrf_token() : '');
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#062835">

  <title>Manage Users | HPMRMS</title>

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
      color: #1e293b;
      margin: 0;
    }

    .users-main {
      min-height: 100vh;
      margin-left: var(--hpm-sidebar-width, 270px);
      padding: 24px 16px;
      transition: margin-left .25s ease;
    }

    @media (min-width: 768px) {
      .users-main {
        padding: 30px 28px;
      }
    }

    @media (max-width: 768px) {
      .users-main {
        margin-left: 0 !important;
        padding-top: 86px !important;
      }
    }

    .page-container {
      max-width: 1440px;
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
      background: var(--hpm-surface, #ffffff);
      border: 1px solid var(--hpm-border, #e2e8f0);
      border-radius: 16px;
      box-shadow: 0 2px 8px rgba(15, 23, 42, .035);
    }

    .form-label {
      display: block;
      font-size: 12px;
      font-weight: 700;
      color: #475569;
      margin-bottom: 7px;
      letter-spacing: .02em;
    }

    .form-input {
      width: 100%;
      min-height: 43px;
      border: 1px solid #cbd5e1;
      border-radius: 9px;
      padding: 10px 12px;
      background: #fff;
      color: #0f172a;
      font-size: 13px;
      outline: none;
      transition: border-color .2s, box-shadow .2s;
    }

    .form-input:focus {
      border-color: #0d9488;
      box-shadow: 0 0 0 3px rgba(13, 148, 136, .13);
    }

    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 7px;
      min-height: 38px;
      padding: 8px 13px;
      border-radius: 9px;
      font-size: 12px;
      font-weight: 700;
      text-decoration: none;
      transition: all .2s;
      cursor: pointer;
    }

    .btn-primary {
      background: #0f766e;
      color: #fff;
      border: 1px solid #0f766e;
    }

    .btn-primary:hover {
      background: #115e59;
      border-color: #115e59;
    }

    .btn-light {
      background: #fff;
      color: #475569;
      border: 1px solid #e2e8f0;
    }

    .btn-light:hover {
      background: #f8fafc;
    }

    .btn-danger {
      background: #fff;
      color: #dc2626;
      border: 1px solid #fecaca;
    }

    .btn-danger:hover {
      background: #fef2f2;
    }

    .table-head {
      background: #f8fafc;
      color: #64748b;
      font-size: 10px;
      font-weight: 800;
      letter-spacing: .07em;
      text-transform: uppercase;
    }

    .table-cell {
      padding: 14px 16px;
      vertical-align: middle;
      border-bottom: 1px solid #f1f5f9;
    }

    .user-avatar {
      display: flex;
      align-items: center;
      justify-content: center;
      width: 37px;
      height: 37px;
      border-radius: 11px;
      background: #f0fdfa;
      color: #0f766e;
      border: 1px solid #99f6e4;
      font-size: 13px;
      font-weight: 800;
      flex-shrink: 0;
    }

    .stat-card {
      background: var(--hpm-surface, #fff);
      border: 1px solid var(--hpm-border, #e2e8f0);
      border-radius: 14px;
      padding: 17px;
    }

    .checkbox-custom {
      width: 16px;
      height: 16px;
      accent-color: #0f766e;
      cursor: pointer;
    }
  </style>
</head>

<body class="min-h-screen text-slate-800">

  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="users-main">
    <div class="page-container">

      <!-- Hero Banner (Audit & Activity Center style) -->
      <section class="hero-banner mb-7">
        <div class="hero-content">
          <div class="hero-crumb">Dashboard / User Management</div>
          <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-5">
            <div>
              <div class="hero-pill">
                <span class="hero-pill-dot"></span>
                <span>Access Control</span>
              </div>
              <h1 class="text-2xl sm:text-3xl font-extrabold tracking-tight text-white">
                <?= $editRow ? 'Edit User Account' : 'User Management' ?>
              </h1>
              <p class="mt-2 text-sm text-slate-200/90 max-w-2xl leading-relaxed">
                Manage system accounts, RBAC roles, doctor links, account lockouts, and access permissions.
              </p>
            </div>

            <div class="flex flex-wrap items-center gap-2.5 shrink-0">
              <a href="index.php" class="hero-btn-ghost">&larr; Dashboard</a>
              <a href="./manage-users.php" class="hero-btn-teal">+ New User</a>
            </div>
          </div>

          <div class="hero-meta">
            <span>Total Users: <strong><?= number_format($totalUsers) ?></strong></span>
            <span>Showing: <strong><?= count($rows) ?></strong></span>
            <span>Page: <strong><?= $currentPage ?> / <?= $pages ?></strong></span>
            <span>Roles: <strong><?= count($allowedRoles) ?></strong></span>
          </div>
        </div>
      </section>

      <?php render_flash(); ?>

      <?php if (!$hasIsActive): ?>
        <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 flex gap-3">
          <div>
            <h3 class="text-sm font-bold text-amber-900">Account status management unavailable</h3>
            <p class="text-xs text-amber-800 mt-1">
              The <code>is_active</code> column was not found in the users table. Active/Inactive account controls are
              currently unavailable.
            </p>
          </div>
        </div>
      <?php endif; ?>

      <!-- STATISTICS -->
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 mb-7">
        <div class="stat-card">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-slate-500">Total User Accounts</p>
              <h2
                class="text-2xl font-extrabold text-slate-900 mt-2 tabular-nums"><?= number_format($totalUsers) ?></h2>
              <p class="text-[11px] text-slate-400 mt-1">Registered system accounts</p>
            </div>
            <div
              class="w-11 h-11 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center font-bold text-sm">U</div>
          </div>
        </div>

        <div class="stat-card">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-slate-500">Current Page</p>
              <h2 class="text-2xl font-extrabold text-slate-900 mt-2 tabular-nums"><?= count($rows) ?></h2>
              <p class="text-[11px] text-slate-400 mt-1">Accounts displayed on this page</p>
            </div>
            <div
              class="w-11 h-11 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center font-bold text-sm">P</div>
          </div>
        </div>

        <div class="stat-card">
          <div class="flex items-center justify-between">
            <div>
              <p class="text-xs font-semibold text-slate-500">Access Roles</p>
              <h2 class="text-2xl font-extrabold text-slate-900 mt-2 tabular-nums"><?= count($allowedRoles) ?></h2>
              <p class="text-[11px] text-slate-400 mt-1">Defined system role categories</p>
            </div>
            <div
              class="w-11 h-11 rounded-xl bg-violet-50 text-violet-600 flex items-center justify-center font-bold text-sm">R</div>
          </div>
        </div>
      </div>

      <!-- USER FORM -->
      <section class="page-card mb-7 overflow-hidden">
        <div class="px-5 sm:px-6 py-5 border-b border-slate-100 flex items-center justify-between gap-4">
          <div>
            <h2 class="font-bold text-slate-900">
              <?= $editRow ? 'Edit User Account' : 'Create New User' ?>
            </h2>
            <p class="text-xs text-slate-500 mt-1">
              <?= $editRow ? 'Update account information and access settings.' : 'Register a new account for an authorized system user.' ?>
            </p>
          </div>
          <span
            class="hidden sm:inline-flex items-center rounded-full border <?= $editRow ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-teal-200 bg-teal-50 text-teal-800' ?> px-3 py-1 text-[10px] font-bold">
            <?= $editRow ? 'EDIT MODE' : 'NEW ACCOUNT' ?>
          </span>
        </div>

        <form method="post" class="p-5 sm:p-6 space-y-6">
          <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>">
          <?php if ($editRow): ?>
            <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>">
          <?php endif; ?>
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

          <div>
            <div class="flex items-center gap-2 mb-4">
              <span
                class="w-6 h-6 rounded-lg bg-teal-50 text-teal-800 flex items-center justify-center text-xs font-bold">01</span>
              <h3 class="text-sm font-bold text-slate-800">Account Information</h3>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
              <div>
                <label class="form-label" for="username">USERNAME <span class="text-red-500">*</span></label>
                <input id="username" class="form-input" name="username" type="text" placeholder="Enter username"
                  autocomplete="username" value="<?= hpm_user_escape($editRow['username'] ?? '') ?>" required>
              </div>

              <div>
                <label class="form-label" for="email">EMAIL ADDRESS <span class="text-red-500">*</span></label>
                <input id="email" class="form-input" name="email" type="email" placeholder="user@example.com"
                  autocomplete="email" value="<?= hpm_user_escape($editRow['email'] ?? '') ?>" required>
              </div>

              <div>
                <label class="form-label" for="password">
                  PASSWORD
                  <?= $editRow ? '<span class="text-slate-400 font-normal">(Optional)</span>' : '<span class="text-red-500">*</span>' ?>
                </label>
                <input id="password" class="form-input" name="password" type="password" minlength="10"
                  autocomplete="new-password"
                  placeholder="<?= $editRow ? 'Leave blank to keep current' : 'Create a secure password' ?>"
                  <?= $editRow ? '' : 'required' ?>>
                <p class="text-[10px] text-slate-400 mt-2">
                  Minimum 10 characters, uppercase, lowercase, number and symbol.
                </p>
              </div>
            </div>
          </div>

          <div class="border-t border-slate-100"></div>

          <div>
            <div class="flex items-center gap-2 mb-4">
              <span
                class="w-6 h-6 rounded-lg bg-violet-50 text-violet-600 flex items-center justify-center text-xs font-bold">02</span>
              <h3 class="text-sm font-bold text-slate-800">Role &amp; Access Configuration</h3>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
              <div>
                <label class="form-label" for="role">SYSTEM ROLE</label>
                <select id="role" name="role" class="form-input">
                  <?php foreach ($allowedRoles as $r): ?>
                    <option value="<?= hpm_user_escape($r) ?>" <?= $selectedRole === $r ? 'selected' : '' ?>>
                    <?= hpm_user_escape(str_replace('_', ' ', $r)) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <p class="text-[10px] text-slate-400 mt-2">Determines the user's system access level.</p>
              </div>

              <div>
                <label class="form-label" for="linked_doctor_id">LINKED DOCTOR PROFILE</label>
                <select id="linked_doctor_id" name="linked_doctor_id" class="form-input">
                  <option value="">No linked doctor</option>
                  <?php foreach ($doctors as $d): ?>
                    <option value="<?= (int) $d['id'] ?>"
                    <?= $editRow && (int) ($editRow['linked_doctor_id'] ?? 0) === (int) $d['id'] ? 'selected' : '' ?>>
                    <?= hpm_user_escape(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? '')) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <p class="text-[10px] text-slate-400 mt-2">Link this account to a doctor profile when applicable.</p>
              </div>

              <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                <h4 class="text-xs font-bold text-slate-700 mb-3">Account Settings</h4>
                <div class="space-y-3">
                  <?php if ($hasIsActive): ?>
                    <label class="flex items-start gap-3 cursor-pointer">
                      <input type="checkbox" name="is_active" value="1"
                    <?= $editActive ? 'checked' : '' ?> class="checkbox-custom mt-0.5">
                      <span>
                        <span class="block text-xs font-semibold text-slate-700">Active Account</span>
                        <span class="block text-[10px] text-slate-400 mt-0.5">Allow this user to access the system.</span>
                      </span>
                    </label>
                  <?php endif; ?>

                  <?php if ($hasMustChangePwd): ?>
                    <label class="flex items-start gap-3 cursor-pointer">
                      <input type="checkbox" name="must_change_password" value="1"
                    <?= $editMustChangePwd ? 'checked' : '' ?> class="checkbox-custom mt-0.5">
                      <span>
                        <span class="block text-xs font-semibold text-slate-700">Require Password Change</span>
                        <span class="block text-[10px] text-slate-400 mt-0.5">Require a new password at next login.</span>
                      </span>
                    </label>
                  <?php endif; ?>

                  <?php if (!$hasIsActive && !$hasMustChangePwd): ?>
                    <p class="text-xs text-slate-500">No additional account settings are available.</p>
                  <?php endif; ?>
                </div>
              </div>
            </div>
          </div>

          <div
            class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-3 border-t border-slate-100 pt-5">
            <p class="text-[11px] text-slate-400"><span class="text-red-500">*</span> Required fields</p>
            <div class="flex items-center gap-2">
              <?php if ($editRow): ?>
                <a href="./manage-users.php" class="btn btn-light">Cancel</a>
              <?php endif; ?>
              <button type="submit" class="btn btn-primary">
                <?= $editRow ? 'Save Changes' : 'Create Account' ?>
              </button>
            </div>
          </div>
        </form>
      </section>

      <!-- USERS LIST -->
      <section class="page-card overflow-hidden">
        <div class="px-5 sm:px-6 py-5 border-b border-slate-100">
          <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div>
              <div class="flex items-center gap-2">
                <h2 class="text-base font-extrabold text-slate-900">System Users</h2>
                <span
                  class="rounded-full bg-teal-50 text-teal-800 border border-teal-200 px-2.5 py-1 text-[10px] font-bold">
                  <?= number_format($totalUsers) ?> TOTAL
                </span>
              </div>
              <p class="text-xs text-slate-500 mt-1">View and manage registered user accounts.</p>
            </div>

            <form method="get" class="flex flex-col sm:flex-row gap-2">
              <input type="search" name="q" value="<?= hpm_user_escape($searchQuery) ?>" placeholder="Search users..."
                class="form-input sm:w-64">
              <button type="submit" class="btn btn-primary">Search</button>
              <?php if ($searchQuery !== ''): ?>
                <a href="./manage-users.php" class="btn btn-light">Clear</a>
              <?php endif; ?>
            </form>
          </div>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full min-w-[1050px] text-left">
            <thead class="table-head">
              <tr>
                <th class="px-5 py-4">User Account</th>
                <th class="px-4 py-4">Email Address</th>
                <th class="px-4 py-4">System Role</th>
                <th class="px-4 py-4">Doctor Link</th>
                <th class="px-4 py-4">Account Status</th>
                <th class="px-5 py-4 text-right">Actions</th>
              </tr>
            </thead>

            <tbody class="text-sm">
              <?php foreach ($rows as $r): ?>
                <?php
                $isActiveRow = !isset($r['is_active']) || (int) $r['is_active'] === 1;
                $isLockedRow = $hasLockedUntil && hpm_is_locked($r['locked_until'] ?? null);
                $role = hpm_normalize_user_role((string) ($r['role'] ?? 'RECEPTIONIST'), $allowedRoles);
                $roleCls = hpm_role_classes($role);
                $username = (string) ($r['username'] ?? '');
                $initial = strtoupper(function_exists('mb_substr') ? mb_substr($username, 0, 1, 'UTF-8') : substr($username, 0, 1));
                $isCurrentUser = (int) ($r['id'] ?? 0) === $currentUserId;
                ?>
                <tr class="hover:bg-slate-50/80 transition">
                  <td class="table-cell">
                    <div class="flex items-center gap-3">
                      <div class="user-avatar"><?= hpm_user_escape($initial !== '' ? $initial : 'U') ?></div>
                      <div>
                        <div class="flex items-center gap-2">
                          <span class="font-bold text-slate-800"><?= hpm_user_escape($username) ?></span>
                <?php if ($isCurrentUser): ?>
                  <span
                    class="rounded-full bg-teal-50 border border-teal-200 px-2 py-0.5 text-[9px] font-bold text-teal-800">YOU</span>
                <?php endif; ?>
                        </div>
                        <span class="text-[10px] text-slate-400">Account ID: #<?= (int) ($r['id'] ?? 0) ?></span>
                      </div>
                    </div>
                  </td>

                  <td class="table-cell">
                    <span class="text-xs text-slate-600"><?= hpm_user_escape($r['email'] ?? '') ?></span>
                  </td>

                  <td class="table-cell">
                    <span
                      class="inline-flex items-center rounded-lg border px-2.5 py-1 text-[10px] font-extrabold <?= $roleCls ?>">
                <?= hpm_user_escape(str_replace('_', ' ', $role)) ?>
                    </span>
                  </td>

                  <td class="table-cell">
                <?php if (!empty($r['linked_doctor_id'])): ?>
                  <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-700">
                    Doctor #<?= (int) $r['linked_doctor_id'] ?>
                  </span>
                <?php else: ?>
                  <span class="text-xs text-slate-400">Not linked</span>
                <?php endif; ?>
                  </td>

                  <td class="table-cell">
                    <div class="flex flex-wrap items-center gap-1.5">
                <?php if ($isActiveRow): ?>
                  <span
                    class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[10px] font-bold text-emerald-700">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Active
                  </span>
                <?php else: ?>
                  <span
                    class="inline-flex items-center gap-1.5 rounded-full border border-red-200 bg-red-50 px-2.5 py-1 text-[10px] font-bold text-red-700">
                    <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span> Inactive
                  </span>
                <?php endif; ?>

                <?php if ($isLockedRow): ?>
                  <span
                    class="inline-flex items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1 text-[10px] font-bold text-amber-700">
                    Locked
                  </span>
                <?php endif; ?>
                    </div>
                  </td>

                  <td class="table-cell">
                    <div class="flex items-center justify-end gap-1.5 whitespace-nowrap">
                <?php if ($isLockedRow): ?>
                  <form method="post" onsubmit="return confirm('Unlock this user account?');">
                    <input type="hidden" name="action" value="unlock">
                    <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <button type="submit"
                      class="btn border border-amber-200 bg-amber-50 text-amber-700 hover:bg-amber-100">Unlock</button>
                  </form>
                <?php endif; ?>

                <?php if ($hasIsActive && !$isCurrentUser): ?>
                  <form method="post"
                    onsubmit="return confirm('<?= $isActiveRow ? 'Deactivate' : 'Activate' ?> this user account?');">
                    <input type="hidden" name="action" value="toggle_status">
                    <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <button type="submit" class="btn <?= $isActiveRow
                      ? 'border border-amber-200 bg-amber-50 text-amber-700 hover:bg-amber-100'
                      : 'border border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100' ?>">
                  <?= $isActiveRow ? 'Deactivate' : 'Activate' ?>
                    </button>
                  </form>
                <?php endif; ?>

                      <a href="?edit=<?= (int) ($r['id'] ?? 0) ?>"
                        class="btn border border-teal-200 bg-teal-50 text-teal-800 hover:bg-teal-100">Edit</a>

                <?php if (!$isCurrentUser): ?>
                  <form method="post"
                    onsubmit="return confirm('Are you sure you want to delete this user account? This action cannot be undone.');">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int) ($r['id'] ?? 0) ?>">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <button type="submit" class="btn btn-danger">Delete</button>
                  </form>
                <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>

              <?php if (!$rows): ?>
                <tr>
                  <td colspan="6" class="px-5 py-16 text-center">
                    <h3 class="text-sm font-bold text-slate-700">No users found</h3>
                    <p class="text-xs text-slate-400 mt-1">
                <?= $searchQuery !== '' ? 'Try another search term.' : 'No user accounts have been registered yet.' ?>
                    </p>
                <?php if ($searchQuery !== ''): ?>
                  <a href="./manage-users.php"
                    class="text-xs font-bold text-teal-700 hover:text-teal-900 mt-3 inline-block">Clear search</a>
                <?php endif; ?>
                  </td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <div
          class="px-5 sm:px-6 py-4 border-t border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <p class="text-xs text-slate-500">
            Showing <span class="font-bold text-slate-700"><?= count($rows) ?></span> of <span
              class="font-bold text-slate-700"><?= number_format($totalUsers) ?></span> user accounts
          </p>

          <?php if ($pages > 1): ?>
            <nav aria-label="User pagination" class="flex items-center gap-1 flex-wrap">
            <?php if ($currentPage > 1): ?>
              <a href="?page=<?= $currentPage - 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                class="btn btn-light">&larr; Previous</a>
            <?php endif; ?>

            <?php
            $startPage = max(1, $currentPage - 2);
            $endPage = min($pages, $currentPage + 2);
            ?>

            <?php if ($startPage > 1): ?>
              <a href="?page=1&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>" class="btn btn-light">1</a>
              <?php if ($startPage > 2): ?><span class="px-1 text-slate-400">...</span><?php endif; ?>
            <?php endif; ?>

            <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
              <a href="?page=<?= $i ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                aria-current="<?= $i === $currentPage ? 'page' : 'false' ?>"
                class="btn <?= $i === $currentPage ? 'bg-teal-700 text-white border border-teal-700' : 'btn-light' ?>"><?= $i ?></a>
            <?php endfor; ?>

            <?php if ($endPage < $pages): ?>
              <?php if ($endPage < $pages - 1): ?><span class="px-1 text-slate-400">...</span><?php endif; ?>
              <a href="?page=<?= $pages ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                class="btn btn-light"><?= $pages ?></a>
            <?php endif; ?>

            <?php if ($currentPage < $pages): ?>
              <a href="?page=<?= $currentPage + 1 ?>&amp;per=<?= $perPage ?>&amp;q=<?= urlencode($searchQuery) ?>"
                class="btn btn-light">Next &rarr;</a>
            <?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
      </section>

      <footer class="mt-7 pb-5 text-center">
        <p class="text-[10px] text-slate-400">HPMRMS &middot; Hospital Patient and Medical Record Management System</p>
        <p class="text-[10px] text-slate-400 mt-1">User and Access Management</p>
      </footer>
    </div>
  </main>

</body>
</html>