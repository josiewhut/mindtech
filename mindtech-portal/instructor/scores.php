<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only instructors can create assessments and encode scores
require_once __DIR__ . '/../config/database.php';

$instructorId = (int) $_SESSION['user_id'];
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

// Fetch all classes belonging to this instructor
$cStmt = $pdo->prepare(
    'SELECT id, name, class_code FROM classes WHERE instructor_id = ? ORDER BY created_at DESC, id DESC'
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

$error = '';
$title = '';
$category = 'activity';
$maxScoreInput = '100';

// Handle POST actions (create assessment, save scores, delete assessment)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedClass) {
    $action = $_POST['action'] ?? '';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'create_assessment') {
        $title         = clean_text($_POST['title'] ?? '');
        $category      = $_POST['category'] ?? '';
        $maxScoreInput = trim($_POST['max_score'] ?? '');

        if (!isset($categories[$category])) {
            $error = 'Select a valid assessment category.';
        } elseif ($title === '') {
            $error = 'Enter an assessment title.';
        } elseif (str_len($title) > 120) {
            $error = 'Title must be 120 characters or fewer.';
        } elseif (!valid_decimal_input($maxScoreInput) || (float) $maxScoreInput < 1 || (float) $maxScoreInput > 9999.99) {
            $error = 'Max score must be a number between 1 and 9999.99 (up to 2 decimal places).';
        } else {
            $maxScore = round((float) $maxScoreInput, 2);
            try {
                $ins = $pdo->prepare(
                    'INSERT INTO assessments (class_id, category, title, max_score) VALUES (?, ?, ?, ?)'
                );
                $ins->execute([$classId, $category, $title, $maxScore]);
                $newId = (int) $pdo->lastInsertId();
                audit_log('assessment.create', 'Created ' . $category . ' "' . $title . '" (max ' . fmt_num($maxScore) . ') in class #' . $classId . '.', 'assessment', $newId);

                $enrolledStmts = $pdo->prepare('SELECT student_id FROM enrollments WHERE class_id = ?');
                $enrolledStmts->execute([$classId]);
                $enrolledSids = $enrolledStmts->fetchAll(PDO::FETCH_COLUMN);
                foreach ($enrolledSids as $sid) {
                    add_notification(
                        (int) $sid,
                        'New assessment: ' . $title,
                        'A new ' . $category . ' "' . $title . '" (Max ' . fmt_num($maxScore) . ' pts) was posted in ' . $selectedClass['name'] . '.',
                        BASE_URL . '/student/scores.php?class_id=' . $classId,
                        'assessment'
                    );
                }

                $_SESSION['flash_success'] = 'Assessment "' . $title . '" created. You can now encode student scores below.';
                header('Location: ' . BASE_URL . '/instructor/scores.php?class_id=' . $classId . '&assessment_id=' . $newId);
                exit;
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062 || (string) $e->getCode() === '23000') {
                    $error = 'An assessment with that title and category already exists in this class.';
                } else {
                    throw $e;
                }
            }
        }
    } elseif ($action === 'delete_assessment') {
        $delId = (int) ($_POST['assessment_id'] ?? 0);
        $del = $pdo->prepare('DELETE FROM assessments WHERE id = ? AND class_id = ?');
        $del->execute([$delId, $classId]);
        if ($del->rowCount() > 0) {
            audit_log('assessment.delete', 'Deleted assessment #' . $delId . ' (and its scores) from class #' . $classId . '.', 'assessment', $delId);
        }

        $_SESSION['flash_success'] = 'Assessment deleted.';
        header('Location: ' . BASE_URL . '/instructor/scores.php?class_id=' . $classId);
        exit;
    } elseif ($action === 'save_scores') {
        $assessmentId = (int) ($_POST['assessment_id'] ?? 0);

        // Verify assessment belongs to this instructor's selected class
        $aChk = $pdo->prepare('SELECT id, title, max_score FROM assessments WHERE id = ? AND class_id = ? LIMIT 1');
        $aChk->execute([$assessmentId, $classId]);
        $targetAssessment = $aChk->fetch();

        if (!$targetAssessment) {
            $error = 'Assessment not found.';
        } else {
            $maxScore = (float) $targetAssessment['max_score'];

            // Fetch enrolled student IDs for this class
            $eStmt = $pdo->prepare('SELECT student_id FROM enrollments WHERE class_id = ?');
            $eStmt->execute([$classId]);
            $validStudents = array_flip(array_map('intval', $eStmt->fetchAll(PDO::FETCH_COLUMN)));

            $postedScores = $_POST['scores'] ?? [];
            if (!is_array($postedScores)) {
                $postedScores = [];
            }

            $toUpsert = [];
            $toDelete = [];

            foreach ($postedScores as $sid => $rawVal) {
                $sid = (int) $sid;
                if (!isset($validStudents[$sid])) {
                    continue;
                }
                $val = trim((string) $rawVal);
                if ($val === '') {
                    $toDelete[] = $sid;
                } elseif (!valid_decimal_input($val) || (float) $val < 0 || (float) $val > $maxScore) {
                    $error = 'Every score must be a number between 0 and ' . fmt_num($maxScore) . ' (up to 2 decimal places).';
                    break;
                } else {
                    $toUpsert[$sid] = round((float) $val, 2);
                }
            }

            if ($error === '') {
                $pdo->beginTransaction();
                try {
                    if (!empty($toUpsert)) {
                        $upStmt = $pdo->prepare(
                            'INSERT INTO scores (assessment_id, student_id, score)
                             VALUES (?, ?, ?)
                             ON DUPLICATE KEY UPDATE score = VALUES(score)'
                        );
                        foreach ($toUpsert as $sid => $sc) {
                            $upStmt->execute([$assessmentId, $sid, $sc]);
                        }
                    }
                    if (!empty($toDelete)) {
                        $delStmt = $pdo->prepare('DELETE FROM scores WHERE assessment_id = ? AND student_id = ?');
                        foreach ($toDelete as $sid) {
                            $delStmt->execute([$assessmentId, $sid]);
                        }
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    throw $e;
                }

                audit_log(
                    'scores.save',
                    'Saved scores for "' . $targetAssessment['title'] . '": ' . count($toUpsert) . ' recorded, ' . count($toDelete) . ' cleared.',
                    'assessment',
                    $assessmentId
                );

                foreach ($toUpsert as $sid => $sc) {
                    add_notification(
                        (int) $sid,
                        'Score updated: ' . $targetAssessment['title'],
                        'Your score for "' . $targetAssessment['title'] . '" in ' . $selectedClass['name'] . ' is ' . fmt_num($sc) . ' / ' . fmt_num($maxScore) . '.',
                        BASE_URL . '/student/scores.php?class_id=' . $classId,
                        'score'
                    );
                }

                $_SESSION['flash_success'] = 'Scores saved for "' . $targetAssessment['title'] . '".';
                header('Location: ' . BASE_URL . '/instructor/scores.php?class_id=' . $classId . '&assessment_id=' . $assessmentId);
                exit;
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// Fetch assessments for the selected class
$assessments = [];
$selectedAssessment = null;
$students = [];

if ($selectedClass) {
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

    $reqAssessmentId = isset($_GET['assessment_id'])
        ? (int) $_GET['assessment_id']
        : (int) ($_POST['assessment_id'] ?? 0);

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
            'SELECT u.id AS student_id, u.first_name, u.last_name, u.username,
                    s.score, s.updated_at
             FROM enrollments e
             JOIN users u ON u.id = e.student_id
             LEFT JOIN scores s ON s.assessment_id = ? AND s.student_id = u.id
             WHERE e.class_id = ?
             ORDER BY u.last_name ASC, u.first_name ASC, u.id ASC'
        );
        $sStmt->execute([(int) $selectedAssessment['id'], $classId]);
        $students = $sStmt->fetchAll();
    }
}

$pageTitle = 'Assessments & scores';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/instructor/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Assessments &amp; scores</h1>
      <p>Create activities, labs, quizzes, and exams, then encode scores for enrolled students.</p>
    </div>
    <?php if (!empty($classes)): ?>
      <div class="d-flex flex-wrap align-items-center gap-2">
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
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newAssessmentModal">
          <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> New assessment
        </button>
      </div>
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
    <p class="mb-3 text-secondary">You need to create a class before adding assessments and encoding scores.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/instructor/classes.php">Go to My classes</a>
  </section>
<?php else: ?>
  <?php if (!$selectedAssessment): ?>
    <section class="records p-4 p-md-5 text-center">
      <p class="mb-3 text-secondary">No assessments created for <strong><?= e($selectedClass['name']) ?></strong> yet.</p>
      <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newAssessmentModal">
        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Create first assessment
      </button>
    </section>
  <?php else: ?>
    <section class="records" aria-labelledby="encode-heading">
      <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <span class="cat-badge"><?= e($categories[$selectedAssessment['category']] ?? $selectedAssessment['category']) ?></span>
          <form method="get" class="d-inline-flex align-items-center gap-2 m-0">
            <input type="hidden" name="class_id" value="<?= $classId ?>">
            <label for="assessment_id" id="encode-heading" class="visually-hidden">Assessment</label>
            <select id="assessment_id" name="assessment_id" class="form-select form-select-sm fw-semibold" onchange="this.form.submit()">
              <?php foreach ($assessments as $a): ?>
                <option value="<?= (int) $a['id'] ?>" <?= (int) $a['id'] === (int) $selectedAssessment['id'] ? 'selected' : '' ?>>
                  <?= e($a['title']) ?> (<?= e($categories[$a['category']] ?? ucfirst($a['category'])) ?> &middot; Max <?= e(fmt_num($a['max_score'])) ?> &middot; <?= (int) $a['graded_count'] ?> scored)
                </option>
              <?php endforeach; ?>
            </select>
          </form>
        </div>
        <form method="post" onsubmit="return confirm('Delete this assessment and all its recorded scores?');">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="delete_assessment">
          <input type="hidden" name="class_id" value="<?= $classId ?>">
          <input type="hidden" name="assessment_id" value="<?= (int) $selectedAssessment['id'] ?>">
          <button type="submit" class="btn btn-outline-danger btn-sm">Delete assessment</button>
        </form>
      </div>

      <?php if (empty($students)): ?>
        <div class="p-4 text-secondary">
          No students are enrolled in <strong><?= e($selectedClass['name']) ?></strong> yet.
          Share class code <span class="class-code"><?= e($selectedClass['class_code']) ?></span> so students can join.
        </div>
      <?php else: ?>
        <form method="post" novalidate>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_scores">
          <input type="hidden" name="class_id" value="<?= $classId ?>">
          <input type="hidden" name="assessment_id" value="<?= (int) $selectedAssessment['id'] ?>">

          <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex flex-wrap align-items-center gap-2">
              <div class="input-group input-group-sm" style="max-width: 260px;">
                <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
                <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search student name or username..." aria-label="Search students">
              </div>
              <div class="d-flex align-items-center gap-1">
                <label for="sortScores" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
                <select id="sortScores" class="form-select form-select-sm table-sort-select" style="width: auto;">
                  <option value="name-asc">Name (A–Z)</option>
                  <option value="name-desc">Name (Z–A)</option>
                  <option value="score-desc">Score (High to Low)</option>
                  <option value="score-asc">Score (Low to High)</option>
                  <option value="status-desc">Graded first</option>
                  <option value="status-asc">Ungraded first</option>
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
                  <th scope="col" style="width: 175px;">Score (out of <?= e(fmt_num($selectedAssessment['max_score'])) ?>)</th>
                  <th scope="col" class="pe-3 text-end">Status</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($students as $st):
                  $sid = (int) $st['student_id'];
                  $currentVal = $_POST['scores'][$sid] ?? ($st['score'] !== null ? fmt_num($st['score']) : '');
                  $hasScore = ($st['score'] !== null || $currentVal !== '');
                ?>
                  <tr data-name="<?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?>"
                      data-score="<?= $currentVal !== '' ? (float) $currentVal : ($st['score'] !== null ? (float) $st['score'] : -1) ?>"
                      data-status="<?= $hasScore ? 1 : 0 ?>">
                    <td class="ps-3 fw-semibold">
                      <label for="score_<?= $sid ?>" class="mb-0">
                        <?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?>
                      </label>
                    </td>
                    <td class="text-secondary small"><?= e($st['username']) ?></td>
                    <td>
                      <div class="input-group input-group-sm">
                        <input id="score_<?= $sid ?>"
                               name="scores[<?= $sid ?>]"
                               type="number"
                               class="form-control text-end"
                               min="0"
                               max="<?= e(fmt_num($selectedAssessment['max_score'])) ?>"
                               step="0.01"
                               placeholder="—"
                               value="<?= e((string) $currentVal) ?>">
                        <span class="input-group-text text-secondary">/ <?= e(fmt_num($selectedAssessment['max_score'])) ?></span>
                      </div>
                    </td>
                    <td class="pe-3 text-end small">
                      <?php if ($st['score'] !== null): ?>
                        <span class="text-success fw-semibold">Recorded</span>
                      <?php else: ?>
                        <span class="text-secondary">Not graded</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <div class="p-3 bg-light border-top d-flex justify-content-between align-items-center">
            <span class="text-secondary small">Leave a score blank if not yet graded.</span>
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-check2-circle me-1" aria-hidden="true"></i> Save scores
            </button>
          </div>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <!-- New Assessment Modal -->
  <div class="modal fade" id="newAssessmentModal" tabindex="-1" aria-labelledby="new-assessment-heading" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title fs-5" id="new-assessment-heading">New assessment — <?= e($selectedClass['name']) ?></h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="post" novalidate>
          <div class="modal-body">
            <?php if ($error !== '' && ($_POST['action'] ?? '') === 'create_assessment'): ?>
              <div class="alert alert-danger py-2 small" role="alert"><?= e($error) ?></div>
            <?php endif; ?>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="create_assessment">
            <input type="hidden" name="class_id" value="<?= $classId ?>">

            <div class="mb-3">
              <label for="category" class="form-label">Category</label>
              <select id="category" name="category" class="form-select" required>
                <?php foreach ($categories as $key => $label): ?>
                  <option value="<?= e($key) ?>" <?= $category === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-3">
              <label for="title" class="form-label">Title</label>
              <input id="title" name="title" type="text" class="form-control" maxlength="120"
                     placeholder="e.g. Quiz 1 — HTML Fundamentals"
                     value="<?= e($title) ?>" required>
            </div>

            <div class="mb-0">
              <label for="max_score" class="form-label">Max score (total items/points)</label>
              <input id="max_score" name="max_score" type="number" class="form-control"
                     min="1" max="9999.99" step="0.01"
                     value="<?= e($maxScoreInput) ?>" required>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Add assessment
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <?php if ($error !== '' && ($_POST['action'] ?? '') === 'create_assessment'): ?>
    <script>
      document.addEventListener('DOMContentLoaded', () => {
        const el = document.getElementById('newAssessmentModal');
        if (el && typeof bootstrap !== 'undefined') new bootstrap.Modal(el).show();
      });
    </script>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
