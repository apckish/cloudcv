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

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $db->prepare('SELECT email, full_name, dob, gender, photo FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if (!$user) {
            jsonResponse(['error' => 'User not found'], 404);
        }
        jsonResponse([
            'user' => [
                'email' => $user['email'],
                'fullName' => $user['full_name'],
                'dob' => $user['dob'],
                'gender' => $user['gender'],
                'photo' => $user['photo'] ? '/uploads/photos/' . $user['photo'] : null
            ]
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $updates = [];
        $params = [];
        if (isset($input['fullName'])) { $updates[] = 'full_name = ?'; $params[] = $input['fullName']; }
        if (isset($input['dob'])) { $updates[] = 'dob = ?'; $params[] = $input['dob']; }
        if (isset($input['gender'])) { $updates[] = 'gender = ?'; $params[] = $input['gender']; }

        if ($updates) {
            $params[] = $email;
            $stmt = $db->prepare('UPDATE users SET ' . implode(', ', $updates) . ' WHERE email = ?');
            $stmt->execute($params);
        }

        $stmt = $db->prepare('SELECT email, full_name, dob, gender, photo FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        jsonResponse([
            'success' => true,
            'user' => [
                'email' => $user['email'],
                'fullName' => $user['full_name'],
                'dob' => $user['dob'],
                'gender' => $user['gender'],
                'photo' => $user['photo'] ? '/uploads/photos/' . $user['photo'] : null
            ]
        ]);
    }
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
