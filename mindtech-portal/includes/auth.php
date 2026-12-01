<?php
require_once __DIR__ . '/../config/config.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; font-src 'self' https://cdn.jsdelivr.net https://fonts.gstatic.com data:; img-src 'self' data: blob:; media-src 'self' blob:; object-src 'self' blob:; frame-src 'self' blob:; frame-ancestors 'self'; base-uri 'self'; form-action 'self'");
    if ($isHttps) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

if (session_status() === PHP_SESSION_NONE) {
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

// Validates a 24-hour time string (HH:MM or HH:MM:SS).
function valid_time_hm(string $t): bool {
    return (bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $t);
}

// Standard self-service password recovery security questions.
function security_questions(): array {
    return [
        "What is your mother's maiden name?",
        "What was the name of your elementary school?",
        "What is the name of your first pet?",
        "What city were you born in?",
        "What is your favorite subject or course?",
    ];
}

// Normalizes a security answer for case-insensitive, whitespace-trimmed hashing & verification.
function normalize_security_answer(string $ans): string {
    $clean = clean_text($ans);
    return function_exists('mb_strtolower') ? mb_strtolower($clean, 'UTF-8') : strtolower($clean);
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
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !empty($_GET['qr'])) {
            $_SESSION['after_login_redirect'] = $_SERVER['REQUEST_URI'] ?? '';
        }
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

// Records an entry in the audit_logs table. Never throws (a logging failure must not break the request)
// and must never be given passwords, password hashes, or QR tokens.
// $actorId / $actorUsername / $actorRole default to the logged-in user; pass them explicitly for
// events without a session (failed logins, registrations).
function audit_log(
    string $action,
    string $details = '',
    ?string $entityType = null,
    ?int $entityId = null,
    ?int $actorId = null,
    ?string $actorUsername = null,
    ?string $actorRole = null
): void {
    global $pdo;
    if (!($pdo instanceof PDO)) {
        return;
    }
    try {
        if ($actorId === null && isset($_SESSION['user_id'])) {
            $actorId = (int) $_SESSION['user_id'];
        }
        if ($actorRole === null && $actorId !== null && isset($_SESSION['user_id']) && (int) $_SESSION['user_id'] === $actorId) {
            $actorRole = $_SESSION['role'] ?? null;
        }
        if ($actorId !== null && ($actorUsername === null || $actorRole === null)) {
            $q = $pdo->prepare('SELECT username, role FROM users WHERE id = ? LIMIT 1');
            $q->execute([$actorId]);
            $u = $q->fetch();
            if ($u) {
                $actorUsername ??= $u['username'];
                $actorRole     ??= $u['role'];
            }
        }
        $details = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $details) ?? '';
        if (function_exists('mb_substr')) {
            $details = mb_substr($details, 0, 500, 'UTF-8');
            if ($actorUsername !== null) {
                $actorUsername = mb_substr($actorUsername, 0, 120, 'UTF-8');
            }
        } else {
            $details = substr($details, 0, 500);
        }
        $ins = $pdo->prepare(
            'INSERT INTO audit_logs (actor_id, actor_username, actor_role, action, entity_type, entity_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $actorId,
            $actorUsername,
            $actorRole,
            substr($action, 0, 50),
            $entityType,
            $entityId,
            $details,
            substr(client_network_ip(), 0, 45) ?: null,
        ]);
    } catch (Throwable $e) {
        error_log('audit_log failed: ' . $e->getMessage());
    }
}

// Adds an in-portal notification for a user.
function add_notification(int $userId, string $title, string $message, ?string $link = null, string $type = 'info'): bool {
    global $pdo;
    if (!($pdo instanceof PDO) || $userId <= 0) {
        return false;
    }
    try {
        $title   = clean_text($title);
        $message = clean_text($message);
        if (function_exists('mb_substr')) {
            $title   = mb_substr($title, 0, 150, 'UTF-8');
            $message = mb_substr($message, 0, 500, 'UTF-8');
        } else {
            $title   = substr($title, 0, 150);
            $message = substr($message, 0, 500);
        }
        $stmt = $pdo->prepare(
            'INSERT INTO notifications (user_id, type, title, message, link, is_read)
             VALUES (?, ?, ?, ?, ?, 0)'
        );
        return $stmt->execute([$userId, substr($type, 0, 50), $title, $message, $link]);
    } catch (Throwable $e) {
        error_log('add_notification failed: ' . $e->getMessage());
        return false;
    }
}

