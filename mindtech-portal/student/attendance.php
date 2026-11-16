<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');   // only students can open this page
require_once __DIR__ . '/../config/database.php';

$studentId = (int) $_SESSION['user_id'];
$statuses = [
    'present' => ['Present', 'text-bg-success'],
    'late'    => ['Late',    'text-bg-warning'],
    'absent'  => ['Absent',  'text-bg-danger'],
    'excused' => ['Excused', 'text-bg-secondary'],
];

/**
 * Extracts a 32-character hex qr_token from either a raw token string or a scanned URL.
 */
function extract_qr_token(string $raw): string {
    $raw = trim($raw);
    if (preg_match('/^[a-f0-9]{32}$/i', $raw)) {
        return strtolower($raw);
    }
    if (preg_match('/[?&]qr=([a-f0-9]{32})\b/i', $raw, $m)) {
        return strtolower($m[1]);
    }
    return '';
}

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
$enrolledMap = [];
foreach ($classes as $c) {
    $enrolledMap[(int) $c['id']] = $c;
}

$today   = date('Y-m-d');
$nowTime = date('H:i:s');
$error   = '';

// Check if a QR code was scanned (via GET ?qr=... from phone camera or POST qr_payload from in-page scanner)
$scannedRaw = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'qr_time_in') {
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $scannedRaw = trim((string) ($_POST['qr_payload'] ?? ''));
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['qr'])) {
    $scannedRaw = trim((string) $_GET['qr']);
}

if ($scannedRaw !== '' && $error === '') {
    $qrToken = extract_qr_token($scannedRaw);
    if ($qrToken === '') {
        $_SESSION['flash_error'] = 'Invalid QR code. Scan the session QR code shown by your instructor.';
        header('Location: ' . BASE_URL . '/student/attendance.php');
        exit;
    }

    // Look up the attendance session matching this QR token
    $qrStmt = $pdo->prepare(
        'SELECT id, class_id, session_date, start_time, end_time, wifi_ip
         FROM attendance_sessions
         WHERE qr_token = ?
         LIMIT 1'
    );
    $qrStmt->execute([$qrToken]);
    $qrSession = $qrStmt->fetch();

    if (!$qrSession) {
        $_SESSION['flash_error'] = 'Unrecognized or expired attendance QR code.';
        header('Location: ' . BASE_URL . '/student/attendance.php');
        exit;
    }

    $targetClassId = (int) $qrSession['class_id'];
    if (!isset($enrolledMap[$targetClassId])) {
        $_SESSION['flash_error'] = 'You are not enrolled in the class for that QR code.';
        header('Location: ' . BASE_URL . '/student/attendance.php');
        exit;
    }

    $studentWifiIp = client_network_ip();
    $nowTime  = date('H:i:s');
    $sessDate = $qrSession['session_date'];
    $startSec = strtotime('1970-01-01 ' . $qrSession['start_time']);
    $endSec   = strtotime('1970-01-01 ' . $qrSession['end_time']);
    $nowSec   = strtotime('1970-01-01 ' . $nowTime);

    if (!same_wifi_network($qrSession['wifi_ip'] ?? '', $studentWifiIp)) {
        audit_log(
            'attendance.qr_rejected',
            'QR time-in rejected (not on classroom Wi-Fi): scanned from ' . $studentWifiIp . ', required ' . format_wifi_scope($qrSession['wifi_ip'] ?? '') . ' for class #' . $targetClassId . ' session ' . $sessDate . '.',
            'class',
            $targetClassId
        );
        $_SESSION['flash_error'] = 'QR time-in denied: You must be connected to the classroom Wi-Fi network to scan the attendance QR code.';
    } elseif ($sessDate > $today) {
        $_SESSION['flash_error'] = 'This QR code is for a future session (' . date('M j, Y', strtotime($sessDate)) . ').';
    } elseif ($sessDate < $today || $nowSec > $endSec) {
        sync_expired_attendance($pdo, $targetClassId);
        $_SESSION['flash_error'] = 'This attendance session ended at ' . fmt_time($qrSession['end_time']) . '. Unrecorded attendance has been marked as Absent.';
    } elseif ($nowSec < $startSec) {
        $_SESSION['flash_error'] = 'Today\'s session has not started yet. QR time-in opens at ' . fmt_time($qrSession['start_time']) . '.';
    } else {
        // Determine 'present' vs 'late' (10+ mins after start_time is marked as 'late')
        $computedStatus = compute_time_in_status($qrSession['start_time'], $nowTime);

        $ins = $pdo->prepare(
            'INSERT INTO attendance (class_id, student_id, session_date, status, time_in)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               status  = IF(time_in IS NULL, VALUES(status), status),
               time_in = COALESCE(time_in, VALUES(time_in))'
        );
        $ins->execute([$targetClassId, $studentId, $today, $computedStatus, $nowTime]);

        if ($ins->rowCount() > 0) {
            audit_log('attendance.qr_time_in', 'QR time-in for class #' . $targetClassId . ' session ' . $today . ' at ' . $nowTime . ' marked ' . $computedStatus . ' (from ' . $studentWifiIp . ').', 'class', $targetClassId);
            $statusLabel = $computedStatus === 'late' ? 'Late (10+ mins past start time)' : 'Present';
            add_notification(
                $studentId,
                'Attendance time-in: ' . ($enrolledMap[$targetClassId]['name'] ?? 'Class'),
                'Your attendance was recorded as ' . $statusLabel . ' at ' . fmt_time($nowTime) . '.',
                BASE_URL . '/student/attendance.php?class_id=' . $targetClassId,
                'attendance'
            );
            $_SESSION['flash_success'] = 'QR code scanned at ' . fmt_time($nowTime) . ' — marked as ' . $statusLabel . '.';
        } else {
            $_SESSION['flash_success'] = 'Your attendance for this session is already recorded.';
        }
    }

    header('Location: ' . BASE_URL . '/student/attendance.php?class_id=' . $targetClassId);
    exit;
}

