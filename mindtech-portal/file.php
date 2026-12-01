<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/materials.php';

$materialId = (int) ($_GET['id'] ?? 0);
$mode       = ($_GET['mode'] ?? 'download') === 'view' ? 'view' : 'download';
$userId     = (int) $_SESSION['user_id'];
$role       = (string) ($_SESSION['role'] ?? '');

if ($materialId <= 0) {
    http_response_code(404);
    exit('File not found.');
}

$stmt = $pdo->prepare(
    'SELECT m.*, c.instructor_id AS class_instructor_id
     FROM class_materials m
     JOIN classes c ON c.id = m.class_id
     WHERE m.id = ?
     LIMIT 1'
);
$stmt->execute([$materialId]);
$mat = $stmt->fetch();

if (!$mat) {
    http_response_code(404);
    exit('File not found.');
}

// Verify role-based authorization before serving any bytes
$allowed = false;
if ($role === 'admin') {
    $allowed = true;
} elseif ($role === 'instructor') {
    $allowed = ((int) $mat['class_instructor_id'] === $userId);
} elseif ($role === 'student') {
    $eStmt = $pdo->prepare('SELECT 1 FROM enrollments WHERE class_id = ? AND student_id = ? LIMIT 1');
    $eStmt->execute([(int) $mat['class_id'], $userId]);
    $allowed = (bool) $eStmt->fetchColumn();
}

if (!$allowed) {
    http_response_code(403);
    exit('Access denied.');
}

$safeStored = basename((string) $mat['stored_name']);
$filePath   = material_upload_dir() . '/' . $safeStored;
if ($safeStored === '' || !is_file($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    exit('File could not be located on the server.');
}

$meta       = material_type_meta((string) $mat['original_name']);
$canView    = ($mode === 'view' && $meta['preview'] !== false);
$safeName   = preg_replace('/[^A-Za-z0-9._ \-]/', '_', (string) $mat['original_name']) ?: ('file.' . $meta['ext']);
$fileSize   = (int) filesize($filePath);

if ($canView) {
    $contentType = match ($meta['preview']) {
        'text'  => 'text/plain; charset=UTF-8',
        'pdf'   => 'application/pdf',
        'image' => $mat['mime_type'] ?: 'image/' . ($meta['ext'] === 'jpg' ? 'jpeg' : $meta['ext']),
        default => 'application/octet-stream',
    };
    $disposition = 'inline';
} else {
    $contentType = 'application/octet-stream';
    $disposition = 'attachment';
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $contentType);
header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
header('Content-Length: ' . $fileSize);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');

readfile($filePath);
exit;