// Returns the count of unread notifications for a user.
function unread_notification_count(int $userId): int {
    global $pdo;
    if (!($pdo instanceof PDO) || $userId <= 0) {
        return 0;
    }
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

// Returns the recent notifications for a user.
function recent_notifications(int $userId, int $limit = 6): array {
    global $pdo;
    if (!($pdo instanceof PDO) || $userId <= 0) {
        return [];
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT id, type, title, message, link, is_read, created_at
             FROM notifications
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT ?'
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $notifs = $stmt->fetchAll();

        // If the user has 0 notifications, seed a welcome notification based on their role
        if (empty($notifs) && empty($_SESSION['notif_seeded_' . $userId])) {
            $_SESSION['notif_seeded_' . $userId] = true;
            $role = $_SESSION['role'] ?? 'student';
            if ($role === 'student') {
                add_notification($userId, 'Welcome to MindTech Portal!', 'Join a class using the 8-character code from your instructor to start tracking your attendance and scores.', BASE_URL . '/student/classes.php', 'system');
            } elseif ($role === 'instructor') {
                add_notification($userId, 'Welcome, Instructor!', 'Create your classes, upload attendance sessions, and record student assessment scores.', BASE_URL . '/instructor/classes.php', 'system');
            } else {
                add_notification($userId, 'Welcome, Administrator!', 'Manage accounts, review system audit logs, and monitor class records across the portal.', BASE_URL . '/admin/audit.php', 'system');
            }
            $stmt->execute();
            $notifs = $stmt->fetchAll();
        }

        return $notifs;
    } catch (Throwable $e) {
        return [];
    }
}

// Returns a human-friendly relative time string (e.g., 'Just now', '5m ago', '2h ago', 'Yesterday', 'Nov 14').
function time_ago(?string $datetime): string {
    if (!$datetime) return '';
    $ts = strtotime($datetime);
    if ($ts === false) return $datetime;
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'Just now';
    }
    if ($diff < 3600) {
        $m = (int) floor($diff / 60);
        return $m . 'm ago';
    }
    if ($diff < 86400) {
        $h = (int) floor($diff / 3600);
        return $h . 'h ago';
    }
    if ($diff < 172800) {
        return 'Yesterday ' . date('g:i A', $ts);
    }
    if (date('Y') === date('Y', $ts)) {
        return date('M j, g:i A', $ts);
    }
    return date('M j, Y', $ts);
}

// Returns an icon name for notification types.
function notif_icon(string $type): string {
    return match ($type) {
        'score'      => 'bi-award',
        'assessment' => 'bi-file-earmark-text',
        'attendance' => 'bi-calendar-check',
        'class'      => 'bi-journal-bookmark',
        'security'   => 'bi-shield-lock',
        'system'     => 'bi-info-circle',
        'success'    => 'bi-check-circle',
        'warning'    => 'bi-exclamation-triangle',
        default      => 'bi-bell',
    };
}

// Returns a bootstrap color variant for notification types.
function notif_color(string $type): string {
    return match ($type) {
        'score', 'success'    => 'success',
        'attendance'          => 'primary',
        'assessment'          => 'info',
        'class'               => 'primary',
        'security', 'warning' => 'warning',
        'danger'              => 'danger',
        default               => 'secondary',
    };
}

// Returns the scheme + host (+ optional port) for QR code links.
// When accessed via localhost/127.0.0.1 on XAMPP, substitutes the machine's LAN IPv4 address
// so phone cameras on the same Wi-Fi/hotspot can open the scanned link directly.
function qr_origin(): string {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $isHttps ? 'https' : 'http';
    $rawHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $parts = explode(':', $rawHost, 2);
    $host = strtolower($parts[0]);
    $port = isset($parts[1]) ? ':' . $parts[1] : '';

    if ($host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]') {
        $ips = @gethostbynamel((string) @gethostname()) ?: [];
        foreach ($ips as $ip) {
            if ($ip !== '127.0.0.1' && !str_starts_with($ip, '192.168.56.') && !str_starts_with($ip, '169.254.')) {
                $host = $ip;
                break;
            }
        }
    }
    return $scheme . '://' . $host . $port;
}

