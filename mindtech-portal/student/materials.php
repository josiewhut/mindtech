<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/materials.php';

$studentId = (int) $_SESSION['user_id'];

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

// Fetch uploaded materials for the selected class
$materials = [];
if ($selectedClass) {
    $mStmt = $pdo->prepare(
        'SELECT id, title, description, original_name, mime_type, file_size, created_at
         FROM class_materials
         WHERE class_id = ?
         ORDER BY created_at DESC, id DESC'
    );
    $mStmt->execute([$classId]);
    $materials = $mStmt->fetchAll();
}

$pageTitle = 'Materials';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/student/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Class materials</h1>
      <p>View or download handouts, slides, and files uploaded by your instructor.</p>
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
    <p class="mb-3 text-secondary">You have not joined any classes yet. Join a class first to view shared files and handouts.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/student/classes.php">Join a class</a>
  </section>
<?php else: ?>
  <section class="records" aria-labelledby="student-materials-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="student-materials-heading"><?= e($selectedClass['name']) ?> &mdash; Files (<?= count($materials) ?>)</span>
      <span class="text-secondary small fw-normal">
        Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
      </span>
    </div>

    <?php if (empty($materials)): ?>
      <div class="p-4 text-secondary">
        Your instructor has not uploaded any files for this class yet.
      </div>
    <?php else: ?>
      <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <div class="input-group input-group-sm" style="max-width: 260px;">
            <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search file title or name..." aria-label="Search files">
          </div>
          <div class="d-flex align-items-center gap-1">
            <label for="sortStuMat" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
            <select id="sortStuMat" class="form-select form-select-sm table-sort-select" style="width: auto;">
              <option value="date-desc">Newest first</option>
              <option value="date-asc">Oldest first</option>
              <option value="name-asc">Title (A&ndash;Z)</option>
              <option value="name-desc">Title (Z&ndash;A)</option>
              <option value="size-desc">Size (Largest)</option>
              <option value="size-asc">Size (Smallest)</option>
            </select>
          </div>
        </div>
        <span class="small text-secondary table-search-count" data-label="files">Showing <?= count($materials) ?> files</span>
      </div>

      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th scope="col" class="ps-3">Title &amp; file</th>
              <th scope="col">Type</th>
              <th scope="col">Size</th>
              <th scope="col">Posted</th>
              <th scope="col" class="pe-3 text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($materials as $m):
              $mid     = (int) $m['id'];
              $meta    = material_type_meta((string) $m['original_name']);
              $viewUrl = BASE_URL . '/file.php?id=' . $mid . '&mode=view';
              $dlUrl   = BASE_URL . '/file.php?id=' . $mid . '&mode=download';
            ?>
              <tr data-name="<?= e($m['title']) ?>"
                  data-date="<?= strtotime($m['created_at']) ?>"
                  data-size="<?= (int) $m['file_size'] ?>">
                <td class="ps-3">
                  <div class="d-flex align-items-start gap-2">
                    <i class="bi <?= e($meta['icon']) ?> fs-4 mt-1" aria-hidden="true"></i>
                    <div>
                      <div class="fw-semibold"><?= e($m['title']) ?></div>
                      <div class="text-secondary small"><?= e($m['original_name']) ?></div>
                      <?php if (!empty($m['description'])): ?>
                        <div class="text-secondary small mt-1"><?= e($m['description']) ?></div>
                      <?php endif; ?>
                    </div>
                  </div>
                </td>
                <td><span class="cat-badge"><?= e($meta['label']) ?></span></td>
                <td class="text-secondary small text-nowrap"><?= e(material_format_bytes((int) $m['file_size'])) ?></td>
                <td class="text-secondary small text-nowrap"><?= e(date('M j, Y', strtotime($m['created_at']))) ?></td>
                <td class="pe-3 text-end text-nowrap">
                  <div class="d-inline-flex gap-1">
                    <?php if ($meta['preview'] !== false): ?>
                      <button type="button"
                              class="btn btn-outline-primary btn-sm"
                              data-bs-toggle="modal"
                              data-bs-target="#materialPreviewModal"
                              data-title="<?= e($m['title']) ?>"
                              data-sub="<?= e($m['original_name']) ?> &middot; <?= e(material_format_bytes((int) $m['file_size'])) ?>"
                              data-view-url="<?= e($viewUrl) ?>"
                              data-dl-url="<?= e($dlUrl) ?>"
                              data-preview-kind="<?= e($meta['preview']) ?>">
                        <i class="bi bi-eye me-1" aria-hidden="true"></i>View
                      </button>
                    <?php endif; ?>
                    <a class="btn btn-primary btn-sm" href="<?= e($dlUrl) ?>">
                      <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                    </a>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <?= render_material_preview_modal() ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
