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

    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? 'list';

    // LIST cover letters for a CV
    if ($method === 'GET' && $action === 'list') {
        $cvId = intval($_GET['cv_id'] ?? 0);
        if ($cvId) {
            $stmt = $db->prepare('SELECT id, cv_id, title, content, language, model, cl_type, recipient, created_at FROM cover_letters WHERE user_id = ? AND cv_id = ? ORDER BY created_at DESC');
            $stmt->execute([$userId, $cvId]);
        } else {
            $stmt = $db->prepare('SELECT id, cv_id, title, content, language, model, cl_type, recipient, created_at FROM cover_letters WHERE user_id = ? ORDER BY created_at DESC');
            $stmt->execute([$userId]);
        }
        $letters = $stmt->fetchAll();
        jsonResponse(['cover_letters' => $letters]);
    }

    // GET single cover letter
    if ($method === 'GET' && $action === 'get') {
        $id = intval($_GET['id'] ?? 0);
        if (!$id) jsonResponse(['error' => 'ID required'], 400);
        $stmt = $db->prepare('SELECT id, cv_id, title, content, language, model, cl_type, recipient, created_at FROM cover_letters WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);
        $cl = $stmt->fetch();
        if (!$cl) jsonResponse(['error' => 'Cover letter not found'], 404);
        jsonResponse(['cover_letter' => $cl]);
    }

    // SAVE a new cover letter
    if ($method === 'POST' && $action === 'save') {
        $input = json_decode(file_get_contents('php://input'), true);
        $cvId = intval($input['cv_id'] ?? 0);
        $title = trim($input['title'] ?? 'Cover Letter');
        $content = trim($input['content'] ?? '');
        $language = trim($input['language'] ?? 'English');
        $model = trim($input['model'] ?? 'crog');
        $clType = trim($input['cl_type'] ?? 'general');
        $recipient = trim($input['recipient'] ?? '');

        if (!$cvId) jsonResponse(['error' => 'CV ID required'], 400);
        if (!$content) jsonResponse(['error' => 'Content required'], 400);

        // Verify the CV belongs to this user
        $stmt = $db->prepare('SELECT id FROM cv_documents WHERE id = ? AND user_id = ?');
        $stmt->execute([$cvId, $userId]);
        if (!$stmt->fetch()) jsonResponse(['error' => 'CV not found'], 404);

        $stmt = $db->prepare('INSERT INTO cover_letters (user_id, cv_id, title, content, language, model, cl_type, recipient) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $cvId, $title, $content, $language, $model, $clType, $recipient]);
        $newId = $db->lastInsertId();

        jsonResponse(['success' => true, 'id' => $newId, 'title' => $title]);
    }

    // DELETE a cover letter
    if ($method === 'POST' && $action === 'delete') {
        $input = json_decode(file_get_contents('php://input'), true);
        $id = intval($input['id'] ?? 0);
        if (!$id) jsonResponse(['error' => 'ID required'], 400);

        $stmt = $db->prepare('DELETE FROM cover_letters WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $userId]);

        jsonResponse(['success' => true]);
    }

    // COUNT cover letters per CV (for badge display)
    if ($method === 'GET' && $action === 'counts') {
        $stmt = $db->prepare('SELECT cv_id, COUNT(*) as count FROM cover_letters WHERE user_id = ? GROUP BY cv_id');
        $stmt->execute([$userId]);
        $counts = [];
        while ($row = $stmt->fetch()) {
            $counts[$row['cv_id']] = intval($row['count']);
        }
        jsonResponse(['counts' => $counts]);
    }

    jsonResponse(['error' => 'Invalid action'], 400);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
