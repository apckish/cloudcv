<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/email.php';
handleCors();

// Credit packages ($5 segments - pay as you go)
// Last 2 packages get bonus credits: 3x = +5%, 5x = +10%
$PACKAGES = [
    'basic'    => ['credits' => 50,  'price' => 5.00,  'label' => '1x Recharge'],
    'double'   => ['credits' => 100, 'price' => 10.00, 'label' => '2x Recharge'],
    'triple'   => ['credits' => 158, 'price' => 15.00, 'label' => '3x Recharge'],
    'mega'     => ['credits' => 275, 'price' => 25.00, 'label' => '5x Recharge'],
];

$NOWPAYMENTS_API_KEY = 'YOUR_NOWPAYMENTS_API_KEY';
$NOWPAYMENTS_IPN_SECRET = 'YOUR_NOWPAYMENTS_IPN_SECRET';
$PAYPAL_CLIENT_ID = 'YOUR_PAYPAL_CLIENT_ID';
$PAYPAL_CLIENT_SECRET = 'YOUR_PAYPAL_CLIENT_SECRET';

$action = $_GET['action'] ?? '';

// ── Get packages (public, no auth needed) ──
if ($action === 'packages' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $out = [];
    foreach ($PACKAGES as $key => $pkg) {
        $out[] = ['id' => $key, 'credits' => $pkg['credits'], 'price' => round($pkg['price'], 2), 'label' => $pkg['label']];
    }
    jsonResponse(['packages' => $out]);
}

// ── NOWPayments IPN callback (no auth token — verified by HMAC signature) ──
if ($action === 'crypto-ipn' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    $sig = $_SERVER['HTTP_X_NOWPAYMENTS_SIG'] ?? '';

    $data = json_decode($raw, true);
    if (!$data) {
        error_log('crypto-ipn: invalid JSON body');
        jsonResponse(['error' => 'Invalid body'], 400);
    }
    ksort($data);
    $expectedSig = hash_hmac('sha512', json_encode($data), $NOWPAYMENTS_IPN_SECRET);

    if ($sig !== $expectedSig) {
        error_log('crypto-ipn: signature mismatch');
        jsonResponse(['error' => 'Invalid signature'], 403);
    }

    $paymentStatus = $data['payment_status'] ?? '';
    $invoiceId = $data['invoice_id'] ?? '';
    error_log("crypto-ipn: status=$paymentStatus invoice=$invoiceId");

    if ($paymentStatus === 'finished' || $paymentStatus === 'confirmed') {
        $db = getDB();
        $stmt = $db->prepare('SELECT * FROM payments WHERE payment_id = ? AND payment_method = ? AND status = ?');
        $stmt->execute([$invoiceId, 'crypto', 'pending']);
        $payment = $stmt->fetch();

        if ($payment) {
            $db->beginTransaction();
            $stmt = $db->prepare('UPDATE payments SET status = ? WHERE id = ?');
            $stmt->execute(['completed', $payment['id']]);
            $stmt = $db->prepare('UPDATE users SET credits = credits + ? WHERE id = ?');
            $stmt->execute([$payment['credits'], $payment['user_id']]);
            $stmt = $db->prepare('INSERT INTO usage_history (user_id, action_type, description, credits_used) VALUES (?, ?, ?, ?)');
            $stmt->execute([$payment['user_id'], 'credit_purchase', 'Crypto: ' . $payment['credits'] . ' credits', -$payment['credits']]);
            $db->commit();

            try {
                $stmt = $db->prepare('SELECT email, full_name, credits FROM users WHERE id = ?');
                $stmt->execute([$payment['user_id']]);
                $cryptoUser = $stmt->fetch();
                if ($cryptoUser) {
                    sendTopUpEmail($cryptoUser['email'], $cryptoUser['full_name'], $payment['credits'], $payment['amount'], 'crypto', $cryptoUser['credits']);
                }
            } catch (Exception $emailErr) {
                error_log('Top-up email failed (Crypto): ' . $emailErr->getMessage());
            }
            error_log("crypto-ipn: fulfilled payment #{$payment['id']} — {$payment['credits']} credits");
        } else {
            error_log("crypto-ipn: no matching pending payment for invoice $invoiceId");
        }
    }
    jsonResponse(['success' => true]);
}

// ── All other actions require auth ──
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = str_replace('Bearer ', '', $authHeader);
$email = verifyToken($token);
if (!$email) {
    jsonResponse(['error' => 'Invalid or expired token'], 401);
}

$db = getDB();
$stmt = $db->prepare('SELECT id, credits FROM users WHERE email = ?');
$stmt->execute([$email]);
$user = $stmt->fetch();
if (!$user) jsonResponse(['error' => 'User not found'], 404);
$userId = $user['id'];

