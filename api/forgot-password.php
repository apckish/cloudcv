<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/email.php';
handleCors();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
$email = trim(strtolower($input['email'] ?? ''));

if (!$email) {
    jsonResponse(['error' => 'Email is required'], 400);
}

try {
    $db = getDB();
    $stmt = $db->prepare('SELECT id, full_name FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Always return success (don't reveal if email exists)
    if (!$user) {
        jsonResponse(['success' => true, 'message' => 'If an account with that email exists, you will receive a password reset link.']);
    }

    // Generate reset token (valid 1 hour)
    $resetToken = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + 3600);

    $stmt = $db->prepare('UPDATE users SET reset_token = ?, reset_token_expires = ? WHERE id = ?');
    $stmt->execute([$resetToken, $expires, $user['id']]);

    // Send reset email
    sendPasswordResetEmail($email, $user['full_name'], $resetToken);

    jsonResponse(['success' => true, 'message' => 'If an account with that email exists, you will receive a password reset link.']);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error'], 500);
}
