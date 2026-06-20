<?php
define('DB_HOST', 'localhost');
define('DB_NAME', 'your_database_name');
define('DB_USER', 'your_database_user');
define('DB_PASS', 'your_database_password');
define('JWT_SECRET', 'your_jwt_secret_key');

function getDB() {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    return $pdo;
}

function jsonResponse($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    echo json_encode($data);
    exit;
}

function handleCors() {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function generateToken($email) {
    $payload = json_encode(['email' => $email, 'exp' => time() + 30 * 24 * 3600]);
    $sig = hash_hmac('sha256', $payload, JWT_SECRET);
    return base64_encode($payload) . '.' . $sig;
}

function verifyToken($token) {
    $parts = explode('.', $token);
    if (count($parts) !== 2) return null;
    $payload = base64_decode($parts[0]);
    $sig = $parts[1];
    $expected = hash_hmac('sha256', $payload, JWT_SECRET);
    if (!hash_equals($expected, $sig)) return null;
    $data = json_decode($payload, true);
    if (!$data || $data['exp'] < time()) return null;
    return $data['email'];
}

function isAdmin($email) {
    $db = getDB();
    $stmt = $db->prepare('SELECT is_admin FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    return $row && $row['is_admin'] == 1;
}

function isActiveUser($email) {
    $db = getDB();
    $stmt = $db->prepare('SELECT is_active FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    return $row && $row['is_active'] == 1;
}

define('ADMIN_EMAIL', 'support@cloudcv.ai');

// Brevo API key — set via environment variable BREVO_API_KEY
if (!defined('BREVO_API_KEY')) {
    $brevoKey = getenv('BREVO_API_KEY') ?: 'YOUR_BREVO_API_KEY';
    define('BREVO_API_KEY', $brevoKey);
}
