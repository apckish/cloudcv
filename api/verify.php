<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/email.php';

$token = $_GET['token'] ?? '';

if (!$token) {
    header('Location: /login?error=invalid_token');
    exit;
}

try {
    $db = getDB();
    $stmt = $db->prepare('SELECT id, email, full_name, email_verified FROM users WHERE verification_token = ?');
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        header('Location: /login?error=invalid_token');
        exit;
    }

    if ($user['email_verified']) {
        header('Location: /login?verified=already');
        exit;
    }

    // Mark as verified
    $stmt = $db->prepare('UPDATE users SET email_verified = 1, verification_token = NULL WHERE id = ?');
    $stmt->execute([$user['id']]);

    // Send welcome email
    sendWelcomeEmail($user['email'], $user['full_name']);

    // Redirect to login with success
    header('Location: /login?verified=success');
    exit;

} catch (Exception $e) {
    header('Location: /login?error=server_error');
    exit;
}
