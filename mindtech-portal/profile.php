<?php
require_once __DIR__ . '/includes/auth.php';
require_login();   // available to admin, instructor, and student roles
require_once __DIR__ . '/config/database.php';

$userId = (int) $_SESSION['user_id'];

$uStmt = $pdo->prepare(
    'SELECT id, role, first_name, last_name, username, password_hash, security_question, security_answer_hash, status, created_at
     FROM users
     WHERE id = ?
     LIMIT 1'
);
$uStmt->execute([$userId]);
$account = $uStmt->fetch();

if (!$account) {
    logout_user();
    header('Location: ' . BASE_URL . '/login.php');
    exit;
}

$error            = '';
$firstName        = $account['first_name'];
$lastName         = $account['last_name'];
$username         = $account['username'];
$secQuestions     = security_questions();
$selectedQuestion = $account['security_question'] ?? '';
$hasRecovery      = !empty($account['security_question']) && !empty($account['security_answer_hash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'update_details') {
        $firstName = clean_text($_POST['first_name'] ?? '');
        $lastName  = clean_text($_POST['last_name'] ?? '');
        $username  = strtolower(clean_text($_POST['username'] ?? ''));

        if (!valid_person_name($firstName)) {
            $error = 'Enter a valid first name (letters only, up to 60 characters).';
        } elseif (!valid_person_name($lastName, true)) {
            $error = 'Enter a valid last name (letters only, up to 60 characters).';
        } elseif (!valid_username($username)) {
            $error = 'Username must be 3 to 60 characters, start and end with a letter or number, and contain only letters, numbers, dots, underscores, or hyphens.';
        } else {
            try {
                $upd = $pdo->prepare(
                    'UPDATE users
                     SET first_name = ?, last_name = ?, username = ?
                     WHERE id = ?'
                );
                $upd->execute([$firstName, $lastName, $username, $userId]);

                $changes = [];
                if ($account['username'] !== $username) {
                    $changes[] = 'username "' . $account['username'] . '" → "' . $username . '"';
                }
                if ($account['first_name'] !== $firstName || $account['last_name'] !== $lastName) {
                    $changes[] = 'name "' . trim($account['first_name'] . ' ' . $account['last_name']) . '" → "' . trim($firstName . ' ' . $lastName) . '"';
                }
                if ($changes) {
                    audit_log('profile.update', 'Updated own profile: ' . implode('; ', $changes) . '.', 'user', $userId, $userId, $username);
                }

                $_SESSION['name'] = trim($firstName . ' ' . $lastName);
                $_SESSION['flash_success'] = 'Your profile details have been updated.';
                header('Location: ' . BASE_URL . '/profile.php');
                exit;
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062 || (string) $e->getCode() === '23000') {
                    $error = 'That username is already taken by another account.';
                } else {
                    throw $e;
                }
            }
        }
    } elseif ($action === 'update_password') {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword     = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($currentPassword === '' || !password_verify($currentPassword, $account['password_hash'])) {
            $error = 'Your current password is incorrect.';
        } elseif (strlen($newPassword) < 8 || strlen($newPassword) > 128) {
            $error = 'New password must be between 8 and 128 characters.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'New passwords do not match.';
        } else {
            $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $updPw = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $updPw->execute([$newHash, $userId]);
            audit_log('profile.password_change', 'Changed own password.', 'user', $userId);
            add_notification($userId, 'Password updated', 'Your account password was successfully changed.', BASE_URL . '/profile.php', 'security');

            session_regenerate_id(true);
            $_SESSION['flash_success'] = 'Your password has been updated.';
            header('Location: ' . BASE_URL . '/profile.php');
            exit;
        }
    } elseif ($action === 'update_recovery') {
        $selectedQuestion = trim((string) ($_POST['security_question'] ?? ''));
        $rawAnswer        = (string) ($_POST['security_answer'] ?? '');
        $normAnswer       = normalize_security_answer($rawAnswer);
        $currentPassword  = $_POST['recovery_password'] ?? '';

        if ($currentPassword === '' || !password_verify($currentPassword, $account['password_hash'])) {
            $error = 'Enter your current password to update your recovery question.';
        } elseif (!in_array($selectedQuestion, $secQuestions, true)) {
            $error = 'Select a valid security question from the list.';
        } elseif (str_len($normAnswer) < 2 || str_len($normAnswer) > 120) {
            $error = 'Your security answer must be between 2 and 120 characters.';
        } else {
            $ansHash = password_hash($normAnswer, PASSWORD_DEFAULT);
            $updRec = $pdo->prepare(
                'UPDATE users SET security_question = ?, security_answer_hash = ? WHERE id = ?'
            );
            $updRec->execute([$selectedQuestion, $ansHash, $userId]);
            audit_log('profile.recovery_update', 'Updated self-service password recovery question.', 'user', $userId);
            add_notification($userId, 'Recovery question updated', 'Your self-service password recovery question was updated.', BASE_URL . '/profile.php', 'security');

            $_SESSION['flash_success'] = 'Your password recovery question has been saved. You can now use "Forgot password?" on the login page anytime.';
            header('Location: ' . BASE_URL . '/profile.php?tab=security');
            exit;
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

$pageTitle = 'My profile';
require __DIR__ . '/includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= e(role_home($_SESSION['role'])) ?>">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-2">
    <div>
      <h1>Profile</h1>
      <p>Update your name, username, and account password.</p>
    </div>
    <span class="text-secondary small">
      Role: <span class="role-tag ms-1"><?= e($account['role']) ?></span>
      &middot; Registered <?= e(date('M j, Y', strtotime($account['created_at']))) ?>
    </span>
  </div>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php $pwActive = in_array($_POST['action'] ?? '', ['update_password', 'update_recovery'], true) || (($_GET['tab'] ?? '') === 'security'); ?>
<div class="mx-auto" style="max-width: 680px;">
  <section class="records" aria-label="Profile settings">
    <div class="records-title pb-0 border-bottom-0">
      <ul class="nav nav-tabs card-header-tabs" role="tablist">
        <li class="nav-item" role="presentation">
          <button class="nav-link <?= !$pwActive ? 'active' : '' ?>" id="tab-details" data-bs-toggle="tab" data-bs-target="#pane-details" type="button" role="tab" aria-selected="<?= !$pwActive ? 'true' : 'false' ?>">
            <i class="bi bi-person me-1" aria-hidden="true"></i> Account details
          </button>
        </li>
        <li class="nav-item" role="presentation">
          <button class="nav-link <?= $pwActive ? 'active' : '' ?>" id="tab-password" data-bs-toggle="tab" data-bs-target="#pane-password" type="button" role="tab" aria-selected="<?= $pwActive ? 'true' : 'false' ?>">
            <i class="bi bi-shield-lock me-1" aria-hidden="true"></i> Security &amp; password
          </button>
        </li>
      </ul>
    </div>

    <div class="tab-content border-top">
      <div class="tab-pane fade <?= !$pwActive ? 'show active' : '' ?>" id="pane-details" role="tabpanel" aria-labelledby="tab-details">
        <form method="post" class="p-3 p-md-4" novalidate>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="update_details">

          <div class="row g-3 mb-3">
            <div class="col-sm-6">
              <label for="first_name" class="form-label">First name</label>
              <input id="first_name" name="first_name" type="text" class="form-control"
                     maxlength="60" value="<?= e($firstName) ?>" autocomplete="given-name" required>
            </div>
            <div class="col-sm-6">
              <label for="last_name" class="form-label">Last name</label>
              <input id="last_name" name="last_name" type="text" class="form-control"
                     maxlength="60" value="<?= e($lastName) ?>" autocomplete="family-name">
            </div>
          </div>

          <div class="mb-4">
            <label for="username" class="form-label">Username</label>
            <input id="username" name="username" type="text" class="form-control"
                   maxlength="60" value="<?= e($username) ?>" autocomplete="username" required>
            <div class="form-text">3–60 characters (letters, numbers, dots, underscores, or hyphens).</div>
          </div>

          <button type="submit" class="btn btn-primary">
            <i class="bi bi-check2-circle me-1" aria-hidden="true"></i> Save account details
          </button>
        </form>
      </div>

      <div class="tab-pane fade <?= $pwActive ? 'show active' : '' ?>" id="pane-password" role="tabpanel" aria-labelledby="tab-password">
        <form method="post" class="p-3 p-md-4" novalidate>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="update_password">

          <div class="mb-3">
            <label for="current_password" class="form-label">Current password</label>
            <input id="current_password" name="current_password" type="password" class="form-control"
                   autocomplete="current-password" required>
          </div>

          <div class="mb-3">
            <label for="new_password" class="form-label">New password</label>
            <div class="input-group">
              <input id="new_password" name="new_password" type="password" class="form-control"
                     minlength="8" maxlength="128" placeholder="At least 8 characters"
                     autocomplete="new-password" required>
              <button class="btn btn-outline-secondary fs-6" type="button" id="toggleNewPw" aria-pressed="false">Show</button>
            </div>
          </div>

          <div class="mb-4">
            <label for="confirm_password" class="form-label">Confirm new password</label>
            <input id="confirm_password" name="confirm_password" type="password" class="form-control"
                   minlength="8" maxlength="128" placeholder="Re-enter new password"
                   autocomplete="new-password" required>
          </div>

          <button type="submit" class="btn btn-primary">
            <i class="bi bi-shield-lock me-1" aria-hidden="true"></i> Update password
          </button>
        </form>

        <hr class="my-0">

        <form method="post" class="p-3 p-md-4" novalidate>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="update_recovery">

          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
              <h2 class="h6 fw-bold mb-0">Password recovery question</h2>
              <p class="text-secondary small mb-0">Allows you to reset your own password from the login page if you forget it.</p>
            </div>
            <?php if ($hasRecovery): ?>
              <span class="badge text-bg-success"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Configured</span>
            <?php else: ?>
              <span class="badge text-bg-warning"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>Not set</span>
            <?php endif; ?>
          </div>

          <div class="mb-3">
            <label for="security_question" class="form-label">Security question</label>
            <select id="security_question" name="security_question" class="form-select" required>
              <option value="">— Choose a question —</option>
              <?php foreach ($secQuestions as $qOpt): ?>
                <option value="<?= e($qOpt) ?>" <?= $selectedQuestion === $qOpt ? 'selected' : '' ?>><?= e($qOpt) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="mb-3">
            <label for="security_answer" class="form-label">Security answer</label>
            <input id="security_answer" name="security_answer" type="text" class="form-control"
                   maxlength="120" placeholder="<?= $hasRecovery ? 'Enter new answer to update' : 'Enter your answer (case-insensitive)' ?>"
                   autocomplete="off" required>
            <div class="form-text">Answers are stored securely hashed and checked case-insensitively.</div>
          </div>

          <div class="mb-4">
            <label for="recovery_password" class="form-label">Current password</label>
            <input id="recovery_password" name="recovery_password" type="password" class="form-control"
                   autocomplete="current-password" required>
          </div>

          <button type="submit" class="btn btn-outline-primary">
            <i class="bi bi-key me-1" aria-hidden="true"></i> <?= $hasRecovery ? 'Update recovery question' : 'Save recovery question' ?>
          </button>
        </form>
      </div>
    </div>
  </section>
</div>

<script>
  const newPw = document.getElementById('new_password'), toggleBtn = document.getElementById('toggleNewPw');
  if (newPw && toggleBtn) {
    toggleBtn.addEventListener('click', () => {
      const show = newPw.type === 'password';
      newPw.type = show ? 'text' : 'password';
      toggleBtn.textContent = show ? 'Hide' : 'Show';
      toggleBtn.setAttribute('aria-pressed', show);
    });
  }
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
