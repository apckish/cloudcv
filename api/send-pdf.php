<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/email.php';
handleCors();

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = str_replace('Bearer ', '', $authHeader);
$email = verifyToken($token);

if (!$email) {
    jsonResponse(['error' => 'Invalid or expired token'], 401);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
$pdfBase64 = $input['pdf'] ?? '';
$cvTitle = $input['title'] ?? 'My CV';
$targetEmail = $input['email'] ?? $email; // Default to user's email

if (!$pdfBase64) {
    jsonResponse(['error' => 'No PDF data provided'], 400);
}

if (!filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
    jsonResponse(['error' => 'Invalid email address'], 400);
}

try {
    $db = getDB();
    $stmt = $db->prepare('SELECT full_name FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    $name = $user['full_name'] ?? '';

    // Send PDF via Brevo
    $sent = sendCvPdfEmail($targetEmail, $name, $pdfBase64, $cvTitle);

    if ($sent) {
        jsonResponse(['success' => true, 'message' => 'CV sent to ' . $targetEmail]);
    } else {
        jsonResponse(['error' => 'Failed to send email. Please try again.'], 500);
    }
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
