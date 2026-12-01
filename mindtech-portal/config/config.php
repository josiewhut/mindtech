<?php
// Load local .env file if present in the project root
$envFile = __DIR__ . '/../.env';
if (file_exists($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('/^([A-Za-z0-9_]+)\s*=\s*(.*)$/', $line, $matches)) {
            $key = $matches[1];
            $val = trim($matches[2]);
            // Strip matching surrounding quotes if present
            if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false) {
                putenv("$key=$val");
                $_ENV[$key] = $val;
                $_SERVER[$key] = $val;
            }
        }
    }
}

// Environment mode ('development' or 'production')
$isLocalhost = in_array($_SERVER['SERVER_NAME'] ?? ($_SERVER['HTTP_HOST'] ?? ''), ['localhost', '127.0.0.1'], true);
$appEnv = getenv('APP_ENV') ?: ($isLocalhost ? 'development' : 'production');
define('APP_ENV', $appEnv);

// Debug toggle (suppresses detailed errors in production)
$appDebug = getenv('APP_DEBUG') !== false
    ? filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOLEAN)
    : ($appEnv === 'development');
define('APP_DEBUG', $appDebug);

if (APP_DEBUG) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}

// Session security defaults in php.ini
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
}

// Default timezone (Asia/Manila for local batches; override with APP_TIMEZONE env var if needed).
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Manila');

// URL path where the project lives (no trailing slash).
// Priority: 1) APP_BASE_URL env var/file, 2) auto-detected path relative to DOCUMENT_ROOT, 3) fallback based on host.
$defaultBase = $isLocalhost ? '/mindtech-portal' : '';
if (!empty($_SERVER['DOCUMENT_ROOT'])) {
    $docRoot = rtrim(str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']), '/');
    $projRoot = rtrim(str_replace('\\', '/', realpath(__DIR__ . '/..') ?: dirname(__DIR__)), '/');
    if ($docRoot !== '' && stripos($projRoot, $docRoot) === 0) {
        $defaultBase = rtrim(substr($projRoot, strlen($docRoot)), '/');
    }
}
define('BASE_URL', rtrim(getenv('APP_BASE_URL') !== false ? getenv('APP_BASE_URL') : $defaultBase, '/'));
define('APP_NAME', 'MindTech Student Portal');
define('SESSION_TIMEOUT', 1800); // 30 minutes of inactivity
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', (string) SESSION_TIMEOUT);
}

// When true, the app creates the database and tables from database/schema.sql on first run.
// Set APP_AUTO_INSTALL=0 (or change to false) in production once the database is provisioned.
define('AUTO_INSTALL', getenv('APP_AUTO_INSTALL') !== false
    ? filter_var(getenv('APP_AUTO_INSTALL'), FILTER_VALIDATE_BOOLEAN)
    : true);

// Bootstrap 5 and Bootstrap Icons from the jsDelivr CDN (pinned versions with integrity hashes).
// The browser needs internet access to load them.
define('BOOTSTRAP_CSS', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css');
define('BOOTSTRAP_CSS_SRI', 'sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH');
define('BOOTSTRAP_JS', 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js');
define('BOOTSTRAP_JS_SRI', 'sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz');
define('ICONS_CSS', 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css');
define('ICONS_CSS_SRI', 'sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+');

// Heading font (Source Serif 4) from Google Fonts. No integrity hash: Google serves different CSS per browser.
define('FONTS_CSS', 'https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700&family=Playfair+Display:wght@700&display=swap');

// QR code generator, scanner, and Chart.js libraries from the jsDelivr CDN.
define('QRCODE_JS', 'https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js');
define('HTML5_QRCODE_JS', 'https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js');
define('CHART_JS', 'https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js');