// Returns the client's network IP address (resolving loopback on local XAMPP to the machine's Wi-Fi/LAN IPv4).
// Only trusts reverse-proxy headers (X-Forwarded-For / CF-Connecting-IP) when APP_TRUST_PROXY=true,
// preventing clients from spoofing X-Forwarded-For to bypass the classroom Wi-Fi check.
function client_network_ip(): string {
    $candidates = [];
    $headers = (getenv('APP_TRUST_PROXY') === 'true')
        ? ['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR']
        : ['REMOTE_ADDR'];
    foreach ($headers as $key) {
        if (!empty($_SERVER[$key])) {
            foreach (explode(',', (string) $_SERVER[$key]) as $part) {
                $ip = trim($part);
                if (stripos($ip, '::ffff:') === 0) {
                    $ip = substr($ip, 7);
                }
                if (filter_var($ip, FILTER_VALIDATE_IP)) {
                    $candidates[] = $ip;
                }
            }
        }
    }
    $ip = $candidates[0] ?? '127.0.0.1';
    if ($ip === '127.0.0.1' || $ip === '::1') {
        $lanIps = @gethostbynamel((string) @gethostname()) ?: [];
        foreach ($lanIps as $lanIp) {
            if ($lanIp !== '127.0.0.1' && !str_starts_with($lanIp, '192.168.56.') && !str_starts_with($lanIp, '169.254.')) {
                return $lanIp;
            }
        }
    }
    return $ip;
}

function is_private_ipv4(string $ip): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return false;
    }
    return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

// Verifies that the scanning student is on the same classroom Wi-Fi network as the instructor's session.
// - Online hosting (public IP): requires matching public IPv4 or matching IPv6 /64 router prefix.
// - Local XAMPP / intranet (private IPv4): requires matching /24 LAN subnet (e.g. 192.168.1.x).
function same_wifi_network(?string $sessionIp, string $clientIp): bool {
    $sessionIp = trim((string) $sessionIp);
    $clientIp  = trim($clientIp);
    if ($sessionIp === '') {
        return true;
    }
    if ($sessionIp === $clientIp) {
        return true;
    }
    if (is_private_ipv4($sessionIp) && is_private_ipv4($clientIp)) {
        $sParts = explode('.', $sessionIp);
        $cParts = explode('.', $clientIp);
        return isset($sParts[2], $cParts[2])
            && $sParts[0] === $cParts[0]
            && $sParts[1] === $cParts[1]
            && $sParts[2] === $cParts[2];
    }
    if (filter_var($sessionIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
        && filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $sBin = @inet_pton($sessionIp);
        $cBin = @inet_pton($clientIp);
        if ($sBin !== false && $cBin !== false) {
            return substr($sBin, 0, 8) === substr($cBin, 0, 8);
        }
    }
    return false;
}

function format_wifi_scope(?string $ip): string {
    $ip = trim((string) $ip);
    if ($ip === '') {
        return 'Any network';
    }
    if (is_private_ipv4($ip)) {
        $parts = explode('.', $ip);
        return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.* (Classroom Wi-Fi LAN)';
    }
    return $ip . ' (Classroom Wi-Fi)';
}

// Determines 'present' vs 'late' based on the uploaded session's start_time (10+ minutes after start_time is 'late').
function compute_time_in_status(string $startTime, string $nowTime): string {
    $startSec = strtotime('1970-01-01 ' . $startTime);
    $nowSec   = strtotime('1970-01-01 ' . $nowTime);
    return ($nowSec - $startSec) >= 600 ? 'late' : 'present';
}

// Automatically marks enrolled students without an attendance record as 'absent'
// for any uploaded attendance_sessions row whose end_time has already passed.
function sync_expired_attendance(PDO $pdo, int $classId): void {
    $today   = date('Y-m-d');
    $nowTime = date('H:i:s');

    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO attendance (class_id, student_id, session_date, status, time_in)
         SELECT e.class_id, e.student_id, s.session_date, "absent", NULL
         FROM enrollments e
         JOIN attendance_sessions s ON s.class_id = e.class_id
         WHERE e.class_id = ?
           AND (s.session_date < ? OR (s.session_date = ? AND s.end_time < ?))'
    );
    $stmt->execute([$classId, $today, $today, $nowTime]);
}