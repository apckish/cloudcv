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

$NOWPAYMENTS_API_KEY = 'HZ9TPCP-CNAM9JT-K6FKHFH-JA8KFVX';
$NOWPAYMENTS_IPN_SECRET = '4b0cc79e-859a-484a-9c97-e74007f11b04';
$PAYPAL_CLIENT_ID = 'AfO1-l5uKv1uQwNu6G5GOhItUNwKKxIs6yq9kbRVpwlQdNWz99W1zXmT5mDSgqOg_pL7EOgMzH6zOigi';
$PAYPAL_CLIENT_SECRET = 'EKILzL-QmJI0ne_Xcx1woqdOunwm_pdmJpnPZJckwv5_1T8e_SAp88VeDR7gi7oOVU_FSq9eGPAoLGc2';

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

            if ($payment['package'] === 'certificate') {
                // Certificate purchase — mark cert as completed
                $stmt = $db->prepare("UPDATE certificates SET status = 'completed' WHERE payment_id = ? AND user_id = ?");
                $stmt->execute([$invoiceId, $payment['user_id']]);
                $db->commit();

                try {
                    $stmt = $db->prepare('SELECT email, full_name FROM users WHERE id = ?');
                    $stmt->execute([$payment['user_id']]);
                    $certUser = $stmt->fetch();
                    $stmt = $db->prepare('SELECT cert_name FROM certificates WHERE payment_id = ?');
                    $stmt->execute([$invoiceId]);
                    $certRow = $stmt->fetch();
                    if ($certUser && $certRow) {
                        sendBrevoEmail($certUser['email'], $certUser['full_name'], 'Certificate Ready - CloudCV',
                            '<div style="font-family:Inter,sans-serif;max-width:500px;margin:0 auto;padding:20px">' .
                            '<h2 style="color:#6B2FA0">Certificate Ready!</h2>' .
                            '<p>Hi ' . htmlspecialchars($certUser['full_name']) . ',</p>' .
                            '<p>Your certificate for <b>' . htmlspecialchars($certRow['cert_name']) . '</b> is ready to download.</p>' .
                            '<p><a href="https://cloudcv.ai/dashboard/?tab=certificate" style="color:#6B2FA0">Go to Dashboard</a></p>' .
                            '</div>'
                        );
                    }
                } catch (Exception $e) { error_log('Cert email failed: ' . $e->getMessage()); }
                error_log("crypto-ipn: certificate payment fulfilled #{$payment['id']}");
            } else {
                // Regular credit top-up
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
            }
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

    // ═══════════════════════════════════════════
    // CERTIFICATE PURCHASE ($10 fixed)
    // ═══════════════════════════════════════════
    $CERT_PRICE = 10.00;

    // ── Certificate: Create PayPal order ──
    if ($action === 'cert-paypal-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $certName = trim($input['name'] ?? '');
        if (!$certName) jsonResponse(['error' => 'Name is required'], 400);

        $ch = curl_init('https://api-m.paypal.com/v1/oauth2/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_USERPWD => $PAYPAL_CLIENT_ID . ':' . $PAYPAL_CLIENT_SECRET,
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $tokenResp = json_decode(curl_exec($ch), true); curl_close($ch);
        if (!isset($tokenResp['access_token'])) jsonResponse(['error' => 'PayPal auth failed'], 500);

        $orderData = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => ['currency_code' => 'USD', 'value' => number_format($CERT_PRICE, 2, '.', '')],
                'description' => 'Professional Certificate for ' . $certName,
            ]],
        ];
        $ch = curl_init('https://api-m.paypal.com/v2/checkout/orders');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($orderData),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $tokenResp['access_token']],
        ]);
        $orderResp = json_decode(curl_exec($ch), true); curl_close($ch);
        if (!isset($orderResp['id'])) jsonResponse(['error' => 'Failed to create PayPal order'], 500);

        $stmt = $db->prepare('INSERT INTO payments (user_id, payment_method, payment_id, package, credits, amount, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, 'paypal', $orderResp['id'], 'certificate', 0, $CERT_PRICE, 'pending']);

        jsonResponse(['orderID' => $orderResp['id']]);
    }

    // ── Certificate: Capture PayPal order ──
    if ($action === 'cert-paypal-capture' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $orderID = $input['orderID'] ?? '';
        $certName = trim($input['name'] ?? '');
        if (!$orderID) jsonResponse(['error' => 'Order ID required'], 400);
        if (!$certName) jsonResponse(['error' => 'Name is required'], 400);

        $ch = curl_init('https://api-m.paypal.com/v1/oauth2/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_USERPWD => $PAYPAL_CLIENT_ID . ':' . $PAYPAL_CLIENT_SECRET,
            CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $tokenResp = json_decode(curl_exec($ch), true); curl_close($ch);
        $accessToken = $tokenResp['access_token'] ?? '';

        $ch = curl_init("https://api-m.paypal.com/v2/checkout/orders/{$orderID}/capture");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '{}',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $accessToken],
        ]);
        $captureResp = json_decode(curl_exec($ch), true); curl_close($ch);

        if (($captureResp['status'] ?? '') !== 'COMPLETED') {
            jsonResponse(['error' => 'Payment not completed', 'details' => $captureResp], 400);
        }

        // Mark payment complete
        $stmt = $db->prepare('UPDATE payments SET status = ? WHERE payment_id = ? AND user_id = ?');
        $stmt->execute(['completed', $orderID, $userId]);

        // Save certificate record
        $certNumber = trim($input['cert_number'] ?? '');
        $accredNumber = trim($input['accred_number'] ?? '');
        $stmt = $db->prepare('INSERT INTO certificates (user_id, cert_name, cert_number, accred_number, payment_id) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $certName, $certNumber, $accredNumber, $orderID]);

        // Send confirmation email
        try {
            $stmt = $db->prepare('SELECT full_name FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $userName = $stmt->fetch()['full_name'] ?? $email;
            sendBrevoEmail($email, $userName, 'Certificate Purchase Confirmed - CloudCV',
                '<div style="font-family:Inter,sans-serif;max-width:500px;margin:0 auto;padding:20px">' .
                '<h2 style="color:#6B2FA0">Certificate Ready!</h2>' .
                '<p>Hi ' . htmlspecialchars($userName) . ',</p>' .
                '<p>Your professional certificate for <b>' . htmlspecialchars($certName) . '</b> has been purchased successfully.</p>' .
                '<p>You can download it anytime from your <a href="https://cloudcv.ai/dashboard/?tab=certificate" style="color:#6B2FA0">Dashboard</a>.</p>' .
                '<p style="color:#6b7280;font-size:13px">Amount paid: $' . number_format($CERT_PRICE, 2) . '</p>' .
                '</div>'
            );
        } catch (Exception $e) { /* email failure doesn't break flow */ }

        jsonResponse(['success' => true]);
    }

    // ── Certificate: Create crypto payment ──
    if ($action === 'cert-crypto-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        $certName = trim($input['name'] ?? '');
        if (!$certName) jsonResponse(['error' => 'Name is required'], 400);

        $invoiceData = [
            'price_amount' => $CERT_PRICE,
            'price_currency' => 'usd',
            'order_id' => 'cert_' . $userId . '_' . time(),
            'order_description' => 'Professional Certificate for ' . $certName,
            'ipn_callback_url' => 'https://cloudcv.ai/api/payment.php?action=crypto-ipn',
            'success_url' => 'https://cloudcv.ai/dashboard/?tab=certificate&payment=success',
            'cancel_url' => 'https://cloudcv.ai/dashboard/?tab=certificate&payment=cancelled',
        ];

        $ch = curl_init('https://api.nowpayments.io/v1/invoice');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($invoiceData),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-api-key: ' . $NOWPAYMENTS_API_KEY],
        ]);
        $invoiceResp = json_decode(curl_exec($ch), true); curl_close($ch);
        if (!isset($invoiceResp['id'])) jsonResponse(['error' => 'Failed to create crypto invoice'], 500);

        $stmt = $db->prepare('INSERT INTO payments (user_id, payment_method, payment_id, package, credits, amount, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, 'crypto', $invoiceResp['id'], 'certificate', 0, $CERT_PRICE, 'pending']);

        // Store cert name for when IPN callback confirms payment
        $certNumber = trim($input['cert_number'] ?? '');
        $accredNumber = trim($input['accred_number'] ?? '');
        $stmt = $db->prepare('INSERT INTO certificates (user_id, cert_name, cert_number, accred_number, payment_id, status) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $certName, $certNumber, $accredNumber, $invoiceResp['id'], 'pending']);

        jsonResponse(['invoice_url' => $invoiceResp['invoice_url'], 'invoice_id' => $invoiceResp['id']]);
    }

    // ── Certificate: List user's certificates ──
    if ($action === 'cert-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $db->prepare("SELECT id, cert_name, cert_number, accred_number, created_at FROM certificates WHERE user_id = ? AND (status = 'completed' OR status IS NULL) ORDER BY created_at DESC");
        $stmt->execute([$userId]);
        $certs = $stmt->fetchAll();
        jsonResponse(['certificates' => $certs]);
    }

    jsonResponse(['error' => 'Invalid action'], 400);
} catch (Exception $e) {
    jsonResponse(['error' => 'Server error: ' . $e->getMessage()], 500);
}
