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
$message = trim($input['message'] ?? '');

if (!$message) {
    jsonResponse(['error' => 'Message is required'], 400);
}

if (strlen($message) > 2000) {
    jsonResponse(['error' => 'Message too long (max 2000 characters)'], 400);
}

try {
    $db = getDB();
    $stmt = $db->prepare('SELECT id, full_name FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) jsonResponse(['error' => 'User not found'], 404);

    // Save to database
    $stmt = $db->prepare('INSERT INTO suggestions (user_id, user_email, user_name, message) VALUES (?, ?, ?, ?)');
    $stmt->execute([$user['id'], $email, $user['full_name'] ?? '', $message]);

    // Send email to support@cloudcv.ai via Brevo
    $userName = $user['full_name'] ?: $email;
    $htmlContent = emailTemplate('New Feedback from ' . htmlspecialchars($userName), '
<p style="color:#374151;font-size:15px;line-height:1.6;margin:0 0 12px"><strong>From:</strong> ' . htmlspecialchars($userName) . ' (' . htmlspecialchars($email) . ')</p>
<p style="color:#374151;font-size:15px;line-height:1.6;margin:0 0 12px"><strong>Date:</strong> ' . date('Y-m-d H:i:s') . '</p>
<div style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:16px;margin:16px 0">
<p style="color:#111827;font-size:14px;line-height:1.6;margin:0;white-space:pre-wrap">' . htmlspecialchars($message) . '</p>
</div>
<p style="color:#6b7280;font-size:12px;margin:12px 0 0">Reply directly to this user at: <a href="mailto:' . htmlspecialchars($email) . '" style="color:#6B2FA0">' . htmlspecialchars($email) . '</a></p>
');
    sendBrevoEmail('support@cloudcv.ai', 'CloudCV Support', 'Feedback from ' . $userName, $htmlContent);

    jsonResponse(['success' => true, 'message' => 'Thank you for your feedback!']);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
