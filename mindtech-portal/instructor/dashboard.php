<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only the instructor role can open this page
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/grades.php';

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

// Analytics accumulators
$classChartLabels   = [];
$classAvgGrades     = [];
$classAvgAttendance = [];
$tierCounts         = ['high' => 0, 'pass' => 0, 'risk' => 0, 'ungraded' => 0];
$atRiskRows         = [];

foreach ($classes as $c) {
    $cid = (int) $c['id'];
    sync_expired_attendance($pdo, $cid);
    $totalEnrollments += (int) $c['student_count'];
    $totalAssessments += (int) $c['assessment_count'];

    $standing   = compute_class_standing($pdo, $cid);
    $gSum       = 0.0;
    $gCnt       = 0;
    $attSum     = 0.0;
    $attCnt     = 0;

    foreach ($standing['students'] as $stRow) {
        $overall = $stRow['overall'];
        $attRate = $stRow['att_rate'];

        if ($overall !== null) {
            $gSum += (float) $overall;
            $gCnt++;
            if ($overall >= 90.0) {
                $tierCounts['high']++;
            } elseif ($overall >= 75.0) {
                $tierCounts['pass']++;
            } else {
                $tierCounts['risk']++;
            }
        } else {
            $tierCounts['ungraded']++;
        }

        if ($attRate !== null) {
            $attSum += (float) $attRate;
            $attCnt++;
        }

        $lowGrade = ($overall !== null && $overall < 75.0);
        $lowAtt   = ($attRate !== null && $attRate < 75.0);
        if ($lowGrade || $lowAtt) {
            $atRiskRows[] = [
                'class_id'   => $cid,
                'class_name' => $c['name'],
                'name'       => $stRow['name'],
                'username'   => $stRow['username'],
                'overall'    => $overall,
                'att_rate'   => $attRate,
                'low_grade'  => $lowGrade,
                'low_att'    => $lowAtt,
            ];
        }
    }

    $classChartLabels[]   = mb_strimwidth($c['name'], 0, 26, '…', 'UTF-8');
    $classAvgGrades[]     = $gCnt > 0 ? round($gSum / $gCnt, 1) : 0;
    $classAvgAttendance[] = $attCnt > 0 ? round($attSum / $attCnt, 1) : 0;
}

// Prioritize most urgent at-risk students first (failing both -> lowest percentage -> name)
usort($atRiskRows, static function (array $a, array $b): int {
    $sevA = ($a['low_grade'] ? 1 : 0) + ($a['low_att'] ? 1 : 0);
    $sevB = ($b['low_grade'] ? 1 : 0) + ($b['low_att'] ? 1 : 0);
    if ($sevA !== $sevB) {
        return $sevB <=> $sevA;
    }
    $minA = min($a['overall'] ?? 100.0, $a['att_rate'] ?? 100.0);
    $minB = min($b['overall'] ?? 100.0, $b['att_rate'] ?? 100.0);
    if (abs($minA - $minB) > 0.001) {
        return $minA <=> $minB;
    }
    return strcasecmp($a['name'], $b['name']);
});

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

// Fetch last 8 sessions across classes for Attendance Trend chart
$trendStmt = $pdo->prepare(
    'SELECT s.session_date, c.name AS class_name,
            COALESCE(SUM(att.status = "present"), 0) AS present_cnt,
            COALESCE(SUM(att.status = "late"), 0)    AS late_cnt,
            COALESCE(SUM(att.status = "absent"), 0)  AS absent_cnt,
            COALESCE(SUM(att.status = "excused"), 0) AS excused_cnt
     FROM attendance_sessions s
     JOIN classes c           ON c.id = s.class_id
     LEFT JOIN attendance att ON att.class_id = s.class_id AND att.session_date = s.session_date
     WHERE c.instructor_id = ?
     GROUP BY s.id, s.session_date, c.name
     ORDER BY s.session_date DESC, s.start_time DESC
     LIMIT 8'
);
$trendStmt->execute([$instructorId]);
$trendSessions = array_reverse($trendStmt->fetchAll());

$trendLabels  = [];
$trendPresent = [];
$trendLate    = [];
$trendAbsent  = [];
$trendExcused = [];
foreach ($trendSessions as $tr) {
    $shortCls = mb_strimwidth($tr['class_name'], 0, 14, '…', 'UTF-8');
    $trendLabels[]  = date('M j', strtotime($tr['session_date'])) . ' (' . $shortCls . ')';
    $trendPresent[] = (int) $tr['present_cnt'];
    $trendLate[]    = (int) $tr['late_cnt'];
    $trendAbsent[]  = (int) $tr['absent_cnt'];
    $trendExcused[] = (int) $tr['excused_cnt'];
}

