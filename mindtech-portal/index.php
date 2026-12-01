<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/grades.php';

if (is_logged_in()) {
    header('Location: ' . role_home($_SESSION['role']));
    exit;
}

$loginUrl    = BASE_URL . '/login.php';
$registerUrl = BASE_URL . '/login.php?mode=register';
$today       = date('Y-m-d');
$nowTime     = date('H:i:s');

// Fetch live aggregate overview data directly from the database (no individual PII exposed)
$allClasses = $pdo->query(
    'SELECT c.id, c.name,
            (SELECT COUNT(*) FROM enrollments e WHERE e.class_id = c.id) AS student_count,
            (SELECT COUNT(*) FROM assessments a WHERE a.class_id = c.id) AS assessment_count
     FROM classes c
     ORDER BY student_count DESC, c.created_at DESC, c.id DESC'
)->fetchAll();

$totalClasses    = count($allClasses);
$enrolledCount   = (int) $pdo->query('SELECT COUNT(DISTINCT student_id) FROM enrollments')->fetchColumn();
$gradeSum        = 0.0;
$gradeCount      = 0;
$attTotal        = 0;
$attAttended     = 0;
$classSnapshots  = [];

foreach ($allClasses as $cls) {
    $cid = (int) $cls['id'];
    sync_expired_attendance($pdo, $cid);
    $standing = compute_class_standing($pdo, $cid);

    $clsGradeSum   = 0.0;
    $clsGradeCount = 0;
    foreach ($standing['students'] as $stRow) {
        if ($stRow['overall'] !== null) {
            $gradeSum      += (float) $stRow['overall'];
            $gradeCount++;
            $clsGradeSum   += (float) $stRow['overall'];
            $clsGradeCount++;
        }
        $attTotal    += (int) $stRow['att_total'];
        $attAttended += (int) $stRow['att_present'] + (int) $stRow['att_late'] + (int) $stRow['att_excused'];
    }

    if (count($classSnapshots) < 3) {
        $classSnapshots[] = [
            'name'             => $cls['name'],
            'student_count'    => (int) $cls['student_count'],
            'assessment_count' => (int) $cls['assessment_count'],
            'avg_grade'        => $clsGradeCount > 0 ? round($clsGradeSum / $clsGradeCount, 1) : null,
        ];
    }
}

$avgStanding = $gradeCount > 0 ? round($gradeSum / $gradeCount, 1) : null;
$attRate     = $attTotal > 0 ? round(($attAttended / $attTotal) * 100.0, 1) : null;

// Check today's scheduled attendance sessions
$todayStmt = $pdo->prepare(
    'SELECT s.start_time, s.end_time, c.name AS class_name
     FROM attendance_sessions s
     JOIN classes c ON c.id = s.class_id
     WHERE s.session_date = ?
     ORDER BY s.start_time ASC'
);
$todayStmt->execute([$today]);
$todaySessions = $todayStmt->fetchAll();

