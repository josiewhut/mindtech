<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only administrators can read the audit trail
require_once __DIR__ . '/../config/database.php';

$categories = [
    'auth'       => 'Sign-ins & registration',
    'profile'    => 'Profile changes',
    'user'       => 'Account management',
    'backup'     => 'Backup & restore',
    'class'      => 'Classes & enrollment',
    'assessment' => 'Assessments',
    'scores'     => 'Score encoding',
    'weights'    => 'Grading weights',
    'attendance' => 'Attendance',
];
$roleOptions = ['admin' => 'Admin', 'instructor' => 'Instructor', 'student' => 'Student'];

$category = (string) ($_GET['category'] ?? '');
if (!isset($categories[$category])) {
    $category = '';
}
$roleFilter = (string) ($_GET['role'] ?? '');
if (!isset($roleOptions[$roleFilter])) {
    $roleFilter = '';
}
$q    = clean_text($_GET['q'] ?? '');
$q    = function_exists('mb_substr') ? mb_substr($q, 0, 80, 'UTF-8') : substr($q, 0, 80);
$from = trim((string) ($_GET['from'] ?? ''));
$to   = trim((string) ($_GET['to'] ?? ''));
$error = '';
if ($from !== '' && !valid_iso_date($from)) {
    $error = 'Enter a valid "from" date.';
    $from = '';
}
if ($to !== '' && !valid_iso_date($to)) {
    $error = 'Enter a valid "to" date.';
    $to = '';
}
if ($from !== '' && $to !== '' && $from > $to) {
    $error = 'The "from" date must not be after the "to" date.';
    $from = $to = '';
}

$where  = [];
$params = [];
if ($category !== '') {
    $where[]  = 'action LIKE ?';
    $params[] = $category . '.%';
}
if ($roleFilter !== '') {
    $where[]  = 'actor_role = ?';
    $params[] = $roleFilter;
}
if ($q !== '') {
    $like     = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[]  = '(actor_username LIKE ? OR details LIKE ? OR action LIKE ? OR ip_address LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
if ($from !== '') {
    $where[]  = 'created_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== '') {
    $where[]  = 'created_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $params[] = $to . ' 00:00:00';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// CSV export of the current filter (capped at 5000 rows); the export itself is audited
if (($_GET['export'] ?? '') === 'csv' && $error === '') {
    audit_log('audit.export', 'Exported audit log to CSV' . ($where ? ' (filtered)' : '') . '.');
    $stmt = $pdo->prepare(
        "SELECT id, created_at, actor_username, actor_role, action, entity_type, entity_id, details, ip_address
         FROM audit_logs $whereSql ORDER BY id DESC LIMIT 5000"
    );
    $stmt->execute($params);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mindtech_audit_log_' . date('Ymd_His') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Timestamp', 'Username', 'Role', 'Action', 'Entity', 'Entity ID', 'Details', 'IP address']);
    // Neutralise spreadsheet formula injection in text cells
    $safe = static fn($v) => is_string($v) && $v !== '' && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v;
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        fputcsv($out, array_map($safe, $row));
    }
    fclose($out);
    exit;
}

$perPage = 50;
$cStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs $whereSql");
$cStmt->execute($params);
$total      = (int) $cStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
$page       = min(max(1, (int) ($_GET['page'] ?? 1)), $totalPages);
$offset     = ($page - 1) * $perPage;

$lStmt = $pdo->prepare(
    "SELECT id, actor_id, actor_username, actor_role, action, entity_type, entity_id, details, ip_address, created_at
     FROM audit_logs $whereSql
     ORDER BY id DESC
     LIMIT $perPage OFFSET $offset"
);
$lStmt->execute($params);
$logs = $lStmt->fetchAll();

$todayCount = (int) $pdo->query('SELECT COUNT(*) FROM audit_logs WHERE created_at >= CURDATE()')->fetchColumn();
$failed24h  = (int) $pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action IN ('auth.login_failed','auth.lockout','attendance.qr_rejected') AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn();

$baseQuery = array_filter([
    'category' => $category,
    'role'     => $roleFilter,
    'q'        => $q,
    'from'     => $from,
    'to'       => $to,
], static fn($v) => $v !== '');
$pageUrl = static function (int $p) use ($baseQuery): string {
    return BASE_URL . '/admin/audit.php?' . http_build_query($baseQuery + ['page' => $p]);
};
$exportUrl = BASE_URL . '/admin/audit.php?' . http_build_query($baseQuery + ['export' => 'csv']);

function audit_badge_class(string $action): string {
    return match (true) {
        in_array($action, ['auth.login_failed', 'auth.lockout', 'attendance.qr_rejected'], true) => 'text-bg-danger',
        str_starts_with($action, 'auth.')       => 'text-bg-primary',
        str_starts_with($action, 'user.'),
        str_starts_with($action, 'backup.')     => 'text-bg-warning',
        str_ends_with($action, '.delete')       => 'text-bg-danger',
        str_starts_with($action, 'attendance.') => 'text-bg-success',
        default                                 => 'text-bg-secondary',
    };
}

$pageTitle = 'Audit logs';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/admin/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Audit logs</h1>
      <p>A read-only trail of sign-ins and every change made to accounts, classes, scores, attendance, and backups.</p>
    </div>
    <a class="btn btn-outline-primary" href="<?= e($exportUrl) ?>">
      <i class="bi bi-filetype-csv me-1" aria-hidden="true"></i> Export CSV
    </a>
  </div>
</header>

