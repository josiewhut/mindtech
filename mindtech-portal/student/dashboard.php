<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');   // only the student role can open this page
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/grades.php';

$studentId = (int) $_SESSION['user_id'];
$today     = date('Y-m-d');
$nowTime   = date('H:i:s');

// Fetch enrolled classes
$cStmt = $pdo->prepare(
    'SELECT c.id, c.name, c.class_code,
            u.first_name AS inst_first, u.last_name AS inst_last
     FROM enrollments e
     JOIN classes c ON c.id = e.class_id
     JOIN users u   ON u.id = c.instructor_id
     WHERE e.student_id = ?
     ORDER BY e.joined_at DESC, e.id DESC'
);
$cStmt->execute([$studentId]);
$classes = $cStmt->fetchAll();

// Sync expired attendance & compute overall standing + attendance rate across classes
$gradeSum   = 0.0;
$gradeCount = 0;
$attTotal   = 0;
$attPresent = 0;

foreach ($classes as $c) {
    $cid = (int) $c['id'];
    sync_expired_attendance($pdo, $cid);
    $standing = compute_class_standing($pdo, $cid, $studentId);
    $stRow    = $standing['students'][$studentId] ?? null;
    if ($stRow) {
        if ($stRow['overall'] !== null) {
            $gradeSum += (float) $stRow['overall'];
            $gradeCount++;
        }
        $attTotal   += (int) $stRow['att_total'];
        $attPresent += (int) $stRow['att_present'] + (int) $stRow['att_late'] + (int) $stRow['att_excused'];
    }
}

$avgStanding = $gradeCount > 0 ? round($gradeSum / $gradeCount, 1) : null;
$attRate     = $attTotal > 0 ? round(($attPresent / $attTotal) * 100.0, 1) : null;
$unreadNotifs = unread_notification_count($studentId);

// Fetch today's uploaded attendance sessions across enrolled classes
$sessStmt = $pdo->prepare(
    'SELECT s.class_id, s.start_time, s.end_time, s.wifi_ip,
            c.name AS class_name,
            a.status AS att_status, a.time_in
     FROM enrollments e
     JOIN classes c             ON c.id = e.class_id
     JOIN attendance_sessions s ON s.class_id = c.id AND s.session_date = ?
     LEFT JOIN attendance a     ON a.class_id = s.class_id AND a.session_date = s.session_date AND a.student_id = e.student_id
     WHERE e.student_id = ?
     ORDER BY s.start_time ASC'
);
$sessStmt->execute([$today, $studentId]);
$todaySessions = $sessStmt->fetchAll();

// Fetch latest 5 recorded scores
$scStmt = $pdo->prepare(
    'SELECT sc.score, sc.updated_at, a.title, a.category, a.max_score,
            c.id AS class_id, c.name AS class_name
     FROM scores sc
     JOIN assessments a ON a.id = sc.assessment_id
     JOIN classes c     ON c.id = a.class_id
     JOIN enrollments e ON e.class_id = c.id AND e.student_id = sc.student_id
     WHERE sc.student_id = ?
     ORDER BY sc.updated_at DESC, sc.id DESC
     LIMIT 5'
);
$scStmt->execute([$studentId]);
$recentScores = $scStmt->fetchAll();

$categories = grade_categories();
$attStatuses = [
    'present' => ['Present', 'text-bg-success'],
    'late'    => ['Late',    'text-bg-warning'],
    'absent'  => ['Absent',  'text-bg-danger'],
    'excused' => ['Excused', 'text-bg-secondary'],
];

$pageTitle = 'Student dashboard';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head d-flex flex-wrap justify-content-between align-items-end gap-3">
  <div>
    <h1>Welcome, <?= e($_SESSION['name']) ?></h1>
    <p class="mb-0">Here is your overview for <?= e(date('l, F j, Y', strtotime($today))) ?>.</p>
  </div>
  <a class="join-btn" href="<?= BASE_URL ?>/student/classes.php">
    <i class="bi bi-plus-lg" aria-hidden="true"></i> Join class
  </a>
</header>

<div class="stat-strip" aria-label="Summary">
  <div class="stat-cell">
    <div class="stat-val text-primary"><?= count($classes) ?></div>
    <div class="stat-lbl">Enrolled classes</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val <?= $avgStanding !== null ? ($avgStanding >= 75 ? 'text-success' : 'text-danger') : 'text-secondary' ?>">
      <?= $avgStanding !== null ? e(fmt_grade($avgStanding, 1)) . '%' : '—' ?>
    </div>
    <div class="stat-lbl">Average standing</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val text-success"><?= $attRate !== null ? e(fmt_grade($attRate, 1)) . '%' : '—' ?></div>
    <div class="stat-lbl">Attendance rate</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val <?= $unreadNotifs > 0 ? 'text-danger' : 'text-secondary' ?>"><?= $unreadNotifs ?></div>
    <div class="stat-lbl">Unread notifications</div>
  </div>
</div>

