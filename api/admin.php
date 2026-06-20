<?php
require_once __DIR__ . '/config.php';
handleCors();

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = str_replace('Bearer ', '', $authHeader);
$email = verifyToken($token);

if (!$email) {
    jsonResponse(['error' => 'Invalid or expired token'], 401);
}

if (!isAdmin($email)) {
    jsonResponse(['error' => 'Access denied'], 403);
}

try {
    $db = getDB();
    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? 'users';

    // LIST users
    if ($method === 'GET' && $action === 'users') {
        $search = $_GET['search'] ?? '';
        $page = max(1, intval($_GET['page'] ?? 1));
        $limit = 25;
        $offset = ($page - 1) * $limit;

        $where = '';
        $params = [];
        if ($search) {
            $where = 'WHERE email LIKE ? OR full_name LIKE ?';
            $params = ["%$search%", "%$search%"];
        }

        $stmt = $db->prepare("SELECT COUNT(*) as total FROM users $where");
        $stmt->execute($params);
        $total = $stmt->fetch()['total'];

        $stmt = $db->prepare("SELECT id, email, full_name, credits, is_admin, is_active, created_at FROM users $where ORDER BY created_at DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $users = $stmt->fetchAll();

        // Add CV count for each user (only fully completed: all sections + ATS score done)
        foreach ($users as &$u) {
            $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM cv_documents WHERE user_id = ? AND cv_data IS NOT NULL AND JSON_EXTRACT(cv_data, '$.lastAtsScore') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(cv_data, '$.lastAtsScore')) != ''");
            $stmt->execute([$u['id']]);
            $u['cv_count'] = $stmt->fetch()['cnt'];
        }

        // Stats
        $stmt = $db->query("SELECT COUNT(*) as cnt FROM cv_documents WHERE DATE(created_at) = CURDATE() AND cv_data IS NOT NULL AND JSON_EXTRACT(cv_data, '$.lastAtsScore') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(cv_data, '$.lastAtsScore')) != ''");
        $cvsToday = $stmt->fetch()['cnt'];
        $stmt = $db->query("SELECT COUNT(*) as cnt FROM cv_documents WHERE cv_data IS NOT NULL AND JSON_EXTRACT(cv_data, '$.lastAtsScore') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(cv_data, '$.lastAtsScore')) != ''");
        $totalCvs = $stmt->fetch()['cnt'];
        $stmt = $db->query("SELECT COUNT(*) as cnt FROM users WHERE is_active = 1");
        $activeUsers = $stmt->fetch()['cnt'];
        $stmt = $db->query("SELECT COALESCE(SUM(credits), 0) as total FROM users");
        $totalCredits = $stmt->fetch()['total'];

        jsonResponse([
            'users' => $users,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit),
            'stats' => [
                'cvs_today' => intval($cvsToday),
                'total_cvs' => intval($totalCvs),
                'total_users' => intval($total),
                'active_users' => intval($activeUsers),
                'total_credits' => intval($totalCredits)
            ]
        ]);
    }

    // GET single user details
    if ($method === 'GET' && $action === 'user') {
        $uid = intval($_GET['id'] ?? 0);
        if (!$uid) jsonResponse(['error' => 'User ID required'], 400);

        $stmt = $db->prepare('SELECT id, email, full_name, credits, is_admin, is_active, created_at, dob, gender FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $user = $stmt->fetch();
        if (!$user) jsonResponse(['error' => 'User not found'], 404);

        $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM cv_documents WHERE user_id = ? AND cv_data IS NOT NULL AND JSON_EXTRACT(cv_data, '$.lastAtsScore') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(cv_data, '$.lastAtsScore')) != ''");
        $stmt->execute([$uid]);
        $user['cv_count'] = $stmt->fetch()['cnt'];

        jsonResponse(['user' => $user]);
    }

    // UPDATE user balance
    if ($method === 'POST' && $action === 'balance') {
        $input = json_decode(file_get_contents('php://input'), true);
        $uid = intval($input['user_id'] ?? 0);
        $operation = $input['operation'] ?? ''; // topup, decrease, set
        $amount = intval($input['amount'] ?? 0);

        if (!$uid || !$operation || $amount < 0) {
            jsonResponse(['error' => 'Invalid parameters'], 400);
        }

        $stmt = $db->prepare('SELECT credits FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $user = $stmt->fetch();
        if (!$user) jsonResponse(['error' => 'User not found'], 404);

        $newCredits = $user['credits'];
        switch ($operation) {
            case 'topup':
                $newCredits += $amount;
                break;
            case 'decrease':
                $newCredits = max(0, $newCredits - $amount);
                break;
            case 'set':
                $newCredits = $amount;
                break;
            default:
                jsonResponse(['error' => 'Invalid operation'], 400);
        }

        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE users SET credits = ? WHERE id = ?');
        $stmt->execute([$newCredits, $uid]);
        $desc = "Admin ({$email}): {$operation} {$amount} credits";
        $creditsUsed = $operation === 'topup' ? -$amount : ($operation === 'decrease' ? $amount : 0);
        $stmt = $db->prepare('INSERT INTO usage_history (user_id, action_type, description, credits_used) VALUES (?, ?, ?, ?)');
        $stmt->execute([$uid, 'admin_adjustment', $desc, $creditsUsed]);
        $db->commit();

        jsonResponse(['success' => true, 'credits' => $newCredits]);
    }

    // TOGGLE active status
    if ($method === 'POST' && $action === 'toggle-active') {
        $input = json_decode(file_get_contents('php://input'), true);
        $uid = intval($input['user_id'] ?? 0);
        if (!$uid) jsonResponse(['error' => 'User ID required'], 400);

        $stmt = $db->prepare('SELECT is_active FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $user = $stmt->fetch();
        if (!$user) jsonResponse(['error' => 'User not found'], 404);

        $newStatus = $user['is_active'] ? 0 : 1;
        $stmt = $db->prepare('UPDATE users SET is_active = ? WHERE id = ?');
        $stmt->execute([$newStatus, $uid]);

        jsonResponse(['success' => true, 'is_active' => $newStatus]);
    }

    // LOGIN AS user (generate token for impersonation)
    if ($method === 'POST' && $action === 'login-as') {
        $input = json_decode(file_get_contents('php://input'), true);
        $uid = intval($input['user_id'] ?? 0);
        if (!$uid) jsonResponse(['error' => 'User ID required'], 400);

        $stmt = $db->prepare('SELECT email, full_name FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $target = $stmt->fetch();
        if (!$target) jsonResponse(['error' => 'User not found'], 404);

        $impToken = generateToken($target['email']);
        jsonResponse([
            'success' => true,
            'token' => $impToken,
            'user' => [
                'email' => $target['email'],
                'fullName' => $target['full_name']
            ]
        ]);
    }

    // DELETE user and all related data
    if ($method === 'POST' && $action === 'delete-user') {
        $input = json_decode(file_get_contents('php://input'), true);
        $uid = intval($input['user_id'] ?? 0);
        if (!$uid) jsonResponse(['error' => 'User ID required'], 400);

        $stmt = $db->prepare('SELECT email, is_admin FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $target = $stmt->fetch();
        if (!$target) jsonResponse(['error' => 'User not found'], 404);
        if ($target['is_admin']) jsonResponse(['error' => 'Cannot delete admin accounts'], 403);

        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM usage_history WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM cv_documents WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM user_photos WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM suggestions WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM payments WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
            $db->commit();
            jsonResponse(['success' => true, 'deleted_email' => $target['email']]);
        } catch (Exception $e) {
            $db->rollBack();
            jsonResponse(['error' => 'Delete failed: ' . $e->getMessage()], 500);
        }
    }

    // GET suggestions list
    if ($method === 'GET' && $action === 'suggestions') {
        $page = max(1, intval($_GET['page'] ?? 1));
        $limit = 25;
        $offset = ($page - 1) * $limit;

        $stmt = $db->prepare('SELECT COUNT(*) as total FROM suggestions');
        $stmt->execute();
        $total = $stmt->fetch()['total'];

        $stmt = $db->prepare('SELECT s.*, u.full_name, u.email as user_email FROM suggestions s LEFT JOIN users u ON s.user_id = u.id ORDER BY s.created_at DESC LIMIT ? OFFSET ?');
        $stmt->execute([$limit, $offset]);
        $suggestions = $stmt->fetchAll();

        jsonResponse([
            'suggestions' => $suggestions,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]);
    }

    // GET pricing settings
    if ($method === 'GET' && $action === 'pricing') {
        $stmt = $db->query("SELECT setting_key, setting_value, updated_at FROM settings WHERE setting_key LIKE 'rate_%' OR setting_key = 'profit_multiplier' ORDER BY setting_key");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $settings = [];
        foreach ($rows as $r) {
            $settings[$r['setting_key']] = ['value' => $r['setting_value'], 'updated_at' => $r['updated_at']];
        }
        jsonResponse(['settings' => $settings]);
    }

    // POST update pricing settings
    if ($method === 'POST' && $action === 'pricing') {
        $input = json_decode(file_get_contents('php://input'), true);
        $updates = $input['settings'] ?? [];
        $allowedKeys = ['profit_multiplier', 'rate_crog_input', 'rate_crog_output', 'rate_claude_input', 'rate_claude_output', 'rate_chatgpt_input', 'rate_chatgpt_output', 'rate_gemini_input', 'rate_gemini_output', 'rate_deepseek_input', 'rate_deepseek_output'];

        $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $updated = 0;
        foreach ($updates as $key => $value) {
            if (in_array($key, $allowedKeys) && is_numeric($value)) {
                $stmt->execute([$key, strval(floatval($value))]);
                $updated++;
            }
        }
        jsonResponse(['success' => true, 'updated' => $updated]);
    }

    // POST fetch latest rates from providers
    if ($method === 'POST' && $action === 'fetch-rates') {
        // Fetch latest pricing from known provider pages
        $latestRates = [];
        $errors = [];

        // Try fetching from OpenAI
        try {
            $ctx = stream_context_create(['http' => ['timeout' => 10, 'header' => 'User-Agent: CloudCV-Admin/1.0']]);
            $html = @file_get_contents('https://openai.com/api/pricing/', false, $ctx);
            if ($html && preg_match('/GPT-4o.*?\$(\d+\.?\d*)\s*\/\s*1M\s*input.*?\$(\d+\.?\d*)\s*\/\s*1M\s*output/is', $html, $m)) {
                $latestRates['rate_chatgpt_input'] = floatval($m[1]);
                $latestRates['rate_chatgpt_output'] = floatval($m[2]);
            }
        } catch (Exception $e) { $errors[] = 'OpenAI: ' . $e->getMessage(); }

        // Try fetching from Anthropic
        try {
            $html = @file_get_contents('https://docs.anthropic.com/en/docs/about-claude/models', false, $ctx);
            if ($html && preg_match('/Claude 3\.5 Sonnet.*?\$(\d+\.?\d*)\s*\/\s*MTok.*?\$(\d+\.?\d*)\s*\/\s*MTok/is', $html, $m)) {
                $latestRates['rate_claude_input'] = floatval($m[1]);
                $latestRates['rate_claude_output'] = floatval($m[2]);
                $latestRates['rate_crog_input'] = floatval($m[1]);
                $latestRates['rate_crog_output'] = floatval($m[2]);
            }
        } catch (Exception $e) { $errors[] = 'Anthropic: ' . $e->getMessage(); }

        // If auto-fetch found rates, update them
        if (!empty($latestRates)) {
            $stmt = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            foreach ($latestRates as $key => $value) {
                $stmt->execute([$key, strval($value)]);
            }
        }

        // Return current known rates for reference (from live pricing pages)
        $knownRates = [
            'claude' => ['input' => 3.00, 'output' => 15.00, 'source' => 'Claude 3.5 Sonnet - anthropic.com/pricing'],
            'chatgpt' => ['input' => 2.50, 'output' => 10.00, 'source' => 'GPT-4o - openai.com/api/pricing'],
            'gemini' => ['input' => 1.25, 'output' => 5.00, 'source' => 'Gemini 1.5 Pro - ai.google.dev/pricing'],
            'deepseek' => ['input' => 0.27, 'output' => 1.10, 'source' => 'DeepSeek V3 - platform.deepseek.com/api-docs/pricing'],
        ];

        jsonResponse([
            'success' => true,
            'auto_updated' => $latestRates,
            'known_rates' => $knownRates,
            'errors' => $errors,
            'message' => empty($latestRates) ? 'Could not auto-fetch. Please update manually using the known rates above.' : 'Rates updated from provider pages.'
        ]);
    }

    // RESET user (delete CVs, cover letters, usage history, reset first_cv_used)
    if ($method === 'POST' && $action === 'reset-user') {
        $input = json_decode(file_get_contents('php://input'), true);
        $uid = intval($input['user_id'] ?? 0);
        if (!$uid) jsonResponse(['error' => 'User ID required'], 400);

        $stmt = $db->prepare('SELECT email FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $target = $stmt->fetch();
        if (!$target) jsonResponse(['error' => 'User not found'], 404);

        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM cv_documents WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM cover_letters WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM usage_history WHERE user_id = ?')->execute([$uid]);
            $db->prepare('UPDATE users SET first_cv_used = 0 WHERE id = ?')->execute([$uid]);
            $db->commit();
            jsonResponse(['success' => true, 'email' => $target['email']]);
        } catch (Exception $e) {
            $db->rollBack();
            jsonResponse(['error' => 'Reset failed: ' . $e->getMessage()], 500);
        }
    }

    // CHANGE admin password
    if ($method === 'POST' && $action === 'change-password') {
        $input = json_decode(file_get_contents('php://input'), true);
        $currentPass = $input['current_password'] ?? '';
        $newPass = $input['new_password'] ?? '';

        if (!$currentPass || !$newPass) {
            jsonResponse(['error' => 'Current and new password are required'], 400);
        }
        if (strlen($newPass) < 6) {
            jsonResponse(['error' => 'New password must be at least 6 characters'], 400);
        }

        $stmt = $db->prepare('SELECT id, password_hash FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $admin = $stmt->fetch();

        if (!$admin || !password_verify($currentPass, $admin['password_hash'])) {
            jsonResponse(['error' => 'Current password is incorrect'], 400);
        }

        $newHash = password_hash($newPass, PASSWORD_DEFAULT);
        $stmt = $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $stmt->execute([$newHash, $admin['id']]);

        jsonResponse(['success' => true]);
    }

    jsonResponse(['error' => 'Invalid action'], 400);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
