<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only instructors can upload attendance sessions and record attendance
require_once __DIR__ . '/../config/database.php';

$instructorId = (int) $_SESSION['user_id'];
$statuses = [
    'present' => 'Present',
    'late'    => 'Late',
    'absent'  => 'Absent',
    'excused' => 'Excused',
];

// Fetch all classes belonging to this instructor
$cStmt = $pdo->prepare(
    'SELECT id, name, class_code
     FROM classes
     WHERE instructor_id = ?
     ORDER BY created_at DESC, id DESC'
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

$todayDate = date('Y-m-d');
$nowTime   = date('H:i:s');

$formDate  = $todayDate;
$formStart = '08:00';
$formEnd   = '10:00';
$error     = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedClass) {
    $action = $_POST['action'] ?? '';

    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } elseif ($action === 'upload_session') {
        $formDate  = trim((string) ($_POST['session_date'] ?? ''));
        $formStart = trim((string) ($_POST['start_time'] ?? ''));
        $formEnd   = trim((string) ($_POST['end_time'] ?? ''));

        if (!valid_iso_date($formDate)) {
            $error = 'Select a valid attendance date.';
        } elseif (!valid_time_hm($formStart) || !valid_time_hm($formEnd)) {
            $error = 'Enter a valid start time and end time.';
        } else {
            $startSec = strtotime('1970-01-01 ' . $formStart);
            $endSec   = strtotime('1970-01-01 ' . $formEnd);

            if ($endSec - $startSec < 900) {
                $error = 'End time must be at least 15 minutes after start time.';
            } else {
                $normStart = date('H:i:s', $startSec);
                $normEnd   = date('H:i:s', $endSec);
                $qrToken   = bin2hex(random_bytes(16));
                $wifiIp    = client_network_ip();

                $upSession = $pdo->prepare(
                    'INSERT INTO attendance_sessions (class_id, session_date, start_time, end_time, qr_token, wifi_ip)
                     VALUES (?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                       start_time = VALUES(start_time),
                       end_time   = VALUES(end_time),
                       qr_token   = COALESCE(qr_token, VALUES(qr_token)),
                       wifi_ip    = VALUES(wifi_ip)'
                );
                $upSession->execute([$classId, $formDate, $normStart, $normEnd, $qrToken, $wifiIp]);
                audit_log('attendance.session_upload', 'Uploaded attendance session ' . $formDate . ' ' . $normStart . '–' . $normEnd . ' for class #' . $classId . ' (Wi-Fi ' . $wifiIp . ').', 'class', $classId);

                $_SESSION['flash_success'] = 'Attendance session & QR code ready for ' . date('F j, Y', strtotime($formDate)) . ' (' . fmt_time($normStart) . ' – ' . fmt_time($normEnd) . '), locked to classroom Wi-Fi.';
                header('Location: ' . BASE_URL . '/instructor/attendance.php?class_id=' . $classId . '&date=' . urlencode($formDate));
                exit;
            }
        }
    } elseif ($action === 'regenerate_qr') {
        $postDate = trim((string) ($_POST['session_date'] ?? ''));
        if (!valid_iso_date($postDate)) {
            $error = 'Select a valid session date.';
        } else {
            $newToken = bin2hex(random_bytes(16));
            $wifiIp   = client_network_ip();
            $updQr = $pdo->prepare('UPDATE attendance_sessions SET qr_token = ?, wifi_ip = ? WHERE class_id = ? AND session_date = ?');
            $updQr->execute([$newToken, $wifiIp, $classId, $postDate]);
            audit_log('attendance.qr_regenerate', 'Regenerated QR code for class #' . $classId . ' session ' . $postDate . ' (Wi-Fi ' . $wifiIp . ').', 'class', $classId);

            $_SESSION['flash_success'] = 'Generated a new QR code and synced classroom Wi-Fi for ' . date('F j, Y', strtotime($postDate)) . '.';
            header('Location: ' . BASE_URL . '/instructor/attendance.php?class_id=' . $classId . '&date=' . urlencode($postDate));
            exit;
        }
    } elseif ($action === 'sync_wifi') {
        $postDate = trim((string) ($_POST['session_date'] ?? ''));
        if (!valid_iso_date($postDate)) {
            $error = 'Select a valid session date.';
        } else {
            $wifiIp = client_network_ip();
            $updWifi = $pdo->prepare('UPDATE attendance_sessions SET wifi_ip = ? WHERE class_id = ? AND session_date = ?');
            $updWifi->execute([$wifiIp, $classId, $postDate]);
            audit_log('attendance.wifi_sync', 'Locked class #' . $classId . ' session ' . $postDate . ' to Wi-Fi ' . $wifiIp . '.', 'class', $classId);

            $_SESSION['flash_success'] = 'Session QR code locked to current classroom Wi-Fi (' . format_wifi_scope($wifiIp) . ').';
            header('Location: ' . BASE_URL . '/instructor/attendance.php?class_id=' . $classId . '&date=' . urlencode($postDate));
            exit;
        }
    } elseif ($action === 'delete_session') {
        $postDate = trim((string) ($_POST['session_date'] ?? ''));
        if (!valid_iso_date($postDate)) {
            $error = 'Select a valid session date.';
        } else {
            $pdo->beginTransaction();
            try {
                $delAtt = $pdo->prepare('DELETE FROM attendance WHERE class_id = ? AND session_date = ?');
                $delAtt->execute([$classId, $postDate]);

                $delSess = $pdo->prepare('DELETE FROM attendance_sessions WHERE class_id = ? AND session_date = ?');
                $delSess->execute([$classId, $postDate]);

                $pdo->commit();
                audit_log('attendance.session_delete', 'Deleted attendance session ' . $postDate . ' (and its records) for class #' . $classId . '.', 'class', $classId);
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }

            $_SESSION['flash_success'] = 'Attendance session for ' . date('M j, Y', strtotime($postDate)) . ' deleted.';
            header('Location: ' . BASE_URL . '/instructor/attendance.php?class_id=' . $classId);
            exit;
        }
    } elseif ($action === 'save_attendance') {
        $postDate = trim((string) ($_POST['session_date'] ?? ''));

        if (!valid_iso_date($postDate)) {
            $error = 'Select a valid session date.';
        } elseif ($postDate > $todayDate) {
            $error = 'Cannot record student attendance for a future session date.';
        } else {
            // Verify the session exists in attendance_sessions
            $sChk = $pdo->prepare('SELECT id FROM attendance_sessions WHERE class_id = ? AND session_date = ? LIMIT 1');
            $sChk->execute([$classId, $postDate]);
            if (!$sChk->fetch()) {
                $error = 'Upload the attendance session date and time first.';
            } else {
                $eStmt = $pdo->prepare('SELECT student_id FROM enrollments WHERE class_id = ?');
                $eStmt->execute([$classId]);
                $enrolledIds = array_map('intval', $eStmt->fetchAll(PDO::FETCH_COLUMN));

                if (empty($enrolledIds)) {
                    $error = 'No students are enrolled in this class yet.';
                } else {
                    $postedStatus = $_POST['status'] ?? [];
                    if (!is_array($postedStatus)) {
                        $postedStatus = [];
                    }

                    $records = [];
                    foreach ($enrolledIds as $sid) {
                        $st = trim((string) ($postedStatus[$sid] ?? ''));
                        if ($st === '' || $st === 'unmarked') {
                            continue; // left unmarked so student can still scan the QR code before session ends
                        }
                        if (!isset($statuses[$st])) {
                            $error = 'Select a valid attendance status.';
                            break;
                        }
                        $records[$sid] = $st;
                    }

                    if ($error === '') {
                        $nowStamp = date('H:i:s');
                        $pdo->beginTransaction();
                        try {
                            // Automatically sets time_in to current timestamp when instructor records attendance
                            // (or preserves existing time_in if already recorded)
                            $upStmt = $pdo->prepare(
                                'INSERT INTO attendance (class_id, student_id, session_date, status, time_in)
                                 VALUES (?, ?, ?, ?, ?)
                                 ON DUPLICATE KEY UPDATE
                                   status  = VALUES(status),
                                   time_in = COALESCE(time_in, VALUES(time_in))'
                            );
                            foreach ($records as $sid => $st) {
                                $upStmt->execute([$classId, $sid, $postDate, $st, $nowStamp]);
                            }
                            $pdo->commit();
                        } catch (Throwable $e) {
                            $pdo->rollBack();
                            throw $e;
                        }

                        $tally = array_count_values($records);
                        audit_log(
                            'attendance.record',
                            'Recorded attendance for class #' . $classId . ' session ' . $postDate . ': '
                                . (int) ($tally['present'] ?? 0) . ' present, ' . (int) ($tally['late'] ?? 0) . ' late, '
                                . (int) ($tally['absent'] ?? 0) . ' absent, ' . (int) ($tally['excused'] ?? 0) . ' excused.',
                            'class',
                            $classId
                        );
                        $_SESSION['flash_success'] = 'Attendance recorded with timestamp for ' . date('M j, Y', strtotime($postDate)) . '. Recorded students no longer need to scan the QR code.';
                        header('Location: ' . BASE_URL . '/instructor/attendance.php?class_id=' . $classId . '&date=' . urlencode($postDate));
                        exit;
                    }
                }
            }
        }
    }
}

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

