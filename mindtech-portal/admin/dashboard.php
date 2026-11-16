<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only the admin role can open this page
require_once __DIR__ . '/../config/database.php';

$today = date('Y-m-d');

// 1. User counts by role & status
$userRows = $pdo->query('SELECT role, status, COUNT(*) AS cnt FROM users GROUP BY role, status')->fetchAll();
$totalUsers   = 0;
$activeUsers  = 0;
$inactiveUsers = 0;
$roleCounts   = ['admin' => 0, 'instructor' => 0, 'student' => 0];

foreach ($userRows as $r) {
    $cnt = (int) $r['cnt'];
    $totalUsers += $cnt;
    if ($r['status'] === 'active') {
        $activeUsers += $cnt;
    } else {
        $inactiveUsers += $cnt;
    }
    if (isset($roleCounts[$r['role']])) {
        $roleCounts[$r['role']] += $cnt;
    }
}

// 2. Classes & enrollments
$totalClasses     = (int) $pdo->query('SELECT COUNT(*) FROM classes')->fetchColumn();
$totalEnrollments = (int) $pdo->query('SELECT COUNT(*) FROM enrollments')->fetchColumn();

// 3. Attendance sessions today
$todaySessStmt = $pdo->prepare('SELECT COUNT(*) FROM attendance_sessions WHERE session_date = ?');
$todaySessStmt->execute([$today]);
$sessionsToday = (int) $todaySessStmt->fetchColumn();

// 4. Security alerts in last 24h
$alerts24h = (int) $pdo->query(
    "SELECT COUNT(*) FROM audit_logs
     WHERE action IN ('auth.login_failed', 'auth.lockout', 'attendance.qr_rejected')
       AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)"
)->fetchColumn();

// 5. Recent audit log entries
$recentLogs = $pdo->query(
    'SELECT actor_username, actor_role, action, details, ip_address, created_at
     FROM audit_logs
     ORDER BY id DESC
     LIMIT 8'
)->fetchAll();

function dash_audit_badge(string $action): string {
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

$pageTitle = 'Administrator dashboard';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head d-flex flex-wrap justify-content-between align-items-end gap-3">
  <div>
    <h1>Welcome, <?= e($_SESSION['name']) ?></h1>
    <p class="mb-0">Portal overview and recent activity for <?= e(date('l, F j, Y', strtotime($today))) ?>.</p>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-primary btn-sm" href="<?= BASE_URL ?>/admin/backup.php">
      <i class="bi bi-database-down me-1" aria-hidden="true"></i> Backup
    </a>
    <a class="btn btn-primary btn-sm" href="<?= BASE_URL ?>/admin/users.php">
      <i class="bi bi-person-plus me-1" aria-hidden="true"></i> Create account
    </a>
  </div>
</header>

<div class="stat-strip" aria-label="Summary">
  <div class="stat-cell">
    <div class="stat-val text-primary"><?= number_format($totalUsers) ?></div>
    <div class="stat-lbl">
      Accounts (<?= $roleCounts['student'] ?> S &middot; <?= $roleCounts['instructor'] ?> I &middot; <?= $roleCounts['admin'] ?> A)
      <?php if ($inactiveUsers > 0): ?>
        &middot; <span class="text-danger"><?= $inactiveUsers ?> inactive</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="stat-cell">
    <div class="stat-val text-success"><?= number_format($totalClasses) ?></div>
    <div class="stat-lbl">Classes (<?= number_format($totalEnrollments) ?> enrollments)</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val"><?= number_format($sessionsToday) ?></div>
    <div class="stat-lbl">Sessions today (<?= e(date('M j', strtotime($today))) ?>)</div>
  </div>
  <div class="stat-cell">
    <div class="stat-val <?= $alerts24h > 0 ? 'text-danger' : 'text-secondary' ?>"><?= number_format($alerts24h) ?></div>
    <div class="stat-lbl">Security alerts (24h)</div>
  </div>
</div>

<section class="records" aria-labelledby="recent-audit-heading">
  <div class="records-title d-flex justify-content-between align-items-center">
    <span id="recent-audit-heading">
      <i class="bi bi-shield-check me-1" aria-hidden="true"></i> Recent audit activity
    </span>
    <a class="small text-decoration-none" href="<?= BASE_URL ?>/admin/audit.php">View full log</a>
  </div>

  <?php if (empty($recentLogs)): ?>
    <div class="p-4 text-secondary small">
      No audit events recorded yet. Activity such as sign-ins, account updates, and attendance scans will appear here.
    </div>
  <?php else: ?>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th scope="col" class="ps-3 text-nowrap">Time</th>
            <th scope="col">User</th>
            <th scope="col">Action</th>
            <th scope="col">Details</th>
            <th scope="col" class="pe-3 text-nowrap">IP</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentLogs as $log): ?>
            <tr>
              <td class="ps-3 small text-nowrap text-secondary" title="<?= e(date('M j, Y g:i:s A', strtotime($log['created_at']))) ?>">
                <?= e(time_ago($log['created_at'])) ?>
              </td>
              <td class="small">
                <?php if (!empty($log['actor_username'])): ?>
                  <span class="fw-semibold"><?= e($log['actor_username']) ?></span>
                  <?php if (!empty($log['actor_role'])): ?>
                    <span class="text-secondary">(<?= e($log['actor_role']) ?>)</span>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="text-secondary">Anonymous</span>
                <?php endif; ?>
              </td>
              <td class="text-nowrap">
                <span class="badge <?= e(dash_audit_badge($log['action'])) ?>"><?= e($log['action']) ?></span>
              </td>
              <td class="small"><?= e($log['details']) ?></td>
              <td class="pe-3 small text-secondary text-nowrap"><?= e($log['ip_address'] ?? '—') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/../includes/footer.php';
