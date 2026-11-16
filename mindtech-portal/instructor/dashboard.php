<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only the instructor role can open this page
require_once __DIR__ . '/../config/database.php';

$instructorId = (int) $_SESSION['user_id'];
$today        = date('Y-m-d');
$nowTime      = date('H:i:s');

// Fetch instructor's classes with enrollment and assessment counts
$cStmt = $pdo->prepare(
    'SELECT c.id, c.name, c.description, c.class_code,
            COUNT(DISTINCT e.student_id) AS student_count,
            COUNT(DISTINCT a.id)         AS assessment_count
     FROM classes c
     LEFT JOIN enrollments e ON e.class_id = c.id
     LEFT JOIN assessments a ON a.class_id = c.id
     WHERE c.instructor_id = ?
     GROUP BY c.id, c.name, c.description, c.class_code
     ORDER BY c.created_at DESC, c.id DESC'
);
$cStmt->execute([$instructorId]);
$classes = $cStmt->fetchAll();

$totalEnrollments = 0;
$totalAssessments = 0;
foreach ($classes as $c) {
    sync_expired_attendance($pdo, (int) $c['id']);
    $totalEnrollments += (int) $c['student_count'];
    $totalAssessments += (int) $c['assessment_count'];
}

// Fetch today's uploaded attendance sessions with live counts
$sStmt = $pdo->prepare(
    'SELECT s.class_id, s.session_date, s.start_time, s.end_time, c.name AS class_name,
            COALESCE(SUM(att.status = "present"), 0) AS present_cnt,
            COALESCE(SUM(att.status = "late"), 0)    AS late_cnt,
            COALESCE(SUM(att.status = "absent"), 0)  AS absent_cnt,
            COALESCE(SUM(att.status = "excused"), 0) AS excused_cnt
     FROM attendance_sessions s
     JOIN classes c           ON c.id = s.class_id
     LEFT JOIN attendance att ON att.class_id = s.class_id AND att.session_date = s.session_date
     WHERE c.instructor_id = ? AND s.session_date = ?
     GROUP BY s.class_id, s.session_date, s.start_time, s.end_time, c.name
     ORDER BY s.start_time ASC'
);
$sStmt->execute([$instructorId, $today]);
$todaySessions = $sStmt->fetchAll();

$pageTitle = 'Instructor dashboard';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head d-flex flex-wrap justify-content-between align-items-end gap-3">
  <div>
    <h1>Welcome, <?= e($_SESSION['name']) ?></h1>
    <p class="mb-0">Class overview and today's sessions for <?= e(date('l, F j, Y', strtotime($today))) ?>.</p>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-primary btn-sm" href="<?= BASE_URL ?>/instructor/classes.php">
      <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> New class
    </a>
    <a class="btn btn-primary btn-sm" href="<?= BASE_URL ?>/instructor/attendance.php">
      <i class="bi bi-qr-code me-1" aria-hidden="true"></i> Upload session QR
    </a>
  </div>
</header>

<div class="stat-strip" aria-label="Summary">
  <div class="stat-cell">
    <div class="stat-val text-primary"><?= count($classes) ?></div>
    <div class="stat-lbl">My classes</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val text-success"><?= $totalEnrollments ?></div>
    <div class="stat-lbl">Enrolled students</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val"><?= $totalAssessments ?></div>
    <div class="stat-lbl">Assessments</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val text-primary"><?= count($todaySessions) ?></div>
    <div class="stat-lbl">Today's sessions</div>
  </div>
</div>

