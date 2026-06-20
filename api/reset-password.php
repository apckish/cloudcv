<?php
require_once __DIR__ . '/config.php';
handleCors();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
$token = $input['token'] ?? '';
$password = $input['password'] ?? '';

if (!$token || !$password) {
    jsonResponse(['error' => 'Token and new password are required'], 400);
}
if (strlen($password) < 6) {
    jsonResponse(['error' => 'Password must be at least 6 characters'], 400);
}

try {
    $db = getDB();
    $stmt = $db->prepare('SELECT id, email FROM users WHERE reset_token = ? AND reset_token_expires > NOW()');
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        jsonResponse(['error' => 'Invalid or expired reset link. Please request a new one.'], 400);
    }

    // Update password and clear token
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $stmt = $db->prepare('UPDATE users SET password_hash = ?, reset_token = NULL, reset_token_expires = NULL WHERE id = ?');
    $stmt->execute([$hash, $user['id']]);

    jsonResponse(['success' => true, 'message' => 'Password reset successfully. You can now log in.']);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error'], 500);
}
