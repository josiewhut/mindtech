<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');   // only students can open this page
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/grades.php';

$studentId = (int) $_SESSION['user_id'];
$categories = grade_categories();

// Fetch all classes this student is enrolled in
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

// Determine selected class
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

if ($selectedClass) {
    sync_expired_attendance($pdo, $classId);
}
$standing = $selectedClass ? compute_class_standing($pdo, $classId, $studentId) : null;
$myRow = ($standing && isset($standing['students'][$studentId])) ? $standing['students'][$studentId] : null;

$pageTitle = 'My standing';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/student/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>My standing</h1>
      <p>View your automatically computed grade and category breakdown for each class.</p>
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

<?php if (empty($classes)): ?>
  <section class="records p-4">
    <p class="mb-3 text-secondary">You have not joined any classes yet. Join a class first to view your standing.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/student/classes.php">Join a class</a>
  </section>
<?php elseif ($myRow): ?>
  <div class="row g-3 mb-4">
    <div class="col-md-4">
      <div class="records p-3 text-center h-100 d-flex flex-column justify-content-center">
        <div class="small text-secondary mb-1">Computed Grade</div>
        <div class="fs-2 fw-bold">
          <?= $myRow['overall'] !== null ? e(fmt_grade($myRow['overall'], 2)) . '%' : '—' ?>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="records p-3 text-center h-100 d-flex flex-column justify-content-center">
        <div class="small text-secondary mb-1">Standing</div>
        <div>
          <?php if ($myRow['overall'] === null): ?>
            <span class="badge text-bg-secondary fs-6">No grades yet</span>
          <?php elseif ($myRow['passed']): ?>
            <span class="badge text-bg-success fs-6">Passed</span>
          <?php else: ?>
            <span class="badge text-bg-warning fs-6">Needs improvement</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="col-md-4">
      <div class="records p-3 text-center h-100 d-flex flex-column justify-content-center">
        <div class="small text-secondary mb-1">Attendance Rate</div>
        <div class="fs-3 fw-bold">
          <?= $myRow['att_rate'] !== null ? e(fmt_grade($myRow['att_rate'], 1)) . '%' : '—' ?>
        </div>
        <div class="small text-secondary">
          <?= $myRow['att_present'] ?> P &middot; <?= $myRow['att_late'] ?> L &middot; <?= $myRow['att_absent'] ?> A &middot; <?= $myRow['att_excused'] ?> E
        </div>
      </div>
    </div>
  </div>

  <section class="records" aria-labelledby="breakdown-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="breakdown-heading"><?= e($selectedClass['name']) ?> — Category breakdown</span>
      <span class="text-secondary small fw-normal">
        Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
      </span>
    </div>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th scope="col" class="ps-3">Category</th>
            <th scope="col" class="text-end">Weight</th>
            <th scope="col" class="text-end">Assessments</th>
            <th scope="col" class="text-end">Total score</th>
            <th scope="col" class="text-end">Category average</th>
            <th scope="col" class="pe-3 text-end">Weighted points</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($myRow['categories'] as $cat => $cData): ?>
            <tr>
              <td class="ps-3 fw-semibold"><?= e($cData['label']) ?></td>
              <td class="text-end"><?= e(fmt_grade($cData['weight'])) ?>%</td>
              <td class="text-end text-secondary small">
                <?= (int) $cData['graded_count'] ?> / <?= (int) $cData['count'] ?> graded
              </td>
              <td class="text-end">
                <?php if ($cData['max'] > 0): ?>
                  <span class="fw-semibold"><?= e(fmt_grade($cData['earned'])) ?></span>
                  <span class="text-secondary small">/ <?= e(fmt_grade($cData['max'])) ?></span>
                <?php else: ?>
                  <span class="text-secondary small">No items</span>
                <?php endif; ?>
              </td>
              <td class="text-end">
                <?= $cData['pct'] !== null ? e(fmt_grade($cData['pct'], 2)) . '%' : '<span class="text-secondary">—</span>' ?>
              </td>
              <td class="pe-3 text-end fw-semibold">
                <?= $cData['pct'] !== null && $cData['weight'] > 0 ? e(fmt_grade($cData['contribution'], 2)) . '%' : '<span class="text-secondary fw-normal">—</span>' ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