<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<div class="stat-strip" aria-label="Audit summary">
  <div class="stat-cell">
    <div class="stat-val"><?= number_format($total) ?></div>
    <div class="stat-lbl"><?= $where ? 'Matching entries' : 'Total entries' ?></div>
  </div>
  <div class="stat-cell">
    <div class="stat-val"><?= number_format($todayCount) ?></div>
    <div class="stat-lbl">Entries today</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val text-danger"><?= number_format($failed24h) ?></div>
    <div class="stat-lbl">Failed sign-ins &amp; rejected scans (24h)</div>
  </div>
</div>

<section class="records" aria-labelledby="log-heading">
  <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span id="log-heading">Activity log</span>
    <span class="text-secondary small fw-normal">
      Page <?= $page ?> of <?= $totalPages ?> &middot; newest first
    </span>
  </div>

  <?php $hasExtraFilters = ($category !== '' || $roleFilter !== '' || $from !== '' || $to !== ''); ?>
  <form method="get" class="panel-toolbar" aria-label="Filter audit logs">
    <div class="d-flex flex-wrap gap-2 align-items-center">
      <div class="flex-grow-1" style="min-width: 220px;">
        <label for="q" class="visually-hidden">Search</label>
        <input id="q" name="q" type="search" class="form-control form-control-sm" maxlength="80"
               placeholder="Search username, details, action, or IP…" value="<?= e($q) ?>">
      </div>
      <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#auditFiltersCollapse"
              aria-expanded="<?= $hasExtraFilters ? 'true' : 'false' ?>" aria-controls="auditFiltersCollapse">
        <i class="bi bi-sliders me-1" aria-hidden="true"></i> Filters<?= $hasExtraFilters ? ' (active)' : '' ?>
      </button>
      <button type="submit" class="btn btn-primary btn-sm">
        <i class="bi bi-search me-1" aria-hidden="true"></i> Search
      </button>
      <?php if ($where): ?>
        <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/admin/audit.php">Clear</a>
      <?php endif; ?>
    </div>

    <div class="collapse <?= $hasExtraFilters ? 'show' : '' ?>" id="auditFiltersCollapse">
      <div class="row g-2 pt-3 mt-2 border-top">
        <div class="col-6 col-md-3">
          <label for="category" class="form-label small mb-1">Activity</label>
          <select id="category" name="category" class="form-select form-select-sm">
            <option value="">All activity</option>
            <?php foreach ($categories as $key => $label): ?>
              <option value="<?= e($key) ?>" <?= $category === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-6 col-md-3">
          <label for="role" class="form-label small mb-1">Role</label>
          <select id="role" name="role" class="form-select form-select-sm">
            <option value="">All roles</option>
            <?php foreach ($roleOptions as $key => $label): ?>
              <option value="<?= e($key) ?>" <?= $roleFilter === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-6 col-md-3">
          <label for="from" class="form-label small mb-1">From date</label>
          <input id="from" name="from" type="date" class="form-control form-control-sm" min="2000-01-01" max="2100-12-31" value="<?= e($from) ?>">
        </div>
        <div class="col-6 col-md-3">
          <label for="to" class="form-label small mb-1">To date</label>
          <input id="to" name="to" type="date" class="form-control form-control-sm" min="2000-01-01" max="2100-12-31" value="<?= e($to) ?>">
        </div>
      </div>
    </div>
  </form>

  <?php if (empty($logs)): ?>
    <div class="p-4 text-secondary">No audit entries match your filters.</div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th scope="col" class="ps-3 text-nowrap">Timestamp</th>
            <th scope="col">User</th>
            <th scope="col">Action</th>
            <th scope="col">Details</th>
            <th scope="col" class="pe-3 text-nowrap">IP address</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($logs as $log):
            $ts = strtotime($log['created_at']);
          ?>
            <tr>
              <td class="ps-3 text-nowrap small">
                <div class="fw-semibold"><?= e(date('M j, Y', $ts)) ?></div>
                <div class="text-secondary"><?= e(date('g:i:s A', $ts)) ?></div>
              </td>
              <td class="small">
                <?php if ($log['actor_username'] !== null && $log['actor_username'] !== ''): ?>
                  <div class="fw-semibold"><?= e($log['actor_username']) ?></div>
                  <?php if ($log['actor_role']): ?>
                    <div class="text-secondary"><?= e(ucfirst($log['actor_role'])) ?></div>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="text-secondary">Anonymous</span>
                <?php endif; ?>
              </td>
              <td class="text-nowrap">
                <span class="badge <?= e(audit_badge_class($log['action'])) ?>"><?= e($log['action']) ?></span>
              </td>
              <td class="small"><?= e($log['details']) ?></td>
              <td class="pe-3 small text-secondary text-nowrap"><?= e($log['ip_address'] ?? '—') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
      <nav class="p-3 border-top d-flex justify-content-between align-items-center" aria-label="Audit log pages">
        <a class="btn btn-outline-secondary btn-sm <?= $page <= 1 ? 'disabled' : '' ?>"
           href="<?= e($pageUrl(max(1, $page - 1))) ?>" <?= $page <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>
          <i class="bi bi-chevron-left" aria-hidden="true"></i> Newer
        </a>
        <span class="small text-secondary">Showing <?= number_format($offset + 1) ?>–<?= number_format($offset + count($logs)) ?> of <?= number_format($total) ?></span>
        <a class="btn btn-outline-secondary btn-sm <?= $page >= $totalPages ? 'disabled' : '' ?>"
           href="<?= e($pageUrl(min($totalPages, $page + 1))) ?>" <?= $page >= $totalPages ? 'aria-disabled="true" tabindex="-1"' : '' ?>>
          Older <i class="bi bi-chevron-right" aria-hidden="true"></i>
        </a>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>
