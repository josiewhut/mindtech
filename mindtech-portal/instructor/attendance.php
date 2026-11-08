<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only instructors can record attendance
require_once __DIR__ . '/../config/database.php';

$instructorId = (int) $_SESSION['user_id'];
$statuses = [
    'present' => 'Present',
    'late'    => 'Late',
    'absent'  => 'Absent',
    'excused' => 'Excused',
];

function valid_date(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

// Fetch all classes belonging to this instructor
$cStmt = $pdo->prepare(
    'SELECT id, name, class_code, start_time, end_time
     FROM classes
     WHERE instructor_id = ?
     ORDER BY created_at DESC, id DESC'
);
$cStmt->execute([$instructorId]);
$classes = $cStmt->fetchAll();

// Determine selected class
$selectedClass = null;
$reqClassId = isset($_GET['class_id']) ? (int) $_GET['class_id'] : (int) ($_POST['class_id'] ?? 0);
foreach ($classes as $c) {
    if ((int) $c['id'] === $reqClassId) {
        $selectedClass = $c;
        break;
    }
}
if (!$selectedClass && !empty($classes)) {
    $selectedClass = $classes[0];
}
$classId = $selectedClass ? (int) $selectedClass['id'] : 0;

// Determine selected session date (defaults to today; clamped to valid bounds)
$todayDate = date('Y-m-d');
$reqDate = trim((string) ($_GET['date'] ?? ($_POST['session_date'] ?? $todayDate)));
$sessionDate = valid_iso_date($reqDate) ? $reqDate : $todayDate;

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedClass) {
    $action = $_POST['action'] ?? '';
    $postDate = trim((string) ($_POST['session_date'] ?? ''));

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (!valid_iso_date($postDate)) {
        $error = 'Select a valid session date.';
    } elseif ($postDate > $todayDate && $action === 'save_attendance') {
        $error = 'Cannot record attendance for a future date.';
    } elseif ($action === 'delete_session') {
        $del = $pdo->prepare('DELETE FROM attendance WHERE class_id = ? AND session_date = ?');
        $del->execute([$classId, $postDate]);

        $_SESSION['flash_success'] = 'Attendance records for ' . date('M j, Y', strtotime($postDate)) . ' deleted.';
        header('Location: ' . BASE_URL . '/instructor/attendance.php?class_id=' . $classId);
        exit;
    } elseif ($action === 'save_attendance') {
        $sessionDate = $postDate;
        $nowTime = date('H:i:s');

        // Fetch enrolled student IDs for this class
        $eStmt = $pdo->prepare('SELECT student_id FROM enrollments WHERE class_id = ?');
        $eStmt->execute([$classId]);
        $enrolledIds = array_map('intval', $eStmt->fetchAll(PDO::FETCH_COLUMN));

        if (empty($enrolledIds)) {
            $error = 'No students are enrolled in this class yet.';
        } else {
            $postedStatus = $_POST['status'] ?? [];
            if (!is_array($postedStatus)) {
                $postedStatus = [];
            }

            $records = [];
            foreach ($enrolledIds as $sid) {
                $st = trim((string) ($postedStatus[$sid] ?? ''));
                if ($st === '' || $st === 'unmarked') {
                    continue; // left unmarked so student can still time in before session ends
                }
                if (!isset($statuses[$st])) {
                    $error = 'Select a valid attendance status.';
                    break;
                }
                $records[$sid] = $st;
            }

            if ($error === '') {
                $pdo->beginTransaction();
                try {
                    // Automatically sets time_in to current timestamp when instructor records attendance
                    // (or preserves existing time_in if already recorded)
                    $upStmt = $pdo->prepare(
                        'INSERT INTO attendance (class_id, student_id, session_date, status, time_in)
                         VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE
                           status  = VALUES(status),
                           time_in = COALESCE(time_in, VALUES(time_in))'
                    );
                    foreach ($records as $sid => $st) {
                        $upStmt->execute([$classId, $sid, $sessionDate, $st, $nowTime]);
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    throw $e;
                }

                $_SESSION['flash_success'] = 'Attendance recorded with timestamp for ' . date('M j, Y', strtotime($sessionDate)) . '. Recorded students no longer need to time in.';
                header('Location: ' . BASE_URL . '/instructor/attendance.php?class_id=' . $classId . '&date=' . urlencode($sessionDate));
                exit;
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

$sessions = [];
$students = [];
$hasExistingSession = false;

if ($selectedClass) {
    // Auto-mark unmarked students as 'absent' if the session has already ended
    sync_expired_attendance($pdo, $classId, $selectedClass['end_time'], $sessionDate);

    // Fetch recorded sessions for this class with status counts
    $sessStmt = $pdo->prepare(
        'SELECT session_date,
                SUM(status = "present") AS present_count,
                SUM(status = "late")    AS late_count,
                SUM(status = "absent")  AS absent_count,
                SUM(status = "excused") AS excused_count,
                COUNT(*)                AS total_marked
         FROM attendance
         WHERE class_id = ?
         GROUP BY session_date
         ORDER BY session_date DESC'
    );
    $sessStmt->execute([$classId]);
    $sessions = $sessStmt->fetchAll();

    foreach ($sessions as $sess) {
        if ($sess['session_date'] === $sessionDate) {
            $hasExistingSession = true;
            break;
        }
    }

    // Fetch enrolled students and their attendance status + time_in for the selected date
    $stStmt = $pdo->prepare(
        'SELECT u.id AS student_id, u.first_name, u.last_name, u.username, a.status, a.time_in
         FROM enrollments e
         JOIN users u ON u.id = e.student_id
         LEFT JOIN attendance a
                ON a.class_id = e.class_id
               AND a.student_id = u.id
               AND a.session_date = ?
         WHERE e.class_id = ?
         ORDER BY u.last_name ASC, u.first_name ASC, u.id ASC'
    );
    $stStmt->execute([$sessionDate, $classId]);
    $students = $stStmt->fetchAll();
}

$lateCutoff = $selectedClass
    ? date('g:i A', strtotime('1970-01-01 ' . $selectedClass['start_time']) + 600)
    : '';

$pageTitle = 'Attendance';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/instructor/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Attendance</h1>
      <p>Record student attendance (automatically timestamped) or monitor student self time-ins.</p>
    </div>
    <?php if (!empty($classes)): ?>
      <form method="get" class="d-flex align-items-center gap-2">
        <input type="hidden" name="date" value="<?= e($sessionDate) ?>">
        <label for="class_id" class="form-label mb-0 text-nowrap">Class:</label>
        <select id="class_id" name="class_id" class="form-select" onchange="this.form.submit()">
          <?php foreach ($classes as $c): ?>
            <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $classId ? 'selected' : '' ?>>
              <?= e($c['name']) ?> (<?= e($c['class_code']) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </form>
    <?php endif; ?>
  </div>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if (empty($classes)): ?>
  <section class="records p-4">
    <p class="mb-3 text-secondary">You need to create a class before recording attendance.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/instructor/classes.php">Go to My classes</a>
  </section>
<?php else: ?>
  <div class="row g-4">
    <div class="col-lg-4">
      <section class="records mb-4" aria-labelledby="pick-date-heading">
        <div class="records-title" id="pick-date-heading">Session &amp; schedule — <?= e($selectedClass['name']) ?></div>
        <div class="p-3 p-md-4 border-bottom bg-light small">
          <div class="mb-1">
            <strong>Class schedule:</strong>
            <?= e(fmt_time($selectedClass['start_time'])) ?> – <?= e(fmt_time($selectedClass['end_time'])) ?>
          </div>
          <div class="text-secondary">
            &bull; Student time-in at or after <strong><?= e($lateCutoff) ?></strong> (10 mins late) is marked <strong>Late</strong>.<br>
            &bull; Students with no record after <strong><?= e(fmt_time($selectedClass['end_time'])) ?></strong> are automatically marked <strong>Absent</strong>.
          </div>
        </div>
        <form method="get" class="p-3 p-md-4">
          <input type="hidden" name="class_id" value="<?= $classId ?>">
          <div class="mb-3">
            <label for="date" class="form-label">Select session date</label>
            <input id="date" name="date" type="date" class="form-control"
                   min="2000-01-01" max="<?= e($todayDate) ?>"
                   value="<?= e($sessionDate) ?>" required>
          </div>
          <button type="submit" class="btn btn-outline-primary w-100">
            <i class="bi bi-calendar-event me-1" aria-hidden="true"></i> Load session date
          </button>
        </form>
      </section>

      <section class="records" aria-labelledby="recorded-sessions-heading">
        <div class="records-title" id="recorded-sessions-heading">
          Recorded sessions (<?= count($sessions) ?>)
        </div>
        <?php if (empty($sessions)): ?>
          <div class="p-3 p-md-4 text-secondary small">
            No attendance sessions recorded for this class yet.
          </div>
        <?php else: ?>
          <?php foreach ($sessions as $sess):
            $d = $sess['session_date'];
            $active = ($d === $sessionDate);
            $url = BASE_URL . '/instructor/attendance.php?class_id=' . $classId . '&date=' . urlencode($d);
          ?>
            <div class="record-row record-row-link <?= $active ? 'record-row-active' : '' ?>">
              <div class="record-text">
                <h2>
                  <a class="text-reset text-decoration-none" href="<?= e($url) ?>">
                    <?= e(date('F j, Y', strtotime($d))) ?>
                  </a>
                </h2>
                <p class="small text-secondary mt-1">
                  <span class="text-success"><?= (int) $sess['present_count'] ?> P</span> &middot;
                  <span class="text-warning-emphasis"><?= (int) $sess['late_count'] ?> L</span> &middot;
                  <span class="text-danger"><?= (int) $sess['absent_count'] ?> A</span> &middot;
                  <span class="text-secondary"><?= (int) $sess['excused_count'] ?> E</span>
                </p>
              </div>
              <a class="btn <?= $active ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm" href="<?= e($url) ?>">
                <?= $active ? 'Selected' : 'Open' ?>
              </a>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </div>

    <div class="col-lg-8">
      <section class="records" aria-labelledby="sheet-heading">
        <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div>
            <span id="sheet-heading">Attendance sheet — <?= e(date('F j, Y', strtotime($sessionDate))) ?></span>
            <?php if ($hasExistingSession): ?>
              <span class="cat-badge ms-2">Recorded</span>
            <?php else: ?>
              <span class="badge text-bg-secondary ms-2">Open session</span>
            <?php endif; ?>
          </div>
          <?php if ($hasExistingSession): ?>
            <form method="post" onsubmit="return confirm('Delete all attendance records for this date?');">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="delete_session">
              <input type="hidden" name="class_id" value="<?= $classId ?>">
              <input type="hidden" name="session_date" value="<?= e($sessionDate) ?>">
              <button type="submit" class="btn btn-outline-danger btn-sm">Delete session</button>
            </form>
          <?php endif; ?>
        </div>

        <?php if (empty($students)): ?>
          <div class="p-4 text-secondary">
            No students are enrolled in <strong><?= e($selectedClass['name']) ?></strong> yet.
            Share class code <span class="class-code"><?= e($selectedClass['class_code']) ?></span> so students can join.
          </div>
        <?php else: ?>
          <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_attendance">
            <input type="hidden" name="class_id" value="<?= $classId ?>">
            <input type="hidden" name="session_date" value="<?= e($sessionDate) ?>">

            <div class="px-3 py-2 border-bottom bg-light d-flex flex-wrap justify-content-between align-items-center gap-2">
              <span class="small text-secondary">
                When you record a student's status here, a timestamp is saved automatically and the student no longer needs to time in.
              </span>
              <div class="d-flex gap-2">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="markAllPresent">
                  Mark all Present
                </button>
              </div>
            </div>

            <div class="table-responsive">
              <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                  <tr>
                    <th scope="col" class="ps-3">Student</th>
                    <th scope="col">Username</th>
                    <th scope="col">Timestamp</th>
                    <th scope="col" class="pe-3 text-end">Status</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($students as $st):
                    $sid = (int) $st['student_id'];
                    $current = $_POST['status'][$sid] ?? ($st['status'] ?? 'unmarked');
                  ?>
                    <tr>
                      <td class="ps-3 fw-semibold"><?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?></td>
                      <td class="text-secondary small"><?= e($st['username']) ?></td>
                      <td class="text-secondary small"><?= e(fmt_time($st['time_in'] ?? null)) ?></td>
                      <td class="pe-3 text-end">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Attendance status for <?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?>">
                          <?php if ($st['status'] === null): ?>
                            <input type="radio" class="btn-check att-radio"
                                   name="status[<?= $sid ?>]"
                                   id="att_<?= $sid ?>_unmarked"
                                   value="unmarked"
                                   <?= $current === 'unmarked' ? 'checked' : '' ?>>
                            <label class="btn btn-outline-secondary" for="att_<?= $sid ?>_unmarked" title="Leave unmarked until student times in or session ends">—</label>
                          <?php endif; ?>
                          <?php foreach ($statuses as $key => $label):
                            $inputId = 'att_' . $sid . '_' . $key;
                            $btnVariant = match ($key) {
                                'present' => 'btn-outline-success',
                                'late'    => 'btn-outline-warning',
                                'absent'  => 'btn-outline-danger',
                                'excused' => 'btn-outline-secondary',
                            };
                          ?>
                            <input type="radio" class="btn-check att-radio"
                                   name="status[<?= $sid ?>]"
                                   id="<?= e($inputId) ?>"
                                   value="<?= e($key) ?>"
                                   <?= $current === $key ? 'checked' : '' ?>>
                            <label class="btn <?= $btnVariant ?>" for="<?= e($inputId) ?>"><?= e($label) ?></label>
                          <?php endforeach; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <div class="p-3 bg-light border-top d-flex justify-content-between align-items-center">
              <span class="text-secondary small">Unmarked students (—) can still time in until <?= e(fmt_time($selectedClass['end_time'])) ?>.</span>
              <button type="submit" class="btn btn-primary">
                <i class="bi bi-calendar-check me-1" aria-hidden="true"></i> Save attendance
              </button>
            </div>
          </form>
        <?php endif; ?>
      </section>
    </div>
  </div>

  <script>
    const markAllBtn = document.getElementById('markAllPresent');
    if (markAllBtn) {
      markAllBtn.addEventListener('click', () => {
        document.querySelectorAll('.att-radio[value="present"]').forEach(r => { r.checked = true; });
      });
    }
  </script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
