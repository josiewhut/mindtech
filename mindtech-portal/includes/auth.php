<?php
require_once __DIR__ . '/../config/config.php';

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL !== '' ? BASE_URL : '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $isHttps,
    ]);
    session_start();
}

// Auto logout after inactivity
if (isset($_SESSION['user_id'], $_SESSION['last_activity'])
    && time() - $_SESSION['last_activity'] > SESSION_TIMEOUT) {
    logout_user();
    header('Location: ' . BASE_URL . '/login.php?timeout=1');
    exit;
}
if (isset($_SESSION['user_id'])) {
    $_SESSION['last_activity'] = time();
}

function e(?string $v): string {
    return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
}

function str_len(string $s): int {
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}

// Normalizes single-line text input: strips control characters, trims, and collapses internal whitespace.
function clean_text(?string $s): string {
    $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $s);
    $cleaned = preg_replace('/\s+/u', ' ', $cleaned ?? '');
    return trim($cleaned ?? '');
}

// Validates a person's first or last name (letters, spaces, periods, apostrophes, hyphens; 1..60 chars).
function valid_person_name(string $s, bool $allowEmpty = false): bool {
    if ($s === '') {
        return $allowEmpty;
    }
    if (str_len($s) > 60) {
        return false;
    }
    return (bool) preg_match('/^[\p{L}][\p{L}\s.\'-]*$/u', $s);
}

// Validates a username (3..60 chars; lowercase letters, numbers, dots, underscores, hyphens, or @).
function valid_username(string $u): bool {
    return (bool) preg_match('/^[a-z0-9][a-z0-9_.\-@]{1,58}[a-z0-9]$/', $u);
}

// Validates a non-negative decimal input with up to 2 decimal places (rejects scientific notation or negative signs).
function valid_decimal_input(string $v): bool {
    return (bool) preg_match('/^\d{1,4}(?:\.\d{1,2})?$/', $v);
}

// Validates a Y-m-d calendar date within reasonable academic bounds (2000-01-01 to 2100-12-31).
function valid_iso_date(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) {
        return false;
    }
    return $d >= '2000-01-01' && $d <= '2100-12-31';
}

function is_logged_in(): bool {
    return isset($_SESSION['user_id'], $_SESSION['role']);
}

function role_home(string $role): string {
    return match ($role) {
        'admin'      => BASE_URL . '/admin/dashboard.php',
        'instructor' => BASE_URL . '/instructor/dashboard.php',
        'student'    => BASE_URL . '/student/dashboard.php',
        default      => BASE_URL . '/login.php',
    };
}

function require_login(): void {
    if (!is_logged_in()) {
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }
}

// Call at the top of every protected page.
function require_role(string ...$roles): void {
    require_login();
    if (!in_array($_SESSION['role'], $roles, true)) {
        header('Location: ' . role_home($_SESSION['role'])); // send them to their own area
        exit;
    }
}

function logout_user(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $token): bool {
    return !empty($_SESSION['csrf']) && is_string($token) && hash_equals($_SESSION['csrf'], $token);
}

function fmt_time(?string $t): string {
    if ($t === null || $t === '') return '—';
    $ts = strtotime($t);
    return $ts !== false ? date('g:i A', $ts) : $t;
}

// Determines 'present' vs 'late' based on class start_time (10+ minutes after start_time is 'late').
function compute_time_in_status(string $startTime, string $nowTime): string {
    $startSec = strtotime('1970-01-01 ' . $startTime);
    $nowSec   = strtotime('1970-01-01 ' . $nowTime);
    return ($nowSec - $startSec) >= 600 ? 'late' : 'present';
}

// Automatically marks enrolled students without an attendance record as 'absent'
// once the session has ended (past dates that had a session, or today's date when current time > class end_time).
function sync_expired_attendance(PDO $pdo, int $classId, string $endTime, ?string $targetDate = null): void {
    $today   = date('Y-m-d');
    $nowTime = date('H:i:s');
    $endSec  = strtotime('1970-01-01 ' . $endTime);
    $nowSec  = strtotime('1970-01-01 ' . $nowTime);

    // 1. For any past session date that already has attendance records, mark missing enrolled students absent
    $pastStmt = $pdo->prepare(
        'INSERT IGNORE INTO attendance (class_id, student_id, session_date, status, time_in)
         SELECT e.class_id, e.student_id, s.session_date, "absent", NULL
         FROM enrollments e
         JOIN (SELECT DISTINCT session_date FROM attendance WHERE class_id = ? AND session_date < ?) s
         WHERE e.class_id = ? AND DATE(e.joined_at) <= s.session_date'
    );
    $pastStmt->execute([$classId, $today, $classId]);

    // 2. If today's session is being viewed/checked and has already ended, mark missing enrolled students absent
    if ($targetDate === $today && $nowSec > $endSec) {
        $insStmt = $pdo->prepare(
            'INSERT IGNORE INTO attendance (class_id, student_id, session_date, status, time_in)
             SELECT e.class_id, e.student_id, ?, "absent", NULL
             FROM enrollments e
             WHERE e.class_id = ? AND DATE(e.joined_at) <= ?'
        );
        $insStmt->execute([$today, $classId, $today]);
    }
}