$sessions = [];
$activeSession = null;
$students = [];

if ($selectedClass) {
    // Auto-mark unmarked students as 'absent' for any uploaded session whose end_time has already passed
    sync_expired_attendance($pdo, $classId);

    // Fetch all uploaded attendance sessions for this class with status counts, qr_token, and wifi_ip
    $sessStmt = $pdo->prepare(
        'SELECT s.id, s.session_date, s.start_time, s.end_time, s.qr_token, s.wifi_ip,
                COALESCE(SUM(a.status = "present"), 0) AS present_count,
                COALESCE(SUM(a.status = "late"), 0)    AS late_count,
                COALESCE(SUM(a.status = "absent"), 0)  AS absent_count,
                COALESCE(SUM(a.status = "excused"), 0) AS excused_count,
                COUNT(a.id)                            AS total_marked
         FROM attendance_sessions s
         LEFT JOIN attendance a
                ON a.class_id = s.class_id
               AND a.session_date = s.session_date
         WHERE s.class_id = ?
         GROUP BY s.id, s.session_date, s.start_time, s.end_time, s.qr_token, s.wifi_ip
         ORDER BY s.session_date DESC'
    );
    $sessStmt->execute([$classId]);
    $sessions = $sessStmt->fetchAll();

    $reqDate = trim((string) ($_GET['date'] ?? ($_POST['session_date'] ?? '')));
    foreach ($sessions as $sess) {
        if ($sess['session_date'] === $reqDate) {
            $activeSession = $sess;
            break;
        }
    }
    if (!$activeSession && !empty($sessions)) {
        $activeSession = $sessions[0];
    }

    if ($activeSession) {
        // Automatically lock legacy sessions without a wifi_ip to the instructor's current Wi-Fi network
        if (empty($activeSession['wifi_ip'])) {
            $curWifiIp = client_network_ip();
            $pdo->prepare('UPDATE attendance_sessions SET wifi_ip = ? WHERE id = ?')
                ->execute([$curWifiIp, (int) $activeSession['id']]);
            $activeSession['wifi_ip'] = $curWifiIp;
        }

        $stStmt = $pdo->prepare(
            'SELECT u.id AS student_id, u.first_name, u.last_name, u.username, a.status, a.time_in
             FROM enrollments e
             JOIN users u ON u.id = e.student_id
             LEFT JOIN attendance a
                    ON a.class_id = e.class_id
                   AND a.student_id = u.id
                   AND a.session_date = ?
             WHERE e.class_id = ?
             ORDER BY u.last_name ASC, u.first_name ASC, u.id ASC'
        );
        $stStmt->execute([$activeSession['session_date'], $classId]);
        $students = $stStmt->fetchAll();
    }
}

