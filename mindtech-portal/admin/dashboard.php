<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only the admin role can open this page
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/grades.php';
require_once __DIR__ . '/../includes/materials.php';

$today = date('Y-m-d');

// 1. User counts by role, status & recovery adoption
$userRows = $pdo->query(
    'SELECT role, status,
            COUNT(*) AS cnt,
            SUM(security_answer_hash IS NOT NULL AND status = "active") AS rec_cnt
     FROM users
     GROUP BY role, status'
)->fetchAll();
$totalUsers     = 0;
$activeUsers    = 0;
$inactiveUsers  = 0;
$recoveryReady  = 0;
$roleCounts     = ['admin' => 0, 'instructor' => 0, 'student' => 0];

foreach ($userRows as $r) {
    $cnt = (int) $r['cnt'];
    $totalUsers += $cnt;
    if ($r['status'] === 'active') {
        $activeUsers   += $cnt;
        $recoveryReady += (int) $r['rec_cnt'];
    } else {
        $inactiveUsers += $cnt;
    }
    if (isset($roleCounts[$r['role']])) {
        $roleCounts[$r['role']] += $cnt;
    }
}

// 2. Classes, enrollments & class analytics
$classRows = $pdo->query(
    'SELECT c.id, c.name, c.class_code,
            u.first_name AS inst_first, u.last_name AS inst_last,
            (SELECT COUNT(*) FROM enrollments e WHERE e.class_id = c.id) AS student_count,
            (SELECT COUNT(*) FROM assessments a WHERE a.class_id = c.id) AS assessment_count,
            (SELECT COUNT(*) FROM class_materials m WHERE m.class_id = c.id) AS material_count
     FROM classes c
     JOIN users u ON u.id = c.instructor_id
     ORDER BY student_count DESC, c.created_at DESC'
)->fetchAll();

$totalClasses     = count($classRows);
$totalEnrollments = 0;
$classAnalytics   = [];
$classChartNames  = [];
$classChartAvg    = [];
$classChartEnr    = [];
$setupIssues      = [];

foreach ($classRows as $cr) {
    $cid = (int) $cr['id'];
    sync_expired_attendance($pdo, $cid);
    $stCount  = (int) $cr['student_count'];
    $asCount  = (int) $cr['assessment_count'];
    $matCount = (int) $cr['material_count'];
    $totalEnrollments += $stCount;

    $standing = compute_class_standing($pdo, $cid);
    $gSum = 0.0;
    $gCnt = 0;
    $aSum = 0.0;
    $aCnt = 0;
    foreach ($standing['students'] as $stRow) {
        if ($stRow['overall'] !== null) {
            $gSum += (float) $stRow['overall'];
            $gCnt++;
        }
        if ($stRow['att_rate'] !== null) {
            $aSum += (float) $stRow['att_rate'];
            $aCnt++;
        }
    }

    $avgGrade = $gCnt > 0 ? round($gSum / $gCnt, 1) : null;
    $avgAtt   = $aCnt > 0 ? round($aSum / $aCnt, 1) : null;

    $classAnalytics[] = [
        'id'         => $cid,
        'name'       => $cr['name'],
        'instructor' => trim($cr['inst_first'] . ' ' . $cr['inst_last']),
        'students'   => $stCount,
        'avg_grade'  => $avgGrade,
        'avg_att'    => $avgAtt,
        'materials'  => $matCount,
    ];

    if (count($classChartNames) < 8) {
        $classChartNames[] = mb_strimwidth($cr['name'], 0, 22, '…', 'UTF-8');
        $classChartAvg[]   = $avgGrade ?? 0;
        $classChartEnr[]   = $stCount;
    }

    if ($asCount === 0 || $matCount === 0) {
        $missing = [];
        if ($asCount === 0)  $missing[] = 'no assessments';
        if ($matCount === 0) $missing[] = 'no uploaded files';
        $setupIssues[] = [
            'id'      => $cid,
            'name'    => $cr['name'],
            'details' => implode(' · ', $missing),
        ];
    }
}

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