// Fetch assessments that still have ungraded enrolled students
$pendStmt = $pdo->prepare(
    'SELECT a.id, a.class_id, a.title, a.category, c.name AS class_name,
            (SELECT COUNT(*) FROM enrollments e WHERE e.class_id = a.class_id) AS enrolled_cnt,
            (SELECT COUNT(DISTINCT sc.student_id)
             FROM scores sc
             JOIN enrollments e2 ON e2.class_id = a.class_id AND e2.student_id = sc.student_id
             WHERE sc.assessment_id = a.id) AS graded_cnt
     FROM assessments a
     JOIN classes c ON c.id = a.class_id
     WHERE c.instructor_id = ?
     ORDER BY a.created_at DESC, a.id DESC'
);
$pendStmt->execute([$instructorId]);
$pendingAssessments = [];
foreach ($pendStmt->fetchAll() as $pa) {
    $enr = (int) $pa['enrolled_cnt'];
    $grd = (int) $pa['graded_cnt'];
    if ($enr > 0 && $grd < $enr) {
        $pa['enrolled_cnt'] = $enr;
        $pa['graded_cnt']   = $grd;
        $pendingAssessments[] = $pa;
    }
}

$attentionTotal = count($atRiskRows) + count($pendingAssessments);

$pageTitle = 'Instructor dashboard';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head d-flex flex-wrap justify-content-between align-items-end gap-3">
  <div>
    <h1>Welcome, <?= e($_SESSION['name']) ?></h1>
    <p class="mb-0">Class analytics, standing insights, and today's sessions for <?= e(date('l, F j, Y', strtotime($today))) ?>.</p>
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

<?php if (!empty($classes)): ?>
  <div class="row g-3 mb-4">
    <div class="col-lg-7">
      <section class="records h-100" aria-labelledby="chart-perf-heading">
        <div class="records-title d-flex justify-content-between align-items-center">
          <span id="chart-perf-heading"><i class="bi bi-bar-chart me-1 text-primary" aria-hidden="true"></i> Class standing vs. attendance (%)</span>
          <span class="small text-secondary fw-normal">Passing grade: 75%</span>
        </div>
        <div class="p-3">
          <div class="chart-wrap">
            <canvas id="instClassChart" aria-label="Bar chart of class standing and attendance"></canvas>
          </div>
        </div>
      </section>
    </div>

    <div class="col-lg-5">
      <section class="records h-100" aria-labelledby="chart-dist-heading">
        <div class="records-title d-flex justify-content-between align-items-center">
          <span id="chart-dist-heading"><i class="bi bi-pie-chart me-1 text-primary" aria-hidden="true"></i> Student standing distribution</span>
          <span class="small text-secondary fw-normal"><?= array_sum($tierCounts) ?> records</span>
        </div>
        <div class="p-3">
          <?php if (array_sum($tierCounts) === 0): ?>
            <div class="text-secondary small py-5 text-center">No enrolled students yet to chart standing tiers.</div>
          <?php else: ?>
            <div class="chart-wrap">
              <canvas id="instTierChart" aria-label="Doughnut chart of student standing tiers"></canvas>
            </div>
          <?php endif; ?>
        </div>
      </section>
    </div>
  </div>
