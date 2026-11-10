<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';
if (is_logged_in()) {
    audit_log('auth.logout', 'Signed out.');
}
logout_user();
header('Location: ' . BASE_URL . '/login.php?loggedout=1');
exit;
