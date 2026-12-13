<?php
session_start();
if (!isset($_SESSION['user_id']) || strtolower((string)($_SESSION['user_role'] ?? '')) !== 'admin') {
    http_response_code(403); exit('Forbidden');
}
require_once __DIR__ . '/db_connect.php';
$userId = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT);
$type = (string)($_GET['type'] ?? '');
if (!$userId || !in_array($type, ['face', 'id'], true)) { http_response_code(400); exit('Invalid request'); }
$column = $type === 'face' ? 'face_image_path' : 'id_image_path';
$stmt = $pdo->prepare("SELECT {$column} AS image_path FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $userId]);
$path = $stmt->fetchColumn();
if (!$path) { http_response_code(404); exit('Image not found'); }
$base = realpath(__DIR__ . '/private_uploads/identity');
$file = realpath(__DIR__ . '/' . $path);
if (!$base || !$file || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    http_response_code(404); exit('Image not found');
}
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($file);
if (!in_array($mime, ['image/jpeg','image/png','image/webp'], true)) { http_response_code(415); exit('Unsupported image'); }
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
readfile($file);
exit;
?>