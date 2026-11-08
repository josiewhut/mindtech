<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');   // only students can open this page
require_once __DIR__ . '/../config/database.php';

$studentId = (int) $_SESSION['user_id'];
$statuses = [
    'present' => ['Present', 'text-bg-success'],
    'late'    => ['Late',    'text-bg-warning'],
    'absent'  => ['Absent',  'text-bg-danger'],
    'excused' => ['Excused', 'text-bg-secondary'],
];

// Fetch all classes this student is enrolled in (including start_time and end_time)
$cStmt = $pdo->prepare(
    'SELECT c.id, c.name, c.class_code, c.start_time, c.end_time,
            u.first_name AS inst_first, u.last_name AS inst_last
     FROM enrollments e
     JOIN classes c ON c.id = e.class_id
     JOIN users u   ON u.id = c.instructor_id
     WHERE e.student_id = ?
     ORDER BY e.joined_at DESC, e.id DESC'
);
$cStmt->execute([$studentId]);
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

$today   = date('Y-m-d');
$nowTime = date('H:i:s');
$error   = '';

// Handle Student Self "Time In"
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedClass) {
    $action = $_POST['action'] ?? '';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'time_in') {
        $nowTime = date('H:i:s');
        $endSec  = strtotime('1970-01-01 ' . $selectedClass['end_time']);
        $nowSec  = strtotime('1970-01-01 ' . $nowTime);

        if ($nowSec > $endSec) {
            // Session already ended: auto-mark missing record as absent
            sync_expired_attendance($pdo, $classId, $selectedClass['end_time'], $today);
            $_SESSION['flash_error'] = 'Today\'s session ended at ' . fmt_time($selectedClass['end_time']) . '. Unrecorded attendance has been marked as Absent.';
        } else {
            // Determine 'present' vs 'late' (10+ mins after start_time is marked as 'late')
            $computedStatus = compute_time_in_status($selectedClass['start_time'], $nowTime);

            $ins = $pdo->prepare(
                'INSERT IGNORE INTO attendance (class_id, student_id, session_date, status, time_in)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $ins->execute([$classId, $studentId, $today, $computedStatus, $nowTime]);

            if ($ins->rowCount() > 0) {
                $statusLabel = $computedStatus === 'late' ? 'Late (10+ mins past start time)' : 'Present';
                $_SESSION['flash_success'] = 'Timed in at ' . fmt_time($nowTime) . ' — marked as ' . $statusLabel . '.';
            } else {
                $_SESSION['flash_success'] = 'Your attendance for today is already recorded.';
            }
        }

        header('Location: ' . BASE_URL . '/student/attendance.php?class_id=' . $classId);
        exit;
    }
}

$success = $_SESSION['flash_success'] ?? '';
$flashErr = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);
if ($flashErr !== '' && $error === '') {
    $error = $flashErr;
}

$records = [];
$counts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
$todayRecord = null;

if ($selectedClass) {
    // Automatically mark as 'absent' if today's session (or any past session) has ended without a record
    sync_expired_attendance($pdo, $classId, $selectedClass['end_time'], $today);

    $aStmt = $pdo->prepare(
        'SELECT session_date, status, time_in
         FROM attendance
         WHERE class_id = ? AND student_id = ?
         ORDER BY session_date DESC'
    );
    $aStmt->execute([$classId, $studentId]);
    $records = $aStmt->fetchAll();

    foreach ($records as $r) {
        if (isset($counts[$r['status']])) {
            $counts[$r['status']]++;
        }
        if ($r['session_date'] === $today) {
            $todayRecord = $r;
        }
    }
}

$totalSessions = count($records);
$lateCutoff = $selectedClass
    ? date('g:i A', strtotime('1970-01-01 ' . $selectedClass['start_time']) + 600)
    : '';

$pageTitle = 'My attendance';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/student/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>My attendance</h1>
      <p>Time in for today's class session and view your attendance history.</p>
    </div>
    <?php if (!empty($classes)): ?>
      <form method="get" class="d-flex align-items-center gap-2">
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
    <p class="mb-3 text-secondary">You have not joined any classes yet. Join a class first to time in and see your attendance records.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/student/classes.php">Join a class</a>
  </section>