try {
    // ── Create PayPal order ──
    if ($action === 'paypal-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $pkgId = $input['package'] ?? '';
        if (!isset($PACKAGES[$pkgId])) jsonResponse(['error' => 'Invalid package'], 400);
        $pkg = $PACKAGES[$pkgId];

        // Get PayPal access token
        $ch = curl_init('https://api-m.paypal.com/v1/oauth2/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_USERPWD => $PAYPAL_CLIENT_ID . ':' . $PAYPAL_CLIENT_SECRET,
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $tokenResp = json_decode(curl_exec($ch), true);
        curl_close($ch);
        if (!isset($tokenResp['access_token'])) {
            jsonResponse(['error' => 'PayPal auth failed'], 500);
        }
        $accessToken = $tokenResp['access_token'];

        // Create order
        $orderData = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => ['currency_code' => 'USD', 'value' => number_format($pkg['price'], 2, '.', '')],
                'description' => $pkg['label'] . ' - ' . $pkg['credits'] . ' AI Credits',
            ]],
        ];
        $ch = curl_init('https://api-m.paypal.com/v2/checkout/orders');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($orderData),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $accessToken,
            ],
        ]);
        $orderResp = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (!isset($orderResp['id'])) {
            jsonResponse(['error' => 'Failed to create PayPal order', 'details' => $orderResp], 500);
        }

        // Save pending payment
        $stmt = $db->prepare('INSERT INTO payments (user_id, payment_method, payment_id, package, credits, amount, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, 'paypal', $orderResp['id'], $pkgId, $pkg['credits'], $pkg['price'], 'pending']);

        jsonResponse(['orderID' => $orderResp['id']]);
    }

    // ── Capture PayPal order (after user approves) ──
    if ($action === 'paypal-capture' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $orderID = $input['orderID'] ?? '';
        if (!$orderID) jsonResponse(['error' => 'Order ID required'], 400);

        // Get access token
        $ch = curl_init('https://api-m.paypal.com/v1/oauth2/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_USERPWD => $PAYPAL_CLIENT_ID . ':' . $PAYPAL_CLIENT_SECRET,
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $tokenResp = json_decode(curl_exec($ch), true);
        curl_close($ch);
        $accessToken = $tokenResp['access_token'] ?? '';

        // Capture
        $ch = curl_init("https://api-m.paypal.com/v2/checkout/orders/{$orderID}/capture");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '{}',
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $accessToken,
            ],
        ]);
        $captureResp = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (($captureResp['status'] ?? '') !== 'COMPLETED') {
            jsonResponse(['error' => 'Payment not completed', 'details' => $captureResp], 400);
        }

        // Find pending payment and fulfill
        $stmt = $db->prepare('SELECT * FROM payments WHERE payment_id = ? AND user_id = ? AND status = ?');
        $stmt->execute([$orderID, $userId, 'pending']);
        $payment = $stmt->fetch();
        if (!$payment) jsonResponse(['error' => 'Payment record not found'], 404);

        $db->beginTransaction();
        $stmt = $db->prepare('UPDATE payments SET status = ? WHERE id = ?');
        $stmt->execute(['completed', $payment['id']]);
        $stmt = $db->prepare('UPDATE users SET credits = credits + ? WHERE id = ?');
        $stmt->execute([$payment['credits'], $userId]);
        $stmt = $db->prepare('INSERT INTO usage_history (user_id, action_type, description, credits_used) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, 'credit_purchase', 'PayPal: ' . $payment['credits'] . ' credits (' . $PACKAGES[$payment['package']]['label'] . ')', -$payment['credits']]);
        $db->commit();

        $stmt = $db->prepare('SELECT credits, full_name FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $userRow = $stmt->fetch();
        $newCredits = $userRow['credits'];

        // Send top-up confirmation email
        try {
            sendTopUpEmail($email, $userRow['full_name'], $payment['credits'], $payment['amount'], 'paypal', $newCredits);
        } catch (Exception $emailErr) {
            error_log('Top-up email failed (PayPal): ' . $emailErr->getMessage());
        }

        jsonResponse(['success' => true, 'credits' => $newCredits]);
    }

    // ── Create NOWPayments invoice (crypto) ──
    if ($action === 'crypto-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $pkgId = $input['package'] ?? '';
        if (!isset($PACKAGES[$pkgId])) jsonResponse(['error' => 'Invalid package'], 400);
        $pkg = $PACKAGES[$pkgId];

        $invoiceData = [
            'price_amount' => $pkg['price'],
            'price_currency' => 'usd',
            'order_id' => 'cv_' . $userId . '_' . time(),
            'order_description' => $pkg['label'] . ' - ' . $pkg['credits'] . ' AI Credits',
            'ipn_callback_url' => 'https://cloudcv.ai/api/payment.php?action=crypto-ipn',
            'success_url' => 'https://cloudcv.ai/dashboard/?payment=success',
            'cancel_url' => 'https://cloudcv.ai/dashboard/?payment=cancelled',
        ];

        $ch = curl_init('https://api.nowpayments.io/v1/invoice');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($invoiceData),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-api-key: ' . $NOWPAYMENTS_API_KEY,
            ],
        ]);
        $invoiceResp = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (!isset($invoiceResp['id'])) {
            jsonResponse(['error' => 'Failed to create crypto invoice', 'details' => $invoiceResp], 500);
        }

        // Save pending payment
        $stmt = $db->prepare('INSERT INTO payments (user_id, payment_method, payment_id, package, credits, amount, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, 'crypto', $invoiceResp['id'], $pkgId, $pkg['credits'], $pkg['price'], 'pending']);

        jsonResponse(['invoice_url' => $invoiceResp['invoice_url'], 'invoice_id' => $invoiceResp['id']]);
    }


    // ── Payment history ──
    if ($action === 'history' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $db->prepare('SELECT payment_method, package, credits, amount, currency, status, created_at FROM payments WHERE user_id = ? ORDER BY created_at DESC LIMIT 50');
        $stmt->execute([$userId]);
        $payments = $stmt->fetchAll();
        jsonResponse(['payments' => $payments]);
    }

    jsonResponse(['error' => 'Invalid action'], 400);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
