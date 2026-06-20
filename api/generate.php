<?php
require_once __DIR__ . '/config.php';
handleCors();

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = str_replace('Bearer ', '', $authHeader);
$email = verifyToken($token);

if (!$email) jsonResponse(['error' => 'Invalid or expired token'], 401);

$db = getDB();
$stmt = $db->prepare('SELECT id, email, full_name, credits, first_cv_used FROM users WHERE email = ?');
$stmt->execute([$email]);
$user = $stmt->fetch();
if (!$user) jsonResponse(['error' => 'User not found'], 404);
$userId = $user['id'];

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// CHECK if user's first CV is still free
if ($method === 'GET' && $action === 'check-free') {
    jsonResponse(['free' => !$user['first_cv_used']]);
}

// SUBMIT a CV generation job
if ($method === 'POST' && $action === 'submit') {
    $input = json_decode(file_get_contents('php://input'), true);
    $model = $input['model'] ?? 'crog';
    $profLevel = intval($input['proficiency_level'] ?? 5);
    $title = trim($input['title'] ?? '');
    $nationality = trim($input['nationality'] ?? '');
    $targetCompany = trim($input['target_company'] ?? '');
    $languages = $input['languages'] ?? [];
    $contactEmail = $input['contact_email'] ?? $user['email'];
    $contactName = $input['contact_name'] ?? ($user['full_name'] ?? '');

    if (!$title) jsonResponse(['error' => 'Professional title required'], 400);

    // Check free CV limit — first CV generation is always free
    $isFirstCvFree = !$user['first_cv_used'];
    if (!$isFirstCvFree && ($user['credits'] ?? 0) <= 0) {
        jsonResponse(['error' => 'You need credits to generate more CVs. Top up in your dashboard.', 'limit_reached' => true], 403);
    }

    // Check model access
    if ($model !== 'crog' && ($user['credits'] ?? 0) <= 0) {
        $model = 'crog';
    }

    // Mark first CV as used (so next generation requires credits)
    if ($isFirstCvFree) {
        $stmt = $db->prepare('UPDATE users SET first_cv_used = 1 WHERE id = ?');
        $stmt->execute([$userId]);
    }

    // Inline mode: just validate eligibility and return success (no job queue)
    $inline = !empty($input['inline']);
    if ($inline) {
        jsonResponse(['success' => true, 'inline' => true, 'free' => $isFirstCvFree, 'message' => 'Eligibility confirmed. Generate inline.']);
    }

    // Queue mode (legacy): Create job record
    $jobData = json_encode([
        'model' => $model,
        'proficiency_level' => $profLevel,
        'title' => $title,
        'nationality' => $nationality,
        'target_company' => $targetCompany,
        'languages' => $languages,
        'contact_email' => $contactEmail,
        'contact_name' => $contactName,
    ]);

    $stmt = $db->prepare('INSERT INTO cv_jobs (user_id, status, input_data, created_at) VALUES (?, ?, ?, NOW())');
    $stmt->execute([$userId, 'pending', $jobData]);
    $jobId = $db->lastInsertId();

    // Fire-and-forget: trigger background processing
    $processUrl = 'https://cloudcv.ai/api/process_jobs.php?key=' . urlencode(JWT_SECRET);
    $ch = curl_init($processUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT_MS => 500, // don't wait for it
        CURLOPT_NOSIGNAL => 1,
    ]);
    curl_exec($ch);
    curl_close($ch);

    jsonResponse(['success' => true, 'job_id' => $jobId, 'message' => 'CV generation started. You will be notified by email when ready.']);
}

// CHECK job status
if ($method === 'GET' && $action === 'status') {
    $jobId = intval($_GET['job_id'] ?? 0);
    if (!$jobId) jsonResponse(['error' => 'Job ID required'], 400);

    $stmt = $db->prepare('SELECT id, status, progress, cv_id, created_at, completed_at FROM cv_jobs WHERE id = ? AND user_id = ?');
    $stmt->execute([$jobId, $userId]);
    $job = $stmt->fetch();
    if (!$job) jsonResponse(['error' => 'Job not found'], 404);

    jsonResponse(['job' => $job]);
}

// LIST user's jobs
if ($method === 'GET' && $action === 'jobs') {
    $stmt = $db->prepare('SELECT id, status, progress, cv_id, created_at, completed_at FROM cv_jobs WHERE user_id = ? ORDER BY created_at DESC LIMIT 10');
    $stmt->execute([$userId]);
    $jobs = $stmt->fetchAll();
    jsonResponse(['jobs' => $jobs]);
}

jsonResponse(['error' => 'Invalid action'], 400);
