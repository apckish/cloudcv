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
    $stmt = $db->prepare('SELECT id FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) jsonResponse(['error' => 'User not found'], 404);
    $userId = $user['id'];

    $action = $_GET['action'] ?? 'list';
    $method = $_SERVER['REQUEST_METHOD'];

    // GET: list user's photos
    if ($method === 'GET' && $action === 'list') {
        $stmt = $db->prepare('SELECT id, filename, original_filename, source, ai_model, created_at FROM user_photos WHERE user_id = ? ORDER BY created_at DESC');
        $stmt->execute([$userId]);
        $photos = $stmt->fetchAll();
        // Add full URL
        foreach ($photos as &$p) {
            $p['url'] = '/uploads/user_photos/' . $p['filename'];
        }
        jsonResponse(['photos' => $photos]);
    }

    // POST: upload a photo
    if ($method === 'POST' && $action === 'upload') {
        if (!isset($_FILES['photo'])) {
            jsonResponse(['error' => 'No photo file provided'], 400);
        }
        $file = $_FILES['photo'];
        if ($file['size'] > 5 * 1024 * 1024) {
            jsonResponse(['error' => 'File too large (max 5MB)'], 400);
        }
        $allowed = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($file['type'], $allowed)) {
            jsonResponse(['error' => 'Only JPG, PNG, WebP allowed'], 400);
        }

        $ext = pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'jpg';
        $filename = 'photo_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $uploadDir = __DIR__ . '/../uploads/user_photos/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        if (!move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
            jsonResponse(['error' => 'Upload failed'], 500);
        }

        $stmt = $db->prepare('INSERT INTO user_photos (user_id, filename, original_filename, source) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $filename, $file['name'], 'upload']);

        jsonResponse(['success' => true, 'photo' => [
            'id' => $db->lastInsertId(),
            'filename' => $filename,
            'url' => '/uploads/user_photos/' . $filename,
            'source' => 'upload'
        ]]);
    }

    // POST: save AI-generated photo
    if ($method === 'POST' && $action === 'save_ai') {
        $input = json_decode(file_get_contents('php://input'), true);
        $imageData = $input['image'] ?? '';
        $aiModel = $input['ai_model'] ?? 'chatgpt';
        $promptUsed = $input['prompt'] ?? '';

        if (!$imageData) {
            jsonResponse(['error' => 'No image data'], 400);
        }

        // Decode base64 image
        $base64 = preg_replace('/^data:image\/\w+;base64,/', '', $imageData);
        $decoded = base64_decode($base64);
        if (!$decoded) {
            jsonResponse(['error' => 'Invalid image data'], 400);
        }

        $filename = 'ai_' . $userId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.png';
        $uploadDir = __DIR__ . '/../uploads/user_photos/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        file_put_contents($uploadDir . $filename, $decoded);

        $stmt = $db->prepare('INSERT INTO user_photos (user_id, filename, original_filename, source, ai_model, prompt_used) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $filename, 'AI Generated', 'ai_generated', $aiModel, $promptUsed]);

        jsonResponse(['success' => true, 'photo' => [
            'id' => $db->lastInsertId(),
            'filename' => $filename,
            'url' => '/uploads/user_photos/' . $filename,
            'source' => 'ai_generated',
            'ai_model' => $aiModel
        ]]);
    }

    // DELETE: remove a photo
    if ($method === 'POST' && $action === 'delete') {
        $input = json_decode(file_get_contents('php://input'), true);
        $photoId = intval($input['id'] ?? 0);
        if (!$photoId) jsonResponse(['error' => 'Photo ID required'], 400);

        $stmt = $db->prepare('SELECT filename FROM user_photos WHERE id = ? AND user_id = ?');
        $stmt->execute([$photoId, $userId]);
        $photo = $stmt->fetch();
        if (!$photo) jsonResponse(['error' => 'Photo not found'], 404);

        // Delete file
        $filePath = __DIR__ . '/../uploads/user_photos/' . $photo['filename'];
        if (file_exists($filePath)) unlink($filePath);

        // Delete DB record
        $stmt = $db->prepare('DELETE FROM user_photos WHERE id = ? AND user_id = ?');
        $stmt->execute([$photoId, $userId]);

        jsonResponse(['success' => true]);
    }

    jsonResponse(['error' => 'Invalid action'], 400);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