// Determine selected class for viewing
$selectedClass = null;
$reqClassId = isset($_GET['class_id']) ? (int) $_GET['class_id'] : (int) ($_POST['class_id'] ?? 0);
if (isset($enrolledMap[$reqClassId])) {
    $selectedClass = $enrolledMap[$reqClassId];
} elseif (!empty($classes)) {
    $selectedClass = $classes[0];
}
$classId = $selectedClass ? (int) $selectedClass['id'] : 0;

$success = $_SESSION['flash_success'] ?? '';
$flashErr = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);
if ($flashErr !== '' && $error === '') {
    $error = $flashErr;
}

$sessions = [];
$counts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
$todaySession = null;
$nextUpcomingSession = null;

if ($selectedClass) {
    // Automatically mark as 'absent' for any uploaded session whose end_time has already passed
    sync_expired_attendance($pdo, $classId);

    // Fetch all uploaded sessions for this class alongside this student's attendance record
    $aStmt = $pdo->prepare(
        'SELECT s.session_date, s.start_time, s.end_time, s.qr_token, s.wifi_ip,
                a.status, a.time_in
         FROM attendance_sessions s
         LEFT JOIN attendance a
                ON a.class_id = s.class_id
               AND a.session_date = s.session_date
               AND a.student_id = ?
         WHERE s.class_id = ?
         ORDER BY s.session_date DESC'
    );
    $aStmt->execute([$studentId, $classId]);
    $sessions = $aStmt->fetchAll();

    foreach ($sessions as $s) {
        if ($s['status'] !== null && isset($counts[$s['status']])) {
            $counts[$s['status']]++;
        }
        if ($s['session_date'] === $today) {
            $todaySession = $s;
        } elseif ($s['session_date'] > $today) {
            $nextUpcomingSession = $s;
        }
    }
}

$totalSessions = count($sessions);
$pageTitle = 'My attendance';
require __DIR__ . '/../includes/header.php';
?>

