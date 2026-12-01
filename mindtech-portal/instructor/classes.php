<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only instructors can create and manage classes
require_once __DIR__ . '/../config/database.php';

function random_class_code(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max = strlen($alphabet) - 1;
    $code = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return $code;
}

$error = '';
$name = '';
$description = '';
$instructorId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $name        = clean_text($_POST['name'] ?? '');
        $description = clean_text($_POST['description'] ?? '');

        if ($name === '') {
            $error = 'Enter a class name.';
        } elseif (str_len($name) > 120) {
            $error = 'Class name must be 120 characters or fewer.';
        } elseif (str_len($description) > 255) {
            $error = 'Description must be 255 characters or fewer.';
        } else {
            // Check for duplicate class name under the same instructor
            $dupChk = $pdo->prepare('SELECT id FROM classes WHERE instructor_id = ? AND name = ? LIMIT 1');
            $dupChk->execute([$instructorId, $name]);
            if ($dupChk->fetch()) {
                $error = 'You already have a class named "' . $name . '".';
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO classes (instructor_id, name, description, class_code)
                     VALUES (?, ?, ?, ?)'
                );
                $code = '';
                for ($attempt = 0; $attempt < 5; $attempt++) {
                    $code = random_class_code();
                    try {
                        $stmt->execute([
                            $instructorId,
                            $name,
                            $description !== '' ? $description : null,
                            $code,
                        ]);
                        break;
                    } catch (PDOException $e) {
                        if (str_contains($e->getMessage(), 'uq_instructor_class_name')) {
                            $error = 'You already have a class named "' . $name . '".';
                            break;
                        }
                        if ((int) ($e->errorInfo[1] ?? 0) !== 1062 || $attempt === 4) {
                            throw $e;
                        }
                    }
                }

                if ($error === '') {
                    audit_log('class.create', 'Created class "' . $name . '" (code ' . $code . ').', 'class', (int) $pdo->lastInsertId());
                    $_SESSION['flash_success'] = 'Class "' . $name . '" created. Share class code ' . $code . ' with your students.';
                    header('Location: ' . BASE_URL . '/instructor/classes.php');
                    exit;
                }
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// Fetch all classes taught by this instructor
$stmt = $pdo->prepare(
    'SELECT c.id, c.name, c.description, c.class_code, c.created_at,
            COUNT(e.id) AS student_count
     FROM classes c
     LEFT JOIN enrollments e ON e.class_id = c.id
     WHERE c.instructor_id = ?
     GROUP BY c.id, c.name, c.description, c.class_code, c.created_at
     ORDER BY c.created_at DESC, c.id DESC'
);
$stmt->execute([$instructorId]);
$classes = $stmt->fetchAll();

// Optional: view enrolled students for one of this instructor's classes
$rosterClass = null;
$rosterStudents = [];
$rosterId = isset($_GET['roster']) ? (int) $_GET['roster'] : 0;
if ($rosterId > 0) {
    foreach ($classes as $c) {
        if ((int) $c['id'] === $rosterId) {
            $rosterClass = $c;
            break;
        }
    }
    if ($rosterClass) {
        $rStmt = $pdo->prepare(
            'SELECT u.first_name, u.last_name, u.username, e.joined_at
             FROM enrollments e
             JOIN users u ON u.id = e.student_id
             WHERE e.class_id = ?
             ORDER BY u.last_name ASC, u.first_name ASC, e.joined_at ASC'
        );
        $rStmt->execute([$rosterId]);
        $rosterStudents = $rStmt->fetchAll();
    }
}

$pageTitle = 'My classes';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/instructor/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <h1>My classes</h1>
  <p>Create classes for your batches and share the 8-character class code with your students.</p>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-4">
    <section class="records" aria-labelledby="create-class-heading">
      <div class="records-title" id="create-class-heading">Create a class</div>
      <form method="post" class="p-3 p-md-4" novalidate>
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <div class="mb-3">
          <label for="name" class="form-label">Class name</label>
          <input id="name" name="name" type="text" class="form-control" maxlength="120"
                 placeholder="e.g. Web Development — Batch A"
                 value="<?= e($name) ?>" required>
        </div>
        <div class="mb-3">
          <label for="description" class="form-label">Description / room / notes <span class="text-secondary fw-normal">(optional)</span></label>
          <textarea id="description" name="description" class="form-control" rows="2" maxlength="255"
                    placeholder="e.g. Saturdays, Lab 2"><?= e($description) ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary w-100">
          <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Create class
        </button>
      </form>
    </section>
  </div>

  <div class="col-lg-8">
    <?php if ($rosterClass): ?>
      <section class="records mb-4" aria-labelledby="roster-heading">
        <div class="records-title d-flex justify-content-between align-items-center">
          <span id="roster-heading">Enrolled students — <?= e($rosterClass['name']) ?> (<?= count($rosterStudents) ?>)</span>
          <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/instructor/classes.php">Close</a>
        </div>
        <?php if (empty($rosterStudents)): ?>
          <div class="p-4 text-secondary small">
            No students have joined this class yet. Share code <span class="class-code"><?= e($rosterClass['class_code']) ?></span> with your class.
          </div>
        <?php else: ?>
          <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex flex-wrap align-items-center gap-2">
              <div class="input-group input-group-sm" style="max-width: 260px;">
                <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
                <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search student name or username..." aria-label="Search students">
              </div>
              <div class="d-flex align-items-center gap-1">
                <label for="sortInstRoster" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
                <select id="sortInstRoster" class="form-select form-select-sm table-sort-select" style="width: auto;">
                  <option value="name-asc">Name (A–Z)</option>
                  <option value="name-desc">Name (Z–A)</option>
                  <option value="date-desc">Joined (Newest first)</option>
                  <option value="date-asc">Joined (Oldest first)</option>
                </select>
              </div>
            </div>
            <span class="small text-secondary table-search-count" data-label="students">Showing <?= count($rosterStudents) ?> students</span>
          </div>

          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th scope="col" class="ps-3">Student</th>
                  <th scope="col">Username</th>
                  <th scope="col" class="pe-3 text-end">Joined</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($rosterStudents as $s): ?>
                  <tr data-name="<?= e(trim($s['first_name'] . ' ' . $s['last_name'])) ?>"
                      data-date="<?= strtotime($s['joined_at']) ?>">
                    <td class="ps-3 fw-semibold"><?= e(trim($s['first_name'] . ' ' . $s['last_name'])) ?></td>
                    <td class="text-secondary small"><?= e($s['username']) ?></td>
                    <td class="pe-3 text-end text-secondary small"><?= e(date('M j, Y', strtotime($s['joined_at']))) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <section class="records" aria-labelledby="class-list-heading">
      <div class="records-title d-flex justify-content-between align-items-center">
        <span id="class-list-heading">Your classes (<?= count($classes) ?>)</span>
      </div>

      <?php if (empty($classes)): ?>
        <div class="p-4 text-secondary">
          You have not created any classes yet. Use the form on this page to create your first class and generate its class code.
        </div>
      <?php else: ?>
        <?php foreach ($classes as $c): ?>
          <div class="record-row flex-wrap">
            <i class="bi bi-journal-bookmark record-icon" aria-hidden="true"></i>
            <div class="record-text">
              <h2><?= e($c['name']) ?></h2>
              <?php if (!empty($c['description'])): ?>
                <p><?= e($c['description']) ?></p>
              <?php endif; ?>
              <p class="small text-secondary mt-1">
                <?= (int) $c['student_count'] ?> <?= (int) $c['student_count'] === 1 ? 'student' : 'students' ?> enrolled
                &middot; Created <?= e(date('M j, Y', strtotime($c['created_at']))) ?>
              </p>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
              <span class="class-code" title="Class code"><?= e($c['class_code']) ?></span>
              <button type="button" class="btn btn-outline-secondary btn-sm copy-code-btn"
                      data-code="<?= e($c['class_code']) ?>">Copy</button>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/classes.php?roster=<?= (int) $c['id'] ?>">
                Students (<?= (int) $c['student_count'] ?>)
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/scores.php?class_id=<?= (int) $c['id'] ?>">
                Scores
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/attendance.php?class_id=<?= (int) $c['id'] ?>">
                Attendance
              </a>
              <a class="btn btn-outline-primary btn-sm"
                 href="<?= BASE_URL ?>/instructor/standing.php?class_id=<?= (int) $c['id'] ?>">
                Standing
              </a>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
  </div>
</div>

<script>
  document.querySelectorAll('.copy-code-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      const code = btn.getAttribute('data-code');
      if (navigator.clipboard && code) {
        navigator.clipboard.writeText(code).then(() => {
          const orig = btn.textContent;
          btn.textContent = 'Copied';
          setTimeout(() => { btn.textContent = orig; }, 1500);
        });
      }
    });
  });
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>