<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');   // only students can open this page
require_once __DIR__ . '/../config/database.php';

$studentId = (int) $_SESSION['user_id'];
$categories = [
    'activity'   => 'Activity',
    'laboratory' => 'Laboratory',
    'quiz'       => 'Quiz',
    'exam'       => 'Exam',
    'other'      => 'Other',
];

function fmt_num(string|float|int|null $n): string {
    if ($n === null || $n === '') return '';
    return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
}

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

// Fetch assessments and this student's score for the selected class
$items = [];
if ($selectedClass) {
    $aStmt = $pdo->prepare(
        'SELECT a.id, a.category, a.title, a.max_score, a.created_at,
                s.score, s.updated_at
         FROM assessments a
         LEFT JOIN scores s
                ON s.assessment_id = a.id
               AND s.student_id = ?
         WHERE a.class_id = ?
         ORDER BY a.created_at DESC, a.id DESC'
    );
    $aStmt->execute([$studentId, $classId]);
    $items = $aStmt->fetchAll();
}

$pageTitle = 'My scores';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/student/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>My scores</h1>
      <p>View your recorded activity, laboratory, quiz, and exam scores for each class.</p>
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
    <p class="mb-3 text-secondary">You have not joined any classes yet. Join a class first to see your assessments and scores.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/student/classes.php">Join a class</a>
  </section>
<?php else: ?>
  <section class="records" aria-labelledby="scores-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="scores-heading"><?= e($selectedClass['name']) ?> — Assessments (<?= count($items) ?>)</span>
      <span class="text-secondary small fw-normal">
        Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
      </span>
    </div>

    <?php if (empty($items)): ?>
      <div class="p-4 text-secondary">
        Your instructor has not posted any assessments for this class yet.
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th scope="col" class="ps-3">Assessment</th>
              <th scope="col">Category</th>
              <th scope="col">Date posted</th>
              <th scope="col" class="text-end">Your score</th>
              <th scope="col" class="pe-3 text-end">Percentage</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($items as $it):
              $hasScore = $it['score'] !== null;
              $max = (float) $it['max_score'];
              $pct = ($hasScore && $max > 0) ? round(((float) $it['score'] / $max) * 100, 1) : null;
            ?>
              <tr>
                <td class="ps-3 fw-semibold"><?= e($it['title']) ?></td>
                <td>
                  <span class="cat-badge"><?= e($categories[$it['category']] ?? ucfirst($it['category'])) ?></span>
                </td>
                <td class="text-secondary small"><?= e(date('M j, Y', strtotime($it['created_at']))) ?></td>
                <td class="text-end">
                  <?php if ($hasScore): ?>
                    <span class="fw-semibold"><?= e(fmt_num($it['score'])) ?></span>
                    <span class="text-secondary small">/ <?= e(fmt_num($it['max_score'])) ?></span>
                  <?php else: ?>
                    <span class="text-secondary small">Not yet graded ( / <?= e(fmt_num($it['max_score'])) ?>)</span>
                  <?php endif; ?>
                </td>
                <td class="pe-3 text-end">
                  <?php if ($pct !== null): ?>
                    <span class="fw-semibold"><?= e(fmt_num($pct)) ?>%</span>
                  <?php else: ?>
                    <span class="text-secondary">—</span>
                  <?php endif; ?>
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
