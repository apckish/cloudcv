<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/email.php';
handleCors();

// Pricing model:
// - $1 USD = 10 credits
// - User is charged (profit_multiplier)× our actual API cost
// - Formula: credits = actual_cost_USD × profit_multiplier × 10
// - Rates and multiplier stored in DB settings table (admin-editable)

function loadPricingSettings() {
    static $cache = null;
    if ($cache !== null) return $cache;
    try {
        $db = getDB();
        $stmt = $db->query("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'rate_%' OR setting_key = 'profit_multiplier'");
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $cache = $rows;
    } catch (Exception $e) {
        $cache = [];
    }
    return $cache;
}

function getModelRates() {
    $s = loadPricingSettings();
    return [
        'crog'     => ['input' => floatval($s['rate_crog_input'] ?? 3.00),    'output' => floatval($s['rate_crog_output'] ?? 15.00)],
        'claude'   => ['input' => floatval($s['rate_claude_input'] ?? 3.00),   'output' => floatval($s['rate_claude_output'] ?? 15.00)],
        'chatgpt'  => ['input' => floatval($s['rate_chatgpt_input'] ?? 2.50),  'output' => floatval($s['rate_chatgpt_output'] ?? 10.00)],
        'gemini'   => ['input' => floatval($s['rate_gemini_input'] ?? 1.25),   'output' => floatval($s['rate_gemini_output'] ?? 5.00)],
        'deepseek' => ['input' => floatval($s['rate_deepseek_input'] ?? 0.27), 'output' => floatval($s['rate_deepseek_output'] ?? 1.10)],
    ];
}

function getProfitMultiplier() {
    $s = loadPricingSettings();
    return floatval($s['profit_multiplier'] ?? 5);
}

// Minimum credit cost per request (floor)
$MIN_COST = [
    'crog' => 1,
    'claude' => 1,
    'chatgpt' => 1,
    'gemini' => 1,
    'deepseek' => 1,
];

function calculateCost($model, $inputTokens, $outputTokens) {
    global $MIN_COST;
    $rates = getModelRates();
    $multiplier = getProfitMultiplier();
    $modelRates = $rates[$model] ?? ['input' => 3.00, 'output' => 15.00];
    $min = $MIN_COST[$model] ?? 1;
    // Actual cost in USD: (tokens / 1M) × rate_per_M
    $actualCostUSD = ($inputTokens / 1000000) * $modelRates['input'] + ($outputTokens / 1000000) * $modelRates['output'];
    // Credits = actual cost × multiplier × 10 (credits per dollar)
    $cost = round($actualCostUSD * $multiplier * 10, 3);
    return max($min, $cost);
}

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = str_replace('Bearer ', '', $authHeader);
$email = verifyToken($token);

if (!$email) {
    jsonResponse(['error' => 'Invalid or expired token'], 401);
}