<section class="records" aria-label="Instructor overview">
  <div class="records-title pb-0 border-bottom-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <ul class="nav nav-tabs card-header-tabs" role="tablist">
      <li class="nav-item" role="presentation">
        <button class="nav-link active" id="tab-inst-today" data-bs-toggle="tab" data-bs-target="#pane-inst-today" type="button" role="tab" aria-selected="true">
          <i class="bi bi-calendar-check me-1" aria-hidden="true"></i> Today's sessions (<?= count($todaySessions) ?>)
        </button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-inst-classes" data-bs-toggle="tab" data-bs-target="#pane-inst-classes" type="button" role="tab" aria-selected="false">
          <i class="bi bi-journal-bookmark me-1" aria-hidden="true"></i> My classes (<?= count($classes) ?>)
        </button>
      </li>
    </ul>
  </div>

  <div class="tab-content border-top">
    <div class="tab-pane fade show active" id="pane-inst-today" role="tabpanel" aria-labelledby="tab-inst-today">
      <?php if (empty($todaySessions)): ?>
        <div class="p-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
          <span class="text-secondary small">No attendance sessions uploaded for today yet.</span>
          <a class="btn btn-outline-primary btn-sm" href="<?= BASE_URL ?>/instructor/attendance.php">Upload session</a>
        </div>
      <?php else: ?>
        <?php foreach ($todaySessions as $sess):
          if ($nowTime < $sess['start_time']) {
              $stateBadge = '<span class="badge text-bg-secondary">Upcoming</span>';
          } elseif ($nowTime <= $sess['end_time']) {
              $stateBadge = '<span class="badge text-bg-success">Active now</span>';
          } else {
              $stateBadge = '<span class="cat-badge">Ended</span>';
          }
          $attUrl = BASE_URL . '/instructor/attendance.php?class_id=' . (int) $sess['class_id'] . '&date=' . urlencode($sess['session_date']);
        ?>
          <div class="record-row">
            <div class="record-text">
              <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <?= $stateBadge ?>
                <span class="text-secondary small"><?= e(fmt_time($sess['start_time'])) ?> – <?= e(fmt_time($sess['end_time'])) ?></span>
              </div>
              <h2>
                <a class="text-reset text-decoration-none" href="<?= e($attUrl) ?>"><?= e($sess['class_name']) ?></a>
              </h2>
              <p class="small text-secondary">
                <span class="text-success"><?= (int) $sess['present_cnt'] ?> Present</span> &middot;
                <span class="text-warning-emphasis"><?= (int) $sess['late_cnt'] ?> Late</span> &middot;
                <span class="text-danger"><?= (int) $sess['absent_cnt'] ?> Absent</span> &middot;
                <span><?= (int) $sess['excused_cnt'] ?> Excused</span>
              </p>
            </div>
            <a class="btn btn-outline-primary btn-sm" href="<?= e($attUrl) ?>">Open QR &amp; sheet</a>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="tab-pane fade" id="pane-inst-classes" role="tabpanel" aria-labelledby="tab-inst-classes">
      <?php if (empty($classes)): ?>
        <div class="p-4 text-secondary small">
          You have not created any classes yet. Click <strong>New class</strong> above to generate a class code for your students.
        </div>
      <?php else: ?>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th scope="col" class="ps-3">Class</th>
                <th scope="col">Code</th>
                <th scope="col" class="text-center">Students</th>
                <th scope="col" class="text-center">Assessments</th>
                <th scope="col" class="pe-3 text-end">Quick actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($classes as $c):
                $cid = (int) $c['id'];
              ?>
                <tr>
                  <td class="ps-3">
                    <div class="fw-semibold"><?= e($c['name']) ?></div>
                    <?php if (!empty($c['description'])): ?>
                      <div class="text-secondary small"><?= e($c['description']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td><span class="class-code"><?= e($c['class_code']) ?></span></td>
                  <td class="text-center"><?= (int) $c['student_count'] ?></td>
                  <td class="text-center"><?= (int) $c['assessment_count'] ?></td>
                  <td class="pe-3 text-end text-nowrap">
                    <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/instructor/scores.php?class_id=<?= $cid ?>">Scores</a>
                    <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/instructor/attendance.php?class_id=<?= $cid ?>">Attendance</a>
                    <a class="btn btn-outline-primary btn-sm" href="<?= BASE_URL ?>/instructor/standing.php?class_id=<?= $cid ?>">Standing</a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php require __DIR__ . '/../includes/footer.php';
