<?php
require_once __DIR__ . '/../config/rbac.php';
require_once __DIR__ . '/../database.php';
require_any_role([ROLE_ADMIN]);

$doctors = doctors_options();
$allowedRoles = ['ADMIN', 'RECEPTIONIST', 'DOCTOR', 'NURSE', 'LAB_TECH', 'MRO'];
$hasIsActive = db_has_column('users', 'is_active');
$hasMustChangePwd = db_has_column('users', 'must_change_password');
$hasLockedUntil = db_has_column('users', 'locked_until');

function hpm_normalize_user_role(string $role, array $allowedRoles): string
{
  $normalized = normalize_role_code($role);
  if ($normalized === 'STAFF') {
    $normalized = 'RECEPTIONIST';
  }
  if (in_array($normalized, $allowedRoles, true)) {
    return $normalized;
  }
  return 'RECEPTIONIST';
}

function hpm_is_locked(?string $lockedUntil): bool
{
  if (!$lockedUntil) {
    return false;
  }
  $ts = strtotime($lockedUntil);
  return $ts !== false && $ts > time();
}

// CREATE USER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create') {
  verify_csrf_or_die();

  $username = trim((string) ($_POST['username'] ?? ''));
  $email = trim((string) ($_POST['email'] ?? ''));
  $password = (string) ($_POST['password'] ?? '');
  $role = hpm_normalize_user_role((string) ($_POST['role'] ?? 'RECEPTIONIST'), $allowedRoles);
  $linkDoc = ($_POST['linked_doctor_id'] ?? '') !== '' ? (int) $_POST['linked_doctor_id'] : null;
  $isActive = isset($_POST['is_active']) ? 1 : 0;
  $mustChangePwd = isset($_POST['must_change_password']) ? 1 : 1;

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
      $newId = create_user($username, $email, $password, $role, $linkDoc);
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
        $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
      }

      audit_log($pdo, 'USER_CREATE', 'users', (string) $newId, null, [
        'username' => $username,
        'role' => $role,
        'is_active' => $isActive,
        'must_change_password' => $mustChangePwd,
      ]);
      flash_add('success', 'User created.');
    } catch (Throwable $e) {
      flash_add('error', 'Could not create user (duplicate username/email or DB constraint).');
    }
  }

  redirect('./manage-users.php');
}

// UPDATE USER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update') {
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
      }

      if ($newPassword !== '' && function_exists('validate_password_policy')) {
        $pwdErrors = validate_password_policy($newPassword);
        if (!empty($pwdErrors)) {
          flash_add('error', implode(' ', $pwdErrors));
          redirect('./manage-users.php?edit=' . $id);
        }
      }

      $role = hpm_normalize_user_role((string) ($_POST['role'] ?? ($oldRow['role'] ?? 'RECEPTIONIST')), $allowedRoles);
      $linkDoc = ($_POST['linked_doctor_id'] ?? '') !== '' ? (int) $_POST['linked_doctor_id'] : null;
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
        $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
      }

      audit_log($pdo, 'USER_UPDATE', 'users', (string) $id, [
        'username' => $oldRow['username'] ?? null,
        'role' => $oldRow['role'] ?? null,
        'is_active' => $oldRow['is_active'] ?? null,
      ], [
        'username' => $payload['username'],
        'role' => $role,
        'is_active' => $isActive,
        'password_rotated' => $newPassword !== '',
      ]);
      flash_add('success', 'User updated.');
    } catch (Throwable $e) {
      flash_add('error', 'Could not update user.');
    }
  }

  redirect('./manage-users.php');
}

