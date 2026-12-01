<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only administrators can open this page
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/grades.php';

$categories = [
    'activity'   => 'Activity',
    'laboratory' => 'Laboratory',
    'quiz'       => 'Quiz',
    'exam'       => 'Exam',
    'other'      => 'Other',
];
$attStatuses = [
    'present' => ['Present', 'text-bg-success'],
    'late'    => ['Late',    'text-bg-warning'],
    'absent'  => ['Absent',  'text-bg-danger'],
    'excused' => ['Excused', 'text-bg-secondary'],
];

function fmt_num(string|float|int|null $n): string {
    if ($n === null || $n === '') return '';
    return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
}

// Fetch all classes across the portal
$cStmt = $pdo->query(
    'SELECT c.id, c.name, c.class_code,
            u.first_name AS inst_first, u.last_name AS inst_last
     FROM classes c
     JOIN users u ON u.id = c.instructor_id
     ORDER BY c.created_at DESC, c.id DESC'
);
$classes = $cStmt->fetchAll();

// Determine selected class & active tab ('scores', 'attendance', or 'standing')
$view = in_array($_GET['view'] ?? '', ['scores', 'attendance', 'standing'], true) ? $_GET['view'] : 'scores';
$selectedClass = null;
$reqClassId = isset($_GET['class_id']) ? (int) $_GET['class_id'] : 0;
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

$assessments = [];
$selectedAssessment = null;
$students = [];

$sessions = [];
$selectedSession = null;
$selectedDate = '';
$attStudents = [];
$standingData = null;

if ($selectedClass) {
    if ($view === 'standing') {
        sync_expired_attendance($pdo, $classId);
        $standingData = compute_class_standing($pdo, $classId);
    } elseif ($view === 'scores') {
        $aStmt = $pdo->prepare(
            'SELECT a.id, a.category, a.title, a.max_score, a.created_at,
                    COUNT(s.id) AS graded_count
             FROM assessments a
             LEFT JOIN scores s ON s.assessment_id = a.id
             WHERE a.class_id = ?
             GROUP BY a.id, a.category, a.title, a.max_score, a.created_at
             ORDER BY a.created_at DESC, a.id DESC'
        );
        $aStmt->execute([$classId]);
        $assessments = $aStmt->fetchAll();

        $reqAssessmentId = isset($_GET['assessment_id']) ? (int) $_GET['assessment_id'] : 0;
        foreach ($assessments as $a) {
            if ((int) $a['id'] === $reqAssessmentId) {
                $selectedAssessment = $a;
                break;
            }
        }
        if (!$selectedAssessment && !empty($assessments)) {
            $selectedAssessment = $assessments[0];
        }

        if ($selectedAssessment) {
            $sStmt = $pdo->prepare(
                'SELECT u.first_name, u.last_name, u.username, s.score, s.updated_at
                 FROM enrollments e
                 JOIN users u ON u.id = e.student_id
                 LEFT JOIN scores s ON s.assessment_id = ? AND s.student_id = u.id
                 WHERE e.class_id = ?
                 ORDER BY u.last_name ASC, u.first_name ASC, u.id ASC'
            );
            $sStmt->execute([(int) $selectedAssessment['id'], $classId]);
            $students = $sStmt->fetchAll();
        }
    } else {
        $reqDate = trim((string) ($_GET['date'] ?? date('Y-m-d')));
        sync_expired_attendance($pdo, $classId);

        $sessStmt = $pdo->prepare(
            'SELECT s.session_date, s.start_time, s.end_time,
                    COALESCE(SUM(a.status = "present"), 0) AS present_count,
                    COALESCE(SUM(a.status = "late"), 0)    AS late_count,
                    COALESCE(SUM(a.status = "absent"), 0)  AS absent_count,
                    COALESCE(SUM(a.status = "excused"), 0) AS excused_count
             FROM attendance_sessions s
             LEFT JOIN attendance a
                    ON a.class_id = s.class_id
                   AND a.session_date = s.session_date
             WHERE s.class_id = ?
             GROUP BY s.session_date, s.start_time, s.end_time
             ORDER BY s.session_date DESC'
        );
        $sessStmt->execute([$classId]);
        $sessions = $sessStmt->fetchAll();

        foreach ($sessions as $sess) {
            if ($sess['session_date'] === $reqDate) {
                $selectedSession = $sess;
                $selectedDate = $reqDate;
                break;
            }
        }
        if (!$selectedSession && !empty($sessions)) {
            $selectedSession = $sessions[0];
            $selectedDate = $sessions[0]['session_date'];
        }

        if ($selectedDate !== '') {
            $stStmt = $pdo->prepare(
                'SELECT u.first_name, u.last_name, u.username, a.status, a.time_in
                 FROM enrollments e
                 JOIN users u ON u.id = e.student_id
                 LEFT JOIN attendance a
                        ON a.class_id = e.class_id
                       AND a.student_id = u.id
                       AND a.session_date = ?
                 WHERE e.class_id = ?
                 ORDER BY u.last_name ASC, u.first_name ASC, u.id ASC'
            );
            $stStmt->execute([$selectedDate, $classId]);
            $attStudents = $stStmt->fetchAll();
        }
    }
}

