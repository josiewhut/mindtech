<?php
require_once __DIR__ . '/config.php';

// Detect whether running locally on XAMPP or online (e.g. InfinityFree)
$isLocalhost = in_array($_SERVER['SERVER_NAME'] ?? ($_SERVER['HTTP_HOST'] ?? ''), ['localhost', '127.0.0.1'], true);

if ($isLocalhost) {
    // Local XAMPP MySQL defaults
    $dbHost = getenv('DB_HOST') ?: 'localhost';
    $dbPort = getenv('DB_PORT') ?: '3306';
    $dbName = getenv('DB_NAME') ?: 'mindtech_portal';
    $dbUser = getenv('DB_USER') ?: 'root';
    $dbPass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
} else {
    // InfinityFree Production MySQL credentials
    $dbHost = getenv('DB_HOST') ?: 'sql107.infinityfree.com';
    $dbPort = getenv('DB_PORT') ?: '3306';
    $dbName = getenv('DB_NAME') ?: 'if0_43483331_portal';
    $dbUser = getenv('DB_USER') ?: 'if0_43483331';
    $dbPass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : 'mindtechportal';
}

$dbOptions = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
    PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
];

function db_fail(Throwable $e): never {
    global $dbHost;
    error_log('[DB Error] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    if (defined('APP_DEBUG') && APP_DEBUG) {
        exit('Database error: ' . htmlspecialchars($e->getMessage()));
    }
    exit('Database error connecting to ' . htmlspecialchars($dbHost ?? 'database') . ': ' . htmlspecialchars($e->getMessage()));
}

// Runs database/schema.sql statement by statement (skips CREATE DATABASE / USE,
// because the database name comes from this file).
function run_schema(PDO $pdo): void {
    $sql = file_get_contents(__DIR__ . '/../database/schema.sql');
    $sql = preg_replace('/--.*$/m', '', $sql);             // strip comments
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (preg_match('/^(CREATE DATABASE|USE)\b/i', $stmt)) continue;
        $pdo->exec($stmt);
    }
}

