<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';

if (is_logged_in()) {
    header('Location: ' . role_home($_SESSION['role']));
    exit;
}

$mode = (($_GET['mode'] ?? ($_POST['action'] ?? 'login')) === 'register') ? 'register' : 'login';

$error       = '';
$username    = $_SESSION['registered_username'] ?? '';
$firstName   = '';
$lastName    = '';
$regUsername = '';
unset($_SESSION['registered_username']);

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

$notice = isset($_GET['timeout']) ? 'You were logged out after 30 minutes of inactivity. Please log in again.'
        : (isset($_GET['loggedout']) ? 'You have been logged out.' : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'login';
    $mode   = ($action === 'register') ? 'register' : 'login';

    // Basic brute-force throttle: 5 failures, then a 60-second wait
    if (time() < ($_SESSION['locked_until'] ?? 0)) {
        $error = 'Too many attempts. Wait a minute and try again.';
    } elseif (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'register') {
        // Self-registration is strictly restricted to the 'student' role
        $firstName   = clean_text($_POST['first_name'] ?? '');
        $lastName    = clean_text($_POST['last_name'] ?? '');
        $regUsername = strtolower(clean_text($_POST['username'] ?? ''));
        $password    = $_POST['password'] ?? '';
        $confirm     = $_POST['confirm_password'] ?? '';

        if (!valid_person_name($firstName)) {
            $error = 'Enter a valid first name (letters only, up to 60 characters).';
        } elseif (!valid_person_name($lastName)) {
            $error = 'Enter a valid last name (letters only, up to 60 characters).';
        } elseif (!valid_username($regUsername)) {
            $error = 'Username must be 3 to 60 characters, start and end with a letter or number, and contain only letters, numbers, dots, underscores, or hyphens.';
        } elseif (strlen($password) < 8 || strlen($password) > 128) {
            $error = 'Password must be between 8 and 128 characters.';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            try {
                $ins = $pdo->prepare(
                    'INSERT INTO users (role, first_name, last_name, username, password_hash, status)
                     VALUES ("student", ?, ?, ?, ?, "active")'
                );
                $ins->execute([$firstName, $lastName, $regUsername, $hash]);
                audit_log(
                    'auth.register',
                    'Student self-registered account "' . $regUsername . '".',
                    'user',
                    (int) $pdo->lastInsertId(),
                    (int) $pdo->lastInsertId(),
                    $regUsername,
                    'student'
                );

                $_SESSION['flash_success']       = 'Student account created for ' . trim($firstName . ' ' . $lastName) . '. You can now log in.';
                $_SESSION['registered_username'] = $regUsername;
                header('Location: ' . BASE_URL . '/login.php');
                exit;
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062 || (string) $e->getCode() === '23000') {
                    $error = 'That username is already taken.';
                } else {
                    throw $e;
                }
            }
        }
    } else {
        $username = strtolower(clean_text($_POST['username'] ?? ''));
        $password = $_POST['password'] ?? '';

        if ($username === '' || $password === '') {
            $error = 'Enter your username and password.';
        } else {
            $stmt = $pdo->prepare('SELECT id, role, first_name, last_name, password_hash
                                   FROM users WHERE username = ? AND status = "active" LIMIT 1');
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            // Always run a hash check so response time doesn't reveal whether the username exists
            $dummy = '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012345';
            $ok = password_verify($password, $user['password_hash'] ?? $dummy);

            if ($user && $ok) {
                $afterRedirect = $_SESSION['after_login_redirect'] ?? '';
                session_regenerate_id(true);
                $_SESSION = [
                    'user_id'       => (int) $user['id'],
                    'role'          => $user['role'],
                    'name'          => trim($user['first_name'] . ' ' . $user['last_name']),
                    'last_activity' => time(),
                ];
                if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                    $upd = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                    $upd->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                }
                audit_log('auth.login', 'Signed in successfully.', 'user', (int) $user['id'], (int) $user['id'], $username, $user['role']);
                if ($user['role'] === 'student'
                    && $afterRedirect !== ''
                    && str_starts_with($afterRedirect, BASE_URL . '/student/attendance.php')) {
                    header('Location: ' . $afterRedirect);
                    exit;
                }
                header('Location: ' . role_home($user['role']));
                exit;
            }

            $_SESSION['fails'] = ($_SESSION['fails'] ?? 0) + 1;
            audit_log(
                'auth.login_failed',
                'Failed sign-in attempt for username "' . $username . '"' . ($user ? '' : ' (no active account found)') . '.',
                'user',
                $user ? (int) $user['id'] : null,
                $user ? (int) $user['id'] : null,
                $username,
                $user ? $user['role'] : null
            );
            if ($_SESSION['fails'] >= 5) {
                $_SESSION['locked_until'] = time() + 60;
                $_SESSION['fails'] = 0;
                audit_log('auth.lockout', 'Sign-in temporarily locked for 60 seconds after 5 failed attempts (username "' . $username . '").');
            }
            $error = 'Incorrect username or password.';
        }
    }
}
$cssVer = @filemtime(__DIR__ . '/assets/css/style.css') ?: 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $mode === 'register' ? 'Create student account' : 'Log in' ?> | <?= APP_NAME ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="<?= FONTS_CSS ?>">
  <link rel="stylesheet" href="<?= BOOTSTRAP_CSS ?>" integrity="<?= BOOTSTRAP_CSS_SRI ?>" crossorigin="anonymous">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= $cssVer ?>">