$openTodayCount     = 0;
$upcomingTodayCount = 0;
$openClassName      = '';
foreach ($todaySessions as $ts) {
    if ($nowTime >= $ts['start_time'] && $nowTime <= $ts['end_time']) {
        $openTodayCount++;
        if ($openClassName === '') {
            $openClassName = $ts['class_name'];
        }
    } elseif ($nowTime < $ts['start_time']) {
        $upcomingTodayCount++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e(APP_NAME) ?> — Academic Records &amp; Attendance System</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="<?= FONTS_CSS ?>">
  <link rel="stylesheet" href="<?= BOOTSTRAP_CSS ?>" integrity="<?= BOOTSTRAP_CSS_SRI ?>" crossorigin="anonymous">
  <link rel="stylesheet" href="<?= ICONS_CSS ?>" integrity="<?= ICONS_CSS_SRI ?>" crossorigin="anonymous">
  <style>
    :root {
      --navy: #1b2a4e;
      --navy2: #2c4177;
      --gold: #c9a227;
      --gold-soft: #fbf6e4;
      --bg: #f3f6fb;
      --surface: #ffffff;
      --line: #dde3ee;
      --muted: #5f6d82;
    }

    html { scroll-behavior: smooth; }

    body.landing {
      font-family: "Nunito", "Segoe UI", system-ui, -apple-system, sans-serif;
      color: var(--navy);
      background-color: var(--surface);
      margin: 0;
    }

    h1, h2, h3, .serif-heading {
      font-family: "Playfair Display", Georgia, "Times New Roman", serif;
      color: var(--navy);
    }

    /* ---------- Top Accent & Navbar ---------- */
    .top-accent {
      height: 4px;
      background: linear-gradient(90deg, var(--navy), var(--gold) 50%, var(--navy));
    }

    .land-nav {
      background: rgba(255, 255, 255, .96);
      backdrop-filter: blur(8px);
      border-bottom: 1px solid var(--line);
      padding: .8rem 0;
    }

    .brand-lockup {
      display: inline-flex;
      align-items: center;
      gap: .75rem;
      text-decoration: none;
      color: var(--navy);
    }

    .brand-shield {
      width: 38px;
      height: 43px;
      display: grid;
      place-items: center;
      background: var(--navy);
      color: var(--gold);
      font-weight: 700;
      font-size: .82rem;
      letter-spacing: .04em;
      clip-path: polygon(0 0, 100% 0, 100% 62%, 50% 100%, 0 62%);
      flex-shrink: 0;
    }

    .brand-title {
      font-weight: 700;
      font-size: .98rem;
      letter-spacing: .12em;
      text-transform: uppercase;
      line-height: 1.1;
      display: block;
    }

    .brand-sub {
      font-size: .64rem;
      font-weight: 700;
      letter-spacing: .14em;
      text-transform: uppercase;
      color: var(--gold);
      display: block;
      margin-top: .15rem;
    }

    .land-nav .nav-link {
      color: var(--muted);
      font-weight: 600;
      font-size: .9rem;
      padding: .4rem .85rem;
      border-radius: 8px;
      transition: color .15s ease, background .15s ease;
    }

    .land-nav .nav-link:hover {
      color: var(--navy);
      background: var(--bg);
    }

    /* ---------- Buttons ---------- */
    .btn-navy {
      background: linear-gradient(90deg, var(--navy), var(--navy2));
      border: 0;
      color: #fff;
      font-weight: 700;
      border-radius: 9px;
      padding: .62rem 1.25rem;
      box-shadow: 0 6px 14px rgba(27, 42, 78, .2);
      transition: filter .15s ease, transform .15s ease;
    }

    .btn-navy:hover, .btn-navy:focus {
      filter: brightness(1.09);
      color: #fff;
    }

    .btn-outline-navy {
      background: #fff;
      border: 1px solid var(--line);
      color: var(--navy);
      font-weight: 700;
      border-radius: 9px;
      padding: .62rem 1.25rem;
      transition: background .15s ease, border-color .15s ease;
    }

    .btn-outline-navy:hover, .btn-outline-navy:focus {
      background: var(--bg);
      border-color: #bcc8dc;
      color: var(--navy);
    }

    /* ---------- Hero Section ---------- */
    .hero-section {
      background-color: var(--bg);
      background-image:
        linear-gradient(rgba(27, 42, 78, .04) 1px, transparent 1px),
        linear-gradient(90deg, rgba(27, 42, 78, .04) 1px, transparent 1px);
      background-size: 34px 34px;
      border-bottom: 1px solid var(--line);
      padding: 4.5rem 0 4.75rem;
    }

    .hero-kicker {
      display: inline-flex;
      align-items: center;
      gap: .45rem;
      padding: .32rem .8rem;
      border-radius: 999px;
      background: var(--gold-soft);
      border: 1px solid rgba(201, 162, 39, .35);
      color: #8b6c10;
      font-size: .75rem;
      font-weight: 700;
      letter-spacing: .06em;
      text-transform: uppercase;
      margin-bottom: 1.25rem;
    }

    .hero-title {
      font-size: clamp(2.1rem, 4vw, 3.05rem);
      font-weight: 700;
      line-height: 1.16;
      margin-bottom: 1.15rem;
    }

    .hero-lead {
      font-size: 1.05rem;
      line-height: 1.65;
      color: var(--muted);
      max-width: 520px;
      margin-bottom: 1.85rem;
    }

    .hero-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 1.15rem;
      margin-top: 2rem;
      padding-top: 1.35rem;
      border-top: 1px solid rgba(27, 42, 78, .09);
      font-size: .84rem;
      color: var(--muted);
      font-weight: 600;
    }

    .hero-meta i {
      color: var(--gold);
      margin-right: .35rem;
    }

    /* ---------- Portal Preview Mockup Card ---------- */
    .preview-card {
      background: #fff;
      border: 1px solid var(--line);
      border-radius: 16px;
      overflow: hidden;
      box-shadow: 0 22px 48px rgba(27, 42, 78, .12), 0 4px 12px rgba(27, 42, 78, .05);
    }

    .preview-top {
      background: var(--navy);
      color: #fff;
      padding: .9rem 1.25rem;
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: .82rem;
    }

    .preview-dots {
      display: inline-flex;
      gap: .35rem;
    }

    .preview-dots span {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: rgba(255, 255, 255, .28);
    }

    .preview-body {
      padding: 1.35rem;
    }

    .preview-stat-row {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: .75rem;
      margin-bottom: 1.1rem;
    }

    .preview-stat {
      background: var(--bg);
      border: 1px solid var(--line);
      border-radius: 10px;
      padding: .75rem .8rem;
      text-align: center;
    }

    .preview-stat-val {
      font-size: 1.2rem;
      font-weight: 700;
      color: var(--navy);
      line-height: 1.2;
    }

    .preview-stat-lbl {
      font-size: .7rem;
      color: var(--muted);
      font-weight: 600;
      margin-top: .15rem;
    }

    .preview-course {
      border: 1px solid var(--line);
      border-radius: 10px;
      padding: .85rem 1rem;
      margin-bottom: .7rem;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: .75rem;
    }

    .preview-course:last-of-type {
      margin-bottom: 0;
    }

    .preview-qr-banner {
      margin-top: 1rem;
      padding: .75rem 1rem;
      border-radius: 10px;
      background: #edf7f2;
      border: 1px solid #cce8db;
      color: #14584b;
      font-size: .8rem;
      font-weight: 600;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: .5rem;
    }

    .preview-qr-banner.is-muted {
      background: var(--bg);
      border-color: var(--line);
      color: var(--muted);
    }

    /* ---------- Content Sections ---------- */
    .section-pad {
      padding: 4.5rem 0;
    }

    .section-soft {
      background: var(--bg);
      border-top: 1px solid var(--line);
      border-bottom: 1px solid var(--line);
    }

    .section-eyebrow {
      font-size: .74rem;
      font-weight: 700;
      letter-spacing: .14em;
      text-transform: uppercase;
      color: var(--gold);
      margin-bottom: .5rem;
    }

    .section-title {
      font-size: clamp(1.65rem, 2.8vw, 2.2rem);
      font-weight: 700;
      margin-bottom: .75rem;
    }

    .section-desc {
      color: var(--muted);
      font-size: .98rem;
      max-width: 600px;
      margin: 0 auto;
    }

    /* ---------- Feature & Role Cards ---------- */
    .info-card {
      height: 100%;
      background: #fff;
      border: 1px solid var(--line);
      border-radius: 14px;
      padding: 1.65rem;
      transition: transform .16s ease, box-shadow .16s ease, border-color .16s ease;
    }

    .info-card:hover {
      transform: translateY(-2px);
      border-color: #c2cfe4;
      box-shadow: 0 12px 26px rgba(27, 42, 78, .07);
    }

    .icon-box {
      width: 44px;
      height: 44px;
      border-radius: 11px;
      display: inline-grid;
      place-items: center;
      background: var(--bg);
      color: var(--navy);
      font-size: 1.25rem;
      margin-bottom: 1rem;
      border: 1px solid var(--line);
    }

    .icon-box-gold {
      background: var(--gold-soft);
      color: #937212;
      border-color: rgba(201, 162, 39, .3);
    }

    .info-card h3 {
      font-family: "Nunito", "Segoe UI", system-ui, sans-serif;
      font-size: 1.08rem;
      font-weight: 700;
      margin-bottom: .5rem;
    }

    .info-card p {
      color: var(--muted);
      font-size: .9rem;
      line-height: 1.6;
      margin-bottom: 0;
    }

    .role-list {
      list-style: none;
      padding: 0;
      margin: 1rem 0 0;
    }

    .role-list li {
      position: relative;
      padding-left: 1.35rem;
      font-size: .88rem;
      color: var(--muted);
      margin-bottom: .5rem;
      line-height: 1.5;
    }

    .role-list li:last-child {
      margin-bottom: 0;
    }

    .role-list li i {
      position: absolute;
      left: 0;
      top: .18rem;
      color: var(--gold);
      font-size: .82rem;
    }

    /* ---------- How It Works Steps ---------- */
    .step-badge {
      width: 38px;
      height: 38px;
      border-radius: 50%;
      display: inline-grid;
      place-items: center;
      background: var(--navy);
      color: var(--gold);
      font-weight: 700;
      font-size: .95rem;
      margin-bottom: 1rem;
      box-shadow: 0 0 0 4px var(--bg);
    }

    /* ---------- Final CTA ---------- */
    .cta-box {
      background: linear-gradient(135deg, var(--navy) 0%, var(--navy2) 100%);
      color: #fff;
      border-radius: 18px;
      padding: 3rem 2rem;
      position: relative;
      overflow: hidden;
      box-shadow: 0 18px 36px rgba(27, 42, 78, .18);
    }

    .cta-box::before {
      content: "";
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      height: 4px;
      background: linear-gradient(90deg, var(--gold), #f3d778, var(--gold));
    }

    .cta-box h2 {
      color: #fff;
      margin-bottom: .65rem;
    }

    .cta-box p {
      color: rgba(255, 255, 255, .82);
      max-width: 540px;
      margin: 0 auto 1.65rem;
    }

    .btn-gold {
      background: var(--gold);
      border: 0;
      color: var(--navy);
      font-weight: 700;
      border-radius: 9px;
      padding: .65rem 1.35rem;
    }

    .btn-gold:hover, .btn-gold:focus {
      background: #d8b133;
      color: var(--navy);
    }

    .btn-outline-light-soft {
      background: transparent;
      border: 1px solid rgba(255, 255, 255, .35);
      color: #fff;
      font-weight: 700;
      border-radius: 9px;
      padding: .65rem 1.35rem;
    }

    .btn-outline-light-soft:hover, .btn-outline-light-soft:focus {
      background: rgba(255, 255, 255, .12);
      color: #fff;
    }

    /* ---------- Footer ---------- */
    .land-footer {
      border-top: 1px solid var(--line);
      background: #fff;
      padding: 2rem 0;
      font-size: .84rem;
      color: var(--muted);
    }

    .land-footer a {
      color: var(--muted);
      text-decoration: none;
      font-weight: 600;
    }

    .land-footer a:hover {
      color: var(--navy);
    }

    @media (max-width: 991.98px) {
      .hero-section { padding: 3.25rem 0 3.5rem; }
      .section-pad { padding: 3.25rem 0; }
    }
  </style>
</head>
<body class="landing">

<div class="top-accent"></div>

<nav class="navbar navbar-expand-lg land-nav sticky-top" aria-label="Primary navigation">
  <div class="container">
    <a class="brand-lockup" href="<?= BASE_URL !== '' ? e(BASE_URL) . '/' : '/' ?>">
      <span class="brand-shield" aria-hidden="true">MT</span>
      <span>
        <span class="brand-title">MindTech Synergy</span>
        <span class="brand-sub">Student Portal</span>
      </span>
    </a>

    <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#landingNav"
            aria-controls="landingNav" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>

    <div class="collapse navbar-collapse" id="landingNav">
      <ul class="navbar-nav mx-auto mb-2 mb-lg-0 gap-lg-1">
        <li class="nav-item"><a class="nav-link" href="#features">Features</a></li>
        <li class="nav-item"><a class="nav-link" href="#roles">Roles</a></li>
        <li class="nav-item"><a class="nav-link" href="#how-it-works">How It Works</a></li>
      </ul>
      <div class="d-flex flex-column flex-sm-row gap-2">
        <a class="btn btn-outline-navy btn-sm px-3 py-2" href="<?= e($loginUrl) ?>">Log in</a>
        <a class="btn btn-navy btn-sm px-3 py-2" href="<?= e($registerUrl) ?>">Create account</a>
      </div>
    </div>
  </div>
</nav>

<header class="hero-section">
  <div class="container">
    <div class="row align-items-center g-5">
      <div class="col-lg-6">
        <span class="hero-kicker">
          <i class="bi bi-mortarboard-fill" aria-hidden="true"></i>
          Academic Records &amp; Attendance System
        </span>
        <h1 class="hero-title">Academic records, attendance, and class standing in one place.</h1>
        <p class="hero-lead">
          MindTech Synergy connects instructors, students, and administrators in a clean web portal—from classroom QR attendance and weighted grade computation to instant enrollment and audit-ready records.
        </p>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-navy px-4 py-2" href="<?= e($loginUrl) ?>">
            <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i> Sign in to portal
          </a>
          <a class="btn btn-outline-navy px-4 py-2" href="<?= e($registerUrl) ?>">
            <i class="bi bi-person-plus me-1" aria-hidden="true"></i> Register as student
          </a>
        </div>
        <div class="hero-meta">
          <span><i class="bi bi-qr-code-scan" aria-hidden="true"></i> Classroom QR Time-in</span>
          <span><i class="bi bi-calculator" aria-hidden="true"></i> Weighted Standing</span>
          <span><i class="bi bi-shield-check" aria-hidden="true"></i> Role-Based Access</span>
        </div>
      </div>

      <div class="col-lg-6">
        <div class="preview-card" aria-label="Live academic overview">
          <div class="preview-top">
            <span class="fw-semibold">
              <i class="bi bi-journal-bookmark-fill text-warning me-1" aria-hidden="true"></i>
              Live Academic Overview
            </span>
            <span class="badge bg-white bg-opacity-25 text-white fw-semibold" style="font-size:.7rem;">
              <?= $enrolledCount ?> <?= $enrolledCount === 1 ? 'Student' : 'Students' ?>
            </span>
          </div>
          <div class="preview-body">
            <div class="preview-stat-row">
              <div class="preview-stat">
                <div class="preview-stat-val"><?= $totalClasses ?></div>
                <div class="preview-stat-lbl"><?= $totalClasses === 1 ? 'Active Class' : 'Active Classes' ?></div>
              </div>
              <div class="preview-stat">
                <div class="preview-stat-val <?= $avgStanding !== null ? ($avgStanding >= 75 ? 'text-success' : 'text-danger') : 'text-secondary' ?>">
                  <?= $avgStanding !== null ? e(fmt_grade($avgStanding, 1)) . '%' : '—' ?>
                </div>
                <div class="preview-stat-lbl">Avg. Standing</div>
              </div>
              <div class="preview-stat">
                <div class="preview-stat-val <?= $attRate !== null ? ($attRate >= 75 ? 'text-success' : 'text-danger') : 'text-secondary' ?>">
                  <?= $attRate !== null ? e(fmt_grade($attRate, 1)) . '%' : '—' ?>
                </div>
                <div class="preview-stat-lbl">Attendance Rate</div>
              </div>
            </div>

            <?php if (empty($classSnapshots)): ?>
              <div class="preview-course">
                <div>
                  <div class="fw-bold small text-secondary">No classes created yet</div>
                  <div class="text-secondary" style="font-size: .76rem;">Sign in as an instructor to create a class and invite students.</div>
                </div>
                <span class="badge text-bg-light text-secondary rounded-pill px-3 py-2">Ready</span>
              </div>
            <?php else: ?>
              <?php foreach ($classSnapshots as $snap): ?>
                <div class="preview-course">
                  <div>
                    <div class="fw-bold small"><?= e($snap['name']) ?></div>
                    <div class="text-secondary" style="font-size: .76rem;">
                      <?= $snap['student_count'] ?> <?= $snap['student_count'] === 1 ? 'student' : 'students' ?> enrolled
                      &middot; <?= $snap['assessment_count'] ?> <?= $snap['assessment_count'] === 1 ? 'assessment' : 'assessments' ?>
                    </div>
                  </div>
                  <?php if ($snap['avg_grade'] === null): ?>
                    <span class="badge text-bg-secondary rounded-pill px-3 py-2">No grades yet</span>
                  <?php elseif ($snap['avg_grade'] >= 75): ?>
                    <span class="badge text-bg-success rounded-pill px-3 py-2"><?= e(fmt_grade($snap['avg_grade'], 1)) ?>% &middot; Passing</span>
                  <?php else: ?>
                    <span class="badge text-bg-warning rounded-pill px-3 py-2"><?= e(fmt_grade($snap['avg_grade'], 1)) ?>% &middot; Needs improvement</span>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($openTodayCount > 0): ?>
              <div class="preview-qr-banner">
                <span>
                  <i class="bi bi-wifi me-1" aria-hidden="true"></i>
                  <?= $openTodayCount === 1
                      ? 'Today&rsquo;s Session (' . e($openClassName) . ') &mdash; QR Time-in Open'
                      : $openTodayCount . ' Sessions Open for QR Time-in Today' ?>
                </span>
                <span class="badge bg-success">Open</span>
              </div>
            <?php elseif ($upcomingTodayCount > 0): ?>
              <div class="preview-qr-banner is-muted">
                <span>
                  <i class="bi bi-clock me-1" aria-hidden="true"></i>
                  <?= $upcomingTodayCount ?> <?= $upcomingTodayCount === 1 ? 'session' : 'sessions' ?> scheduled later today
                </span>
                <span class="badge text-bg-secondary">Upcoming</span>
              </div>
            <?php elseif (!empty($todaySessions)): ?>
              <div class="preview-qr-banner is-muted">
                <span>
                  <i class="bi bi-calendar-check me-1" aria-hidden="true"></i>
                  <?= count($todaySessions) ?> <?= count($todaySessions) === 1 ? 'session' : 'sessions' ?> completed today
                </span>
                <span class="badge text-bg-secondary">Ended</span>
              </div>
            <?php else: ?>
              <div class="preview-qr-banner is-muted">
                <span>
                  <i class="bi bi-calendar-event me-1" aria-hidden="true"></i>
                  No attendance sessions scheduled for today
                </span>
                <span class="badge text-bg-secondary">None today</span>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </div>
</header>

<section id="features" class="section-pad">
  <div class="container">
    <div class="text-center mb-5">
      <div class="section-eyebrow">Core Capabilities</div>
      <h2 class="section-title">Everything needed for daily academic tracking</h2>
      <p class="section-desc">
        Built specifically for classrooms and training cohorts so instructors spend less time on spreadsheets and students always know where they stand.
      </p>
    </div>

    <div class="row g-4">
      <div class="col-md-6">
        <div class="info-card">
          <div class="icon-box icon-box-gold">
            <i class="bi bi-qr-code-scan" aria-hidden="true"></i>
          </div>
          <h3>QR Code &amp; Classroom Wi-Fi Attendance</h3>
          <p>
            Instructors schedule attendance sessions and display a unique QR code locked to the classroom Wi-Fi network. Students scan with their phone camera to record Present or Late timestamps automatically.
          </p>
        </div>
      </div>

      <div class="col-md-6">
        <div class="info-card">
          <div class="icon-box">
            <i class="bi bi-bar-chart-line" aria-hidden="true"></i>
          </div>
          <h3>Automatic Weighted Grade Computation</h3>
          <p>
            Configure category weights for Activities, Laboratories, Quizzes, and Exams per class. As scores are encoded, overall grades and passing standings recalculate in real time.
          </p>
        </div>
      </div>

      <div class="col-md-6">
        <div class="info-card">
          <div class="icon-box">
            <i class="bi bi-key" aria-hidden="true"></i>
          </div>
          <h3>Instant Class Code Enrollment</h3>
          <p>
            Every class gets a unique 8-character class code. Students join in seconds from their dashboard, while instructors and admins can search and sort rosters effortlessly.
          </p>
        </div>
      </div>

      <div class="col-md-6">
        <div class="info-card">
          <div class="icon-box icon-box-gold">
            <i class="bi bi-bell" aria-hidden="true"></i>
          </div>
          <h3>Notifications, Audit Logs &amp; Backups</h3>
          <p>
            In-portal notifications alert students when assessments, scores, or sessions are posted. Administrators get a full security audit trail and one-click SQL backup and restore tools.
          </p>
        </div>
      </div>
    </div>
  </div>
</section>

<section id="roles" class="section-pad section-soft">
  <div class="container">
    <div class="text-center mb-5">
      <div class="section-eyebrow">Role-Based Workspaces</div>
      <h2 class="section-title">Tailored for every member of your school</h2>
      <p class="section-desc">
        Each user logs into a focused workspace with only the tools and records appropriate for their role.
      </p>
    </div>

    <div class="row g-4">
      <div class="col-lg-4">
        <div class="info-card">
          <div class="icon-box">
            <i class="bi bi-person-badge" aria-hidden="true"></i>
          </div>
          <h3>Students</h3>
          <p>Stay on top of classes, attendance, and grades from any device.</p>
          <ul class="role-list">
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Self-register and join classes with a class code</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Scan session QR codes for instant time-in</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>View personal scores and category breakdowns</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Receive alerts for new grades and sessions</li>
          </ul>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="info-card">
          <div class="icon-box icon-box-gold">
            <i class="bi bi-easel2" aria-hidden="true"></i>
          </div>
          <h3>Instructors</h3>
          <p>Manage classes, encode assessments, and track attendance in minutes.</p>
          <ul class="role-list">
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Create classes and share 8-character join codes</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Post assessments and encode scores with live search</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Upload attendance sessions with QR &amp; Wi-Fi lock</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Customize category weights and sort standings</li>
          </ul>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="info-card">
          <div class="icon-box">
            <i class="bi bi-shield-lock" aria-hidden="true"></i>
          </div>
          <h3>Administrators</h3>
          <p>Maintain full oversight, data integrity, and account security.</p>
          <ul class="role-list">
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Create accounts, reset passwords, and manage status</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Monitor classes, scores, attendance, and standings</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Inspect filterable audit logs with CSV export</li>
            <li><i class="bi bi-check-circle-fill" aria-hidden="true"></i>Download and restore academic SQL backups</li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</section>

<section id="how-it-works" class="section-pad">
  <div class="container">
    <div class="text-center mb-5">
      <div class="section-eyebrow">Simple Workflow</div>
      <h2 class="section-title">Get started in three steps</h2>
      <p class="section-desc">
        No complicated onboarding—students and faculty can be up and running in under a minute.
      </p>
    </div>

    <div class="row g-4 text-center">
      <div class="col-md-4">
        <div class="p-3">
          <div class="step-badge">1</div>
          <h3 class="fs-5 fw-bold" style="font-family: 'Nunito', sans-serif;">Create or Sign In</h3>
          <p class="text-secondary small mb-0">
            Students create an account directly from the registration page; instructors and admins sign in with their portal credentials.
          </p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="p-3">
          <div class="step-badge">2</div>
          <h3 class="fs-5 fw-bold" style="font-family: 'Nunito', sans-serif;">Join with a Class Code</h3>
          <p class="text-secondary small mb-0">
            Enter the 8-character class code provided by your instructor to enroll immediately into the course roster.
          </p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="p-3">
          <div class="step-badge">3</div>
          <h3 class="fs-5 fw-bold" style="font-family: 'Nunito', sans-serif;">Track Everything Live</h3>
          <p class="text-secondary small mb-0">
            Scan QR codes to log classroom attendance and check your real-time assessment scores and computed class standing anytime.
          </p>
        </div>
      </div>
    </div>

    <div class="cta-box text-center mt-5">
      <h2 class="section-title">Ready to access your academic records?</h2>
      <p>
        Sign in to your MindTech Synergy dashboard or register a new student account to join your classes today.
      </p>
      <div class="d-flex flex-wrap justify-content-center gap-2">
        <a class="btn btn-gold" href="<?= e($loginUrl) ?>">
          <i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i> Log in
        </a>
        <a class="btn btn-outline-light-soft" href="<?= e($registerUrl) ?>">
          <i class="bi bi-person-plus me-1" aria-hidden="true"></i> Create student account
        </a>
      </div>
    </div>
  </div>
</section>

<footer class="land-footer">
  <div class="container">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-center gap-3">
      <div class="d-flex align-items-center gap-2">
        <span class="fw-bold text-dark">MindTech Synergy</span>
        <span class="text-secondary">&middot;</span>
        <span>Student Portal and Academic Records</span>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-3">
        <a href="#features">Features</a>
        <a href="#roles">Roles</a>
        <a href="#how-it-works">How It Works</a>
        <a href="<?= e($loginUrl) ?>">Log in</a>
        <a href="<?= e($registerUrl) ?>">Register</a>
      </div>
      <div class="small">
        &copy; <?= date('Y') ?> MindTech Synergy. Secured with role-based access.
      </div>
    </div>
  </div>
</footer>

<script src="<?= BOOTSTRAP_JS ?>" integrity="<?= BOOTSTRAP_JS_SRI ?>" crossorigin="anonymous"></script>
</body>
</html>
