<?php
// Usage: $pageTitle = 'Dashboard'; require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/ui.php';
require_login();

$role      = $_SESSION['role'] ?? 'student';
$cur       = basename($_SERVER['SCRIPT_NAME'] ?? '');
$initial   = strtoupper(substr(trim($_SESSION['name'] ?? ''), 0, 1)) ?: '?';
$roleLabel = match ($role) {
    'admin'      => 'Administrator',
    'instructor' => 'Instructor',
    default      => 'Student',
};

$roleNavs = [
    'admin' => [
        ['dashboard.php',     'bi-grid',              'Dashboard',     BASE_URL . '/admin/dashboard.php'],
        ['users.php',         'bi-people',            'Accounts',      BASE_URL . '/admin/users.php'],
        ['classes.php',       'bi-journal-bookmark',  'All classes',   BASE_URL . '/admin/classes.php'],
        ['records.php',       'bi-clipboard-data',    'Records',       BASE_URL . '/admin/records.php'],
        ['backup.php',        'bi-database-down',     'Backup',        BASE_URL . '/admin/backup.php'],
        ['audit.php',         'bi-shield-check',      'Audit logs',    BASE_URL . '/admin/audit.php'],
        ['notifications.php', 'bi-bell',              'Notifications', BASE_URL . '/notifications.php'],
        ['profile.php',       'bi-person-gear',       'Profile',       BASE_URL . '/profile.php'],
    ],
    'instructor' => [
        ['dashboard.php',     'bi-grid',              'Dashboard',      BASE_URL . '/instructor/dashboard.php'],
        ['classes.php',       'bi-journal-bookmark',  'My classes',     BASE_URL . '/instructor/classes.php'],
        ['materials.php',     'bi-folder2-open',      'Materials',      BASE_URL . '/instructor/materials.php'],
        ['scores.php',        'bi-pencil-square',     'Scores',         BASE_URL . '/instructor/scores.php'],
        ['attendance.php',    'bi-calendar-check',    'Attendance',     BASE_URL . '/instructor/attendance.php'],
        ['standing.php',      'bi-graph-up',          'Class standing', BASE_URL . '/instructor/standing.php'],
        ['notifications.php', 'bi-bell',              'Notifications',  BASE_URL . '/notifications.php'],
        ['profile.php',       'bi-person-gear',       'Profile',        BASE_URL . '/profile.php'],
    ],
    'student' => [
        ['dashboard.php',     'bi-grid',               'Dashboard',     BASE_URL . '/student/dashboard.php'],
        ['classes.php',       'bi-box-arrow-in-right', 'My classes',    BASE_URL . '/student/classes.php'],
        ['materials.php',     'bi-folder2-open',       'Materials',     BASE_URL . '/student/materials.php'],
        ['scores.php',        'bi-card-checklist',     'My scores',     BASE_URL . '/student/scores.php'],
        ['attendance.php',    'bi-calendar-check',     'My attendance', BASE_URL . '/student/attendance.php'],
        ['standing.php',      'bi-award',              'My standing',   BASE_URL . '/student/standing.php'],
        ['notifications.php', 'bi-bell',               'Notifications', BASE_URL . '/notifications.php'],
        ['profile.php',       'bi-person-gear',        'Profile',       BASE_URL . '/profile.php'],
    ],
];
$navItems = $roleNavs[$role] ?? $roleNavs['student'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($pageTitle ?? 'Portal') ?> | <?= APP_NAME ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="<?= FONTS_CSS ?>">
  <link rel="stylesheet" href="<?= BOOTSTRAP_CSS ?>" integrity="<?= BOOTSTRAP_CSS_SRI ?>" crossorigin="anonymous">
  <link rel="stylesheet" href="<?= ICONS_CSS ?>" integrity="<?= ICONS_CSS_SRI ?>" crossorigin="anonymous">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
</head>
<body class="has-sidebar">
<div class="app-shell">
  <aside class="app-side">
    <a class="side-brand" href="<?= e(role_home($role)) ?>">
      <span>
        <span class="side-name">MindTech Synergy</span>
        <span class="side-sub">Student Portal</span>
      </span>
    </a>
    <div class="side-user">
      <span class="side-avatar"><?= e($initial) ?></span>
      <span>
        <span class="side-uname"><?= e($_SESSION['name']) ?></span>
        <span class="side-urole"><?= e($roleLabel) ?></span>
      </span>
    </div>
    <nav class="side-nav" aria-label="<?= e($roleLabel) ?> menu">
      <?php foreach ($navItems as [$file, $icon, $label, $url]): ?>
        <a class="side-link <?= $cur === $file ? 'active' : '' ?>" href="<?= e($url) ?>">
          <i class="bi <?= e($icon) ?>" aria-hidden="true"></i> <?= e($label) ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <a class="side-link side-logout" href="<?= BASE_URL ?>/logout.php" data-bs-toggle="modal" data-bs-target="#logoutModal">
      <i class="bi bi-box-arrow-left" aria-hidden="true"></i> Log out
    </a>
  </aside>
  <div class="app-main">
    <div class="app-top">
      <span class="app-top-title"><?= e($pageTitle ?? 'Portal') ?></span>
      <div class="d-flex align-items-center gap-3">
        <?= render_notification_dropdown() ?>
        <span class="app-top-user"><?= e($_SESSION['name']) ?> <span class="side-avatar sm"><?= e($initial) ?></span></span>
      </div>
    </div>
    <main class="app-content">