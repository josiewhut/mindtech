<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/materials.php';

$instructorId = (int) $_SESSION['user_id'];
$error   = '';
$title   = '';
$desc    = '';

// Fetch all classes taught by this instructor
$cStmt = $pdo->prepare('SELECT id, name, class_code FROM classes WHERE instructor_id = ? ORDER BY created_at DESC, id DESC');
$cStmt->execute([$instructorId]);
$classes = $cStmt->fetchAll();

// Determine selected class
$selectedClass = null;
$reqClassId = isset($_REQUEST['class_id']) ? (int) $_REQUEST['class_id'] : 0;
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

// Handle POST actions (upload or delete material)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $error = 'The uploaded file exceeds the server upload size limit (max ' . material_format_bytes(MATERIAL_MAX_BYTES) . ').';
    } elseif (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (!$selectedClass) {
        $error = 'Select a valid class first.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'upload_material') {
            $title = clean_text($_POST['title'] ?? '');
            $desc  = clean_text($_POST['description'] ?? '');
            $file  = $_FILES['material_file'] ?? null;

            if ($title === '' || str_len($title) > 150) {
                $error = 'Enter a file title (up to 150 characters).';
            } elseif (str_len($desc) > 500) {
                $error = 'Description must be 500 characters or fewer.';
            } elseif (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
                $errCode = $file['error'] ?? UPLOAD_ERR_NO_FILE;
                $error = match ($errCode) {
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File exceeds the maximum allowed size of ' . material_format_bytes(MATERIAL_MAX_BYTES) . '.',
                    UPLOAD_ERR_NO_FILE                        => 'Choose a file to upload.',
                    default                                   => 'File upload failed. Please try again.',
                };
            } elseif ((int) $file['size'] <= 0) {
                $error = 'Cannot upload an empty file.';
            } elseif ((int) $file['size'] > MATERIAL_MAX_BYTES) {
                $error = 'File is too large. Maximum allowed size is ' . material_format_bytes(MATERIAL_MAX_BYTES) . '.';
            } else {
                $origName = clean_text(basename((string) $file['name']));
                $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                $allowed  = material_allowed_types();

                if ($origName === '' || !isset($allowed[$ext])) {
                    $error = 'Unsupported file type. Allowed: PDF, Word, PowerPoint, Excel, TXT, CSV, JPG, PNG, GIF, WEBP, or ZIP.';
                } else {
                    $mime = material_detect_mime((string) $file['tmp_name'], $ext);
                    if ($mime === null) {
                        $error = 'The uploaded file content does not match its extension (' . strtoupper($ext) . ').';
                    } else {
                        $storedName = bin2hex(random_bytes(16)) . '.' . $ext;
                        $destPath   = material_upload_dir() . '/' . $storedName;

                        if (!move_uploaded_file((string) $file['tmp_name'], $destPath)) {
                            $error = 'Could not save the uploaded file on the server. Check directory permissions.';
                        } else {
                            try {
                                $ins = $pdo->prepare(
                                    'INSERT INTO class_materials (class_id, instructor_id, title, description, original_name, stored_name, mime_type, file_size)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                                );
                                $ins->execute([
                                    $classId,
                                    $instructorId,
                                    $title,
                                    $desc !== '' ? $desc : null,
                                    substr($origName, 0, 255),
                                    $storedName,
                                    $mime,
                                    (int) $file['size'],
                                ]);
                                $matId = (int) $pdo->lastInsertId();

                                audit_log(
                                    'material.upload',
                                    'Uploaded material "' . $title . '" (' . $origName . ', ' . material_format_bytes((int) $file['size']) . ') to class #' . $classId . '.',
                                    'class_material',
                                    $matId
                                );

                                // Notify enrolled students in the class
                                $sStmt = $pdo->prepare('SELECT student_id FROM enrollments WHERE class_id = ?');
                                $sStmt->execute([$classId]);
                                $matLink = BASE_URL . '/student/materials.php?class_id=' . $classId;
                                foreach ($sStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
                                    add_notification(
                                        (int) $sid,
                                        'New class material posted',
                                        $selectedClass['name'] . ': "' . $title . '" (' . strtoupper($ext) . ') is ready to view or download.',
                                        $matLink,
                                        'info'
                                    );
                                }

                                $_SESSION['flash_success'] = 'Uploaded "' . $title . '" for ' . $selectedClass['name'] . '.';
                                header('Location: ' . BASE_URL . '/instructor/materials.php?class_id=' . $classId);
                                exit;
                            } catch (Throwable $e) {
                                @unlink($destPath);
                                throw $e;
                            }
                        }
                    }
                }
            }
        } elseif ($action === 'delete_material') {
            $delId = (int) ($_POST['material_id'] ?? 0);
            $fStmt = $pdo->prepare('SELECT id, title, stored_name FROM class_materials WHERE id = ? AND class_id = ? LIMIT 1');
            $fStmt->execute([$delId, $classId]);
            $target = $fStmt->fetch();

            if ($target) {
                $pdo->prepare('DELETE FROM class_materials WHERE id = ? AND class_id = ?')->execute([$delId, $classId]);
                $path = material_upload_dir() . '/' . basename((string) $target['stored_name']);
                if (is_file($path)) {
                    @unlink($path);
                }
                audit_log('material.delete', 'Deleted material "' . $target['title'] . '" (#' . $delId . ') from class #' . $classId . '.', 'class_material', $delId);
                $_SESSION['flash_success'] = 'Deleted "' . $target['title'] . '".';
            }

            header('Location: ' . BASE_URL . '/instructor/materials.php?class_id=' . $classId);
            exit;
        }
    }
}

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

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

