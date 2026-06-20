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
$fullName = trim($input['fullName'] ?? '');
$dob = $input['dob'] ?? null;
$gender = $input['gender'] ?? '';

if (!$email || !$password) {
    jsonResponse(['error' => 'Email and password are required'], 400);
}
if (strlen($password) < 6) {
    jsonResponse(['error' => 'Password must be at least 6 characters'], 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse(['error' => 'Invalid email address'], 400);
}

try {
    $db = getDB();

    // Check if email already exists
    $stmt = $db->prepare('SELECT id, email_verified FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $existing = $stmt->fetch();
    if ($existing) {
        if (!$existing['email_verified']) {
            // Resend verification email
            $token = bin2hex(random_bytes(32));
            $stmt = $db->prepare('UPDATE users SET verification_token = ? WHERE id = ?');
            $stmt->execute([$token, $existing['id']]);
            sendVerificationEmail($email, $fullName, $token);
            jsonResponse(['error' => 'This email is registered but not verified. We\'ve resent the verification email.'], 409);
        }
        jsonResponse(['error' => 'An account with this email already exists'], 409);
    }

    // Hash password
    $hash = password_hash($password, PASSWORD_BCRYPT);

    // Generate verification token
    $verificationToken = bin2hex(random_bytes(32));

    // Insert user (not verified yet)
    $stmt = $db->prepare('INSERT INTO users (email, password_hash, full_name, dob, gender, email_verified, verification_token, credits) VALUES (?, ?, ?, ?, ?, 0, ?, 0)');
    $stmt->execute([$email, $hash, $fullName, $dob ?: null, $gender, $verificationToken]);

    // Send verification email
    $emailSent = sendVerificationEmail($email, $fullName, $verificationToken);

    jsonResponse([
        'success' => true,
        'needs_verification' => true,
        'email_sent' => $emailSent,
        'message' => 'Account created! Please check your email to verify your address.'
    ]);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