<header class="page-head">
  <a class="back-link" href="<?= BASE_URL ?>/student/dashboard.php">
    <i class="bi bi-arrow-left" aria-hidden="true"></i> Back to dashboard
  </a>
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
    <div>
      <h1>My attendance</h1>
      <p>Scan your instructor's session QR code to time in and view your attendance history.</p>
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
    <p class="mb-3 text-secondary">You have not joined any classes yet. Join a class first to scan attendance QR codes and see your attendance records.</p>
    <a class="btn btn-primary" href="<?= BASE_URL ?>/student/classes.php">Join a class</a>
  </section>
<?php else: ?>
  <section class="records mb-4" aria-labelledby="timein-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span>
        <i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>
        <span id="timein-heading">QR code time-in — <?= e(date('l, F j, Y', strtotime($today))) ?></span>
      </span>
      <?php if ($todaySession):
        $lateCutoff = date('g:i A', strtotime('1970-01-01 ' . $todaySession['start_time']) + 600);
      ?>
        <span class="text-secondary small fw-normal">
          Uploaded schedule: <strong><?= e(fmt_time($todaySession['start_time'])) ?> – <?= e(fmt_time($todaySession['end_time'])) ?></strong>
          (Late from <?= e($lateCutoff) ?>)
        </span>
      <?php endif; ?>
    </div>
    <div class="p-3 p-md-4">
      <?php if (!$todaySession): ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
          <div>
            <div class="fw-semibold mb-1">No attendance session uploaded for today.</div>
            <div class="text-secondary small">
              <?php if ($nextUpcomingSession): ?>
                Next uploaded session: <strong><?= e(date('F j, Y', strtotime($nextUpcomingSession['session_date']))) ?></strong>
                (<?= e(fmt_time($nextUpcomingSession['start_time'])) ?> – <?= e(fmt_time($nextUpcomingSession['end_time'])) ?>).
              <?php else: ?>
                When your instructor uploads an attendance session and displays its QR code, you can scan it here to time in.
              <?php endif; ?>
            </div>
          </div>
          <span class="badge text-bg-secondary">No session today</span>
        </div>
      <?php elseif ($todaySession['status'] !== null):
        [$tLabel, $tBadge] = $statuses[$todaySession['status']] ?? [ucfirst($todaySession['status']), 'text-bg-secondary'];
      ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
          <div>
            <div class="fw-semibold mb-1">
              Attendance status: <span class="badge <?= e($tBadge) ?> ms-1"><?= e($tLabel) ?></span>
            </div>
            <div class="text-secondary small">
              <?php if (!empty($todaySession['time_in'])): ?>
                Timestamp: <strong><?= e(fmt_time($todaySession['time_in'])) ?></strong>
                &middot; Your attendance for today's session is already recorded (no need to scan the QR code).
              <?php else: ?>
                Session ended at <?= e(fmt_time($todaySession['end_time'])) ?> without a QR scan or instructor record — automatically marked as <strong><?= e($tLabel) ?></strong>.
              <?php endif; ?>
            </div>
          </div>
          <span class="btn btn-outline-secondary disabled">
            <i class="bi bi-check2-circle me-1" aria-hidden="true"></i> Attendance recorded
          </span>
        </div>
      <?php elseif ($nowTime < $todaySession['start_time']): ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
          <div>
            <div class="fw-semibold mb-1">Today's attendance session has not started yet.</div>
            <div class="text-secondary small">
              QR time-in opens at <strong><?= e(fmt_time($todaySession['start_time'])) ?></strong> and closes at <strong><?= e(fmt_time($todaySession['end_time'])) ?></strong>
              (marked <strong>Late</strong> starting at <?= e($lateCutoff) ?>).
            </div>
          </div>
          <span class="btn btn-outline-secondary disabled">
            <i class="bi bi-clock me-1" aria-hidden="true"></i> Opens at <?= e(fmt_time($todaySession['start_time'])) ?>
          </span>
        </div>
      <?php else:
        $studentQrUrl    = qr_origin() . BASE_URL . '/student/attendance.php?class_id=' . $classId . '&qr=' . urlencode($todaySession['qr_token']);
        $onClassroomWifi = same_wifi_network($todaySession['wifi_ip'] ?? '', client_network_ip());
      ?>
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-center gap-4">
          <div class="flex-grow-1">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              <span class="fw-semibold">Scan the session QR code to time in.</span>
              <?php if ($onClassroomWifi): ?>
                <span class="badge text-bg-success">
                  <i class="bi bi-wifi me-1" aria-hidden="true"></i> Classroom Wi-Fi verified
                </span>
              <?php else: ?>
                <span class="badge text-bg-danger">
                  <i class="bi bi-wifi-off me-1" aria-hidden="true"></i> Outside classroom Wi-Fi (Scan will be rejected)
                </span>
              <?php endif; ?>
            </div>
            <div class="text-secondary small mb-3">
              Scan before <strong><?= e($lateCutoff) ?></strong> to be marked <strong>Present</strong>.
              Scanning at or after <strong><?= e($lateCutoff) ?></strong> is marked <strong>Late</strong>.
              If you have no record when the session ends at <strong><?= e(fmt_time($todaySession['end_time'])) ?></strong>, you will be marked <strong>Absent</strong>.<br>
              <span class="text-secondary">
                <i class="bi bi-shield-check me-1" aria-hidden="true"></i>
                Requires connection to classroom Wi-Fi: <strong><?= e(format_wifi_scope($todaySession['wifi_ip'] ?? '')) ?></strong>.
              </span>
            </div>
            <div class="d-flex flex-wrap gap-2">
              <button type="button" class="btn btn-primary" id="startCameraScanBtn">
                <i class="bi bi-camera me-1" aria-hidden="true"></i> Scan with camera
              </button>
            </div>
          </div>

          <div class="text-center flex-shrink-0">
            <div id="studentQrBox"
                 class="p-2 bg-white border rounded shadow-sm mx-auto"
                 data-qr-url="<?= e($studentQrUrl) ?>"
                 style="width: 168px; height: 168px; display: grid; place-items: center;"
                 title="Scan this QR code with a camera while connected to classroom Wi-Fi">
              <span class="text-secondary small">Loading QR…</span>
            </div>
            <div class="small text-secondary mt-1">Session QR code</div>
          </div>
        </div>

        <div id="qrScannerWrap" class="mt-3 d-none">
          <div class="p-3 border rounded bg-light">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <span class="small fw-semibold">Point your camera at the session QR code</span>
              <button type="button" class="btn btn-outline-secondary btn-sm" id="stopCameraScanBtn">Close camera</button>
            </div>
            <div id="qrReader" style="max-width: 380px; margin: 0 auto;"></div>
          </div>
        </div>
        <div id="qrScanMessage" class="small text-danger mt-2 d-none" role="alert"></div>

        <form method="post" id="qrSubmitForm" class="d-none">
          <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="qr_time_in">
          <input type="hidden" name="class_id" value="<?= $classId ?>">
          <input type="hidden" name="qr_payload" id="qrPayloadInput" value="">
        </form>
      <?php endif; ?>
    </div>
  </section>

  <div class="stat-strip" aria-label="Attendance summary">
    <div class="stat-cell">
      <div class="stat-val text-success"><?= $counts['present'] ?></div>
      <div class="stat-lbl">Present</div>
    </div>
    <div class="stat-cell">
      <div class="stat-val text-warning-emphasis"><?= $counts['late'] ?></div>
      <div class="stat-lbl">Late</div>
    </div>
    <div class="stat-cell">
      <div class="stat-val text-danger"><?= $counts['absent'] ?></div>
      <div class="stat-lbl">Absent</div>
    </div>
    <div class="stat-cell">
      <div class="stat-val text-secondary"><?= $counts['excused'] ?></div>
      <div class="stat-lbl">Excused</div>
    </div>
  </div>

  <section class="records" aria-labelledby="att-heading">
    <div class="records-title d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span id="att-heading"><?= e($selectedClass['name']) ?> — Uploaded sessions (<?= $totalSessions ?>)</span>
      <span class="text-secondary small fw-normal">
        Instructor: <?= e(trim($selectedClass['inst_first'] . ' ' . $selectedClass['inst_last'])) ?>
      </span>
    </div>

    <?php if (empty($sessions)): ?>
      <div class="p-4 text-secondary">
        Your instructor has not uploaded any attendance sessions for this class yet.
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th scope="col" class="ps-3">Session date</th>
              <th scope="col">Scheduled time</th>
              <th scope="col">Time in</th>
              <th scope="col" class="pe-3 text-end">Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($sessions as $s):
              $ts = strtotime($s['session_date']);
              if ($s['status'] !== null) {
                  [$label, $badgeClass] = $statuses[$s['status']] ?? [ucfirst($s['status']), 'text-bg-secondary'];
              } elseif ($s['session_date'] === $today && $nowTime >= $s['start_time'] && $nowTime <= $s['end_time']) {
                  [$label, $badgeClass] = ['Open for QR scan', 'text-bg-primary'];
              } else {
                  [$label, $badgeClass] = ['Upcoming', 'text-bg-secondary'];
              }
            ?>
              <tr>
                <td class="ps-3">
                  <div class="fw-semibold"><?= e(date('F j, Y', $ts)) ?></div>
                  <div class="text-secondary small"><?= e(date('l', $ts)) ?></div>
                </td>
                <td class="text-secondary small">
                  <?= e(fmt_time($s['start_time'])) ?> – <?= e(fmt_time($s['end_time'])) ?>
                </td>
                <td class="text-secondary small"><?= e(fmt_time($s['time_in'])) ?></td>
                <td class="pe-3 text-end">
                  <span class="badge <?= e($badgeClass) ?>"><?= e($label) ?></span>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <?php if ($todaySession && $todaySession['status'] === null && $nowTime >= $todaySession['start_time'] && $nowTime <= $todaySession['end_time']): ?>
    <script src="<?= QRCODE_JS ?>"></script>
    <script src="<?= HTML5_QRCODE_JS ?>"></script>
    <script>
      const studentQrBox = document.getElementById('studentQrBox');
      const startBtn = document.getElementById('startCameraScanBtn');
      const stopBtn = document.getElementById('stopCameraScanBtn');
      const scannerWrap = document.getElementById('qrScannerWrap');
      const msgEl = document.getElementById('qrScanMessage');
      const formEl = document.getElementById('qrSubmitForm');
      const payloadInput = document.getElementById('qrPayloadInput');

      let html5Qr = null;
      let submitting = false;

      function showScanError(text) {
        if (!msgEl) return;
        msgEl.textContent = text;
        msgEl.classList.remove('d-none');
      }

      function submitDecodedQr(decodedText) {
        if (submitting || !formEl || !payloadInput) return;
        submitting = true;
        payloadInput.value = decodedText;
        formEl.submit();
      }

      // Render the session QR code directly inside #studentQrBox
      if (studentQrBox && typeof qrcode === 'function') {
        const qrUrl = studentQrBox.getAttribute('data-qr-url');
        const qr = qrcode(0, 'M');
        qr.addData(qrUrl);
        qr.make();

        studentQrBox.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
        const svgEl = studentQrBox.querySelector('svg');
        if (svgEl) {
          svgEl.style.width = '148px';
          svgEl.style.height = '148px';
        }
      }

      if (startBtn) {
        startBtn.addEventListener('click', () => {
          if (typeof Html5Qrcode === 'undefined') {
            showScanError('QR scanner library could not be loaded. Check your internet connection.');
            return;
          }
          msgEl.classList.add('d-none');
          scannerWrap.classList.remove('d-none');
          if (!html5Qr) {
            html5Qr = new Html5Qrcode('qrReader');
          }
          html5Qr.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 230, height: 230 } },
            (decodedText) => {
              html5Qr.stop().catch(() => {}).finally(() => {
                submitDecodedQr(decodedText);
              });
            },
            () => {}
          ).catch(() => {
            scannerWrap.classList.add('d-none');
            showScanError('Camera access was denied or unavailable. Allow camera permissions or scan the instructor\'s QR code with your phone camera while connected to the classroom Wi-Fi.');
          });
        });
      }

      if (stopBtn) {
        stopBtn.addEventListener('click', () => {
          if (html5Qr) {
            html5Qr.stop().catch(() => {}).finally(() => {
              scannerWrap.classList.add('d-none');
            });
          } else {
            scannerWrap.classList.add('d-none');
          }
        });
      }
    </script>
  <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>