// 5. 7-day Login vs Security Alert trend from audit_logs
$trendMap = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i day"));
    $trendMap[$d] = ['logins' => 0, 'alerts' => 0];
}
$secTrendRows = $pdo->query(
    "SELECT DATE(created_at) AS d,
            SUM(action = 'auth.login') AS logins,
            SUM(action IN ('auth.login_failed', 'auth.lockout', 'attendance.qr_rejected')) AS alerts
     FROM audit_logs
     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
     GROUP BY DATE(created_at)
     ORDER BY d ASC"
)->fetchAll();
foreach ($secTrendRows as $sr) {
    if (isset($trendMap[$sr['d']])) {
        $trendMap[$sr['d']]['logins'] = (int) $sr['logins'];
        $trendMap[$sr['d']]['alerts'] = (int) $sr['alerts'];
    }
}
$secLabels = [];
$secLogins = [];
$secAlerts = [];
foreach ($trendMap as $day => $vals) {
    $secLabels[] = date('M j', strtotime($day));
    $secLogins[] = $vals['logins'];
    $secAlerts[] = $vals['alerts'];
}

// 6. Portal-wide attendance status distribution
$attBuckets = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) AS cnt FROM attendance GROUP BY status')->fetchAll() as $ar) {
    if (isset($attBuckets[$ar['status']])) {
        $attBuckets[$ar['status']] = (int) $ar['cnt'];
    }
}
$totalAttMarks = array_sum($attBuckets);
$overallAttPct = $totalAttMarks > 0
    ? round((($attBuckets['present'] + $attBuckets['late'] + $attBuckets['excused']) / $totalAttMarks) * 100, 1)
    : null;

// 7. Storage usage summary for class_materials
$matStat = $pdo->query('SELECT COUNT(*) AS cnt, COALESCE(SUM(file_size), 0) AS total_bytes FROM class_materials')->fetch();
$totalMatFiles = (int) ($matStat['cnt'] ?? 0);
$totalMatBytes = (int) ($matStat['total_bytes'] ?? 0);

// 8. Recent audit log entries
$recentLogs = $pdo->query(
    'SELECT actor_username, actor_role, action, details, ip_address, created_at
     FROM audit_logs
     ORDER BY id DESC
     LIMIT 8'
)->fetchAll();

