<?php
// Default timezone (Asia/Manila for local batches; override with APP_TIMEZONE env var if needed).
date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Asia/Manila');

// URL path where the project lives (no trailing slash).
// Defaults to '/mindtech-portal' for XAMPP; set APP_BASE_URL='' when deployed at a domain root.
define('BASE_URL', rtrim(getenv('APP_BASE_URL') !== false ? getenv('APP_BASE_URL') : '/mindtech-portal', '/'));
define('APP_NAME', 'MindTech Student Portal');
define('SESSION_TIMEOUT', 1800); // 30 minutes of inactivity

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

// QR code generator and scanner libraries from the jsDelivr CDN (used for QR-based attendance time-in).
define('QRCODE_JS', 'https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js');
define('HTML5_QRCODE_JS', 'https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js');