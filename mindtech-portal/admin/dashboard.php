<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');   // only the admin role can open this page
$pageTitle = 'Administrator dashboard';
require __DIR__ . '/../includes/header.php';

render_dashboard('Welcome, ' . $_SESSION['name'], 'Manage accounts and keep an eye on records across every class.', [
    ['bi-people', 'Accounts', 'Create and deactivate instructor and student accounts.', BASE_URL . '/admin/users.php'],
    ['bi-journal-bookmark', 'All classes', 'See every class and who teaches it.', BASE_URL . '/admin/classes.php'],
    ['bi-clipboard-data', 'Records', 'Monitor scores and attendance across classes.', BASE_URL . '/admin/records.php'],
    ['bi-database-down', 'Backup', 'Back up and restore academic records.', BASE_URL . '/admin/backup.php'],
    ['bi-shield-check', 'Audit logs', 'Review sign-ins and every change made across the portal.', BASE_URL . '/admin/audit.php'],
    ['bi-person-gear', 'Profile', 'Edit your name, username, and password.', BASE_URL . '/profile.php'],
]);

require __DIR__ . '/../includes/footer.php';
