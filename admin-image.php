<?php
require_once __DIR__ . '/includes/app.php';
require_admin();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    http_response_code(404);
    exit;
}

$stmt = db()->prepare('SELECT style_upload FROM appointments WHERE id=?');
$stmt->execute([$id]);
$filename = $stmt->fetchColumn();
if (!$filename || !preg_match('/\A[a-f0-9]{32}\.(jpg|png|webp)\z/', $filename)) {
    http_response_code(404);
    exit;
}

$path = __DIR__ . '/uploads/booking-references/' . $filename;
if (!is_file($path)) {
    http_response_code(404);
    exit;
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(415);
    exit;
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
readfile($path);
