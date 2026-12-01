<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only administrators can back up and restore database records
require_once __DIR__ . '/../config/database.php';

// Ordered so parent tables come before child tables
$portalTables = [
    'users',
    'notifications',
    'classes',
    'enrollments',
    'assessments',
    'grading_weights',
    'scores',
    'attendance_sessions',
    'attendance',
    'class_materials',
];

/**
 * Splits a SQL dump into individual executable statements while respecting quoted strings.
 */
function split_sql_statements(string $sql): array {
    $statements = [];
    $current = '';
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        // Skip -- line comments when outside strings
        if (!$inSingle && !$inDouble && !$inBacktick && $ch === '-' && $next === '-') {
            while ($i < $len && $sql[$i] !== "\n") {
                $i++;
            }
            continue;
        }

        // Skip /* ... */ block comments when outside strings
        if (!$inSingle && !$inDouble && !$inBacktick && $ch === '/' && $next === '*') {
            $i += 2;
            while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                $i++;
            }
            $i++;
            continue;
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            $inDouble = !$inDouble;
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        } elseif ($ch === '\\' && ($inSingle || $inDouble) && $i + 1 < $len) {
            $current .= $ch . $sql[++$i];
            continue;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($current);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $current = '';
        } else {
            $current .= $ch;
        }
    }

    $trimmed = trim($current);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }
    return $statements;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'download_backup') {
        audit_log('backup.download', 'Downloaded a full SQL backup of all portal tables.');
        $filename = 'mindtech_backup_' . date('Ymd_His') . '.sql';
        header('Content-Type: application/sql; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        echo "-- MindTech Student Portal SQL Backup\n";
        echo "-- Generated: " . date('Y-m-d H:i:s T') . "\n\n";
        echo "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        foreach ($portalTables as $table) {
            $createRow = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
            $createSql = $createRow['Create Table'] ?? '';

            echo "-- Table: `$table`\n";
            echo "DROP TABLE IF EXISTS `$table`;\n";
            echo $createSql . ";\n\n";

            $rowsStmt = $pdo->query("SELECT * FROM `$table`");
            while ($row = $rowsStmt->fetch(PDO::FETCH_ASSOC)) {
                $cols = array_map(fn($c) => "`$c`", array_keys($row));
                $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                echo "INSERT INTO `$table` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n";
            }
            echo "\n";
        }

        echo "SET FOREIGN_KEY_CHECKS = 1;\n";
        exit;
    } elseif ($action === 'restore_backup') {
        $file = $_FILES['sql_file'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'Select a valid .sql backup file to restore.';
        } elseif (($file['size'] ?? 0) <= 0 || $file['size'] > 10 * 1024 * 1024) {
            $error = 'Backup file must be between 1 byte and 10 MB.';
        } elseif (strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION)) !== 'sql') {
            $error = 'Only .sql backup files are supported.';
        } else {
            $sqlContent = (string) file_get_contents($file['tmp_name']);
            $statements = split_sql_statements($sqlContent);

            // Filter out CREATE DATABASE / USE and validate that statements only operate on portal tables
            $execStatements = [];
            $tablePattern = implode('|', array_map(fn($t) => preg_quote($t, '/'), $portalTables));
            foreach ($statements as $stmt) {
                if (preg_match('/^(CREATE\s+DATABASE|USE)\b/i', $stmt)) {
                    continue;
                }
                if (preg_match('/^SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]$/i', $stmt)
                    || preg_match('/^(DROP\s+TABLE(\s+IF\s+EXISTS)?|CREATE\s+TABLE(\s+IF\s+NOT\s+EXISTS)?|INSERT(\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE|ALTER\s+TABLE)\s+`?(' . $tablePattern . ')`?\b/i', $stmt)) {
                    $execStatements[] = $stmt;
                } else {
                    $error = 'Restore rejected: the SQL file contains unsupported statements outside the portal tables.';
                    break;
                }
            }

            if ($error === '' && empty($execStatements)) {
                $error = 'The uploaded SQL file contains no valid portal statements.';
            } elseif ($error === '') {
                try {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                    foreach ($execStatements as $stmt) {
                        $pdo->exec($stmt);
                    }
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                    unset($_SESSION['schema_v6_synced'], $_SESSION['schema_v7_synced'], $_SESSION['schema_v8_synced'], $_SESSION['schema_v9_synced']);
                    audit_log('backup.restore', 'Restored database backup "' . basename((string) $file['name']) . '" (' . count($execStatements) . ' SQL statements).');

                    $_SESSION['flash_success'] = 'Database backup restored (' . count($execStatements) . ' SQL statements executed).';
                    header('Location: ' . BASE_URL . '/admin/backup.php');
                    exit;
                } catch (Throwable $e) {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                    error_log($e->getMessage());
                    $error = 'Restore failed: the SQL file encountered an error during execution.';
                }
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

// Gather current record counts per table
$tableCounts = [];
foreach ($portalTables as $table) {
    $tableCounts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
}

$pageTitle = 'Backup & restore';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/admin/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <h1>Backup &amp; restore</h1>
  <p>Export a full SQL snapshot of all portal tables or restore records from a previous backup.</p>
</header>

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-6">
    <section class="records mb-4" aria-labelledby="export-heading">
      <div class="records-title" id="export-heading">Download SQL backup</div>
      <div class="p-3 p-md-4">
        <p class="text-secondary small mb-3">
          Generates a complete `.sql` file containing the schema and all rows for accounts, classes, enrollments, assessments, grading weights, scores, and attendance. Works on both XAMPP and online hosts without requiring `mysqldump`.
        </p>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="download_backup">
          <button type="submit" class="btn btn-primary">
            <i class="bi bi-database-down me-1" aria-hidden="true"></i> Download backup (.sql)
          </button>
        </form>
      </div>
    </section>

    <section class="records" aria-labelledby="restore-heading">
      <div class="records-title" id="restore-heading">Restore from backup</div>
      <form method="post" enctype="multipart/form-data" class="p-3 p-md-4"
            onsubmit="return confirm('Restoring a backup will overwrite current database tables and records. Continue?');">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="restore_backup">
        <div class="mb-3">
          <label for="sql_file" class="form-label">Select `.sql` backup file</label>
          <input id="sql_file" name="sql_file" type="file" class="form-control" accept=".sql" required>
          <div class="form-text text-danger">
            Warning: Restoring a backup replaces existing tables with the data in the uploaded `.sql` file.
          </div>
        </div>
        <button type="submit" class="btn btn-outline-danger">
          <i class="bi bi-database-up me-1" aria-hidden="true"></i> Restore database
        </button>
      </form>
    </section>
  </div>

  <div class="col-lg-6">
    <section class="records" aria-labelledby="counts-heading">
      <div class="records-title" id="counts-heading">Current database summary</div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th scope="col" class="ps-3">Table</th>
              <th scope="col" class="pe-3 text-end">Rows stored</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($tableCounts as $tbl => $cnt): ?>
              <tr>
                <td class="ps-3 font-monospace small"><?= e($tbl) ?></td>
                <td class="pe-3 text-end fw-semibold"><?= $cnt ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