function dash_audit_badge(string $action): string {
    return match (true) {
        in_array($action, ['auth.login_failed', 'auth.lockout', 'attendance.qr_rejected', 'auth.reset_failed'], true) => 'text-bg-danger',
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
    <p class="mb-0">Portal analytics, security trends, and system activity for <?= e(date('l, F j, Y', strtotime($today))) ?>.</p>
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

<div class="row g-3 mb-4">
  <div class="col-lg-7">
    <section class="records h-100" aria-labelledby="chart-sec-heading">
      <div class="records-title d-flex justify-content-between align-items-center">
        <span id="chart-sec-heading"><i class="bi bi-activity me-1 text-primary" aria-hidden="true"></i> 7-day sign-ins vs. security alerts</span>
        <a class="small text-decoration-none fw-normal" href="<?= BASE_URL ?>/admin/audit.php">Audit logs</a>
      </div>
      <div class="p-3">
        <div class="chart-wrap">
          <canvas id="adminSecChart" aria-label="Line chart of 7-day sign-ins and security alerts"></canvas>
        </div>
      </div>
    </section>
  </div>

  <div class="col-lg-5">
    <section class="records h-100" aria-labelledby="chart-att-heading">
      <div class="records-title d-flex justify-content-between align-items-center">
        <span id="chart-att-heading"><i class="bi bi-pie-chart me-1 text-primary" aria-hidden="true"></i> Portal attendance health</span>
        <span class="small fw-semibold <?= $overallAttPct !== null && $overallAttPct >= 75 ? 'text-success' : 'text-secondary' ?>">
          <?= $overallAttPct !== null ? e(fmt_grade($overallAttPct, 1)) . '% rate' : 'No records' ?>
        </span>
      </div>
      <div class="p-3">
        <?php if ($totalAttMarks === 0): ?>
          <div class="text-secondary small py-5 text-center">No attendance logs recorded across classes yet.</div>
        <?php else: ?>
          <div class="chart-wrap">
            <canvas id="adminAttChart" aria-label="Doughnut chart of portal attendance statuses"></canvas>
          </div>
        <?php endif; ?>
      </div>
    </section>
  </div>
</div>

<section class="records" aria-label="Administrative monitoring">
  <div class="records-title pb-0 border-bottom-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <ul class="nav nav-tabs card-header-tabs" role="tablist">
      <li class="nav-item" role="presentation">
        <button class="nav-link active" id="tab-admin-audit" data-bs-toggle="tab" data-bs-target="#pane-admin-audit" type="button" role="tab" aria-selected="true">
          <i class="bi bi-shield-check me-1" aria-hidden="true"></i> Recent audit activity
        </button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-admin-classes" data-bs-toggle="tab" data-bs-target="#pane-admin-classes" type="button" role="tab" aria-selected="false">
          <i class="bi bi-bar-chart-line me-1" aria-hidden="true"></i> Class performance (<?= $totalClasses ?>)
        </button>
      </li>
      <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-admin-health" data-bs-toggle="tab" data-bs-target="#pane-admin-health" type="button" role="tab" aria-selected="false">
          <i class="bi bi-hdd-stack me-1" aria-hidden="true"></i> System &amp; storage checks
        </button>
      </li>
    </ul>
    <a class="small text-decoration-none pb-2" href="<?= BASE_URL ?>/admin/audit.php">View full log</a>
  </div>

  <div class="tab-content border-top">
    <div class="tab-pane fade show active" id="pane-admin-audit" role="tabpanel" aria-labelledby="tab-admin-audit">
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
    </div>

    <div class="tab-pane fade" id="pane-admin-classes" role="tabpanel" aria-labelledby="tab-admin-classes">
      <?php if (empty($classAnalytics)): ?>
        <div class="p-4 text-secondary small">No classes have been created yet.</div>
      <?php else: ?>
        <div class="p-3 border-bottom">
          <div class="chart-wrap-sm">
            <canvas id="adminClassChart" aria-label="Bar chart comparing class average standing and enrollments"></canvas>
          </div>
        </div>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th scope="col" class="ps-3">Class</th>
                <th scope="col">Instructor</th>
                <th scope="col" class="text-center">Students</th>
                <th scope="col" class="text-end">Avg. grade</th>
                <th scope="col" class="text-end">Attendance</th>
                <th scope="col" class="pe-3 text-end">Files</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($classAnalytics as $ca): ?>
                <tr>
                  <td class="ps-3 fw-semibold">
                    <a class="text-reset text-decoration-none" href="<?= BASE_URL ?>/admin/records.php?class_id=<?= (int) $ca['id'] ?>">
                      <?= e($ca['name']) ?>
                    </a>
                  </td>
                  <td class="small text-secondary"><?= e($ca['instructor']) ?></td>
                  <td class="text-center"><?= (int) $ca['students'] ?></td>
                  <td class="text-end fw-semibold">
                    <?= $ca['avg_grade'] !== null ? e(fmt_grade($ca['avg_grade'], 1)) . '%' : '<span class="text-secondary fw-normal">—</span>' ?>
                  </td>
                  <td class="text-end">
                    <?= $ca['avg_att'] !== null ? e(fmt_grade($ca['avg_att'], 1)) . '%' : '<span class="text-secondary">—</span>' ?>
                  </td>
                  <td class="pe-3 text-end text-secondary small"><?= (int) $ca['materials'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <div class="tab-pane fade" id="pane-admin-health" role="tabpanel" aria-labelledby="tab-admin-health">
      <div class="p-3 p-md-4">
        <div class="row g-3 mb-4">
          <div class="col-md-4">
            <div class="border rounded p-3 h-100 bg-light-subtle">
              <div class="small text-secondary mb-1">Uploaded course materials</div>
              <div class="fs-4 fw-bold"><?= number_format($totalMatFiles) ?> <?= $totalMatFiles === 1 ? 'file' : 'files' ?></div>
              <div class="small text-secondary"><?= e(material_format_bytes($totalMatBytes)) ?> stored on disk</div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="border rounded p-3 h-100 bg-light-subtle">
              <div class="small text-secondary mb-1">Password recovery readiness</div>
              <div class="fs-4 fw-bold"><?= $recoveryReady ?> / <?= $activeUsers ?></div>
              <div class="small text-secondary">Active accounts with a recovery question set</div>
            </div>
          </div>
          <div class="col-md-4">
            <div class="border rounded p-3 h-100 bg-light-subtle">
              <div class="small text-secondary mb-1">Account status breakdown</div>
              <div class="fs-4 fw-bold text-success"><?= $activeUsers ?> active</div>
              <div class="small text-secondary"><?= $inactiveUsers ?> inactive / suspended</div>
            </div>
          </div>
        </div>

        <h2 class="h6 fw-bold mb-2">Classes with incomplete setup (<?= count($setupIssues) ?>)</h2>
        <?php if (empty($setupIssues)): ?>
          <p class="small text-secondary mb-0">
            <i class="bi bi-check-circle text-success me-1" aria-hidden="true"></i>
            All classes currently have assessments and shared files configured.
          </p>
        <?php else: ?>
          <div class="list-group list-group-flush border rounded">
            <?php foreach ($setupIssues as $si): ?>
              <a href="<?= BASE_URL ?>/admin/records.php?class_id=<?= (int) $si['id'] ?>"
                 class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2">
                <span class="fw-semibold small"><?= e($si['name']) ?></span>
                <span class="badge text-bg-secondary"><?= e($si['details']) ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>

<script src="<?= CHART_JS ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  if (typeof Chart === 'undefined') return;

  const charts = [];
  const palette = {
    navy: '#1b2a4e',
    green: '#14584b',
    amber: '#f59e0b',
    red: '#dc2626',
    slate: '#94a3b8'
  };

  const secCanvas = document.getElementById('adminSecChart');
  if (secCanvas) {
    charts.push(new Chart(secCanvas, {
      type: 'line',
      data: {
        labels: <?= json_encode($secLabels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
        datasets: [
          {
            label: 'Successful Sign-ins',
            data: <?= json_encode($secLogins) ?>,
            borderColor: palette.navy,
            backgroundColor: 'rgba(27, 42, 78, 0.12)',
            fill: true,
            tension: 0.3
          },
          {
            label: 'Security Alerts',
            data: <?= json_encode($secAlerts) ?>,
            borderColor: palette.red,
            backgroundColor: 'rgba(220, 38, 38, 0.12)',
            fill: true,
            tension: 0.3
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
        plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } }
      }
    }));
  }

  const attCanvas = document.getElementById('adminAttChart');
  if (attCanvas) {
    charts.push(new Chart(attCanvas, {
      type: 'doughnut',
      data: {
        labels: ['Present', 'Late', 'Absent', 'Excused'],
        datasets: [{
          data: <?= json_encode(array_values($attBuckets)) ?>,
          backgroundColor: [palette.green, palette.amber, palette.red, palette.slate],
          borderWidth: 2,
          borderColor: '#ffffff'
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '62%',
        plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } }
      }
    }));
  }

  const clsCanvas = document.getElementById('adminClassChart');
  const clsLabels = <?= json_encode($classChartNames, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  if (clsCanvas && clsLabels.length > 0) {
    charts.push(new Chart(clsCanvas, {
      type: 'bar',
      data: {
        labels: clsLabels,
        datasets: [
          { label: 'Avg. Grade %', data: <?= json_encode($classChartAvg) ?>, backgroundColor: palette.navy, borderRadius: 6 },
          { label: 'Enrolled Students', data: <?= json_encode($classChartEnr) ?>, backgroundColor: palette.green, borderRadius: 6 }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: { y: { beginAtZero: true } },
        plugins: { legend: { position: 'bottom', labels: { boxWidth: 12 } } }
      }
    }));
  }

  document.querySelectorAll('[data-bs-toggle="tab"]').forEach(function (tabEl) {
    tabEl.addEventListener('shown.bs.tab', function () {
      charts.forEach(function (c) { c.resize(); });
    });
  });
});
</script>

<?php require __DIR__ . '/../includes/footer.php';