$pageTitle = 'Academic records';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/admin/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Academic records</h1>
      <p>Monitor assessments, student scores, and session attendance across all classes.</p>
    </div>
    <?php if (!empty($classes)): ?>
      <form method="get" class="d-flex flex-wrap align-items-center gap-2">
        <input type="hidden" name="view" value="<?= e($view) ?>">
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

<?php if (empty($classes)): ?>
  <section class="records p-4 text-secondary">
    No classes have been created yet.
  </section>
<?php else: ?>
  <div class="d-flex flex-wrap gap-2 mb-4">
    <a class="btn <?= $view === 'scores' ? 'btn-primary' : 'btn-outline-secondary' ?>"
       href="<?= BASE_URL ?>/admin/records.php?class_id=<?= $classId ?>&view=scores">
      <i class="bi bi-pencil-square me-1" aria-hidden="true"></i> Assessments &amp; scores
    </a>
    <a class="btn <?= $view === 'attendance' ? 'btn-primary' : 'btn-outline-secondary' ?>"
       href="<?= BASE_URL ?>/admin/records.php?class_id=<?= $classId ?>&view=attendance">
      <i class="bi bi-calendar-check me-1" aria-hidden="true"></i> Attendance
    </a>
    <a class="btn <?= $view === 'standing' ? 'btn-primary' : 'btn-outline-secondary' ?>"
       href="<?= BASE_URL ?>/admin/records.php?class_id=<?= $classId ?>&view=standing">
      <i class="bi bi-graph-up me-1" aria-hidden="true"></i> Class standing
    </a>
  </div>

  <?php if ($view === 'standing' && $standingData):
    $weights = $standingData['weights'];
    $stRows = $standingData['students'];
  ?>
    <section class="records" aria-labelledby="admin-standing-heading">
      <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span id="admin-standing-heading">Class standing — <?= e($selectedClass['name']) ?> (<?= count($stRows) ?>)</span>
        <span class="text-secondary small fw-normal">
          Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
        </span>
      </div>
      <?php if (empty($stRows)): ?>
        <div class="p-4 text-secondary">No students are enrolled in this class yet.</div>
      <?php else: ?>
        <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
          <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="input-group input-group-sm" style="max-width: 260px;">
              <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
              <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search student name or username..." aria-label="Search students">
            </div>
            <div class="d-flex align-items-center gap-1">
              <label for="sortAdminStanding" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
              <select id="sortAdminStanding" class="form-select form-select-sm table-sort-select" style="width: auto;">
                <option value="name-asc">Name (A–Z)</option>
                <option value="name-desc">Name (Z–A)</option>
                <option value="grade-desc">Grade (High to Low)</option>
                <option value="grade-asc">Grade (Low to High)</option>
                <option value="att-desc">Attendance (High to Low)</option>
                <option value="att-asc">Attendance (Low to High)</option>
              </select>
            </div>
          </div>
          <span class="small text-secondary table-search-count" data-label="students">Showing <?= count($stRows) ?> students</span>
        </div>

        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th scope="col" class="ps-3">Student</th>
                <?php foreach ($categories as $cat => $label): ?>
                  <?php if ($weights[$cat] > 0 || ($standingData['cat_count'][$cat] ?? 0) > 0): ?>
                    <th scope="col" class="text-end small">
                      <?= e($label) ?><br>
                      <span class="text-secondary fw-normal">(<?= e(fmt_grade($weights[$cat])) ?>%)</span>
                    </th>
                  <?php endif; ?>
                <?php endforeach; ?>
                <th scope="col" class="text-end small">Attendance</th>
                <th scope="col" class="text-end">Grade</th>
                <th scope="col" class="pe-3 text-end">Standing</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($stRows as $st): ?>
                <tr data-name="<?= e($st['name']) ?>"
                    data-grade="<?= $st['overall'] !== null ? (float) $st['overall'] : -1 ?>"
                    data-att="<?= $st['att_rate'] !== null ? (float) $st['att_rate'] : -1 ?>">
                  <td class="ps-3">
                    <div class="fw-semibold"><?= e($st['name']) ?></div>
                    <div class="text-secondary small"><?= e($st['username']) ?></div>
                  </td>
                  <?php foreach ($categories as $cat => $label): ?>
                    <?php if ($weights[$cat] > 0 || ($standingData['cat_count'][$cat] ?? 0) > 0):
                      $cData = $st['categories'][$cat];
                    ?>
                      <td class="text-end small">
                        <?= $cData['pct'] !== null ? e(fmt_grade($cData['pct'], 1)) . '%' : '<span class="text-secondary">—</span>' ?>
                      </td>
                    <?php endif; ?>
                  <?php endforeach; ?>
                  <td class="text-end small">
                    <?= $st['att_rate'] !== null ? e(fmt_grade($st['att_rate'], 1)) . '%' : '<span class="text-secondary">—</span>' ?>
                  </td>
                  <td class="text-end fw-bold">
                    <?= $st['overall'] !== null ? e(fmt_grade($st['overall'], 2)) . '%' : '<span class="text-secondary fw-normal">—</span>' ?>
                  </td>
                  <td class="pe-3 text-end">
                    <?php if ($st['overall'] === null): ?>
                      <span class="badge text-bg-secondary">No grades yet</span>
                    <?php elseif ($st['passed']): ?>
                      <span class="badge text-bg-success">Passed</span>
                    <?php else: ?>
                      <span class="badge text-bg-warning">Needs improvement</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  <?php elseif ($view === 'scores'): ?>
    <div class="row g-4">
      <div class="col-lg-4">
        <section class="records" aria-labelledby="assessments-list-heading">
          <div class="records-title" id="assessments-list-heading">
            Assessments — <?= e($selectedClass['name']) ?> (<?= count($assessments) ?>)
          </div>
          <?php if (empty($assessments)): ?>
            <div class="p-3 p-md-4 text-secondary small">
              No assessments recorded for this class yet.
            </div>
          <?php else: ?>
            <?php foreach ($assessments as $a):
              $active = $selectedAssessment && (int) $a['id'] === (int) $selectedAssessment['id'];
              $url = BASE_URL . '/admin/records.php?class_id=' . $classId . '&view=scores&assessment_id=' . (int) $a['id'];
            ?>
              <div class="record-row record-row-link <?= $active ? 'record-row-active' : '' ?>">
                <div class="record-text">
                  <div class="d-flex align-items-center gap-2 mb-1">
                    <span class="cat-badge"><?= e($categories[$a['category']] ?? ucfirst($a['category'])) ?></span>
                    <span class="text-secondary small">Max: <?= e(fmt_num($a['max_score'])) ?></span>
                  </div>
                  <h2>
                    <a class="text-reset text-decoration-none" href="<?= e($url) ?>">
                      <?= e($a['title']) ?>
                    </a>
                  </h2>
                  <p class="small text-secondary mt-1">
                    <?= (int) $a['graded_count'] ?> scored &middot; <?= e(date('M j, Y', strtotime($a['created_at']))) ?>
                  </p>
                </div>
                <a class="btn <?= $active ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm" href="<?= e($url) ?>">
                  <?= $active ? 'Viewing' : 'View' ?>
                </a>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </section>
      </div>

      <div class="col-lg-8">
        <?php if (!$selectedAssessment): ?>
          <section class="records p-4 text-secondary">
            No assessments have been created for <?= e($selectedClass['name']) ?> yet.
          </section>
        <?php else: ?>
          <section class="records" aria-labelledby="scores-table-heading">
            <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
              <div>
                <span class="cat-badge me-2"><?= e($categories[$selectedAssessment['category']] ?? $selectedAssessment['category']) ?></span>
                <span id="scores-table-heading"><?= e($selectedAssessment['title']) ?></span>
                <span class="text-secondary fw-normal ms-2">(Max score: <?= e(fmt_num($selectedAssessment['max_score'])) ?>)</span>
              </div>
              <span class="text-secondary small fw-normal">
                Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
              </span>
            </div>

            <?php if (empty($students)): ?>
              <div class="p-4 text-secondary">No students are enrolled in this class yet.</div>
            <?php else: ?>
              <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <div class="input-group input-group-sm" style="max-width: 260px;">
                    <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
                    <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search student name or username..." aria-label="Search students">
                  </div>
                  <div class="d-flex align-items-center gap-1">
                    <label for="sortAdminScores" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
                    <select id="sortAdminScores" class="form-select form-select-sm table-sort-select" style="width: auto;">
                      <option value="name-asc">Name (A–Z)</option>
                      <option value="name-desc">Name (Z–A)</option>
                      <option value="score-desc">Score (High to Low)</option>
                      <option value="score-asc">Score (Low to High)</option>
                    </select>
                  </div>
                </div>
                <span class="small text-secondary table-search-count" data-label="students">Showing <?= count($students) ?> students</span>
              </div>

              <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                  <thead class="table-light">
                    <tr>
                      <th scope="col" class="ps-3">Student</th>
                      <th scope="col">Username</th>
                      <th scope="col" class="text-end">Score</th>
                      <th scope="col" class="pe-3 text-end">Percentage</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($students as $st):
                      $hasScore = $st['score'] !== null;
                      $max = (float) $selectedAssessment['max_score'];
                      $pct = ($hasScore && $max > 0) ? round(((float) $st['score'] / $max) * 100, 1) : null;
                    ?>
                      <tr data-name="<?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?>"
                          data-score="<?= $st['score'] !== null ? (float) $st['score'] : -1 ?>">
                        <td class="ps-3 fw-semibold"><?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?></td>
                        <td class="text-secondary small"><?= e($st['username']) ?></td>
                        <td class="text-end">
                          <?php if ($hasScore): ?>
                            <span class="fw-semibold"><?= e(fmt_num($st['score'])) ?></span>
                            <span class="text-secondary small">/ <?= e(fmt_num($selectedAssessment['max_score'])) ?></span>
                          <?php else: ?>
                            <span class="text-secondary small">Not graded</span>
                          <?php endif; ?>
                        </td>
                        <td class="pe-3 text-end">
                          <?= $pct !== null ? '<span class="fw-semibold">' . e(fmt_num($pct)) . '%</span>' : '<span class="text-secondary">—</span>' ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php endif; ?>
          </section>
        <?php endif; ?>
      </div>
    </div>
  <?php else: ?>
    <div class="row g-4">
      <div class="col-lg-4">
        <section class="records" aria-labelledby="sessions-list-heading">
          <div class="records-title" id="sessions-list-heading">
            Sessions — <?= e($selectedClass['name']) ?> (<?= count($sessions) ?>)
          </div>
          <?php if (empty($sessions)): ?>
            <div class="p-3 p-md-4 text-secondary small">
              No attendance sessions recorded for this class yet.
            </div>
          <?php else: ?>
            <?php foreach ($sessions as $sess):
              $d = $sess['session_date'];
              $active = ($d === $selectedDate);
              $url = BASE_URL . '/admin/records.php?class_id=' . $classId . '&view=attendance&date=' . urlencode($d);
            ?>
              <div class="record-row record-row-link <?= $active ? 'record-row-active' : '' ?>">
                <div class="record-text">
                  <div class="text-secondary small mb-1">
                    <?= e(fmt_time($sess['start_time'])) ?> – <?= e(fmt_time($sess['end_time'])) ?>
                  </div>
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
                  <?= $active ? 'Viewing' : 'View' ?>
                </a>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </section>
      </div>

      <div class="col-lg-8">
        <?php if ($selectedDate === ''): ?>
          <section class="records p-4 text-secondary">
            No attendance sessions have been recorded for <?= e($selectedClass['name']) ?> yet.
          </section>
        <?php else: ?>
          <section class="records" aria-labelledby="att-table-heading">
            <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
              <span id="att-table-heading">Attendance — <?= e(date('F j, Y', strtotime($selectedDate))) ?></span>
              <span class="text-secondary small fw-normal">
                Schedule: <?= e(fmt_time($selectedSession['start_time'])) ?> – <?= e(fmt_time($selectedSession['end_time'])) ?>
                &middot; Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
              </span>
            </div>

            <?php if (empty($attStudents)): ?>
              <div class="p-4 text-secondary">No students are enrolled in this class yet.</div>
            <?php else: ?>
              <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div class="d-flex flex-wrap align-items-center gap-2">
                  <div class="input-group input-group-sm" style="max-width: 260px;">
                    <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
                    <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search student name or username..." aria-label="Search students">
                  </div>
                  <div class="d-flex align-items-center gap-1">
                    <label for="sortAdminAtt" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
                    <select id="sortAdminAtt" class="form-select form-select-sm table-sort-select" style="width: auto;">
                      <option value="name-asc">Name (A–Z)</option>
                      <option value="name-desc">Name (Z–A)</option>
                      <option value="status-asc">Status (Present first)</option>
                      <option value="time-desc">Time-in (Latest first)</option>
                      <option value="time-asc">Time-in (Earliest first)</option>
                    </select>
                  </div>
                </div>
                <span class="small text-secondary table-search-count" data-label="students">Showing <?= count($attStudents) ?> students</span>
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
                    <?php foreach ($attStudents as $st):
                      $statusKey = $st['status'] ?? '';
                      [$label, $badgeClass] = $attStatuses[$statusKey] ?? ['Not marked', 'text-bg-light text-secondary'];
                    ?>
                      <tr data-name="<?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?>"
                          data-status="<?= e($statusKey) ?>"
                          data-time="<?= !empty($st['time_in']) ? strtotime('1970-01-01 ' . $st['time_in']) : 0 ?>">
                        <td class="ps-3 fw-semibold"><?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?></td>
                        <td class="text-secondary small"><?= e($st['username']) ?></td>
                        <td class="text-secondary small"><?= e(fmt_time($st['time_in'] ?? null)) ?></td>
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
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>