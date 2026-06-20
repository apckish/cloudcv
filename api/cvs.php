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

    // LIST all CVs for this user
    if ($method === 'GET' && $action === 'list') {
        $stmt = $db->prepare('SELECT id, title, created_at, updated_at FROM cv_documents WHERE user_id = ? ORDER BY updated_at DESC');
        $stmt->execute([$userId]);
        $cvs = $stmt->fetchAll();
        jsonResponse(['cvs' => $cvs]);
    }

    // GET a single CV
    if ($method === 'GET' && $action === 'get') {
        $cvId = intval($_GET['id'] ?? 0);
        if (!$cvId) jsonResponse(['error' => 'CV ID required'], 400);
        $stmt = $db->prepare('SELECT * FROM cv_documents WHERE id = ? AND user_id = ?');
        $stmt->execute([$cvId, $userId]);
        $cv = $stmt->fetch();
        if (!$cv) jsonResponse(['error' => 'CV not found'], 404);
        $cv['cv_data'] = json_decode($cv['cv_data'], true);
        jsonResponse(['cv' => $cv]);
    }

    // SAVE (create or update) a CV
    if ($method === 'POST' && ($action === 'save' || $action === 'create')) {
        $input = json_decode(file_get_contents('php://input'), true);
        $title = $input['title'] ?? 'Untitled CV';
        $cvData = json_encode($input['cv_data'] ?? []);
        $cvId = intval($input['id'] ?? 0);

        if ($cvId) {
            // Update existing
            $stmt = $db->prepare('UPDATE cv_documents SET title = ?, cv_data = ? WHERE id = ? AND user_id = ?');
            $stmt->execute([$title, $cvData, $cvId, $userId]);
        } else {
            // Create new — check credit limit
            $stmt = $db->prepare('SELECT credits, first_cv_used FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $userData = $stmt->fetch();
            $hasCredits = ($userData['credits'] ?? 0) > 0;
            $firstCvUsed = (bool)($userData['first_cv_used'] ?? 0);

            if (!$hasCredits) {
                // Only count fully completed CVs: all sections generated AND ATS score done
                // lastAtsScore in cv_data is set only after the entire generation flow completes
                $stmt2 = $db->prepare("SELECT COUNT(*) as cnt FROM cv_documents WHERE user_id = ? AND cv_data IS NOT NULL AND JSON_EXTRACT(cv_data, '$.lastAtsScore') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(cv_data, '$.lastAtsScore')) != ''");
                $stmt2->execute([$userId]);
                $completedCount = $stmt2->fetch()['cnt'];
                if ($completedCount >= 1) {
                    jsonResponse(['error' => 'You need credits to create more CVs. Top up in your dashboard.', 'limit_reached' => true], 403);
                }
            }

            $stmt = $db->prepare('INSERT INTO cv_documents (user_id, title, cv_data) VALUES (?, ?, ?)');
            $stmt->execute([$userId, $title, $cvData]);
            $cvId = $db->lastInsertId();
        }
        jsonResponse(['success' => true, 'id' => $cvId]);
    }

    // DELETE a CV
    if ($method === 'POST' && $action === 'delete') {
        $input = json_decode(file_get_contents('php://input'), true);
        $cvId = intval($input['id'] ?? 0);
        if (!$cvId) jsonResponse(['error' => 'CV ID required'], 400);

        // Prevent deletion of user's first CV
        $stmt = $db->prepare('SELECT id FROM cv_documents WHERE user_id = ? ORDER BY created_at ASC LIMIT 1');
        $stmt->execute([$userId]);
        $firstCv = $stmt->fetch();
        if ($firstCv && $firstCv['id'] == $cvId) {
            jsonResponse(['error' => 'Your first CV cannot be deleted. This is your free CV.'], 403);
        }

        $stmt = $db->prepare('DELETE FROM cv_documents WHERE id = ? AND user_id = ?');
        $stmt->execute([$cvId, $userId]);
        jsonResponse(['success' => true]);
    }

    // DUPLICATE a CV
    if ($method === 'POST' && $action === 'duplicate') {
        $input = json_decode(file_get_contents('php://input'), true);
        $cvId = intval($input['id'] ?? 0);
        if (!$cvId) jsonResponse(['error' => 'CV ID required'], 400);
        $stmt = $db->prepare('SELECT title, cv_data FROM cv_documents WHERE id = ? AND user_id = ?');
        $stmt->execute([$cvId, $userId]);
        $cv = $stmt->fetch();
        if (!$cv) jsonResponse(['error' => 'CV not found'], 404);
        $stmt = $db->prepare('INSERT INTO cv_documents (user_id, title, cv_data) VALUES (?, ?, ?)');
        $stmt->execute([$userId, $cv['title'] . ' (Copy)', $cv['cv_data']]);
        jsonResponse(['success' => true, 'id' => $db->lastInsertId()]);
    }

    // RENAME a CV
    if ($method === 'POST' && $action === 'rename') {
        $input = json_decode(file_get_contents('php://input'), true);
        $cvId = intval($input['id'] ?? 0);
        $newTitle = trim($input['title'] ?? '');
        if (!$cvId || !$newTitle) jsonResponse(['error' => 'CV ID and title required'], 400);
        $stmt = $db->prepare('UPDATE cv_documents SET title = ? WHERE id = ? AND user_id = ?');
        $stmt->execute([$newTitle, $cvId, $userId]);
        jsonResponse(['success' => true]);
    }

    // TRANSLATE a CV (save as new translated copy)
    if ($method === 'POST' && $action === 'translate') {
        $input = json_decode(file_get_contents('php://input'), true);
        $cvId = intval($input['id'] ?? 0);
        $targetLang = trim($input['language'] ?? '');
        if (!$cvId) jsonResponse(['error' => 'CV ID required'], 400);
        if (!$targetLang) jsonResponse(['error' => 'Target language required'], 400);

        $stmt = $db->prepare('SELECT title, cv_data FROM cv_documents WHERE id = ? AND user_id = ?');
        $stmt->execute([$cvId, $userId]);
        $cv = $stmt->fetch();
        if (!$cv) jsonResponse(['error' => 'CV not found'], 404);

        // Save translated copy (translation done client-side via AI worker)
        $modelLabel = trim($input['model_label'] ?? '');
        // Use translated professional title if available, otherwise original title
        $translatedData = $input['translated_data'] ?? null;
        $baseTitle = $cv['title'];
        if ($translatedData && isset($translatedData['personal']['title'])) {
            $baseTitle = $translatedData['personal']['title'];
        }
        $date = date('d/m/Y');
        $newTitle = $baseTitle . ' - ' . $date . ($modelLabel ? ' ' . $modelLabel : '');
        if (!$translatedData) {
            jsonResponse(['error' => 'Translated data required'], 400);
        }

        $stmt = $db->prepare('INSERT INTO cv_documents (user_id, title, cv_data) VALUES (?, ?, ?)');
        $stmt->execute([$userId, $newTitle, json_encode($translatedData)]);
        $newId = $db->lastInsertId();

        jsonResponse(['success' => true, 'id' => $newId, 'title' => $newTitle]);
    }

    jsonResponse(['error' => 'Invalid action'], 400);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
