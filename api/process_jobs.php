<?php
// Background CV generation processor
// Triggered by generate.php or manually via: php process_jobs.php
require_once __DIR__ . '/config.php';

// Auth: accept via query key or CLI
$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    $key = $_GET['key'] ?? '';
    if ($key !== JWT_SECRET) {
        http_response_code(403);
        echo 'Forbidden';
        exit;
    }
    // Run in background: flush response immediately, continue processing
    ignore_user_abort(true);
    set_time_limit(300);
    header('Content-Type: text/plain');
    echo "Processing started\n";
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        ob_end_flush();
        flush();
    }
}

define('WORKER_URL', 'https://api.cloudcv.ai');
define('DELAY_BETWEEN_CALLS', 5); // seconds between AI calls

$db = getDB();

// Pick ONE pending job (oldest first)
$stmt = $db->prepare("SELECT * FROM cv_jobs WHERE status = 'pending' ORDER BY created_at ASC LIMIT 1");
$stmt->execute();
$job = $stmt->fetch();

if (!$job) {
    // Also check for 'processing' jobs stuck for > 10 minutes (crashed)
    $stmt = $db->prepare("SELECT * FROM cv_jobs WHERE status = 'processing' AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE) ORDER BY created_at ASC LIMIT 1");
    $stmt->execute();
    $job = $stmt->fetch();
    if (!$job) {
        echo "No pending jobs\n";
        exit(0);
    }
    echo "Resuming stuck job #{$job['id']}\n";
}

$jobId = $job['id'];
$userId = $job['user_id'];
$input = json_decode($job['input_data'], true);

// Mark as processing
$db->prepare("UPDATE cv_jobs SET status = 'processing', updated_at = NOW() WHERE id = ?")->execute([$jobId]);

function updateProgress($db, $jobId, $msg) {
    $db->prepare("UPDATE cv_jobs SET progress = ?, updated_at = NOW() WHERE id = ?")->execute([$msg, $jobId]);
    echo "$msg\n";
}

function callWorkerAI($endpoint, $body) {
    $ch = curl_init(WORKER_URL . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_TIMEOUT => 60,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 400) return null;
    return json_decode($resp, true);
}