<?php endif; ?>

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
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-inst-trend" data-bs-toggle="tab" data-bs-target="#pane-inst-trend" type="button" role="tab" aria-selected="false">
          <i class="bi bi-graph-up me-1" aria-hidden="true"></i> Attendance trend
        </button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-inst-attention" data-bs-toggle="tab" data-bs-target="#pane-inst-attention" type="button" role="tab" aria-selected="false">
          <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i> Attention needed
          <?php if ($attentionTotal > 0): ?>
            <span class="badge text-bg-warning ms-1"><?= $attentionTotal ?></span>
          <?php endif; ?>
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
                <span class="text-secondary small"><?= e(fmt_time($sess['start_time'])) ?> &ndash; <?= e(fmt_time($sess['end_time'])) ?></span>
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
                    <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/instructor/materials.php?class_id=<?= $cid ?>">Materials</a>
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

    <div class="tab-pane fade" id="pane-inst-trend" role="tabpanel" aria-labelledby="tab-inst-trend">
      <?php if (empty($trendSessions)): ?>
        <div class="p-4 text-secondary small">
          No attendance sessions recorded yet. Upload sessions to visualize attendance trends across dates.
        </div>
      <?php else: ?>
        <div class="p-3 p-md-4">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="small text-secondary">Last <?= count($trendSessions) ?> attendance sessions across your classes</span>
            <a class="small text-decoration-none" href="<?= BASE_URL ?>/instructor/attendance.php">Open attendance</a>
          </div>
          <div class="chart-wrap">
            <canvas id="instTrendChart" aria-label="Stacked bar chart of session attendance trends"></canvas>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <div class="tab-pane fade" id="pane-inst-attention" role="tabpanel" aria-labelledby="tab-inst-attention">
      <?php if ($attentionTotal === 0): ?>
        <div class="p-4 text-secondary small">
          <i class="bi bi-check-circle text-success me-1" aria-hidden="true"></i>
          Everything looks healthy — all assessments are graded and no enrolled students are currently below 75% standing or attendance.
        </div>
      <?php else: ?>
        <div class="p-3 p-md-4">
          <div class="row g-4">
            <div class="col-lg-6">
              <h2 class="h6 fw-bold mb-2">
                <i class="bi bi-person-exclamation text-danger me-1" aria-hidden="true"></i>
                Students needing support (<?= count($atRiskRows) ?>)
              </h2>
              <?php if (empty($atRiskRows)): ?>
                <p class="small text-secondary mb-0">No students are currently below 75% grade or attendance.</p>
              <?php else:
                $riskLimit = 8;
              ?>
                <div class="list-group list-group-flush border rounded">
                  <?php foreach ($atRiskRows as $idx => $rk):
                    $isExtra = $idx >= $riskLimit;
                  ?>
                    <a href="<?= BASE_URL ?>/instructor/standing.php?class_id=<?= (int) $rk['class_id'] ?>"
                       class="list-group-item list-group-item-action justify-content-between align-items-center gap-2 py-2 <?= $isExtra ? 'd-none attention-extra-risk' : 'd-flex' ?>">
                      <div>
                        <div class="fw-semibold small"><?= e($rk['name']) ?> <span class="text-secondary fw-normal">(<?= e($rk['username']) ?>)</span></div>
                        <div class="text-secondary" style="font-size:.76rem;"><?= e($rk['class_name']) ?></div>
                      </div>
                      <div class="text-end text-nowrap">
                        <?php if ($rk['low_grade']): ?>
                          <span class="badge text-bg-warning">Grade <?= e(fmt_grade($rk['overall'], 1)) ?>%</span>
                        <?php endif; ?>
                        <?php if ($rk['low_att']): ?>
                          <span class="badge text-bg-danger">Att <?= e(fmt_grade($rk['att_rate'], 1)) ?>%</span>
                        <?php endif; ?>
                      </div>
                    </a>
                  <?php endforeach; ?>
                </div>
                <?php if (count($atRiskRows) > $riskLimit): ?>
                  <button type="button"
                          class="btn btn-outline-secondary btn-sm mt-2 attention-toggle-btn"
                          data-target=".attention-extra-risk"
                          data-total="<?= count($atRiskRows) ?>"
                          data-limit="<?= $riskLimit ?>"
                          aria-expanded="false">
                    <i class="bi bi-chevron-down me-1" aria-hidden="true"></i>
                    Show all <?= count($atRiskRows) ?> (<?= count($atRiskRows) - $riskLimit ?> more)
                  </button>
                <?php endif; ?>
              <?php endif; ?>
            </div>

            <div class="col-lg-6">
              <h2 class="h6 fw-bold mb-2">
                <i class="bi bi-pencil-square text-primary me-1" aria-hidden="true"></i>
                Pending score encoding (<?= count($pendingAssessments) ?>)
              </h2>
              <?php if (empty($pendingAssessments)): ?>
                <p class="small text-secondary mb-0">All posted assessments have scores recorded for every enrolled student.</p>
              <?php else:
                $pendLimit = 8;
              ?>
                <div class="list-group list-group-flush border rounded">
                  <?php foreach ($pendingAssessments as $idx => $pa):
                    $isExtra = $idx >= $pendLimit;
                  ?>
                    <a href="<?= BASE_URL ?>/instructor/scores.php?class_id=<?= (int) $pa['class_id'] ?>&amp;assessment_id=<?= (int) $pa['id'] ?>"
                       class="list-group-item list-group-item-action justify-content-between align-items-center gap-2 py-2 <?= $isExtra ? 'd-none attention-extra-pend' : 'd-flex' ?>">
                      <div>
                        <div class="fw-semibold small"><?= e($pa['title']) ?></div>
                        <div class="text-secondary" style="font-size:.76rem;">
                          <?= e($pa['class_name']) ?> &middot; <?= e(ucfirst($pa['category'])) ?>
                        </div>
                      </div>
                      <span class="badge text-bg-secondary text-nowrap">
                        <?= (int) $pa['graded_cnt'] ?> / <?= (int) $pa['enrolled_cnt'] ?> graded
                      </span>
                    </a>
                  <?php endforeach; ?>
                </div>
                <?php if (count($pendingAssessments) > $pendLimit): ?>
                  <button type="button"
                          class="btn btn-outline-secondary btn-sm mt-2 attention-toggle-btn"
                          data-target=".attention-extra-pend"
                          data-total="<?= count($pendingAssessments) ?>"
                          data-limit="<?= $pendLimit ?>"
                          aria-expanded="false">
                    <i class="bi bi-chevron-down me-1" aria-hidden="true"></i>
                    Show all <?= count($pendingAssessments) ?> (<?= count($pendingAssessments) - $pendLimit ?> more)
                  </button>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </div>