<?php else: ?>
  <section class="records mb-4" aria-labelledby="timein-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="timein-heading">Today's attendance — <?= e(date('l, F j, Y', strtotime($today))) ?></span>
      <span class="text-secondary small fw-normal">
        Schedule: <strong><?= e(fmt_time($selectedClass['start_time'])) ?> – <?= e(fmt_time($selectedClass['end_time'])) ?></strong>
        (Late from <?= e($lateCutoff) ?>)
      </span>
    </div>
    <div class="p-3 p-md-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
      <?php if ($todayRecord):
        [$tLabel, $tBadge] = $statuses[$todayRecord['status']] ?? [ucfirst($todayRecord['status']), 'text-bg-secondary'];
      ?>
        <div>
          <div class="fw-semibold mb-1">
            Attendance status: <span class="badge <?= e($tBadge) ?> ms-1"><?= e($tLabel) ?></span>
          </div>
          <div class="text-secondary small">
            <?php if (!empty($todayRecord['time_in'])): ?>
              Timestamp: <strong><?= e(fmt_time($todayRecord['time_in'])) ?></strong>
              &middot; Your attendance for today is already recorded (no need to time in).
            <?php else: ?>
              Session ended at <?= e(fmt_time($selectedClass['end_time'])) ?> without a time-in record — automatically marked as <strong><?= e($tLabel) ?></strong>.
            <?php endif; ?>
          </div>
        </div>
        <button type="button" class="btn btn-outline-secondary" disabled>
          <i class="bi bi-check2-circle me-1" aria-hidden="true"></i> Attendance recorded
        </button>
      <?php else: ?>
        <div>
          <div class="fw-semibold mb-1">You have not timed in for this class today.</div>
          <div class="text-secondary small">
            Time in before <strong><?= e($lateCutoff) ?></strong> to be marked <strong>Present</strong>.
            Timing in at or after <strong><?= e($lateCutoff) ?></strong> is marked <strong>Late</strong>.
            If you have no record when the session ends at <strong><?= e(fmt_time($selectedClass['end_time'])) ?></strong>, you will be marked <strong>Absent</strong>.
          </div>
        </div>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="time_in">
          <input type="hidden" name="class_id" value="<?= $classId ?>">
          <button type="submit" class="btn btn-primary">
            <i class="bi bi-clock-history me-1" aria-hidden="true"></i> Time in now
          </button>
        </form>
      <?php endif; ?>
    </div>
  </section>

  <div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
      <div class="records p-3 text-center">
        <div class="fs-4 fw-bold text-success"><?= $counts['present'] ?></div>
        <div class="small text-secondary">Present</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="records p-3 text-center">
        <div class="fs-4 fw-bold text-warning-emphasis"><?= $counts['late'] ?></div>
        <div class="small text-secondary">Late</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="records p-3 text-center">
        <div class="fs-4 fw-bold text-danger"><?= $counts['absent'] ?></div>
        <div class="small text-secondary">Absent</div>
      </div>
    </div>
    <div class="col-6 col-md-3">
      <div class="records p-3 text-center">
        <div class="fs-4 fw-bold text-secondary"><?= $counts['excused'] ?></div>
        <div class="small text-secondary">Excused</div>
      </div>
    </div>
  </div>

  <section class="records" aria-labelledby="att-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="att-heading"><?= e($selectedClass['name']) ?> — Sessions (<?= $totalSessions ?>)</span>
      <span class="text-secondary small fw-normal">
        Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
      </span>
    </div>

    <?php if (empty($records)): ?>
      <div class="p-4 text-secondary">
        No attendance sessions have been recorded for you in this class yet.
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th scope="col" class="ps-3">Session date</th>
              <th scope="col">Day</th>
              <th scope="col">Timestamp</th>
              <th scope="col" class="pe-3 text-end">Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($records as $r):
              $ts = strtotime($r['session_date']);
              [$label, $badgeClass] = $statuses[$r['status']] ?? [ucfirst($r['status']), 'text-bg-secondary'];
            ?>
              <tr>
                <td class="ps-3 fw-semibold"><?= e(date('F j, Y', $ts)) ?></td>
                <td class="text-secondary small"><?= e(date('l', $ts)) ?></td>
                <td class="text-secondary small"><?= e(fmt_time($r['time_in'])) ?></td>
                <td class="pe-3 text-end">
                  <span class="badge <?= e($badgeClass) ?>"><?= e($label) ?></span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
