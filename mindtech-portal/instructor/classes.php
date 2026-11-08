<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only instructors can create and manage classes
require_once __DIR__ . '/../config/database.php';

function random_class_code(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max = strlen($alphabet) - 1;
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return $code;
}

function valid_time_hm(string $t): bool {
    return (bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $t);
}

$error = '';
$name = '';
$description = '';
$startTime = '08:00';
$endTime   = '10:00';
$instructorId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'create_class';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'update_schedule') {
        $updClassId = (int) ($_POST['class_id'] ?? 0);
        $newStart   = trim($_POST['start_time'] ?? '');
        $newEnd     = trim($_POST['end_time'] ?? '');

        if (!valid_time_hm($newStart) || !valid_time_hm($newEnd)) {
            $error = 'Enter a valid start time and end time.';
        } else {
            $startSec = strtotime('1970-01-01 ' . $newStart);
            $endSec   = strtotime('1970-01-01 ' . $newEnd);
            if ($endSec - $startSec < 900) {
                $error = 'End time must be at least 15 minutes after start time.';
            } else {
                $upd = $pdo->prepare('UPDATE classes SET start_time = ?, end_time = ? WHERE id = ? AND instructor_id = ?');
                $upd->execute([date('H:i:s', $startSec), date('H:i:s', $endSec), $updClassId, $instructorId]);
                $_SESSION['flash_success'] = 'Class time schedule updated.';
                header('Location: ' . BASE_URL . '/instructor/classes.php');
                exit;
            }
        }
    } else {
        $name        = clean_text($_POST['name'] ?? '');
        $description = clean_text($_POST['description'] ?? '');
        $startTime   = trim($_POST['start_time'] ?? '08:00');
        $endTime     = trim($_POST['end_time'] ?? '10:00');

        $startSec = valid_time_hm($startTime) ? strtotime('1970-01-01 ' . $startTime) : 0;
        $endSec   = valid_time_hm($endTime) ? strtotime('1970-01-01 ' . $endTime) : 0;

        if ($name === '') {
            $error = 'Enter a class name.';
        } elseif (str_len($name) > 120) {
            $error = 'Class name must be 120 characters or fewer.';
        } elseif (str_len($description) > 255) {
            $error = 'Description must be 255 characters or fewer.';
        } elseif (!valid_time_hm($startTime) || !valid_time_hm($endTime)) {
            $error = 'Enter a valid start time and end time.';
        } elseif ($endSec - $startSec < 900) {
            $error = 'End time must be at least 15 minutes after start time.';
        } else {
            // Check for duplicate class name under the same instructor
            $dupChk = $pdo->prepare('SELECT id FROM classes WHERE instructor_id = ? AND name = ? LIMIT 1');
            $dupChk->execute([$instructorId, $name]);
            if ($dupChk->fetch()) {
                $error = 'You already have a class named "' . $name . '".';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO classes (instructor_id, name, description, start_time, end_time, class_code)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $code = '';
                for ($attempt = 0; $attempt < 5; $attempt++) {
                    $code = random_class_code();
                    try {
                        $stmt->execute([
                            $instructorId,
                            $name,
                            $description !== '' ? $description : null,
                            date('H:i:s', $startSec),
                            date('H:i:s', $endSec),
                            $code,
                        ]);
                        break;
                    } catch (PDOException $e) {
                        if (str_contains($e->getMessage(), 'uq_instructor_class_name')) {
                            $error = 'You already have a class named "' . $name . '".';
                            break;
                        }
                        if ((int) ($e->errorInfo[1] ?? 0) !== 1062 || $attempt === 4) {
                            throw $e;
                        }
                    }
                }

                if ($error === '') {
                    $_SESSION['flash_success'] = 'Class "' . $name . '" created. Share class code ' . $code . ' with your students.';
                    header('Location: ' . BASE_URL . '/instructor/classes.php');
                    exit;
                }
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// Fetch all classes taught by this instructor
$stmt = $pdo->prepare(
    'SELECT c.id, c.name, c.description, c.start_time, c.end_time, c.class_code, c.created_at,
            COUNT(e.id) AS student_count
     FROM classes c
     LEFT JOIN enrollments e ON e.class_id = c.id
     WHERE c.instructor_id = ?
     GROUP BY c.id, c.name, c.description, c.start_time, c.end_time, c.class_code, c.created_at
     ORDER BY c.created_at DESC, c.id DESC'
);
$stmt->execute([$instructorId]);
$classes = $stmt->fetchAll();

// Optional: view enrolled students for one of this instructor's classes
$rosterClass = null;
$rosterStudents = [];
$rosterId = isset($_GET['roster']) ? (int) $_GET['roster'] : 0;
if ($rosterId > 0) {
    foreach ($classes as $c) {
        if ((int) $c['id'] === $rosterId) {
            $rosterClass = $c;
            break;
        }
    }
    if ($rosterClass) {
        $rStmt = $pdo->prepare(
            'SELECT u.first_name, u.last_name, u.username, e.joined_at
             FROM enrollments e
             JOIN users u ON u.id = e.student_id
             WHERE e.class_id = ?
             ORDER BY u.last_name ASC, u.first_name ASC, e.joined_at ASC'
        );
        $rStmt->execute([$rosterId]);
        $rosterStudents = $rStmt->fetchAll();
    }
}

// Optional: edit schedule for one of this instructor's classes
$scheduleClass = null;
$editSchedId = isset($_GET['schedule']) ? (int) $_GET['schedule'] : 0;
if ($editSchedId > 0) {
    foreach ($classes as $c) {
        if ((int) $c['id'] === $editSchedId) {
            $scheduleClass = $c;
            break;
        }
    }
}

$pageTitle = 'My classes';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/instructor/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <h1>My classes</h1>
  <p>Create classes with their session time schedule and share the 8-character class code with your students.</p>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-4">
    <section class="records" aria-labelledby="create-class-heading">
      <div class="records-title" id="create-class-heading">Create a class</div>
      <form method="post" class="p-3 p-md-4" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create_class">
        <div class="mb-3">
          <label for="name" class="form-label">Class name</label>
          <input id="name" name="name" type="text" class="form-control" maxlength="120"
                 placeholder="e.g. Web Development — Batch A"
                 value="<?= e($name) ?>" required>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label for="start_time" class="form-label">Start time</label>
            <input id="start_time" name="start_time" type="time" class="form-control"
                   value="<?= e($startTime) ?>" required>
          </div>
          <div class="col-6">
            <label for="end_time" class="form-label">End time</label>
            <input id="end_time" name="end_time" type="time" class="form-control"
                   value="<?= e($endTime) ?>" required>
          </div>
          <div class="col-12">
            <div class="form-text">
              Students who time in 10+ minutes after start time are marked <strong>Late</strong>; unmarked students are marked <strong>Absent</strong> once end time passes.
            </div>
          </div>
        </div>
        <div class="mb-3">
          <label for="description" class="form-label">Days / room / notes <span class="text-secondary fw-normal">(optional)</span></label>
          <textarea id="description" name="description" class="form-control" rows="2" maxlength="255"
                    placeholder="e.g. Saturdays, Lab 2"><?= e($description) ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary w-100">
          <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Create class
        </button>
      </form>
    </section>
  </div>

  <div class="col-lg-8">
    <?php if ($scheduleClass): ?>
      <section class="records mb-4" aria-labelledby="sched-heading">
        <div class="records-title d-flex justify-content-between align-items-center">
          <span id="sched-heading">Update time schedule — <?= e($scheduleClass['name']) ?></span>
          <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/instructor/classes.php">Cancel</a>
        </div>
        <form method="post" class="p-3 p-md-4 row g-3 align-items-end" novalidate>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="update_schedule">
          <input type="hidden" name="class_id" value="<?= (int) $scheduleClass['id'] ?>">
          <div class="col-sm-4">
            <label for="upd_start" class="form-label">Start time</label>
            <input id="upd_start" name="start_time" type="time" class="form-control"
                   value="<?= e(substr($scheduleClass['start_time'], 0, 5)) ?>" required>
          </div>
          <div class="col-sm-4">
            <label for="upd_end" class="form-label">End time</label>
            <input id="upd_end" name="end_time" type="time" class="form-control"
                   value="<?= e(substr($scheduleClass['end_time'], 0, 5)) ?>" required>
          </div>
          <div class="col-sm-4">
            <button type="submit" class="btn btn-primary w-100">Save schedule</button>
          </div>
        </form>
      </section>
    <?php endif; ?>

    <?php if ($rosterClass): ?>
      <section class="records mb-4" aria-labelledby="roster-heading">
        <div class="records-title d-flex justify-content-between align-items-center">
          <span id="roster-heading">Enrolled students — <?= e($rosterClass['name']) ?> (<?= count($rosterStudents) ?>)</span>
          <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/instructor/classes.php">Close</a>
        </div>
        <?php if (empty($rosterStudents)): ?>
          <div class="p-4 text-secondary small">
            No students have joined this class yet. Share code <span class="class-code"><?= e($rosterClass['class_code']) ?></span> with your class.
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th scope="col" class="ps-3">Student</th>
                  <th scope="col">Username</th>
                  <th scope="col" class="pe-3 text-end">Joined</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($rosterStudents as $s): ?>
                  <tr>
                    <td class="ps-3 fw-semibold"><?= e(trim($s['first_name'] . ' ' . $s['last_name'])) ?></td>
                    <td class="text-secondary small"><?= e($s['username']) ?></td>
                    <td class="pe-3 text-end text-secondary small"><?= e(date('M j, Y', strtotime($s['joined_at']))) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <section class="records" aria-labelledby="class-list-heading">
      <div class="records-title d-flex justify-content-between align-items-center">
        <span id="class-list-heading">Your classes (<?= count($classes) ?>)</span>
      </div>

      <?php if (empty($classes)): ?>
        <div class="p-4 text-secondary">
          You have not created any classes yet. Use the form on this page to create your first class and generate its class code.
        </div>
      <?php else: ?>
        <?php foreach ($classes as $c): ?>
          <div class="record-row flex-wrap">
            <i class="bi bi-journal-bookmark record-icon" aria-hidden="true"></i>
            <div class="record-text">
              <h2><?= e($c['name']) ?></h2>
              <?php if (!empty($c['description'])): ?>
                <p><?= e($c['description']) ?></p>
              <?php endif; ?>
              <p class="small text-secondary mt-1">
                <i class="bi bi-clock me-1" aria-hidden="true"></i>
                Schedule: <strong><?= e(fmt_time($c['start_time'])) ?> – <?= e(fmt_time($c['end_time'])) ?></strong>
                (<a href="<?= BASE_URL ?>/instructor/classes.php?schedule=<?= (int) $c['id'] ?>">edit</a>)
                &middot;
                <?= (int) $c['student_count'] ?> <?= (int) $c['student_count'] === 1 ? 'student' : 'students' ?> enrolled
              </p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
              <span class="class-code" title="Class code"><?= e($c['class_code']) ?></span>
              <button type="button" class="btn btn-outline-secondary btn-sm copy-code-btn"
                      data-code="<?= e($c['class_code']) ?>">Copy</button>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/classes.php?roster=<?= (int) $c['id'] ?>">
                Students (<?= (int) $c['student_count'] ?>)
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/scores.php?class_id=<?= (int) $c['id'] ?>">
                Scores
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/attendance.php?class_id=<?= (int) $c['id'] ?>">
                Attendance
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/standing.php?class_id=<?= (int) $c['id'] ?>">
                Standing
              </a>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
  </div>
</div>

<script>
  document.querySelectorAll('.copy-code-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      const code = btn.getAttribute('data-code');
      if (navigator.clipboard && code) {
        navigator.clipboard.writeText(code).then(() => {
          const orig = btn.textContent;
          btn.textContent = 'Copied';
          setTimeout(() => { btn.textContent = orig; }, 1500);
        });
      }
    });
  });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
