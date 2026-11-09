<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');   // only the student role can open this page
$pageTitle = 'Student dashboard';
require __DIR__ . '/../includes/header.php';

render_dashboard('Welcome, ' . $_SESSION['name'], 'See your scores and attendance for every class you have joined.', [
    ['bi-box-arrow-in-right', 'Join a class', 'Enter the class code from your instructor.', BASE_URL . '/student/classes.php'],
    ['bi-card-checklist', 'My scores', 'Activities, labs, quizzes, and exams.', BASE_URL . '/student/scores.php'],
    ['bi-calendar-check', 'My attendance', 'Your record for each session.', BASE_URL . '/student/attendance.php'],
    ['bi-award', 'My standing', 'Your current grade in each class.', BASE_URL . '/student/standing.php'],
    ['bi-person-gear', 'Profile', 'Edit your name, username, and password.', BASE_URL . '/profile.php'],
]);

require __DIR__ . '/../includes/footer.php';
