<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only administrators can open this page
require_once __DIR__ . '/../config/database.php';

// Fetch all classes with instructor name, enrolled student count, and assessment count
$stmt = $pdo->query(
    'SELECT c.id, c.name, c.description, c.class_code, c.created_at,
            u.first_name AS inst_first, u.last_name AS inst_last, u.username AS inst_username,
            (SELECT COUNT(*) FROM enrollments e WHERE e.class_id = c.id) AS student_count,
            (SELECT COUNT(*) FROM assessments a WHERE a.class_id = c.id) AS assessment_count
     FROM classes c
     JOIN users u ON u.id = c.instructor_id
     ORDER BY c.created_at DESC, c.id DESC'
);
$classes = $stmt->fetchAll();

// Optional: view student roster for a selected class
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

$pageTitle = 'All classes';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/admin/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <h1>All classes</h1>
  <p>Overview of every class created across the portal, its instructor, and enrolled students.</p>
</header>

<?php if ($rosterClass): ?>
  <section class="records mb-4" aria-labelledby="roster-heading">
    <div class="records-title d-flex justify-content-between align-items-center">
      <span id="roster-heading">Enrolled students — <?= e($rosterClass['name']) ?> (<?= count($rosterStudents) ?>)</span>
      <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/admin/classes.php">Close</a>
    </div>
    <?php if (empty($rosterStudents)): ?>
      <div class="p-4 text-secondary small">No students are enrolled in this class yet.</div>
    <?php else: ?>
      <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <div class="input-group input-group-sm" style="max-width: 260px;">
            <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search student name or username..." aria-label="Search students">
          </div>
          <div class="d-flex align-items-center gap-1">
            <label for="sortAdminRoster" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
            <select id="sortAdminRoster" class="form-select form-select-sm table-sort-select" style="width: auto;">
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

<section class="records" aria-labelledby="all-classes-heading">
  <div class="records-title" id="all-classes-heading">Classes (<?= count($classes) ?>)</div>

  <?php if (empty($classes)): ?>
    <div class="p-4 text-secondary">No classes have been created yet.</div>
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
            Instructor: <strong><?= e(trim($c['inst_first'] . ' ' . $c['inst_last'])) ?></strong> (<?= e($c['inst_username']) ?>)
            &middot;
            <?= (int) $c['student_count'] ?> <?= (int) $c['student_count'] === 1 ? 'student' : 'students' ?>
            &middot;
            <?= (int) $c['assessment_count'] ?> <?= (int) $c['assessment_count'] === 1 ? 'assessment' : 'assessments' ?>
          </p>
        </div>
        <div class="d-flex align-items-center gap-2 ms-auto">
          <span class="class-code" title="Class code"><?= e($c['class_code']) ?></span>
          <a class="btn btn-outline-primary btn-sm"
             href="<?= BASE_URL ?>/admin/classes.php?roster=<?= (int) $c['id'] ?>">
            Students (<?= (int) $c['student_count'] ?>)
          </a>
          <a class="btn btn-outline-primary btn-sm"
             href="<?= BASE_URL ?>/admin/records.php?class_id=<?= (int) $c['id'] ?>">
            Records
          </a>
        </div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>
