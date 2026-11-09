<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('instructor');   // only the instructor role can open this page
$pageTitle = 'Instructor dashboard';
require __DIR__ . '/../includes/header.php';

render_dashboard('Welcome, ' . $_SESSION['name'], 'Create classes, record scores, and take attendance for your weekend batches.', [
    ['bi-journal-bookmark', 'My classes', 'Create classes and share class codes.', BASE_URL . '/instructor/classes.php'],
    ['bi-pencil-square', 'Scores', 'Encode activity, lab, quiz, and exam scores.', BASE_URL . '/instructor/scores.php'],
    ['bi-calendar-check', 'Attendance', 'Record who attended each session.', BASE_URL . '/instructor/attendance.php'],
    ['bi-graph-up', 'Class standing', 'View computed grades and progress.', BASE_URL . '/instructor/standing.php'],
    ['bi-person-gear', 'Profile', 'Edit your name, username, and password.', BASE_URL . '/profile.php'],
]);

require __DIR__ . '/../includes/footer.php';
