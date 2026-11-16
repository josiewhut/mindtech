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

    // Brute-force throttle: 5 failures in 60 seconds (checked in both session and audit_logs by IP)
    $clientIp = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $ipFailsStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM audit_logs
         WHERE action = 'auth.login_failed' AND ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 60 SECOND)"
    );
    $ipFailsStmt->execute([$clientIp]);
    $recentIpFails = (int) $ipFailsStmt->fetchColumn();

    if (time() < ($_SESSION['locked_until'] ?? 0) || $recentIpFails >= 5) {
        $error = 'Too many attempts. Wait a minute and try again.';
    } elseif (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'register') {
        // Self-registration is restricted to the 'student' role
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
            $error = 'Username must be 3 to 60 characters, start and end with a letter or number, and contain only letters, numbers, dots, underscores, hyphens, or @.';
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
                $newId = (int) $pdo->lastInsertId();
                audit_log('auth.register', 'Student self-registered account "' . $regUsername . '".', 'user', $newId, $newId, $regUsername, 'student');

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
            $dummy = password_hash('dummy-password', PASSWORD_DEFAULT);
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
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $mode === 'register' ? 'Create student account' : 'Log in' ?> | <?= APP_NAME ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700&family=Playfair+Display:wght@700&display=swap">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
  <style>
    :root{--navy:#1b2a4e;--navy2:#2c4177;--gold:#c9a227;--line:#d5dfee;--muted:#64748b}
    body.lp{
      min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;
      padding:2rem 1rem;font-family:"Nunito","Segoe UI",system-ui,sans-serif;color:var(--navy);
      background-color:#f3f6fb;
      background-image:
        linear-gradient(rgba(27,42,78,.045) 1px,transparent 1px),
        linear-gradient(90deg,rgba(27,42,78,.045) 1px,transparent 1px);
      background-size:33px 33px;
    }
    .lp-card{width:100%;max-width:440px;background:#fff;border-radius:14px;overflow:hidden;
      box-shadow:0 20px 50px rgba(27,42,78,.14),0 3px 10px rgba(27,42,78,.06)}
    .lp-bar{height:5px;background:linear-gradient(90deg,var(--navy),var(--gold) 50%,var(--navy))}
    .lp-body{padding:2rem 2.1rem 1.6rem}
    .lp-brand{display:flex;flex-direction:column;align-items:center;text-align:center;
      text-decoration:none;color:var(--navy);margin-bottom:1.4rem}
    .lp-seal{width:44px;height:50px;display:grid;place-items:center;background:var(--navy);color:var(--gold);
      font-weight:700;font-size:.95rem;letter-spacing:.04em;margin-bottom:.8rem;
      clip-path:polygon(0 0,100% 0,100% 62%,50% 100%,0 62%)}
    .lp-name{font-size:1.1rem;font-weight:700;letter-spacing:.2em;text-transform:uppercase}
    .lp-sub{display:flex;align-items:center;gap:.6rem;margin-top:.35rem;color:var(--gold);
      font-size:.6rem;font-weight:600;letter-spacing:.2em;text-transform:uppercase}
    .lp-sub::before,.lp-sub::after{content:"";width:26px;height:1px;background:var(--gold)}
    .lp-tabs{display:grid;grid-template-columns:1fr 1fr;gap:.5rem;margin-bottom:1.3rem}
    .lp-tab{text-align:center;padding:.55rem .4rem;border-radius:9px;border:1px solid var(--line);
      color:var(--navy);text-decoration:none;font-weight:600;font-size:.8rem}
    .lp-tab:hover{background:#f3f6fb;color:var(--navy)}
    .lp-tab.active{background:var(--navy);border-color:var(--navy);color:#fff}
    .lp-card h1{font-family:"Playfair Display",Georgia,serif;font-size:1.5rem;font-weight:700;
      text-align:center;margin:0 0 .3rem;color:var(--navy)}
    .lp-subtitle{text-align:center;font-size:.8rem;color:var(--muted);margin:0 0 1.4rem}
    .lp-card .form-label{font-size:.68rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase;
      color:var(--navy);margin-bottom:.4rem}
    .lp-input{border:1px solid var(--line);border-radius:9px;padding:.7rem .9rem;font-size:.85rem;
      color:var(--navy);background:#fff}
    .lp-input:focus{border-color:var(--navy2);box-shadow:0 0 0 .2rem rgba(44,65,119,.14);outline:0}
    .lp-pw{position:relative}
    .lp-pw .lp-input{padding-right:3.6rem}
    .lp-toggle{position:absolute;top:50%;right:.8rem;transform:translateY(-50%);background:none;border:0;
      color:var(--muted);font-size:.78rem;font-weight:700;cursor:pointer;padding:.2rem}
    .lp-toggle:hover{color:var(--navy)}
    .lp-btn{width:100%;border:0;border-radius:9px;padding:.8rem 1rem;color:#fff;font-weight:700;
      font-size:.88rem;letter-spacing:.03em;background:linear-gradient(90deg,var(--navy),var(--navy2));
      box-shadow:0 6px 14px rgba(27,42,78,.25)}
    .lp-btn:hover{filter:brightness(1.1);color:#fff}
    .lp-note{margin:1.4rem 0 0;padding-top:1rem;border-top:1px solid #edf1f7;text-align:center;
      font-size:.72rem;color:var(--muted)}
    .lp-foot{background:#f8fafd;border-top:1px solid #edf1f7;text-align:center;padding:.8rem;
      font-size:.66rem;color:var(--muted)}
    .lp-card .alert{font-size:.8rem;border-radius:9px}
    .lp-alt{display:block;text-align:center;margin-top:.7rem;padding:.75rem 1rem;border:1px solid var(--line);
      border-radius:9px;color:var(--navy);text-decoration:none;font-weight:600;font-size:.85rem;background:#fff}
    .lp-alt:hover{background:#f3f6fb;color:var(--navy)}
  </style>
</head>
<body class="lp">
<div class="lp-card">
  <div class="lp-bar"></div>
  <div class="lp-body">
    <a class="lp-brand" href="<?= BASE_URL ?>/login.php">
      <span class="lp-name">MindTech Synergy</span>
      <span class="lp-sub">Student Portal and Academic Records</span>
    </a>

    <?php if ($notice): ?><div class="alert alert-info py-2"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert alert-success py-2" role="status"><?= e($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger py-2" role="alert"><?= e($error) ?></div><?php endif; ?>

    <?php if ($mode === 'register'): ?>
      <form method="post" action="<?= BASE_URL ?>/login.php?mode=register" novalidate>
        <h1>Create student account</h1>
        <p class="lp-subtitle">Register as a student to join classes with a class code.</p>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="register">

        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label" for="first_name">First name</label>
            <input id="first_name" name="first_name" class="form-control lp-input" maxlength="60" value="<?= e($firstName) ?>" autocomplete="given-name" required>
          </div>
          <div class="col-6">
            <label class="form-label" for="last_name">Last name</label>
            <input id="last_name" name="last_name" class="form-control lp-input" maxlength="60" value="<?= e($lastName) ?>" autocomplete="family-name" required>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="reg_username">Username</label>
          <input id="reg_username" name="username" class="form-control lp-input" maxlength="60" value="<?= e($regUsername) ?>" autocomplete="username" required>
        </div>
        <div class="mb-3">
          <label class="form-label" for="password">Password</label>
          <div class="lp-pw">
            <input id="password" name="password" type="password" class="form-control lp-input" minlength="8" autocomplete="new-password" required>
            <button class="lp-toggle" type="button" id="togglePw">Show</button>
          </div>
        </div>
        <div class="mb-4">
          <label class="form-label" for="confirm_password">Confirm password</label>
          <input id="confirm_password" name="confirm_password" type="password" class="form-control lp-input" minlength="8" autocomplete="new-password" required>
        </div>
        <button class="lp-btn" type="submit">Create account</button>
        <a class="lp-alt" href="<?= BASE_URL ?>/login.php">Log in</a>
      </form>
    <?php else: ?>
      <form method="post" action="<?= BASE_URL ?>/login.php" novalidate>
        <h1>Log in</h1>
        <p class="lp-subtitle">Enter your registered username and password.</p>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="login">

        <div class="mb-3">
          <label class="form-label" for="username">Username</label>
          <input id="username" name="username" class="form-control lp-input" value="<?= e($username) ?>" autocomplete="username" required>
        </div>
        <div class="mb-4">
          <label class="form-label" for="password">Password</label>
          <div class="lp-pw">
            <input id="password" name="password" type="password" class="form-control lp-input" autocomplete="current-password" required>
            <button class="lp-toggle" type="button" id="togglePw">Show</button>
          </div>
        </div>
        <button class="lp-btn" type="submit">Log in</button>
        <a class="lp-alt" href="<?= BASE_URL ?>/login.php?mode=register">Create student account</a>
      </form>
    <?php endif; ?>

    <p class="lp-note">Authorized users only. Each account can see only the records its role allows.</p>
  </div>
  <div class="lp-foot">&copy; <?= date('Y') ?> MindTech Synergy. All rights reserved.</div>
</div>
<script>
  const pw = document.getElementById('password'), btn = document.getElementById('togglePw');
  if (pw && btn) btn.addEventListener('click', () => {
    const show = pw.type === 'password';
    pw.type = show ? 'text' : 'password';
    btn.textContent = show ? 'Hide' : 'Show';
  });
</script>
</body>
</html>