<?php
// Usage: $pageTitle = 'Dashboard'; require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ui.php';
require_login();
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
<body>
<nav class="navbar mt-nav">
  <div class="container">
    <a class="letterhead" href="<?= e(role_home($_SESSION['role'])) ?>">
      <span class="seal" aria-hidden="true">MT</span>
      <span>
        <span class="letterhead-name">MindTech Synergy</span>
        <span class="letterhead-sub">Student Portal</span>
      </span>
    </a>
    <div class="d-flex align-items-center gap-2 gap-sm-3">
      <a class="small text-reset text-decoration-none d-none d-sm-inline" href="<?= BASE_URL ?>/profile.php" title="Edit profile">
        <?= e($_SESSION['name']) ?>
      </a>
      <span class="role-tag"><?= e($_SESSION['role']) ?></span>
      <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/profile.php">Profile</a>
      <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/logout.php">Log out</a>
    </div>
  </div>
</nav>
<main class="container py-4 py-md-5">