</section>

<script src="<?= CHART_JS ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  if (typeof Chart === 'undefined') return;

  const charts = [];
  const palette = {
    navy: '#1b2a4e',
    green: '#14584b',
    gold: '#c9a227',
    amber: '#f59e0b',
    red: '#dc2626',
    slate: '#94a3b8'
  };

  const classLabels = <?= json_encode($classChartLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const classGrades = <?= json_encode($classAvgGrades, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const classAtt    = <?= json_encode($classAvgAttendance, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

  const perfCanvas = document.getElementById('instClassChart');
  if (perfCanvas && classLabels.length > 0) {
    charts.push(new Chart(perfCanvas, {
      type: 'bar',
      data: {
        labels: classLabels,
        datasets: [
          { label: 'Avg. Grade %', data: classGrades, backgroundColor: palette.navy, borderRadius: 6 },
          { label: 'Attendance %', data: classAtt, backgroundColor: palette.green, borderRadius: 6 }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: { y: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } } },
        plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } }
      }
    }));
  }

  const tierData = <?= json_encode(array_values($tierCounts), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const tierCanvas = document.getElementById('instTierChart');
  if (tierCanvas) {
    charts.push(new Chart(tierCanvas, {
      type: 'doughnut',
      data: {
        labels: ['90–100% High', '75–89% Passing', 'Below 75% At-Risk', 'Ungraded'],
        datasets: [{
          data: tierData,
          backgroundColor: [palette.green, palette.navy, palette.amber, palette.slate],
          borderWidth: 2,
          borderColor: '#ffffff'
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '62%',
        plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } } }
      }
    }));
  }

  const trendLabels  = <?= json_encode($trendLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const trendCanvas  = document.getElementById('instTrendChart');
  if (trendCanvas && trendLabels.length > 0) {
    charts.push(new Chart(trendCanvas, {
      type: 'bar',
      data: {
        labels: trendLabels,
        datasets: [
          { label: 'Present', data: <?= json_encode($trendPresent) ?>, backgroundColor: palette.green },
          { label: 'Late',    data: <?= json_encode($trendLate) ?>,    backgroundColor: palette.amber },
          { label: 'Absent',  data: <?= json_encode($trendAbsent) ?>,  backgroundColor: palette.red },
          { label: 'Excused', data: <?= json_encode($trendExcused) ?>, backgroundColor: palette.slate }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: { x: { stacked: true }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } } },
        plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } }
      }
    }));
  }

  document.querySelectorAll('[data-bs-toggle="tab"]').forEach(function (tabEl) {
    tabEl.addEventListener('shown.bs.tab', function () {
      charts.forEach(function (c) { c.resize(); });
    });
  });

  document.querySelectorAll('.attention-toggle-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
      const selector = btn.dataset.target;
      const expanded = btn.getAttribute('aria-expanded') === 'true';
      document.querySelectorAll(selector).forEach(function (item) {
        item.classList.toggle('d-none', expanded);
        item.classList.toggle('d-flex', !expanded);
      });
      const nextState = !expanded;
      btn.setAttribute('aria-expanded', nextState ? 'true' : 'false');
      const total = btn.dataset.total || '';
      const limit = parseInt(btn.dataset.limit || '8', 10);
      const extra = Math.max(0, parseInt(total || '0', 10) - limit);
      btn.innerHTML = nextState
        ? '<i class="bi bi-chevron-up me-1" aria-hidden="true"></i> Show less'
        : '<i class="bi bi-chevron-down me-1" aria-hidden="true"></i> Show all ' + total + ' (' + extra + ' more)';
    });
  });
});
</script>

<?php require __DIR__ . '/../includes/footer.php';