try {
    $dsn = "mysql:host=$dbHost;port=$dbPort;dbname=$dbName;charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, $dbUser, $dbPass, $dbOptions);
    } catch (PDOException $e) {
        $code = (int) ($e->errorInfo[1] ?? $e->getCode());
        if ($code !== 1049 || !AUTO_INSTALL || !preg_match('/^[A-Za-z0-9_]+$/', $dbName) || !$isLocalhost) {
            throw $e;
        }
        // Database does not exist yet (local XAMPP only): create it, then connect to it
        $server = new PDO("mysql:host=$dbHost;port=$dbPort;charset=utf8mb4", $dbUser, $dbPass, $dbOptions);
        $server->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo = new PDO($dsn, $dbUser, $dbPass, $dbOptions);
    }

    // Create the tables and sample accounts if they are missing, or migrate existing schema
    if (AUTO_INSTALL) {
        if ($pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn() === false) {
            run_schema($pdo);
        } elseif (empty($_SESSION['schema_v11_synced'])) {
            // 1. Rename users.email -> users.username if upgrading from an earlier schema
            if ($pdo->query("SHOW COLUMNS FROM users LIKE 'username'")->fetchColumn() === false
                && $pdo->query("SHOW COLUMNS FROM users LIKE 'email'")->fetchColumn() !== false) {
                $pdo->exec("ALTER TABLE users CHANGE COLUMN email username VARCHAR(120) NOT NULL");
            }

            // 2. Ensure sample accounts use role-only display names and short usernames
            $pdo->exec("UPDATE IGNORE users SET username = 'admin',      first_name = 'Admin',      last_name = '' WHERE username IN ('admin@mindtech.test', 'admin')");
            $pdo->exec("UPDATE IGNORE users SET username = 'instructor', first_name = 'Instructor', last_name = '' WHERE username IN ('instructor@mindtech.test', 'instructor')");
            $pdo->exec("UPDATE IGNORE users SET username = 'student',    first_name = 'Student',    last_name = '' WHERE username IN ('student@mindtech.test', 'student')");

            // 3. Create attendance_sessions table if upgrading from an earlier schema
            if ($pdo->query("SHOW TABLES LIKE 'attendance_sessions'")->fetchColumn() === false) {
                $pdo->exec(
                    "CREATE TABLE attendance_sessions (
                       id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                       class_id     INT UNSIGNED NOT NULL,
                       session_date DATE NOT NULL,
                       start_time   TIME NOT NULL,
                       end_time     TIME NOT NULL,
                       qr_token     CHAR(32) NOT NULL,
                       wifi_ip      VARCHAR(45) DEFAULT NULL,
                       created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                       UNIQUE KEY uq_class_session (class_id, session_date),
                       UNIQUE KEY uq_session_qr (qr_token),
                       FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
                     ) ENGINE=InnoDB"
                );
            } else {
                if ($pdo->query("SHOW COLUMNS FROM attendance_sessions LIKE 'qr_token'")->fetchColumn() === false) {
                    $pdo->exec("ALTER TABLE attendance_sessions ADD COLUMN qr_token CHAR(32) NULL AFTER end_time");
                    $pdo->exec("UPDATE attendance_sessions SET qr_token = LOWER(MD5(CONCAT(id, '-', class_id, '-', session_date, '-', RAND()))) WHERE qr_token IS NULL OR qr_token = ''");
                    $pdo->exec("ALTER TABLE attendance_sessions MODIFY COLUMN qr_token CHAR(32) NOT NULL, ADD UNIQUE KEY uq_session_qr (qr_token)");
                }
                if ($pdo->query("SHOW COLUMNS FROM attendance_sessions LIKE 'wifi_ip'")->fetchColumn() === false) {
                    $pdo->exec("ALTER TABLE attendance_sessions ADD COLUMN wifi_ip VARCHAR(45) DEFAULT NULL AFTER qr_token");
                }
            }

            // Backfill any existing attendance dates into attendance_sessions
            $pdo->exec(
                "INSERT IGNORE INTO attendance_sessions (class_id, session_date, start_time, end_time, qr_token)
                 SELECT a.class_id, a.session_date, '08:00:00', '10:00:00',
                        LOWER(MD5(CONCAT(a.class_id, '-', a.session_date, '-', RAND())))
                 FROM (SELECT DISTINCT class_id, session_date FROM attendance) a"
            );

            // 4. Add time_in column to attendance if upgrading from an earlier schema
            if ($pdo->query("SHOW COLUMNS FROM attendance LIKE 'time_in'")->fetchColumn() === false) {
                $pdo->exec("ALTER TABLE attendance ADD COLUMN time_in TIME NULL DEFAULT NULL AFTER status");
            }

            // 5. Add unique constraint on (instructor_id, name) in classes if missing
            if ($pdo->query("SHOW INDEX FROM classes WHERE Key_name = 'uq_instructor_class_name'")->fetchColumn() === false) {
                $pdo->exec(
                    "UPDATE classes c1
                     JOIN classes c2
                       ON c1.instructor_id = c2.instructor_id
                      AND c1.name = c2.name
                      AND c1.id > c2.id
                     SET c1.name = CONCAT(LEFT(c1.name, 108), ' (', c1.class_code, ')')"
                );
                $pdo->exec("ALTER TABLE classes ADD UNIQUE KEY uq_instructor_class_name (instructor_id, name)");
            }

            // 6. Add unique constraint on (class_id, category, title) in assessments if missing
            if ($pdo->query("SHOW INDEX FROM assessments WHERE Key_name = 'uq_class_assessment'")->fetchColumn() === false) {
                $pdo->exec(
                    "UPDATE assessments a1
                     JOIN assessments a2
                       ON a1.class_id = a2.class_id
                      AND a1.category = a2.category
                      AND a1.title = a2.title
                      AND a1.id > a2.id
                     SET a1.title = CONCAT(LEFT(a1.title, 110), ' (#', a1.id, ')')"
                );
                $pdo->exec("ALTER TABLE assessments ADD UNIQUE KEY uq_class_assessment (class_id, category, title)");
            }

            // 7. Create the audit_logs table if upgrading from an earlier schema
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS audit_logs (
                   id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                   actor_id       INT UNSIGNED NULL,
                   actor_username VARCHAR(120) NULL,
                   actor_role     VARCHAR(20) NULL,
                   action         VARCHAR(50) NOT NULL,
                   entity_type    VARCHAR(40) NULL,
                   entity_id      INT UNSIGNED NULL,
                   details        VARCHAR(500) NOT NULL DEFAULT '',
                   ip_address     VARCHAR(45) NULL,
                   created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   KEY idx_audit_created (created_at),
                   KEY idx_audit_actor (actor_id),
                   KEY idx_audit_action (action)
                 ) ENGINE=InnoDB"
            );

            // 8. Create the notifications table if upgrading from an earlier schema
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS notifications (
                   id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                   user_id    INT UNSIGNED NOT NULL,
                   type       VARCHAR(50) NOT NULL DEFAULT 'system',
                   title      VARCHAR(150) NOT NULL,
                   message    VARCHAR(500) NOT NULL,
                   link       VARCHAR(255) NULL DEFAULT NULL,
                   is_read    TINYINT(1) NOT NULL DEFAULT 0,
                   created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   KEY idx_user_read (user_id, is_read),
                   KEY idx_user_created (user_id, created_at),
                   FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                 ) ENGINE=InnoDB"
            );

            // 9. Add self-service password recovery columns to users if upgrading from an earlier schema
            if ($pdo->query("SHOW COLUMNS FROM users LIKE 'security_question'")->fetchColumn() === false) {
                $pdo->exec("ALTER TABLE users ADD COLUMN security_question VARCHAR(160) NULL DEFAULT NULL AFTER password_hash");
            }
            if ($pdo->query("SHOW COLUMNS FROM users LIKE 'security_answer_hash'")->fetchColumn() === false) {
                $pdo->exec("ALTER TABLE users ADD COLUMN security_answer_hash VARCHAR(255) NULL DEFAULT NULL AFTER security_question");
            }

            // 10. Create the class_materials table if upgrading from an earlier schema
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS class_materials (
                   id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                   class_id      INT UNSIGNED NOT NULL,
                   instructor_id INT UNSIGNED NOT NULL,
                   title         VARCHAR(150) NOT NULL,
                   description   VARCHAR(500) NULL DEFAULT NULL,
                   original_name VARCHAR(255) NOT NULL,
                   stored_name   VARCHAR(100) NOT NULL,
                   mime_type     VARCHAR(120) NOT NULL,
                   file_size     INT UNSIGNED NOT NULL,
                   created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                   KEY idx_mat_class (class_id, created_at),
                   FOREIGN KEY (class_id)      REFERENCES classes(id) ON DELETE CASCADE,
                   FOREIGN KEY (instructor_id) REFERENCES users(id)   ON DELETE RESTRICT
                 ) ENGINE=InnoDB"
            );

            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['schema_v11_synced'] = true;
            }
        }
    }

    // Verify active account status & role integrity for any logged-in session
    if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id'])) {
        $chkStmt = $pdo->prepare('SELECT role, first_name, last_name, status FROM users WHERE id = ? LIMIT 1');
        $chkStmt->execute([(int) $_SESSION['user_id']]);
        $activeUser = $chkStmt->fetch();

        if (!$activeUser || $activeUser['status'] !== 'active') {
            if (function_exists('logout_user')) {
                logout_user();
            } else {
                $_SESSION = [];
                session_destroy();
            }
            header('Location: ' . BASE_URL . '/login.php');
            exit;
        }
        $_SESSION['role'] = $activeUser['role'];
        $_SESSION['name'] = trim($activeUser['first_name'] . ' ' . $activeUser['last_name']);
    }
} catch (Throwable $e) {
    db_fail($e);
}
