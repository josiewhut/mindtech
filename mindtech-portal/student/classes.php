<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');   // only students can join classes with a class code
require_once __DIR__ . '/../config/database.php';

$error = '';
$code = '';
$studentId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = strtoupper(trim($_POST['class_code'] ?? ''));

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($code === '') {
        $error = 'Enter the 8-character class code from your instructor.';
    } elseif (!preg_match('/^[A-Z0-9]{8}$/', $code)) {
        $error = 'Class codes are 8 letters and numbers (for example, AB3K9M2P).';
    } else {
        $stmt = $pdo->prepare('SELECT id, name, instructor_id FROM classes WHERE class_code = ? LIMIT 1');
        $stmt->execute([$code]);
        $class = $stmt->fetch();

        if (!$class) {
            $error = 'No class found with that code. Check the code with your instructor.';
        } else {
            // Single atomic query: uq_enroll (class_id, student_id) prevents duplicates
            $ins = $pdo->prepare('INSERT IGNORE INTO enrollments (class_id, student_id) VALUES (?, ?)');
            $ins->execute([(int) $class['id'], $studentId]);

            if ($ins->rowCount() === 0) {
                $error = 'You have already joined "' . $class['name'] . '".';
            } else {
                audit_log('class.join', 'Joined class "' . $class['name'] . '".', 'class', (int) $class['id']);
                add_notification($studentId, 'Enrolled in ' . $class['name'], 'You have successfully joined "' . $class['name'] . '".', BASE_URL . '/student/classes.php', 'class');
                $instId = (int) ($class['instructor_id'] ?? 0);
                if ($instId > 0) {
                    add_notification($instId, 'New student enrolled', $_SESSION['name'] . ' joined your class "' . $class['name'] . '".', BASE_URL . '/instructor/classes.php?class_id=' . (int) $class['id'], 'class');
                }
                $_SESSION['flash_success'] = 'You have joined "' . $class['name'] . '".';
                header('Location: ' . BASE_URL . '/student/classes.php');
                exit;
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// Fetch all classes this student has joined
$stmt = $pdo->prepare(
    'SELECT c.id, c.name, c.description, c.class_code, e.joined_at,
            u.first_name AS inst_first, u.last_name AS inst_last
     FROM enrollments e
     JOIN classes c ON c.id = e.class_id
     JOIN users u   ON u.id = c.instructor_id
     WHERE e.student_id = ?
     ORDER BY e.joined_at DESC, e.id DESC'
);
$stmt->execute([$studentId]);
$enrolledClasses = $stmt->fetchAll();

$pageTitle = 'Join a class';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/student/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <h1>My classes</h1>
  <p>Enter the 8-character class code from your instructor to join a class and view your enrolled batches.</p>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-4">
    <section class="records" aria-labelledby="join-class-heading">
      <div class="records-title" id="join-class-heading">Join a class</div>
      <form method="post" class="p-3 p-md-4" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <div class="mb-3">
          <label for="class_code" class="form-label">Class code</label>
          <input id="class_code" name="class_code" type="text"
                 class="form-control form-control-lg code-input"
                 maxlength="8" placeholder="8-CHAR CODE"
                 value="<?= e($code) ?>" autocomplete="off" required>
          <div class="form-text">Ask your instructor for the 8-character class code.</div>
        </div>
        <button type="submit" class="btn btn-primary w-100">
          <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i> Join class
        </button>
      </form>
    </section>
  </div>

  <div class="col-lg-8">
    <section class="records" aria-labelledby="enrolled-heading">
      <div class="records-title" id="enrolled-heading">Enrolled classes (<?= count($enrolledClasses) ?>)</div>

      <?php if (empty($enrolledClasses)): ?>
        <div class="p-4 text-secondary">
          You have not joined any classes yet. Enter a class code to join your first class.
        </div>
      <?php else: ?>
        <?php foreach ($enrolledClasses as $c): ?>
          <div class="record-row flex-wrap">
            <i class="bi bi-journal-bookmark record-icon" aria-hidden="true"></i>
            <div class="record-text">
              <h2><?= e($c['name']) ?></h2>
              <?php if (!empty($c['description'])): ?>
                <p><?= e($c['description']) ?></p>
              <?php endif; ?>
              <p class="small text-secondary mt-1">
                Instructor: <?= e(trim($c['inst_first'] . ' ' . $c['inst_last'])) ?>
                &middot;
                Joined <?= e(date('M j, Y', strtotime($c['joined_at']))) ?>
              </p>
            </div>
            <div class="d-flex align-items-center gap-2 ms-auto">
              <span class="class-code" title="Class code"><?= e($c['class_code']) ?></span>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/student/scores.php?class_id=<?= (int) $c['id'] ?>">
                My scores
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/student/attendance.php?class_id=<?= (int) $c['id'] ?>">
                Attendance
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/student/standing.php?class_id=<?= (int) $c['id'] ?>">
                Standing
              </a>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
