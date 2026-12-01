<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only administrators can manage user accounts
require_once __DIR__ . '/../config/database.php';

$adminId = (int) $_SESSION['user_id'];
$roles = [
    'student'    => 'Student',
    'instructor' => 'Instructor',
    'admin'      => 'Admin',
];

$error     = '';
$firstName = '';
$lastName  = '';
$username  = '';
$role      = 'student';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'create_user') {
        $role      = $_POST['role'] ?? '';
        $firstName = clean_text($_POST['first_name'] ?? '');
        $lastName  = clean_text($_POST['last_name'] ?? '');
        $username  = strtolower(clean_text($_POST['username'] ?? ''));
        $password  = $_POST['password'] ?? '';

        if (!isset($roles[$role])) {
            $error = 'Select a valid account role.';
        } elseif (!valid_person_name($firstName)) {
            $error = 'Enter a valid first name (letters only, up to 60 characters).';
        } elseif (!valid_person_name($lastName)) {
            $error = 'Enter a valid last name (letters only, up to 60 characters).';
        } elseif (!valid_username($username)) {
            $error = 'Username must be 3 to 60 characters, start and end with a letter or number, and contain only letters, numbers, dots, underscores, or hyphens.';
        } elseif (strlen($password) < 8 || strlen($password) > 128) {
            $error = 'Password must be between 8 and 128 characters.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            try {
                $ins = $pdo->prepare(
                    'INSERT INTO users (role, first_name, last_name, username, password_hash, status)
                     VALUES (?, ?, ?, ?, ?, "active")'
                );
                $ins->execute([$role, $firstName, $lastName, $username, $hash]);
                $newUserId = (int) $pdo->lastInsertId();
                audit_log('user.create', 'Created ' . $role . ' account "' . $username . '".', 'user', $newUserId);
                add_notification($newUserId, 'Account created', 'Welcome to MindTech Synergy. Your ' . $role . ' account is now active.', BASE_URL . '/profile.php', 'system');

                $_SESSION['flash_success'] = ucfirst($role) . ' account created for ' . $username . '.';
                header('Location: ' . BASE_URL . '/admin/users.php');
                exit;
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062 || (string) $e->getCode() === '23000') {
                    $error = 'An account with that username already exists.';
                } else {
                    throw $e;
                }
            }
        }
    } elseif ($action === 'toggle_status') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId === $adminId) {
            $error = 'You cannot deactivate your own administrator account.';
        } else {
            $uStmt = $pdo->prepare('SELECT id, username, status FROM users WHERE id = ? LIMIT 1');
            $uStmt->execute([$targetId]);
            $target = $uStmt->fetch();

            if ($target) {
                $newStatus = $target['status'] === 'active' ? 'inactive' : 'active';
                $upd = $pdo->prepare('UPDATE users SET status = ? WHERE id = ?');
                $upd->execute([$newStatus, $targetId]);
                audit_log('user.status_change', 'Set account "' . $target['username'] . '" to ' . $newStatus . ' (was ' . $target['status'] . ').', 'user', $targetId);

                $_SESSION['flash_success'] = 'Account ' . $target['username'] . ' is now ' . $newStatus . '.';
                header('Location: ' . BASE_URL . '/admin/users.php');
                exit;
            }
        }
    } elseif ($action === 'reset_password') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $newPass  = $_POST['new_password'] ?? '';

        if (strlen($newPass) < 8 || strlen($newPass) > 128) {
            $error = 'New password must be between 8 and 128 characters.';
        } else {
            $uStmt = $pdo->prepare('SELECT id, username FROM users WHERE id = ? LIMIT 1');
            $uStmt->execute([$targetId]);
            $target = $uStmt->fetch();

            if ($target) {
                $upd = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                $upd->execute([password_hash($newPass, PASSWORD_DEFAULT), $targetId]);
                audit_log('user.password_reset', 'Reset password for account "' . $target['username'] . '".', 'user', $targetId);
                add_notification($targetId, 'Password reset', 'Your account password was updated by an administrator.', BASE_URL . '/profile.php', 'security');

                $_SESSION['flash_success'] = 'Password updated for ' . $target['username'] . '.';
                header('Location: ' . BASE_URL . '/admin/users.php');
                exit;
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// Optional role filter
$roleFilter = $_GET['role'] ?? 'all';
if (!isset($roles[$roleFilter])) {
    $roleFilter = 'all';
}

if ($roleFilter === 'all') {
    $stmt = $pdo->query(
        'SELECT id, role, first_name, last_name, username, status, created_at
         FROM users
         ORDER BY role ASC, last_name ASC, first_name ASC, id DESC'
    );
    $users = $stmt->fetchAll();
} else {
    $stmt = $pdo->prepare(
        'SELECT id, role, first_name, last_name, username, status, created_at
         FROM users
         WHERE role = ?
         ORDER BY last_name ASC, first_name ASC, id DESC'
    );
    $stmt->execute([$roleFilter]);
    $users = $stmt->fetchAll();
}

$resetUser = null;
$resetId = isset($_GET['reset']) ? (int) $_GET['reset'] : 0;
if ($resetId > 0) {
    foreach ($users as $u) {
        if ((int) $u['id'] === $resetId) {
            $resetUser = $u;
            break;
        }
    }
}

$pageTitle = 'Accounts';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/admin/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Accounts</h1>
      <p>Register instructor, student, and administrator accounts, reset passwords, or deactivate access.</p>
    </div>
    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createUserModal">
      <i class="bi bi-person-plus me-1" aria-hidden="true"></i> Create account
    </button>
  </div>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($resetUser): ?>
  <section class="records mb-4" aria-labelledby="reset-pw-heading">
    <div class="records-title d-flex justify-content-between align-items-center">
      <span id="reset-pw-heading">Reset password — <?= e($resetUser['username']) ?></span>
      <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/admin/users.php?role=<?= e($roleFilter) ?>">Cancel</a>
    </div>
    <form method="post" class="p-3 p-md-4 row g-3 align-items-end" novalidate>
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="reset_password">
      <input type="hidden" name="user_id" value="<?= (int) $resetUser['id'] ?>">
      <div class="col-sm-8">
        <label for="new_password" class="form-label">New password for <?= e(trim($resetUser['first_name'] . ' ' . $resetUser['last_name'])) ?></label>
        <input id="new_password" name="new_password" type="password" class="form-control"
               minlength="8" placeholder="At least 8 characters" autocomplete="new-password" required>
      </div>
      <div class="col-sm-4">
        <button type="submit" class="btn btn-primary w-100">Save password</button>
      </div>
    </form>
  </section>
<?php endif; ?>

<section class="records" aria-labelledby="accounts-list-heading">
  <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span id="accounts-list-heading">Registered accounts (<?= count($users) ?>)</span>
    <div class="btn-group btn-group-sm" role="group" aria-label="Filter by role">
      <a class="btn <?= $roleFilter === 'all' ? 'btn-primary' : 'btn-outline-secondary' ?>"
         href="<?= BASE_URL ?>/admin/users.php?role=all">All</a>
      <?php foreach ($roles as $rKey => $rLabel): ?>
        <a class="btn <?= $roleFilter === $rKey ? 'btn-primary' : 'btn-outline-secondary' ?>"
           href="<?= BASE_URL ?>/admin/users.php?role=<?= e($rKey) ?>"><?= e($rLabel) ?>s</a>
      <?php endforeach; ?>
    </div>
  </div>

  <?php if (empty($users)): ?>
    <div class="p-4 text-secondary">No accounts match this filter.</div>
  <?php else: ?>
    <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <div class="input-group input-group-sm" style="max-width: 260px;">
          <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
          <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search name or username..." aria-label="Search accounts">
        </div>
        <div class="d-flex align-items-center gap-1">
          <label for="sortUsers" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
          <select id="sortUsers" class="form-select form-select-sm table-sort-select" style="width: auto;">
            <option value="name-asc">Name (A–Z)</option>
            <option value="name-desc">Name (Z–A)</option>
            <option value="role-asc">Role (A–Z)</option>
            <option value="status-desc">Active first</option>
            <option value="status-asc">Inactive first</option>
          </select>
        </div>
      </div>
      <span class="small text-secondary table-search-count" data-label="accounts">Showing <?= count($users) ?> accounts</span>
    </div>

    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th scope="col" class="ps-3">Name &amp; username</th>
            <th scope="col">Role</th>
            <th scope="col">Status</th>
            <th scope="col" class="pe-3 text-end">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($users as $u):
            $uid = (int) $u['id'];
            $isActive = $u['status'] === 'active';
          ?>
            <tr data-name="<?= e(trim($u['first_name'] . ' ' . $u['last_name'])) ?>"
                data-role="<?= e($u['role']) ?>"
                data-status="<?= $isActive ? 1 : 0 ?>">
              <td class="ps-3">
                <div class="fw-semibold"><?= e(trim($u['first_name'] . ' ' . $u['last_name'])) ?></div>
                <div class="text-secondary small"><?= e($u['username']) ?></div>
              </td>
              <td><span class="role-tag"><?= e($u['role']) ?></span></td>
              <td>
                <?php if ($isActive): ?>
                  <span class="badge text-bg-success">Active</span>
                <?php else: ?>
                  <span class="badge text-bg-secondary">Inactive</span>
                <?php endif; ?>
              </td>
              <td class="pe-3 text-end">
                <div class="d-inline-flex gap-1">
                  <a class="btn btn-outline-secondary btn-sm"
                     href="<?= BASE_URL ?>/admin/users.php?role=<?= e($roleFilter) ?>&reset=<?= $uid ?>">
                    Password
                  </a>
                  <?php if ($uid !== $adminId): ?>
                    <form method="post" class="d-inline">
                      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                      <input type="hidden" name="action" value="toggle_status">
                      <input type="hidden" name="user_id" value="<?= $uid ?>">
                      <button type="submit" class="btn <?= $isActive ? 'btn-outline-danger' : 'btn-outline-success' ?> btn-sm">
                        <?= $isActive ? 'Deactivate' : 'Activate' ?>
                      </button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- Create Account Modal -->
<div class="modal fade" id="createUserModal" tabindex="-1" aria-labelledby="new-account-heading" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h2 class="modal-title fs-5" id="new-account-heading">Create an account</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <form method="post" novalidate>
        <div class="modal-body">
          <?php if ($error !== '' && ($_POST['action'] ?? '') === 'create_user'): ?>
            <div class="alert alert-danger py-2 small" role="alert"><?= e($error) ?></div>
          <?php endif; ?>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="create_user">

          <div class="mb-3">
            <label for="role" class="form-label">Role</label>
            <select id="role" name="role" class="form-select" required>
              <?php foreach ($roles as $rKey => $rLabel): ?>
                <option value="<?= e($rKey) ?>" <?= $role === $rKey ? 'selected' : '' ?>><?= e($rLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="row g-2 mb-3">
            <div class="col-6">
              <label for="first_name" class="form-label">First name</label>
              <input id="first_name" name="first_name" type="text" class="form-control" maxlength="60"
                     value="<?= e($firstName) ?>" required>
            </div>
            <div class="col-6">
              <label for="last_name" class="form-label">Last name</label>
              <input id="last_name" name="last_name" type="text" class="form-control" maxlength="60"
                     value="<?= e($lastName) ?>" required>
            </div>
          </div>

          <div class="mb-3">
            <label for="username" class="form-label">Username</label>
            <input id="username" name="username" type="text" class="form-control" maxlength="60"
                   placeholder="e.g. jdelacruz" value="<?= e($username) ?>" required>
          </div>

          <div class="mb-0">
            <label for="password" class="form-label">Initial password</label>
            <input id="password" name="password" type="password" class="form-control"
                   minlength="8" placeholder="At least 8 characters" autocomplete="new-password" required>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary">
            <i class="bi bi-person-plus me-1" aria-hidden="true"></i> Create account
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php if ($error !== '' && ($_POST['action'] ?? '') === 'create_user'): ?>
  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const el = document.getElementById('createUserModal');
      if (el && typeof bootstrap !== 'undefined') new bootstrap.Modal(el).show();
    });
  </script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>