try {
    $db = getDB();
    $stmt = $db->prepare('SELECT id, credits, first_cv_used, full_name, low_balance_notified FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) jsonResponse(['error' => 'User not found'], 404);
    $userId = $user['id'];

    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? 'balance';

    // GET credit balance
    if ($method === 'GET' && $action === 'balance') {
        jsonResponse(['credits' => round(floatval($user['credits']), 3), 'first_cv_used' => (bool)$user['first_cv_used']]);
    }

    // GET usage history
    if ($method === 'GET' && $action === 'history') {
        $page = max(1, intval($_GET['page'] ?? 1));
        $limit = 20;
        $offset = ($page - 1) * $limit;

        $stmt = $db->prepare('SELECT COUNT(*) as total FROM usage_history WHERE user_id = ?');
        $stmt->execute([$userId]);
        $total = $stmt->fetch()['total'];

        $stmt = $db->prepare('SELECT action_type, description, credits_used, created_at FROM usage_history WHERE user_id = ? ORDER BY created_at DESC LIMIT ' . intval($limit) . ' OFFSET ' . intval($offset));
        $stmt->execute([$userId]);
        $history = $stmt->fetchAll();

        jsonResponse([
            'history' => $history,
            'total' => $total,
            'page' => $page,
            'pages' => ceil($total / $limit)
        ]);
    }

    // POST: check if can use AI (pre-check before calling worker)
    if ($method === 'POST' && $action === 'check') {
        $input = json_decode(file_get_contents('php://input'), true);
        $model = $input['model'] ?? 'crog';

        // Check if user has enough credits (at least minimum cost)
        $min = $MIN_COST[$model] ?? 1;
        if ($user['credits'] < $min) {
            jsonResponse(['allowed' => false, 'error' => 'Insufficient credits', 'credits' => round(floatval($user['credits']), 3), 'needed' => $min]);
        }

        jsonResponse(['allowed' => true, 'free' => false, 'credits' => round(floatval($user['credits']), 3)]);
    }

    // POST: deduct credits after AI usage (called after successful AI call)
    if ($method === 'POST' && $action === 'use') {
        $input = json_decode(file_get_contents('php://input'), true);
        $actionType = $input['action_type'] ?? 'ai_generation';
        $description = $input['description'] ?? '';
        $model = $input['model'] ?? 'crog';
        $inputTokens = intval($input['input_tokens'] ?? 0);
        $outputTokens = intval($input['output_tokens'] ?? 0);

        // Calculate cost based on actual token usage (10x our actual cost)
        $cost = 0;
        if ($inputTokens > 0 || $outputTokens > 0) {
            $cost = calculateCost($model, $inputTokens, $outputTokens);
        } else {
            // Fallback: use minimum cost for model if no token info
            $cost = $MIN_COST[$model] ?? 2;
        }

        if ($user['credits'] < $cost) {
            jsonResponse(['error' => 'Insufficient credits', 'credits' => round(floatval($user['credits']), 3), 'cost' => $cost], 402);
        }

        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE users SET credits = credits - ? WHERE id = ? AND credits >= ?');
        $stmt->execute([$cost, $userId, $cost]);
        if ($stmt->rowCount() === 0) {
            $db->rollBack();
            jsonResponse(['error' => 'Insufficient credits'], 402);
        }
        $stmt = $db->prepare('INSERT INTO usage_history (user_id, action_type, description, credits_used) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $actionType, $description, $cost]);
        $db->commit();

        $stmt = $db->prepare('SELECT credits FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $newCredits = round(floatval($stmt->fetch()['credits']), 3);

        // Check low balance and send notification
        if ($newCredits < 30 && !$user['low_balance_notified']) {
            sendLowBalanceEmail($email, $user['full_name'], $newCredits);
            $db->prepare('UPDATE users SET low_balance_notified = 1 WHERE id = ?')->execute([$userId]);
        }
        // Reset notification flag when they top up above threshold
        if ($newCredits >= 30 && $user['low_balance_notified']) {
            $db->prepare('UPDATE users SET low_balance_notified = 0 WHERE id = ?')->execute([$userId]);
        }

        jsonResponse(['success' => true, 'credits' => $newCredits, 'cost' => $cost]);
    }

    // POST: mark first CV as used
    if ($method === 'POST' && $action === 'mark_first_cv') {
        $db->prepare('UPDATE users SET first_cv_used = 1 WHERE id = ?')->execute([$userId]);
        jsonResponse(['success' => true]);
    }

    // POST: add credits (for admin/payment processing)
    if ($method === 'POST' && $action === 'topup') {
        $input = json_decode(file_get_contents('php://input'), true);
        $amount = max(1, intval($input['amount'] ?? 0));
        $package = $input['package'] ?? 'manual';

        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE users SET credits = credits + ? WHERE id = ?');
        $stmt->execute([$amount, $userId]);
        $stmt = $db->prepare('INSERT INTO usage_history (user_id, action_type, description, credits_used) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, 'credit_purchase', 'Purchased ' . $amount . ' credits (' . $package . ')', -$amount]);
        $db->commit();

        // Reset low balance notification
        $db->prepare('UPDATE users SET low_balance_notified = 0 WHERE id = ?')->execute([$userId]);

        $stmt = $db->prepare('SELECT credits FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $newCredits = $stmt->fetch()['credits'];
        jsonResponse(['success' => true, 'credits' => $newCredits]);
    }

    jsonResponse(['error' => 'Invalid action'], 400);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