<section class="records" aria-label="Dashboard activity">
  <div class="records-title pb-0 border-bottom-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <ul class="nav nav-tabs card-header-tabs" role="tablist">
      <li class="nav-item" role="presentation">
        <button class="nav-link active" id="tab-today-att" data-bs-toggle="tab" data-bs-target="#pane-today-att" type="button" role="tab" aria-selected="true">
          <i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i> Today's sessions (<?= count($todaySessions) ?>)
        </button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-recent-scores" data-bs-toggle="tab" data-bs-target="#pane-recent-scores" type="button" role="tab" aria-selected="false">
          <i class="bi bi-card-checklist me-1" aria-hidden="true"></i> Recent scores (<?= count($recentScores) ?>)
        </button>
      </li>
    </ul>
  </div>

  <div class="tab-content border-top">
    <div class="tab-pane fade show active" id="pane-today-att" role="tabpanel" aria-labelledby="tab-today-att">
      <?php if (empty($classes)): ?>
        <div class="p-4 text-secondary small">
          You have not joined any classes yet. Click <strong>Join class</strong> to enter an 8-character class code from your instructor.
        </div>
      <?php elseif (empty($todaySessions)): ?>
        <div class="p-4 text-secondary small">
          No attendance sessions are scheduled for today across your enrolled classes.
        </div>
      <?php else: ?>
        <?php foreach ($todaySessions as $ts):
          $isOpen = ($ts['att_status'] === null && $nowTime >= $ts['start_time'] && $nowTime <= $ts['end_time']);
          $onWifi = same_wifi_network($ts['wifi_ip'] ?? '', client_network_ip());
          if ($ts['att_status'] !== null) {
              [$badgeLabel, $badgeClass] = $attStatuses[$ts['att_status']] ?? [ucfirst($ts['att_status']), 'text-bg-secondary'];
          } elseif ($isOpen) {
              [$badgeLabel, $badgeClass] = ['Open for QR scan', 'text-bg-primary'];
          } elseif ($nowTime < $ts['start_time']) {
              [$badgeLabel, $badgeClass] = ['Upcoming', 'text-bg-secondary'];
          } else {
              [$badgeLabel, $badgeClass] = ['Ended', 'text-bg-secondary'];
          }
        ?>
          <div class="record-row">
            <div class="record-text">
              <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <span class="badge <?= e($badgeClass) ?>"><?= e($badgeLabel) ?></span>
                <?php if ($isOpen): ?>
                  <span class="badge <?= $onWifi ? 'text-bg-success' : 'text-bg-danger' ?>">
                    <i class="bi bi-wifi<?= $onWifi ? '' : '-off' ?> me-1" aria-hidden="true"></i>
                    <?= $onWifi ? 'Classroom Wi-Fi' : 'Wrong Wi-Fi' ?>
                  </span>
                <?php endif; ?>
              </div>
              <h2>
                <a class="text-reset text-decoration-none" href="<?= BASE_URL ?>/student/attendance.php?class_id=<?= (int) $ts['class_id'] ?>">
                  <?= e($ts['class_name']) ?>
                </a>
              </h2>
              <p>
                <?= e(fmt_time($ts['start_time'])) ?> – <?= e(fmt_time($ts['end_time'])) ?>
                <?php if (!empty($ts['time_in'])): ?>
                  &middot; Time in: <strong><?= e(fmt_time($ts['time_in'])) ?></strong>
                <?php endif; ?>
              </p>
            </div>
            <a class="btn <?= $isOpen ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm"
               href="<?= BASE_URL ?>/student/attendance.php?class_id=<?= (int) $ts['class_id'] ?>">
              <?= $isOpen ? 'Scan QR' : 'Open' ?>
            </a>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="tab-pane fade" id="pane-recent-scores" role="tabpanel" aria-labelledby="tab-recent-scores">
      <?php if (empty($recentScores)): ?>
        <div class="p-4 text-secondary small">
          No assessment scores have been recorded for you yet.
        </div>
      <?php else: ?>
        <?php foreach ($recentScores as $sc):
          $max = (float) $sc['max_score'];
          $val = (float) $sc['score'];
          $pct = $max > 0 ? round(($val / $max) * 100, 1) : 0;
          $catLabel = $categories[$sc['category']] ?? ucfirst($sc['category']);
        ?>
          <div class="record-row">
            <div class="record-text">
              <div class="d-flex align-items-center gap-2 mb-1">
                <span class="cat-badge"><?= e($catLabel) ?></span>
                <span class="text-secondary small"><?= e($sc['class_name']) ?></span>
              </div>
              <h2>
                <a class="text-reset text-decoration-none" href="<?= BASE_URL ?>/student/scores.php?class_id=<?= (int) $sc['class_id'] ?>">
                  <?= e($sc['title']) ?>
                </a>
              </h2>
              <p>Recorded <?= e(time_ago($sc['updated_at'])) ?></p>
            </div>
            <div class="text-end text-nowrap">
              <div class="fw-bold"><?= e(fmt_grade($val)) ?> / <?= e(fmt_grade($max)) ?></div>
              <div class="small <?= $pct >= 75 ? 'text-success' : 'text-danger' ?>"><?= e(fmt_grade($pct, 1)) ?>%</div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php require __DIR__ . '/../includes/footer.php';