// TOGGLE ACTIVE / INACTIVE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_status') {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);
  $currentId = (int) (current_user_id() ?? 0);

  if (!$hasIsActive) {
    flash_add('error', 'is_active column is missing in users table.');
    redirect('./manage-users.php');
  }

  if ($id > 0 && $id === $currentId) {
    flash_add('error', 'You cannot deactivate your own account.');
    redirect('./manage-users.php');
  }

  if ($id > 0) {
    try {
      $row = users_get($id);
      if ($row) {
        $oldActive = (int) ($row['is_active'] ?? 1);
        $nextStatus = $oldActive === 1 ? 0 : 1;
        $pdo = db();
        $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$nextStatus, $id]);
        audit_log($pdo, 'USER_STATUS_TOGGLE', 'users', (string) $id, ['is_active' => $oldActive], ['is_active' => $nextStatus]);
        flash_add('success', $nextStatus === 1 ? 'User activated.' : 'User deactivated.');
      }
    } catch (Throwable $e) {
      flash_add('error', 'Could not change user status.');
    }
  }

  redirect('./manage-users.php');
}

// UNLOCK ACCOUNT
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlock') {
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
      audit_log($pdo, 'USER_UNLOCK', 'users', (string) $id, ['locked' => true], ['locked' => false]);
      flash_add('success', 'User account unlocked.');
    } catch (Throwable $e) {
      flash_add('error', 'Could not unlock account.');
    }
  }

  redirect('./manage-users.php');
}

// DELETE USER - POST + CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
  verify_csrf_or_die();

  $id = (int) ($_POST['id'] ?? 0);
  $currentId = (int) (current_user_id() ?? 0);

  if ($id > 0 && $id === $currentId) {
    flash_add('error', 'You cannot delete your own account.');
    redirect('./manage-users.php');
  }

  if ($id > 0) {
    try {
      $oldRow = users_get($id);
      users_delete($id);
      audit_log(db(), 'USER_DELETE', 'users', (string) $id, $oldRow, null);
      flash_add('success', 'User deleted.');
    } catch (Throwable $e) {
      flash_add('error', 'Could not delete user (account may be referenced by clinical/audit records).');
    }
  }

  redirect('./manage-users.php');
}

// PAGINATION AND DATA
$p = get_pagination_params(10);
$data = users_list($p['q'], $p['limit'], $p['offset']);
$rows = $data['rows'];
$pages = (int) ceil(max(1, (int) $data['total']) / $p['per']);

$editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
$editRow = $editId ? users_get($editId) : null;
$selectedRole = hpm_normalize_user_role((string) ($editRow['role'] ?? 'RECEPTIONIST'), $allowedRoles);
$editActive = $editRow ? ((int) ($editRow['is_active'] ?? 1) === 1) : true;
$editMustChangePwd = $editRow ? ((int) ($editRow['must_change_password'] ?? 0) === 1) : true;
?>
<!doctype html>
<html>

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Manage Users</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-50">
  <?php include __DIR__ . '/sidebar.php'; ?>

  <main class="md:ml-64 max-w-6xl mx-auto p-6">

    <div class="mb-6">
      <a class="text-blue-600 hover:underline" href="index.php">&larr; Back</a>
    </div>

    <div class="flex items-center justify-between gap-4">
      <h2 class="text-xl font-semibold">
        <?= $editRow ? 'Edit User' : 'Create User' ?>
      </h2>

      <a href="./manage-users.php"
        class="inline-flex items-center px-3 py-2 rounded bg-emerald-600 text-white hover:bg-emerald-700">
        New User
      </a>
    </div>

    <?php render_flash(); ?>

    <?php if (!$hasIsActive): ?>
      <div class="mb-4 rounded border border-amber-200 bg-amber-50 text-amber-900 px-3 py-2 text-sm">
        Note: <code>is_active</code> column was not found in <code>users</code>. Run SQL to enable Active/Inactive toggle.
      </div>
    <?php endif; ?>

    <form method="get" class="mb-4 flex gap-2">
      <input class="border rounded px-3 py-2" name="q" placeholder="Search..."
        value="<?= htmlspecialchars($p['q']) ?>" />
      <button class="rounded bg-blue-600 text-white px-3 py-2">Search</button>
    </form>

    <!-- CREATE / UPDATE FORM -->
    <form method="post" class="bg-white border rounded p-4 space-y-4">
      <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'create' ?>" />
      <?php if ($editRow): ?>
        <input type="hidden" name="id" value="<?= (int) $editRow['id'] ?>" />
      <?php endif; ?>

      <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <label class="block text-sm">
          Username
          <input class="w-full border rounded px-3 py-2" name="username"
            value="<?= htmlspecialchars($editRow['username'] ?? '') ?>" required />
        </label>

        <label class="block text-sm">
          Email
          <input class="w-full border rounded px-3 py-2" name="email" type="email"
            value="<?= htmlspecialchars($editRow['email'] ?? '') ?>" required />
        </label>

        <label class="block text-sm">
          Password <?= $editRow ? '(leave blank to keep)' : '' ?>
          <input class="w-full border rounded px-3 py-2" name="password" type="password" minlength="10" <?= $editRow ? '' : 'required' ?> />
          <span class="text-xs text-slate-500">Min 10 chars, upper, lower, number, symbol.</span>
        </label>

        <label class="block text-sm">
          Role
          <select name="role" class="border rounded px-3 py-2 w-full">
            <?php foreach ($allowedRoles as $r): ?>
              <option value="<?= $r ?>" <?= $selectedRole === $r ? 'selected' : '' ?>>
                <?= htmlspecialchars($r) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>

        <label class="block text-sm">
          Linked Doctor (optional)
          <select name="linked_doctor_id" class="border rounded px-3 py-2 w-full">
            <option value="">-- None --</option>
            <?php foreach ($doctors as $d): ?>
              <option value="<?= (int) $d['id'] ?>" <?= $editRow && (int) ($editRow['linked_doctor_id'] ?? 0) === (int) $d['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($d['first_name'] . ' ' . $d['last_name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>

        <div class="space-y-2 pt-2">
          <?php if ($hasIsActive): ?>
            <label class="flex items-center gap-2 text-sm">
              <input type="checkbox" name="is_active" value="1" <?= $editActive ? 'checked' : '' ?>
                class="rounded border" />
              <span>Active account</span>
            </label>
          <?php endif; ?>
          <?php if ($hasMustChangePwd): ?>
            <label class="flex items-center gap-2 text-sm">
              <input type="checkbox" name="must_change_password" value="1" <?= $editMustChangePwd ? 'checked' : '' ?>
                class="rounded border" />
              <span>Require password change on next login</span>
            </label>
          <?php endif; ?>
        </div>
      </div>

      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">

      <div class="flex items-center gap-2">
        <button class="rounded bg-blue-600 text-white px-3 py-2">
          <?= $editRow ? 'Update' : 'Create' ?>
        </button>
        <?php if ($editRow): ?>
          <a class="text-slate-600 hover:underline" href="./manage-users.php">Cancel</a>
        <?php endif; ?>
      </div>
    </form>

    <!-- USERS TABLE -->
    <h2 class="text-xl font-semibold mt-8">Users</h2>

    <div class="overflow-x-auto rounded border bg-white mt-4">
      <table class="min-w-full text-sm">
        <thead class="bg-slate-50 text-slate-700">
          <tr>
            <th class="text-left px-4 py-2">ID</th>
            <th class="text-left px-4 py-2">Username</th>
            <th class="text-left px-4 py-2">Email</th>
            <th class="text-left px-4 py-2">Role</th>
            <th class="text-left px-4 py-2">Linked Doctor</th>
            <th class="text-left px-4 py-2">Status</th>
            <th class="px-4 py-2"></th>
          </tr>
        </thead>

        <tbody class="divide-y">
          <?php foreach ($rows as $r): ?>
            <?php
            $isActiveRow = !isset($r['is_active']) || (int) $r['is_active'] === 1;
            $isLockedRow = $hasLockedUntil && hpm_is_locked($r['locked_until'] ?? null);
            $role = hpm_normalize_user_role((string) ($r['role'] ?? 'RECEPTIONIST'), $allowedRoles);
            $roleCls = 'border px-2 py-0.5 rounded text-xs';
            if ($role === 'ADMIN') {
              $roleCls .= ' border-purple-200 bg-purple-50 text-purple-700';
            } elseif ($role === 'DOCTOR') {
              $roleCls .= ' border-sky-200 bg-sky-50 text-sky-700';
            } elseif ($role === 'NURSE') {
              $roleCls .= ' border-teal-200 bg-teal-50 text-teal-700';
            } elseif ($role === 'LAB_TECH') {
              $roleCls .= ' border-amber-200 bg-amber-50 text-amber-700';
            } elseif ($role === 'MRO') {
              $roleCls .= ' border-indigo-200 bg-indigo-50 text-indigo-700';
            } else {
              $roleCls .= ' border-emerald-200 bg-emerald-50 text-emerald-700';
            }
            ?>
            <tr>
              <td class="px-4 py-2"><?= (int) $r['id'] ?></td>
              <td class="px-4 py-2"><?= htmlspecialchars($r['username']) ?></td>
              <td class="px-4 py-2"><?= htmlspecialchars($r['email']) ?></td>
              <td class="px-4 py-2">
                <span class="<?= $roleCls ?>"><?= htmlspecialchars($role) ?></span>
              </td>
              <td class="px-4 py-2"><?= htmlspecialchars((string) ($r['linked_doctor_id'] ?? '')) ?></td>
              <td class="px-4 py-2 space-x-1">
                <span
                  class="inline-flex px-2 py-0.5 rounded text-xs border <?= $isActiveRow ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-red-50 text-red-700 border-red-200' ?>">
                  <?= $isActiveRow ? 'Active' : 'Inactive' ?>
                </span>
                <?php if ($isLockedRow): ?>
                  <span class="inline-flex px-2 py-0.5 rounded text-xs border bg-amber-50 text-amber-800 border-amber-200">
                    Locked
                  </span>
                <?php endif; ?>
              </td>
              <td class="px-4 py-2 text-right space-x-2 whitespace-nowrap">
                <?php if ($isLockedRow): ?>
                  <form method="post" class="inline">
                    <input type="hidden" name="action" value="unlock">
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <button type="submit"
                      class="inline-flex items-center px-2.5 py-1 rounded border border-amber-300 text-amber-800 hover:bg-amber-50">
                      Unlock
                    </button>
                  </form>
                <?php endif; ?>

                <?php if ($hasIsActive): ?>
                  <form method="post" class="inline">
                    <input type="hidden" name="action" value="toggle_status">
                    <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <button type="submit"
                      class="inline-flex items-center px-2.5 py-1 rounded border <?= $isActiveRow ? 'border-amber-200 text-amber-700 hover:bg-amber-50' : 'border-emerald-200 text-emerald-700 hover:bg-emerald-50' ?>">
                      <?= $isActiveRow ? 'Deactivate' : 'Activate' ?>
                    </button>
                  </form>
                <?php endif; ?>

                <a class="inline-flex items-center px-2.5 py-1 rounded border border-blue-200 text-blue-700 hover:bg-blue-50"
                  href="?edit=<?= (int) $r['id'] ?>">
                  Edit
                </a>

                <form method="post" class="inline" onsubmit="return confirm('Delete user?')">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                  <button type="submit"
                    class="inline-flex items-center px-2.5 py-1 rounded border border-red-200 text-red-700 hover:bg-red-50">
                    Delete
                  </button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>

          <?php if (!$rows): ?>
            <tr>
              <td class="px-4 py-3" colspan="7">No rows</td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if ($pages > 1): ?>
      <nav aria-label="pagination" class="mt-4">
        <ul class="flex gap-2">
          <?php for ($i = 1; $i <= $pages; $i++): ?>
            <li>
              <a class="px-3 py-1 rounded border <?= $i === $p['page'] ? 'bg-blue-600 text-white border-blue-600' : 'hover:bg-slate-100' ?>"
                href="?page=<?= $i ?>&per=<?= $p['per'] ?>&q=<?= urlencode($p['q']) ?>">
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