</head>
<body class="login-page">
<main class="login-wrap">
  <div class="letterhead letterhead-lg mb-4">
    <span class="seal" aria-hidden="true">MT</span>
    <span>
      <span class="letterhead-name">MindTech Synergy</span>
      <span class="letterhead-sub">Student Portal and Academic Records</span>
    </span>
  </div>

  <div class="login-panel">
    <div class="d-flex gap-2 mb-4 pb-3 border-bottom">
      <a class="btn btn-sm flex-fill <?= $mode === 'login' ? 'btn-primary' : 'btn-outline-secondary' ?>"
         href="<?= BASE_URL ?>/login.php">
        Log in
      </a>
      <a class="btn btn-sm flex-fill <?= $mode === 'register' ? 'btn-primary' : 'btn-outline-secondary' ?>"
         href="<?= BASE_URL ?>/login.php?mode=register">
        Create student account
      </a>
    </div>

    <?php if ($notice): ?><div class="alert alert-info"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert alert-success" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>

    <?php if ($mode === 'register'): ?>
      <form method="post" action="<?= BASE_URL ?>/login.php?mode=register" novalidate>
        <div class="d-flex justify-content-between align-items-center mb-1">
          <h1 class="mb-0">Create account</h1>
          <span class="cat-badge">Student only</span>
        </div>
        <p class="text-secondary small mb-3">
          Register as a student to join classes with a class code. Instructor and admin accounts are created by an administrator.
        </p>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="register">

        <div class="row g-2 mb-3">
          <div class="col-sm-6">
            <label for="first_name" class="form-label">First name</label>
            <input id="first_name" name="first_name" type="text" class="form-control"
                   maxlength="60" value="<?= e($firstName) ?>" autocomplete="given-name" required autofocus>
          </div>
          <div class="col-sm-6">
            <label for="last_name" class="form-label">Last name</label>
            <input id="last_name" name="last_name" type="text" class="form-control"
                   maxlength="60" value="<?= e($lastName) ?>" autocomplete="family-name" required>
          </div>
        </div>

        <div class="mb-3">
          <label for="reg_username" class="form-label">Username</label>
          <input id="reg_username" name="username" type="text" class="form-control"
                 maxlength="60" placeholder="3–60 characters" value="<?= e($regUsername) ?>" autocomplete="username" required>
        </div>

        <div class="mb-3">
          <label for="password" class="form-label">Password</label>
          <div class="input-group">
            <input id="password" name="password" type="password" class="form-control"
                   minlength="8" placeholder="At least 8 characters" autocomplete="new-password" required>
            <button class="btn btn-outline-secondary fs-6" type="button" id="togglePw" aria-pressed="false">Show</button>
          </div>
        </div>

        <div class="mb-4">
          <label for="confirm_password" class="form-label">Confirm password</label>
          <input id="confirm_password" name="confirm_password" type="password" class="form-control"
                 minlength="8" placeholder="Re-enter your password" autocomplete="new-password" required>
        </div>

        <button class="btn btn-primary btn-lg w-100" type="submit">Create student account</button>
      </form>
    <?php else: ?>
      <form method="post" action="<?= BASE_URL ?>/login.php" novalidate>
        <h1>Log in</h1>
        <p class="text-secondary small mb-4">Enter your registered username and password.</p>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="login">

        <div class="mb-3">
          <label for="username" class="form-label">Username</label>
          <input id="username" name="username" type="text" class="form-control form-control-lg"
                 value="<?= e($username) ?>" autocomplete="username" required <?= $username === '' ? 'autofocus' : '' ?>>
        </div>

        <div class="mb-4">
          <label for="password" class="form-label">Password</label>
          <div class="input-group input-group-lg">
            <input id="password" name="password" type="password" class="form-control"
                   autocomplete="current-password" required <?= $username !== '' ? 'autofocus' : '' ?>>
            <button class="btn btn-outline-secondary fs-6" type="button" id="togglePw" aria-pressed="false">Show</button>
          </div>
        </div>

        <button class="btn btn-primary btn-lg w-100" type="submit">Log in</button>
      </form>
    <?php endif; ?>
  </div>

  <p class="login-note">Authorized users only. Each account can see only the records its role allows.</p>
</main>
<script>
  const pw = document.getElementById('password'), btn = document.getElementById('togglePw');
  if (pw && btn) {
    btn.addEventListener('click', () => {
      const show = pw.type === 'password';
      pw.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Hide' : 'Show';
      btn.setAttribute('aria-pressed', show);
    });
  }
</script>
</body>
</html>