try {
    $model = $input['model'] ?? 'crog';
    $profLevel = $input['proficiency_level'] ?? 5;
    $title = $input['title'] ?? '';
    $nationality = $input['nationality'] ?? '';
    $targetCompany = $input['target_company'] ?? '';
    $languages = $input['languages'] ?? [];
    $contactEmail = $input['contact_email'] ?? '';
    $contactName = $input['contact_name'] ?? '';

    $expCount = $profLevel <= 3 ? 2 : ($profLevel <= 6 ? 3 : ($profLevel <= 8 ? 4 : 5));
    $eduCount = $profLevel <= 4 ? 2 : 3;
    $certCount = $profLevel <= 3 ? 2 : ($profLevel <= 7 ? 3 : 4);
    $projCount = $profLevel <= 4 ? 2 : 3;
    $achieveCount = $profLevel <= 5 ? 2 : 3;

    $ctx = ['target_role' => $title, 'nationality' => $nationality, 'proficiency_level' => $profLevel];
    if ($targetCompany) $ctx['target_company'] = $targetCompany;

    $cvData = [
        'personal' => ['name' => $contactName, 'title' => $title, 'nationality' => $nationality, 'dob' => '', 'gender' => ''],
        'contact' => ['email' => $contactEmail, 'mobile' => '', 'address' => '', 'socials' => []],
        'summary' => '',
        'experience' => [],
        'education' => [],
        'certifications' => [],
        'skills' => ['technical' => [], 'soft' => []],
        'projects' => [],
        'achievements' => [],
        'languages' => $languages,
        'interests' => [],
        'hobbies' => [],
        'goals' => '',
        'aiModel' => $model,
        'proficiencyLevel' => $profLevel,
        'targetCompany' => $targetCompany,
    ];

    // 1. Generate contact details
    updateProgress($db, $jobId, 'Generating contact details...');
    $r = callWorkerAI('/api/generate', ['field_type' => 'phone', 'model' => $model, 'hint' => "Generate a realistic mobile phone number for someone from $nationality. ONLY output the phone number.", 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['contact']['mobile'] = trim($r['text']);
    sleep(DELAY_BETWEEN_CALLS);

    $r = callWorkerAI('/api/generate', ['field_type' => 'address', 'model' => $model, 'hint' => "Generate a realistic residential address for someone from $nationality. Include street, city, country. ONLY output the address.", 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['contact']['address'] = trim($r['text']);
    if ($cvData['contact']['mobile']) $cvData['contact']['socials'] = ['whatsapp' => $cvData['contact']['mobile']];
    sleep(DELAY_BETWEEN_CALLS);

    // 2. Experience
    updateProgress($db, $jobId, 'Generating work experience...');
    $r = callWorkerAI('/api/generate-section', ['section_type' => 'experience', 'count' => $expCount, 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['entries'])) {
        foreach ($r['entries'] as $e) {
            $cvData['experience'][] = [
                'title' => $e['title'] ?? '', 'company' => $e['company'] ?? '', 'dates' => $e['dates'] ?? '',
                'bullets' => is_array($e['bullets'] ?? null) ? implode("\n", $e['bullets']) : ($e['bullets'] ?? ''),
            ];
        }
    }
    sleep(DELAY_BETWEEN_CALLS);

    // 3. Education
    updateProgress($db, $jobId, 'Generating education...');
    $r = callWorkerAI('/api/generate-section', ['section_type' => 'education', 'count' => $eduCount, 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['entries'])) {
        foreach ($r['entries'] as $e) {
            $cvData['education'][] = [
                'degree' => $e['degree'] ?? '', 'institution' => $e['institution'] ?? '', 'dates' => $e['dates'] ?? '',
                'bullets' => is_array($e['bullets'] ?? null) ? implode("\n", $e['bullets']) : ($e['bullets'] ?? ''),
            ];
        }
    }
    sleep(DELAY_BETWEEN_CALLS);

    // 4. Certifications
    updateProgress($db, $jobId, 'Generating certifications...');
    $r = callWorkerAI('/api/generate-section', ['section_type' => 'certifications', 'count' => $certCount, 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['entries'])) {
        foreach ($r['entries'] as $c) {
            $cvData['certifications'][] = [
                'name' => substr($c['name'] ?? '', 0, 200), 'issuer' => substr($c['issuer'] ?? '', 0, 200),
                'date' => substr($c['date'] ?? '', 0, 50),
                'bullets' => is_array($c['bullets'] ?? null) ? implode("\n", $c['bullets']) : ($c['bullets'] ?? ''),
            ];
        }
    }
    sleep(DELAY_BETWEEN_CALLS);

    // 5. Skills
    updateProgress($db, $jobId, 'Generating skills...');
    $r = callWorkerAI('/api/generate', ['field_type' => 'skills', 'hint' => 'technical', 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['skills']['technical'] = array_filter(array_map('trim', explode(',', $r['text'])));
    sleep(DELAY_BETWEEN_CALLS);

    $r = callWorkerAI('/api/generate', ['field_type' => 'skills', 'hint' => 'soft skills', 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['skills']['soft'] = array_filter(array_map('trim', explode(',', $r['text'])));
    sleep(DELAY_BETWEEN_CALLS);

    // 6. Projects
    updateProgress($db, $jobId, 'Generating projects...');
    $r = callWorkerAI('/api/generate-section', ['section_type' => 'projects', 'count' => $projCount, 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['entries'])) {
        foreach ($r['entries'] as $p) {
            $cvData['projects'][] = [
                'name' => $p['name'] ?? '',
                'bullets' => is_array($p['bullets'] ?? null) ? implode("\n", $p['bullets']) : ($p['description'] ?? $p['bullets'] ?? ''),
                'tech' => $p['tech'] ?? '',
            ];
        }
    }
    sleep(DELAY_BETWEEN_CALLS);

    // 7. Achievements
    updateProgress($db, $jobId, 'Generating achievements...');
    $r = callWorkerAI('/api/generate-section', ['section_type' => 'achievements', 'count' => $achieveCount, 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['entries'])) {
        foreach ($r['entries'] as $a) {
            $cvData['achievements'][] = [
                'title' => $a['title'] ?? '',
                'bullets' => is_array($a['bullets'] ?? null) ? implode("\n", $a['bullets']) : ($a['description'] ?? $a['bullets'] ?? ''),
                'date' => $a['date'] ?? '',
            ];
        }
    }
    sleep(DELAY_BETWEEN_CALLS);

    // 8. Interests + Hobbies
    updateProgress($db, $jobId, 'Generating interests and hobbies...');
    $r = callWorkerAI('/api/generate', ['field_type' => 'interests', 'hint' => $title, 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['interests'] = array_filter(array_map('trim', explode(',', $r['text'])));
    sleep(DELAY_BETWEEN_CALLS);

    $r = callWorkerAI('/api/generate', ['field_type' => 'hobbies', 'model' => $model, 'hint' => "personal hobbies for a $title. Return 4-6 hobbies.", 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['hobbies'] = array_filter(array_map('trim', explode(',', $r['text'])));
    if (empty($cvData['hobbies'])) $cvData['hobbies'] = ['Reading', 'Photography', 'Hiking', 'Cooking', 'Chess'];
    sleep(DELAY_BETWEEN_CALLS);

    // 9. Career goals
    updateProgress($db, $jobId, 'Generating career goals...');
    $expTitles = array_map(function($e) { return $e['title']; }, $cvData['experience']);
    $r = callWorkerAI('/api/generate', ['field_type' => 'goals', 'model' => $model, 'hint' => "Career goals for a $title with experience in " . implode(', ', $expTitles) . ". Write 2-3 sentences.", 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['goals'] = $r['text'];
    sleep(DELAY_BETWEEN_CALLS);

    // 10. Summary (last — needs all other data for context)
    updateProgress($db, $jobId, 'Crafting professional summary...');
    $summaryHint = "Name: $contactName\nTitle: $title\n" .
        "Experience: " . implode('; ', array_map(function($e) { return $e['title'] . ' at ' . $e['company']; }, $cvData['experience'])) . "\n" .
        "Education: " . implode('; ', array_map(function($e) { return $e['degree'] . ' from ' . $e['institution']; }, $cvData['education'])) . "\n" .
        "Skills: " . implode(', ', array_merge($cvData['skills']['technical'], $cvData['skills']['soft'])) .
        ($targetCompany ? "\nTarget: $targetCompany" : '');
    $r = callWorkerAI('/api/generate', ['field_type' => 'summary', 'hint' => $summaryHint, 'model' => $model, 'context' => $ctx]);
    if ($r && !empty($r['text'])) $cvData['summary'] = $r['text'];

    // Save CV to database
    $now = new DateTime();
    $cvTitle = $title . ' - ' . $now->format('d M Y H:i');
    $stmt = $db->prepare('INSERT INTO cv_documents (user_id, title, cv_data) VALUES (?, ?, ?)');
    $stmt->execute([$userId, $cvTitle, json_encode($cvData)]);
    $cvId = $db->lastInsertId();

    // Mark job complete
    $db->prepare("UPDATE cv_jobs SET status = 'completed', cv_id = ?, progress = 'Complete', completed_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$cvId, $jobId]);

    // Send email notification via Brevo
    require_once __DIR__ . '/email.php';
    $userStmt = $db->prepare('SELECT email, full_name FROM users WHERE id = ?');
    $userStmt->execute([$userId]);
    $userData = $userStmt->fetch();
    $userEmail = $userData['email'];
    $userName = $userData['full_name'] ?: 'there';

    sendCvReadyEmail($userEmail, $userName, $cvTitle, $cvId);

    echo "Job #$jobId completed! CV #$cvId created for $userEmail\n";

} catch (Exception $e) {
    $db->prepare("UPDATE cv_jobs SET status = 'failed', progress = ?, updated_at = NOW() WHERE id = ?")->execute(['Error: ' . $e->getMessage(), $jobId]);
    echo "Job #$jobId failed: " . $e->getMessage() . "\n";
}
