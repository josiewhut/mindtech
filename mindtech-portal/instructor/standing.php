<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only instructors can configure weights and view class standing
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/grades.php';

$instructorId = (int) $_SESSION['user_id'];
$categories = grade_categories();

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

// Handle saving custom category grading weights
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedClass) {
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $postedWeights = $_POST['weights'] ?? [];
        $newWeights = [];
        $total = 0.0;

        foreach ($categories as $cat => $label) {
            $raw = trim((string) ($postedWeights[$cat] ?? '0'));
            if (!valid_decimal_input($raw) || (float) $raw < 0 || (float) $raw > 100) {
                $error = 'Every category weight must be a number between 0 and 100 (up to 2 decimal places).';
                break;
            }
            $val = round((float) $raw, 2);
            $newWeights[$cat] = $val;
            $total += $val;
        }

        if ($error === '' && round($total, 2) !== 100.00) {
            $error = 'Category weights must add up to exactly 100% (currently ' . fmt_grade($total) . '%).';
        }

        if ($error === '') {
            $pdo->beginTransaction();
            try {
                $upStmt = $pdo->prepare(
                    'INSERT INTO grading_weights (class_id, category, weight)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE weight = VALUES(weight)'
                );
                foreach ($newWeights as $cat => $w) {
                    $upStmt->execute([$classId, $cat, $w]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }

            audit_log(
                'weights.update',
                'Updated grading weights for "' . $selectedClass['name'] . '": ' . implode(', ', array_map(fn($c, $w) => $c . ' ' . $w . '%', array_keys($newWeights), $newWeights)) . '.',
                'class',
                $classId
            );
            $_SESSION['flash_success'] = 'Grading weights updated for "' . $selectedClass['name'] . '".';
            header('Location: ' . BASE_URL . '/instructor/standing.php?class_id=' . $classId);
            exit;
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

if ($selectedClass) {
    sync_expired_attendance($pdo, $classId);
}
$standing = $selectedClass ? compute_class_standing($pdo, $classId) : null;
$weights = $standing ? $standing['weights'] : default_grading_weights();
$students = $standing ? $standing['students'] : [];

$pageTitle = 'Class standing';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/instructor/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Class standing</h1>
      <p>Configure category grading weights and view automatically computed student grades.</p>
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
        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#weightsModal">
          <i class="bi bi-sliders me-1" aria-hidden="true"></i> Configure weights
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
    <p class="mb-3 text-secondary">You need to create a class before viewing class standing.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/instructor/classes.php">Go to My classes</a>
  </section>
<?php else: ?>
  <section class="records" aria-labelledby="standing-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="standing-heading">Computed standing — <?= e($selectedClass['name']) ?> (<?= count($students) ?>)</span>
      <span class="text-secondary small fw-normal">Passing grade: 75%</span>
    </div>

    <?php if (empty($students)): ?>
      <div class="p-4 text-secondary">
        No students are enrolled in <strong><?= e($selectedClass['name']) ?></strong> yet.
        Share class code <span class="class-code"><?= e($selectedClass['class_code']) ?></span> so students can join.
      </div>
    <?php else: ?>
      <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <div class="input-group input-group-sm" style="max-width: 260px;">
            <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search student name or username..." aria-label="Search students">
          </div>
          <div class="d-flex align-items-center gap-1">
            <label for="sortStanding" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
            <select id="sortStanding" class="form-select form-select-sm table-sort-select" style="width: auto;">
              <option value="name-asc">Name (A–Z)</option>
              <option value="name-desc">Name (Z–A)</option>
              <option value="grade-desc">Grade (High to Low)</option>
              <option value="grade-asc">Grade (Low to High)</option>
              <option value="att-desc">Attendance (High to Low)</option>
              <option value="att-asc">Attendance (Low to High)</option>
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
              <?php foreach ($categories as $cat => $label): ?>
                <?php if ($weights[$cat] > 0 || ($standing['cat_count'][$cat] ?? 0) > 0): ?>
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
            <?php foreach ($students as $st): ?>
              <tr data-name="<?= e($st['name']) ?>"
                  data-grade="<?= $st['overall'] !== null ? (float) $st['overall'] : -1 ?>"
                  data-att="<?= $st['att_rate'] !== null ? (float) $st['att_rate'] : -1 ?>">
                <td class="ps-3">
                  <div class="fw-semibold"><?= e($st['name']) ?></div>
                  <div class="text-secondary small"><?= e($st['username']) ?></div>
                </td>
                <?php foreach ($categories as $cat => $label): ?>
                  <?php if ($weights[$cat] > 0 || ($standing['cat_count'][$cat] ?? 0) > 0):
                    $cData = $st['categories'][$cat];
                  ?>
                    <td class="text-end small">
                      <?php if ($cData['pct'] !== null): ?>
                        <span><?= e(fmt_grade($cData['pct'], 1)) ?>%</span>
                      <?php else: ?>
                        <span class="text-secondary">—</span>
                      <?php endif; ?>
                    </td>
                  <?php endif; ?>
                <?php endforeach; ?>
                <td class="text-end small">
                  <?php if ($st['att_rate'] !== null): ?>
                    <?= e(fmt_grade($st['att_rate'], 1)) ?>%
                  <?php else: ?>
                    <span class="text-secondary">—</span>
                  <?php endif; ?>
                </td>
                <td class="text-end fw-bold">
                  <?php if ($st['overall'] !== null): ?>
                    <?= e(fmt_grade($st['overall'], 2)) ?>%
                  <?php else: ?>
                    <span class="text-secondary fw-normal">—</span>
                  <?php endif; ?>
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

  <!-- Grading Weights Modal -->
  <div class="modal fade" id="weightsModal" tabindex="-1" aria-labelledby="weights-heading" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title fs-5" id="weights-heading">Grading weights — <?= e($selectedClass['name']) ?></h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="post" novalidate>
          <div class="modal-body">
            <?php if ($error !== '' && $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
              <div class="alert alert-danger py-2 small" role="alert"><?= e($error) ?></div>
            <?php endif; ?>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="class_id" value="<?= $classId ?>">
            <p class="text-secondary small mb-3">
              Set the percentage weight of each assessment category. Weights must total <strong>100%</strong>.
            </p>

            <?php foreach ($categories as $cat => $label):
              $val = $_POST['weights'][$cat] ?? fmt_grade($weights[$cat]);
              $cnt = $standing['cat_count'][$cat] ?? 0;
            ?>
              <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                  <label for="w_<?= e($cat) ?>" class="form-label mb-0"><?= e($label) ?></label>
                  <span class="text-secondary small"><?= (int) $cnt ?> <?= (int) $cnt === 1 ? 'item' : 'items' ?></span>
                </div>
                <div class="input-group input-group-sm">
                  <input id="w_<?= e($cat) ?>"
                         name="weights[<?= e($cat) ?>]"
                         type="number"
                         class="form-control text-end weight-input"
                         min="0" max="100" step="0.01"
                         value="<?= e((string) $val) ?>" required>
                  <span class="input-group-text">%</span>
                </div>
              </div>
            <?php endforeach; ?>

            <div class="d-flex justify-content-between align-items-center py-2 border-top border-bottom small fw-semibold">
              <span>Total weight</span>
              <span id="weightTotal">100%</span>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-sliders me-1" aria-hidden="true"></i> Save weights
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <script>
    const inputs = document.querySelectorAll('.weight-input');
    const totalEl = document.getElementById('weightTotal');
    function updateWeightTotal() {
      let sum = 0;
      inputs.forEach(inp => { sum += parseFloat(inp.value) || 0; });
      const rounded = Math.round(sum * 100) / 100;
      totalEl.textContent = rounded + '%';
      totalEl.className = Math.abs(rounded - 100) < 0.01 ? 'text-success' : 'text-danger';
    }
    inputs.forEach(inp => inp.addEventListener('input', updateWeightTotal));
    updateWeightTotal();
  </script>
  <?php if ($error !== '' && $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
    <script>
      document.addEventListener('DOMContentLoaded', () => {
        const el = document.getElementById('weightsModal');
        if (el && typeof bootstrap !== 'undefined') new bootstrap.Modal(el).show();
      });
    </script>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