$pageTitle = 'Attendance';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/instructor/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>Attendance</h1>
      <p>Upload attendance dates and times, display the session QR code for students to scan, or record attendance directly.</p>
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

<?php if ($success): ?>
  <div class="alert alert-success" role="status"><?= e($success) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if (empty($classes)): ?>
  <section class="records p-4">
    <p class="mb-3 text-secondary">You need to create a class before uploading attendance sessions.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/instructor/classes.php">Go to My classes</a>
  </section>
<?php else: ?>
  <div class="row g-4">
    <div class="col-lg-4">
      <section class="records mb-4" aria-labelledby="upload-session-heading">
        <div class="records-title" id="upload-session-heading">Upload attendance date &amp; time</div>
        <form method="post" class="p-3 p-md-4" novalidate>
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="upload_session">
          <input type="hidden" name="class_id" value="<?= $classId ?>">

          <div class="mb-3">
            <label for="session_date" class="form-label">Attendance date</label>
            <input id="session_date" name="session_date" type="date" class="form-control"
                   min="2000-01-01" max="2100-12-31"
                   value="<?= e($formDate) ?>" required>
          </div>

          <div class="row g-2 mb-3">
            <div class="col-6">
              <label for="start_time" class="form-label">Start time</label>
              <input id="start_time" name="start_time" type="time" class="form-control"
                     value="<?= e($formStart) ?>" required>
            </div>
            <div class="col-6">
              <label for="end_time" class="form-label">End time</label>
              <input id="end_time" name="end_time" type="time" class="form-control"
                     value="<?= e($formEnd) ?>" required>
            </div>
          </div>

          <div class="form-text mb-3">
            &bull; Generates a unique <strong>QR code</strong> for this session.<br>
            &bull; Students scan the QR code to time in (10+ mins past start time is marked <strong>Late</strong>).<br>
            &bull; Unmarked students are marked <strong>Absent</strong> once <strong>End time</strong> passes.
          </div>

          <button type="submit" class="btn btn-primary w-100">
            <i class="bi bi-qr-code me-1" aria-hidden="true"></i> Upload session &amp; generate QR
          </button>
        </form>
      </section>

      <section class="records" aria-labelledby="recorded-sessions-heading">
        <div class="records-title" id="recorded-sessions-heading">
          Uploaded sessions (<?= count($sessions) ?>)
        </div>
        <?php if (empty($sessions)): ?>
          <div class="p-3 p-md-4 text-secondary small">
            No attendance sessions uploaded for this class yet.
          </div>
        <?php else: ?>
          <?php foreach ($sessions as $sess):
            $d = $sess['session_date'];
            $active = $activeSession && ($d === $activeSession['session_date']);
            $url = BASE_URL . '/instructor/attendance.php?class_id=' . $classId . '&date=' . urlencode($d);

            if ($d > $todayDate || ($d === $todayDate && $nowTime < $sess['start_time'])) {
                $stateBadge = '<span class="badge text-bg-secondary">Upcoming</span>';
            } elseif ($d === $todayDate && $nowTime <= $sess['end_time']) {
                $stateBadge = '<span class="badge text-bg-success">Active now</span>';
            } else {
                $stateBadge = '<span class="cat-badge">Ended</span>';
            }
          ?>
            <div class="record-row record-row-link <?= $active ? 'record-row-active' : '' ?>">
              <div class="record-text">
                <div class="d-flex align-items-center gap-2 mb-1">
                  <?= $stateBadge ?>
                  <span class="text-secondary small">
                    <?= e(fmt_time($sess['start_time'])) ?> – <?= e(fmt_time($sess['end_time'])) ?>
                  </span>
                </div>
                <h2>
                  <a class="text-reset text-decoration-none" href="<?= e($url) ?>">
                    <?= e(date('F j, Y', strtotime($d))) ?>
                  </a>
                </h2>
                <p class="small text-secondary mt-1">
                  <span class="text-success"><?= (int) $sess['present_count'] ?> P</span> &middot;
                  <span class="text-warning-emphasis"><?= (int) $sess['late_count'] ?> L</span> &middot;
                  <span class="text-danger"><?= (int) $sess['absent_count'] ?> A</span> &middot;
                  <span class="text-secondary"><?= (int) $sess['excused_count'] ?> E</span>
                </p>
              </div>
              <a class="btn <?= $active ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm" href="<?= e($url) ?>">
                <?= $active ? 'Selected' : 'Open' ?>
              </a>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>
    </div>

    <div class="col-lg-8">
      <?php if (!$activeSession): ?>
        <section class="records p-4 text-secondary">
          Upload an attendance date and time on the left to generate a session QR code for <strong><?= e($selectedClass['name']) ?></strong>.
        </section>
      <?php else:
        $selDate    = $activeSession['session_date'];
        $lateCutoff = date('g:i A', strtotime('1970-01-01 ' . $activeSession['start_time']) + 600);
        $isFuture   = ($selDate > $todayDate);
        $qrFullUrl  = qr_origin() . BASE_URL . '/student/attendance.php?class_id=' . $classId . '&qr=' . urlencode($activeSession['qr_token']);
      ?>
        <section class="records mb-4" aria-labelledby="qr-heading">
          <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
              <i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>
              <span id="qr-heading">Session QR code — <?= e(date('F j, Y', strtotime($selDate))) ?></span>
            </div>
            <div class="d-flex flex-wrap gap-2">
              <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#qrModal">
                <i class="bi bi-arrows-fullscreen me-1" aria-hidden="true"></i> Enlarge QR
              </button>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="sync_wifi">
                <input type="hidden" name="class_id" value="<?= $classId ?>">
                <input type="hidden" name="session_date" value="<?= e($selDate) ?>">
                <button type="submit" class="btn btn-outline-secondary btn-sm" title="Lock this session to your current classroom Wi-Fi network">
                  <i class="bi bi-wifi me-1" aria-hidden="true"></i> Sync Wi-Fi
                </button>
              </form>
              <form method="post" class="d-inline">
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="regenerate_qr">
                <input type="hidden" name="class_id" value="<?= $classId ?>">
                <input type="hidden" name="session_date" value="<?= e($selDate) ?>">
                <button type="submit" class="btn btn-outline-secondary btn-sm" title="Generate a new QR code and invalidate the old one">
                  <i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i> New QR
                </button>
              </form>
            </div>
          </div>
          <div class="p-3 p-md-4 d-flex flex-wrap align-items-center gap-4">
            <div id="sessionQrBox"
                 class="p-2 bg-white border rounded text-center"
                 data-qr-url="<?= e($qrFullUrl) ?>"
                 data-class-name="<?= e($selectedClass['name']) ?>"
                 data-session-date="<?= e($selDate) ?>"
                 style="min-width: 156px; min-height: 156px; display: grid; place-items: center;">
              <span class="text-secondary small">Loading QR…</span>
            </div>
            <div class="flex-grow-1" style="min-width: 220px;">
              <div class="fw-semibold mb-1">
                <?= e($selectedClass['name']) ?> &middot; <?= e(fmt_time($activeSession['start_time'])) ?> – <?= e(fmt_time($activeSession['end_time'])) ?>
              </div>
              <p class="text-secondary small mb-2">
                Display or project this QR code in class. Only students connected to the <strong>classroom Wi-Fi</strong> can scan it to time in (shared screenshots from outside networks are blocked).
              </p>
              <div class="small text-secondary">
                &bull; Allowed Wi-Fi network: <strong><i class="bi bi-wifi me-1" aria-hidden="true"></i><?= e(format_wifi_scope($activeSession['wifi_ip'] ?? '')) ?></strong><br>
                &bull; Present window: <strong><?= e(fmt_time($activeSession['start_time'])) ?> – <?= e($lateCutoff) ?></strong><br>
                &bull; Late window (10+ mins): <strong><?= e($lateCutoff) ?> – <?= e(fmt_time($activeSession['end_time'])) ?></strong><br>
                &bull; Auto-marked <strong>Absent</strong> after: <strong><?= e(fmt_time($activeSession['end_time'])) ?></strong>
              </div>
            </div>
          </div>
        </section>

        <!-- Large Projector Modal for QR Code -->
        <div class="modal fade" id="qrModal" tabindex="-1" aria-labelledby="qrModalLabel" aria-hidden="true">
          <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
              <div class="modal-header">
                <h2 class="modal-title fs-5" id="qrModalLabel">
                  Scan to Time In — <?= e($selectedClass['name']) ?>
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
              </div>
              <div class="modal-body text-center py-4">
                <div class="fw-semibold mb-1"><?= e(date('l, F j, Y', strtotime($selDate))) ?></div>
                <div class="text-secondary small mb-3">
                  Schedule: <?= e(fmt_time($activeSession['start_time'])) ?> – <?= e(fmt_time($activeSession['end_time'])) ?>
                  (Late from <?= e($lateCutoff) ?>)
                </div>
                <div id="sessionQrLargeBox" class="d-inline-block p-3 bg-white border rounded"></div>
              </div>
            </div>
          </div>
        </div>

        <section class="records" aria-labelledby="sheet-heading">
          <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
              <span id="sheet-heading">Attendance sheet — <?= e(date('F j, Y', strtotime($selDate))) ?></span>
              <span class="text-secondary fw-normal ms-2">
                (<?= e(fmt_time($activeSession['start_time'])) ?> – <?= e(fmt_time($activeSession['end_time'])) ?>)
              </span>
            </div>
            <form method="post" onsubmit="return confirm('Delete this uploaded session and all its attendance records?');">
              <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="delete_session">
              <input type="hidden" name="class_id" value="<?= $classId ?>">
              <input type="hidden" name="session_date" value="<?= e($selDate) ?>">
              <button type="submit" class="btn btn-outline-danger btn-sm">Delete session</button>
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
              <input type="hidden" name="action" value="save_attendance">
              <input type="hidden" name="class_id" value="<?= $classId ?>">
              <input type="hidden" name="session_date" value="<?= e($selDate) ?>">

              <div class="px-3 py-2 border-bottom bg-light d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="small text-secondary">
                  <?php if ($isFuture): ?>
                    This session is scheduled for a future date. Students will be able to scan the QR code on <?= e(date('M j, Y', strtotime($selDate))) ?>.
                  <?php else: ?>
                    Recording a student's status here automatically saves a timestamp so the student no longer needs to scan the QR code.
                  <?php endif; ?>
                </span>
                <?php if (!$isFuture): ?>
                  <button type="button" class="btn btn-outline-secondary btn-sm" id="markAllPresent">
                    Mark all Present
                  </button>
                <?php endif; ?>
              </div>

              <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                  <thead class="table-light">
                    <tr>
                      <th scope="col" class="ps-3">Student</th>
                      <th scope="col">Username</th>
                      <th scope="col">Timestamp</th>
                      <th scope="col" class="pe-3 text-end">Status</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($students as $st):
                      $sid = (int) $st['student_id'];
                      $current = $_POST['status'][$sid] ?? ($st['status'] ?? 'unmarked');
                    ?>
                      <tr>
                        <td class="ps-3 fw-semibold"><?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?></td>
                        <td class="text-secondary small"><?= e($st['username']) ?></td>
                        <td class="text-secondary small"><?= e(fmt_time($st['time_in'] ?? null)) ?></td>
                        <td class="pe-3 text-end">
                          <div class="btn-group btn-group-sm" role="group" aria-label="Attendance status for <?= e(trim($st['first_name'] . ' ' . $st['last_name'])) ?>">
                            <?php if ($st['status'] === null): ?>
                              <input type="radio" class="btn-check att-radio"
                                     name="status[<?= $sid ?>]"
                                     id="att_<?= $sid ?>_unmarked"
                                     value="unmarked"
                                     <?= $current === 'unmarked' ? 'checked' : '' ?>
                                     <?= $isFuture ? 'disabled' : '' ?>>
                              <label class="btn btn-outline-secondary" for="att_<?= $sid ?>_unmarked" title="Leave unmarked until student scans QR or session ends">—</label>
                            <?php endif; ?>
                            <?php foreach ($statuses as $key => $label):
                              $inputId = 'att_' . $sid . '_' . $key;
                              $btnVariant = match ($key) {
                                  'present' => 'btn-outline-success',
                                  'late'    => 'btn-outline-warning',
                                  'absent'  => 'btn-outline-danger',
                                  'excused' => 'btn-outline-secondary',
                              };
                            ?>
                              <input type="radio" class="btn-check att-radio"
                                     name="status[<?= $sid ?>]"
                                     id="<?= e($inputId) ?>"
                                     value="<?= e($key) ?>"
                                     <?= $current === $key ? 'checked' : '' ?>
                                     <?= $isFuture ? 'disabled' : '' ?>>
                              <label class="btn <?= $btnVariant ?>" for="<?= e($inputId) ?>"><?= e($label) ?></label>
                            <?php endforeach; ?>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>

              <div class="p-3 bg-light border-top d-flex justify-content-between align-items-center">
                <span class="text-secondary small">
                  Unmarked students (—) can scan the QR code until <?= e(fmt_time($activeSession['end_time'])) ?>; after that they are marked Absent.
                </span>
                <button type="submit" class="btn btn-primary" <?= $isFuture ? 'disabled' : '' ?>>
                  <i class="bi bi-calendar-check me-1" aria-hidden="true"></i> Save attendance
                </button>
              </div>
            </form>
          <?php endif; ?>
        </section>
      <?php endif; ?>
    </div>
  </div>

  <script src="<?= QRCODE_JS ?>"></script>
  <script>
    const markAllBtn = document.getElementById('markAllPresent');
    if (markAllBtn) {
      markAllBtn.addEventListener('click', () => {
        document.querySelectorAll('.att-radio[value="present"]').forEach(r => { r.checked = true; });
      });
    }

    const qrBox = document.getElementById('sessionQrBox');
    const qrLargeBox = document.getElementById('sessionQrLargeBox');

    if (qrBox && typeof qrcode === 'function') {
      const qrUrl = qrBox.getAttribute('data-qr-url');
      const qr = qrcode(0, 'M');
      qr.addData(qrUrl);
      qr.make();

      qrBox.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
      const svgEl = qrBox.querySelector('svg');
      if (svgEl) {
        svgEl.style.width = '140px';
        svgEl.style.height = '140px';
      }

      if (qrLargeBox) {
        qrLargeBox.innerHTML = qr.createSvgTag({ cellSize: 8, margin: 3, scalable: true });
        const lgSvg = qrLargeBox.querySelector('svg');
        if (lgSvg) {
          lgSvg.style.width = '280px';
          lgSvg.style.height = '280px';
        }
      }
    }
  </script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
