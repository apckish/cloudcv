<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/email.php';
handleCors();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
$email = trim(strtolower($input['email'] ?? ''));
$password = $input['password'] ?? '';

if (!$email || !$password) {
    jsonResponse(['error' => 'Email and password are required'], 400);
}

try {
    $db = getDB();

    $stmt = $db->prepare('SELECT id, email, password_hash, full_name, dob, gender, photo, is_admin, is_active, credits, email_verified, first_cv_used, created_at FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        jsonResponse(['error' => 'Invalid email or password'], 401);
    }

    if (!$user['is_active']) {
        jsonResponse(['error' => 'Your account has been deactivated. Please contact support@cloudcv.ai'], 403);
    }

    if (!$user['email_verified']) {
        // Resend verification email
        $token = bin2hex(random_bytes(32));
        $stmt = $db->prepare('UPDATE users SET verification_token = ? WHERE id = ?');
        $stmt->execute([$token, $user['id']]);
        $emailSent = sendVerificationEmail($email, $user['full_name'], $token);
        jsonResponse(['error' => 'Please verify your email first. We\'ve resent the verification link.', 'needs_verification' => true, 'email_sent' => $emailSent], 403);
    }

    $token = generateToken($email);

    jsonResponse([
        'success' => true,
        'token' => $token,
        'user' => [
            'email' => $user['email'],
            'fullName' => $user['full_name'],
            'dob' => $user['dob'],
            'gender' => $user['gender'],
            'photo' => $user['photo'] ? '/uploads/photos/' . $user['photo'] : null,
            'is_admin' => (bool)$user['is_admin'],
            'credits' => (int)$user['credits'],
            'first_cv_used' => (bool)$user['first_cv_used'],
            'created_at' => $user['created_at']
        ]
    ]);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
