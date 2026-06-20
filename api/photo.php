<?php
require_once __DIR__ . '/config.php';
handleCors();

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = str_replace('Bearer ', '', $authHeader);
$email = verifyToken($token);

if (!$email) {
    jsonResponse(['error' => 'Invalid or expired token'], 401);
}

try {
    $db = getDB();
    $stmt = $db->prepare('SELECT id, photo FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) jsonResponse(['error' => 'User not found'], 404);

    // GET: return current photo URL
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        jsonResponse(['photo' => $user['photo'] ? '/uploads/photos/' . $user['photo'] : null]);
    }

    // POST: upload new photo
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_FILES['photo'])) {
            jsonResponse(['error' => 'No file uploaded'], 400);
        }

        $file = $_FILES['photo'];
        $maxSize = 5 * 1024 * 1024; // 5MB
        if ($file['size'] > $maxSize) {
            jsonResponse(['error' => 'File too large. Max 5MB.'], 400);
        }

        $allowed = ['image/jpeg', 'image/png', 'image/webp'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if (!in_array($mime, $allowed)) {
            jsonResponse(['error' => 'Only JPG, PNG, and WebP images are allowed'], 400);
        }

        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime];
        $filename = 'user_' . $user['id'] . '_' . time() . '.' . $ext;
        $uploadDir = dirname(__DIR__) . '/uploads/photos/';
        $dest = $uploadDir . $filename;

        // Delete old photo if exists
        if ($user['photo'] && file_exists($uploadDir . $user['photo'])) {
            unlink($uploadDir . $user['photo']);
        }

        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            jsonResponse(['error' => 'Failed to save file'], 500);
        }

        // Update DB
        $stmt = $db->prepare('UPDATE users SET photo = ? WHERE id = ?');
        $stmt->execute([$filename, $user['id']]);

        $photoUrl = '/uploads/photos/' . $filename;
        jsonResponse(['success' => true, 'photo' => $photoUrl]);
    }

    // DELETE: remove photo
    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        if ($user['photo']) {
            $uploadDir = dirname(__DIR__) . '/uploads/photos/';
            if (file_exists($uploadDir . $user['photo'])) {
                unlink($uploadDir . $user['photo']);
            }
            $stmt = $db->prepare('UPDATE users SET photo = NULL WHERE id = ?');
            $stmt->execute([$user['id']]);
        }
        jsonResponse(['success' => true, 'photo' => null]);
    }
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