$pageTitle = 'Materials';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/instructor/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Class materials</h1>
      <p>Upload handouts, slides, and references for students to view or download.</p>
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
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#uploadMaterialModal">
          <i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i> Upload file
        </button>
      </div>
    <?php endif; ?>
  </div>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error && ($_POST['action'] ?? '') !== 'upload_material'): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if (empty($classes)): ?>
  <section class="records p-4">
    <p class="mb-3 text-secondary">You need to create a class first before uploading learning materials.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/instructor/classes.php">Go to My classes</a>
  </section>
<?php else: ?>
  <section class="records" aria-labelledby="materials-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="materials-heading">Shared files &mdash; <?= e($selectedClass['name']) ?> (<?= count($materials) ?>)</span>
      <span class="text-secondary small fw-normal">Max <?= e(material_format_bytes(MATERIAL_MAX_BYTES)) ?> per file &middot; PDF, images &amp; text open inline</span>
    </div>

    <?php if (empty($materials)): ?>
      <div class="p-4 text-secondary">
        No files uploaded for <strong><?= e($selectedClass['name']) ?></strong> yet. Click <strong>Upload file</strong> to share course materials with your students.
      </div>
    <?php else: ?>
      <div class="table-search-toolbar d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <div class="input-group input-group-sm" style="max-width: 260px;">
            <span class="input-group-text bg-white text-secondary border-end-0"><i class="bi bi-search"></i></span>
            <input type="search" class="form-control border-start-0 ps-0 table-search-input" placeholder="Search file title or name..." aria-label="Search files">
          </div>
          <div class="d-flex align-items-center gap-1">
            <label for="sortInstMat" class="small text-secondary mb-0 text-nowrap"><i class="bi bi-sort-down me-1" aria-hidden="true"></i>Sort:</label>
            <select id="sortInstMat" class="form-select form-select-sm table-sort-select" style="width: auto;">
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
              <th scope="col">Uploaded</th>
              <th scope="col" class="pe-3 text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($materials as $m):
              $mid  = (int) $m['id'];
              $meta = material_type_meta((string) $m['original_name']);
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
                    <a class="btn btn-outline-secondary btn-sm" href="<?= e($dlUrl) ?>">
                      <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                    </a>
                    <form method="post" class="d-inline m-0" onsubmit="return confirm('Delete this uploaded file permanently?');">
                      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                      <input type="hidden" name="action" value="delete_material">
                      <input type="hidden" name="class_id" value="<?= $classId ?>">
                      <input type="hidden" name="material_id" value="<?= $mid ?>">
                      <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="Delete <?= e($m['title']) ?>">
                        <i class="bi bi-trash" aria-hidden="true"></i>
                      </button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <!-- Upload Material Modal -->
  <div class="modal fade" id="uploadMaterialModal" tabindex="-1" aria-labelledby="uploadMaterialLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h2 class="modal-title fs-5" id="uploadMaterialLabel">
            <i class="bi bi-cloud-arrow-up me-2 text-primary" aria-hidden="true"></i>Upload class file
          </h2>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form method="post" enctype="multipart/form-data" novalidate>
          <div class="modal-body">
            <?php if ($error && ($_POST['action'] ?? '') === 'upload_material'): ?>
              <div class="alert alert-danger small py-2" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="upload_material">
            <input type="hidden" name="class_id" value="<?= $classId ?>">

            <div class="mb-3">
              <label for="mat_title" class="form-label">Title</label>
              <input id="mat_title" name="title" type="text" class="form-control" maxlength="150"
                     placeholder="e.g. Week 1 Lecture Slides" value="<?= e($title) ?>" required>
            </div>

            <div class="mb-3">
              <label for="mat_desc" class="form-label">Description <span class="text-secondary fw-normal">(optional)</span></label>
              <textarea id="mat_desc" name="description" class="form-control" rows="2" maxlength="500"
                        placeholder="Brief instructions or notes for students"><?= e($desc) ?></textarea>
            </div>

            <div class="mb-2">
              <label for="mat_file" class="form-label">Choose file</label>
              <input id="mat_file" name="material_file" type="file" class="form-control"
                     accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.csv,.jpg,.jpeg,.png,.webp,.gif,.zip" required>
              <div class="form-text">
                Max size: <strong><?= e(material_format_bytes(MATERIAL_MAX_BYTES)) ?></strong>.
                Allowed: PDF, Word, PowerPoint, Excel, TXT, CSV, Images, ZIP.<br>
                <em>Tip: PDF, images, and TXT/CSV files support instant in-browser viewing.</em>
              </div>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary">
              <i class="bi bi-upload me-1" aria-hidden="true"></i> Upload &amp; notify class
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <?= render_material_preview_modal() ?>

  <?php if ($error && ($_POST['action'] ?? '') === 'upload_material'): ?>
    <script>
      document.addEventListener('DOMContentLoaded', function () {
        const el = document.getElementById('uploadMaterialModal');
        if (el && typeof bootstrap !== 'undefined') new bootstrap.Modal(el).show();
      });
    </script>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
