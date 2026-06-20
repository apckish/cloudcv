<?php
/**
 * Brevo (Sendinblue) Email Utility for CloudCV
 * Uses Brevo Transactional Email API v3
 */

define('BREVO_API_KEY', getenv('BREVO_API_KEY') ?: 'YOUR_BREVO_API_KEY');
define('FROM_EMAIL', 'info@tutoo.org');
define('FROM_NAME', 'CloudCV');
define('SUPPORT_EMAIL', 'support@cloudcv.ai');

function sendBrevoEmail($to, $toName, $subject, $htmlContent, $attachments = []) {
    $apiKey = BREVO_API_KEY;
    if (!$apiKey) {
        error_log('BREVO_API_KEY not configured');
        return false;
    }

    $payload = [
        'sender' => ['name' => FROM_NAME, 'email' => FROM_EMAIL],
        'to' => [['email' => $to, 'name' => $toName ?: $to]],
        'subject' => $subject,
        'htmlContent' => $htmlContent,
    ];

    if (!empty($attachments)) {
        $payload['attachment'] = $attachments;
    }

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'api-key: ' . $apiKey,
            'content-type: application/json',
        ],
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300) {
        error_log("Brevo email sent OK to $to: HTTP $httpCode - $response");
        return true;
    }
    error_log("Brevo email failed to $to: HTTP $httpCode - curl_error: $curlErr - response: $response - api_key_len: " . strlen($apiKey));
    return false;
}

function emailTemplate($title, $bodyHtml, $preheader = '') {
    $year = date('Y');
    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="X-UA-Compatible" content="IE=edge">
<title>' . htmlspecialchars($title) . '</title>
<!--[if mso]><noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript><![endif]-->
<style>@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap");*{margin:0;padding:0}body,table,td{font-family:"Inter",-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}img{border:0;display:block;outline:none}a{color:#6B2FA0;text-decoration:none}</style>
</head>
<body style="margin:0;padding:0;background-color:#f0edf5;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%">
' . ($preheader ? '<div style="display:none;max-height:0;overflow:hidden;font-size:1px;line-height:1px;color:#f0edf5">' . htmlspecialchars($preheader) . '</div>' : '') . '
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f0edf5;padding:48px 16px">
<tr><td align="center">

<!-- Logo -->
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px">
<tr><td align="center" style="padding:0 0 32px">
<a href="https://cloudcv.ai" style="display:inline-block">
<table role="presentation" cellpadding="0" cellspacing="0"><tr>
<td style="width:36px;height:36px;vertical-align:middle"><img src="https://cloudcv.ai/logo.png" alt="CloudCV" width="36" height="auto" style="display:block;width:36px;height:auto"></td>
<td style="padding-left:10px;font-size:20px;font-weight:700;color:#2D1150;letter-spacing:-0.3px">cloud<span style="color:#6B2FA0">cv</span>.ai</td>
</tr></table>
</a>
</td></tr>
</table>

<!-- Card -->
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 4px 6px rgba(45,17,80,0.04),0 12px 32px rgba(45,17,80,0.08)">

<!-- Purple accent bar -->
<tr><td style="height:4px;background:linear-gradient(90deg,#6B2FA0 0%,#9B59B6 50%,#FF6B6B 100%);font-size:0;line-height:0">&nbsp;</td></tr>

<!-- Body -->
<tr><td style="padding:40px 44px 36px">
<h1 style="margin:0 0 24px;color:#1a1a2e;font-size:22px;font-weight:700;line-height:1.3">' . $title . '</h1>
' . $bodyHtml . '
</td></tr>

<!-- Divider -->
<tr><td style="padding:0 44px"><div style="height:1px;background:#e8e4ef"></div></td></tr>

<!-- Footer -->
<tr><td style="padding:28px 44px 32px;text-align:center">
<p style="margin:0 0 6px;color:#8b7fa3;font-size:12px;line-height:1.5">Need help? Contact us at <a href="mailto:support@cloudcv.ai" style="color:#6B2FA0;font-weight:500">support@cloudcv.ai</a></p>
<p style="margin:0;color:#b0a7c0;font-size:11px;line-height:1.5">&copy; ' . $year . ' CloudCV &middot; AI-Powered Resume Builder &middot; <a href="https://cloudcv.ai" style="color:#6B2FA0">cloudcv.ai</a></p>
</td></tr>

</table>

</td></tr>
</table>
</body></html>';
}

function sendVerificationEmail($email, $name, $token) {
    $verifyUrl = 'https://cloudcv.ai/api/verify.php?token=' . urlencode($token);
    $firstName = explode(' ', trim($name ?: 'there'))[0];
    $html = emailTemplate('Verify your email address', '
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 20px">Hi ' . htmlspecialchars($firstName) . ',</p>
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 24px">Welcome to <strong style="color:#1a1a2e">CloudCV</strong> — the AI-powered resume builder trusted by professionals worldwide. To get started, please verify your email address.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:8px 0 28px">
<a href="' . $verifyUrl . '" style="display:inline-block;padding:14px 44px;background:#6B2FA0;color:#ffffff;border-radius:10px;font-size:15px;font-weight:600;letter-spacing:0.2px;text-decoration:none;box-shadow:0 4px 14px rgba(107,47,160,0.3)">Verify Email Address</a>
</td></tr></table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:10px;margin-bottom:8px"><tr><td style="padding:16px 20px">
<p style="color:#6b7280;font-size:13px;line-height:1.5;margin:0">Button not working? Copy and paste this link into your browser:</p>
<p style="margin:6px 0 0"><a href="' . $verifyUrl . '" style="color:#6B2FA0;font-size:12px;word-break:break-all;font-weight:500">' . $verifyUrl . '</a></p>
</td></tr></table>

<p style="color:#9ca3af;font-size:12px;margin:16px 0 0;text-align:center">This link expires in 24 hours. If you didn\'t create an account, you can ignore this email.</p>
', 'Please verify your email to start building your CV');
    return sendBrevoEmail($email, $name, 'Verify your email - CloudCV', $html);
}

function sendWelcomeEmail($email, $name) {
    $firstName = explode(' ', trim($name ?: 'there'))[0];
    $html = emailTemplate('Welcome to CloudCV!', '
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 20px">Hi ' . htmlspecialchars($firstName) . ',</p>
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 24px">Your email is verified and your account is all set. You\'re ready to create professional, ATS-optimized resumes powered by AI.</p>

<!-- Feature grid -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 28px">
<tr>
<td width="50%" style="padding:0 8px 12px 0;vertical-align:top">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:10px"><tr><td style="padding:16px 18px">
<p style="margin:0 0 4px;font-size:18px">&#9997;&#65039;</p>
<p style="margin:0 0 2px;color:#1a1a2e;font-size:13px;font-weight:600">AI CV Builder</p>
<p style="margin:0;color:#6b7280;font-size:12px;line-height:1.4">First CV is free</p>
</td></tr></table>
</td>
<td width="50%" style="padding:0 0 12px 8px;vertical-align:top">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:10px"><tr><td style="padding:16px 18px">
<p style="margin:0 0 4px;font-size:18px">&#127760;</p>
<p style="margin:0 0 2px;color:#1a1a2e;font-size:13px;font-weight:600">AI Translation</p>
<p style="margin:0;color:#6b7280;font-size:12px;line-height:1.4">Any language, instantly</p>
</td></tr></table>
</td>
</tr>
<tr>
<td width="50%" style="padding:0 8px 0 0;vertical-align:top">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:10px"><tr><td style="padding:16px 18px">
<p style="margin:0 0 4px;font-size:18px">&#128247;</p>
<p style="margin:0 0 2px;color:#1a1a2e;font-size:13px;font-weight:600">AI Photo Studio</p>
<p style="margin:0;color:#6b7280;font-size:12px;line-height:1.4">Professional headshots</p>
</td></tr></table>
</td>
<td width="50%" style="padding:0 0 0 8px;vertical-align:top">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:10px"><tr><td style="padding:16px 18px">
<p style="margin:0 0 4px;font-size:18px">&#129302;</p>
<p style="margin:0 0 2px;color:#1a1a2e;font-size:13px;font-weight:600">5 AI Models</p>
<p style="margin:0;color:#6b7280;font-size:12px;line-height:1.4">Choose your favourite</p>
</td></tr></table>
</td>
</tr>
</table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:0 0 8px">
<a href="https://cloudcv.ai/builder/" style="display:inline-block;padding:14px 44px;background:#6B2FA0;color:#ffffff;border-radius:10px;font-size:15px;font-weight:600;letter-spacing:0.2px;text-decoration:none;box-shadow:0 4px 14px rgba(107,47,160,0.3)">Start Building Your CV</a>
</td></tr></table>

<p style="color:#6b7280;font-size:13px;margin:16px 0 0;text-align:center">Your first CV generation is completely free — no credits needed.</p>
', 'Your account is ready — start building your AI-powered CV');
    return sendBrevoEmail($email, $name, 'Welcome to CloudCV!', $html);
}

function sendPasswordResetEmail($email, $name, $token) {
    $resetUrl = 'https://cloudcv.ai/reset-password?token=' . urlencode($token);
    $firstName = explode(' ', trim($name ?: 'there'))[0];
    $html = emailTemplate('Reset your password', '
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 20px">Hi ' . htmlspecialchars($firstName) . ',</p>
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 24px">We received a request to reset the password for your CloudCV account. Click the button below to choose a new password.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:8px 0 28px">
<a href="' . $resetUrl . '" style="display:inline-block;padding:14px 44px;background:#6B2FA0;color:#ffffff;border-radius:10px;font-size:15px;font-weight:600;letter-spacing:0.2px;text-decoration:none;box-shadow:0 4px 14px rgba(107,47,160,0.3)">Reset Password</a>
</td></tr></table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fef8f0;border-radius:10px;border-left:3px solid #f59e0b;margin-bottom:8px"><tr><td style="padding:14px 18px">
<p style="color:#92400e;font-size:13px;line-height:1.5;margin:0"><strong>Didn\'t request this?</strong> If you didn\'t ask to reset your password, you can safely ignore this email. Your password will remain unchanged.</p>
</td></tr></table>

<p style="color:#9ca3af;font-size:12px;margin:16px 0 0;text-align:center">This link expires in 1 hour for your security.</p>
', 'Reset your CloudCV password');
    return sendBrevoEmail($email, $name, 'Reset your password - CloudCV', $html);
}

function sendLowBalanceEmail($email, $name, $credits) {
    $firstName = explode(' ', trim($name ?: 'there'))[0];
    $html = emailTemplate('Your credits are running low', '
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 20px">Hi ' . htmlspecialchars($firstName) . ',</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fef2f2;border-radius:12px;margin:0 0 24px"><tr><td align="center" style="padding:24px">
<p style="margin:0 0 4px;color:#991b1b;font-size:32px;font-weight:700">' . $credits . '</p>
<p style="margin:0;color:#b91c1c;font-size:14px;font-weight:500">credits remaining</p>
</td></tr></table>

<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 24px">Your CloudCV credit balance is getting low. Top up now to keep using AI features — CV generation, translation, and photo enhancement — without interruption.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:0 0 8px">
<a href="https://cloudcv.ai/dashboard/?tab=credits" style="display:inline-block;padding:14px 44px;background:#6B2FA0;color:#ffffff;border-radius:10px;font-size:15px;font-weight:600;letter-spacing:0.2px;text-decoration:none;box-shadow:0 4px 14px rgba(107,47,160,0.3)">Top Up Credits</a>
</td></tr></table>

<p style="color:#6b7280;font-size:13px;margin:16px 0 0;text-align:center">Recharge starts at just $5.</p>
', 'Your CloudCV credits are running low');
    return sendBrevoEmail($email, $name, 'Your CloudCV credits are running low', $html);
}

function sendCvPdfEmail($email, $name, $pdfBase64, $cvTitle) {
    $firstName = explode(' ', trim($name ?: 'there'))[0];
    $html = emailTemplate('Your CV is ready', '
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 20px">Hi ' . htmlspecialchars($firstName) . ',</p>
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 24px">Your CV is attached to this email as a PDF. Here are the details:</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:12px;margin:0 0 24px"><tr><td style="padding:20px 24px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td style="padding:0 0 8px"><span style="color:#6b7280;font-size:12px;font-weight:500;text-transform:uppercase;letter-spacing:0.5px">Document</span></td></tr>
<tr><td style="padding:0 0 4px"><p style="margin:0;color:#1a1a2e;font-size:16px;font-weight:600">' . htmlspecialchars($cvTitle) . '</p></td></tr>
<tr><td><p style="margin:0;color:#6b7280;font-size:13px">PDF format &middot; Attached below</p></td></tr>
</table>
</td></tr></table>

<p style="color:#6b7280;font-size:13px;margin:0">You can always access and edit your CVs from your <a href="https://cloudcv.ai/dashboard/" style="color:#6B2FA0;font-weight:500">dashboard</a>.</p>
', 'Your CV "' . $cvTitle . '" is attached');
    $attachments = [[
        'content' => $pdfBase64,
        'name' => preg_replace('/[^a-zA-Z0-9_\-\. ]/', '', $cvTitle) . '.pdf',
    ]];
    return sendBrevoEmail($email, $name, 'Your CV: ' . $cvTitle, $html, $attachments);
}

function sendCvReadyEmail($email, $name, $cvTitle, $cvId) {
    $firstName = explode(' ', trim($name ?: 'there'))[0];
    $editLink = "https://cloudcv.ai/builder/?cv=$cvId";
    $html = emailTemplate('Your CV is Ready!', '
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 20px">Hi ' . htmlspecialchars($firstName) . ',</p>
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 24px">Great news — your CV has been generated and is ready for you to review and edit!</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:12px;margin:0 0 24px"><tr><td style="padding:20px 24px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td style="padding:0 0 8px"><span style="color:#6b7280;font-size:12px;font-weight:500;text-transform:uppercase;letter-spacing:0.5px">Your CV</span></td></tr>
<tr><td style="padding:0 0 4px"><p style="margin:0;color:#1a1a2e;font-size:16px;font-weight:700">' . htmlspecialchars($cvTitle) . '</p></td></tr>
<tr><td><p style="margin:0;color:#6b7280;font-size:13px">Generated by AI &middot; Ready to edit</p></td></tr>
</table>
</td></tr></table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px"><tr><td style="text-align:center;padding:0">
<a href="' . $editLink . '" style="display:inline-block;padding:14px 36px;background:linear-gradient(135deg,#6B2FA0,#8B3FC0);color:#ffffff;text-decoration:none;border-radius:10px;font-weight:700;font-size:14px;letter-spacing:0.2px">Start Editing Your CV</a>
</td></tr></table>

<p style="color:#6b7280;font-size:13px;margin:0;text-align:center">You can also find your CV in your <a href="https://cloudcv.ai/dashboard/" style="color:#6B2FA0;font-weight:500">dashboard</a>.</p>
', 'Your CV "' . $cvTitle . '" is ready');
    return sendBrevoEmail($email, $name, 'Your CV is ready: ' . $cvTitle, $html);
}

function sendTopUpEmail($email, $name, $credits, $amount, $paymentMethod, $newBalance) {
    $firstName = explode(' ', trim($name ?: 'there'))[0];
    $methodLabel = $paymentMethod === 'paypal' ? 'PayPal' : 'Crypto';
    $html = emailTemplate('Payment Successful — Credits Added!', '
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 20px">Hi ' . htmlspecialchars($firstName) . ',</p>
<p style="color:#374151;font-size:15px;line-height:1.7;margin:0 0 24px">Your payment has been processed successfully. Your credits have been added to your account.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0fdf4;border-radius:12px;margin:0 0 24px"><tr><td style="padding:24px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
<tr><td style="padding:0 0 16px;border-bottom:1px solid #dcfce7">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
<td style="color:#6b7280;font-size:13px">Payment Method</td>
<td style="text-align:right;color:#1a1a2e;font-size:14px;font-weight:600">' . $methodLabel . '</td>
</tr></table>
</td></tr>
<tr><td style="padding:16px 0;border-bottom:1px solid #dcfce7">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
<td style="color:#6b7280;font-size:13px">Amount Paid</td>
<td style="text-align:right;color:#1a1a2e;font-size:14px;font-weight:600">$' . number_format($amount, 2) . ' USD</td>
</tr></table>
</td></tr>
<tr><td style="padding:16px 0;border-bottom:1px solid #dcfce7">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
<td style="color:#6b7280;font-size:13px">Credits Added</td>
<td style="text-align:right;color:#166534;font-size:18px;font-weight:700">+' . $credits . '</td>
</tr></table>
</td></tr>
<tr><td style="padding:16px 0 0">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
<td style="color:#6b7280;font-size:13px">New Balance</td>
<td style="text-align:right;color:#6B2FA0;font-size:18px;font-weight:700">' . number_format($newBalance, 1) . ' credits</td>
</tr></table>
</td></tr>
</table>
</td></tr></table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:0 0 16px">
<a href="https://cloudcv.ai/dashboard/" style="display:inline-block;padding:14px 44px;background:#6B2FA0;color:#ffffff;border-radius:10px;font-size:15px;font-weight:600;letter-spacing:0.2px;text-decoration:none;box-shadow:0 4px 14px rgba(107,47,160,0.3)">Go to Dashboard</a>
</td></tr></table>

<p style="color:#6b7280;font-size:13px;margin:0;text-align:center">Thank you for your purchase! Start creating amazing CVs.</p>
', 'Your payment of $' . number_format($amount, 2) . ' was successful');
    return sendBrevoEmail($email, $name, 'Payment Confirmed — ' . $credits . ' Credits Added', $html);
}

function sendSuggestionEmail($userEmail, $userName, $suggestion) {
    $html = emailTemplate('New Suggestion from ' . htmlspecialchars($userName ?: $userEmail), '
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f6fb;border-radius:10px;margin:0 0 16px"><tr><td style="padding:16px 20px">
<p style="color:#6b7280;font-size:12px;font-weight:500;text-transform:uppercase;letter-spacing:0.5px;margin:0 0 8px">From</p>
<p style="color:#1a1a2e;font-size:14px;font-weight:600;margin:0">' . htmlspecialchars($userName ?: 'Unknown') . ' &lt;' . htmlspecialchars($userEmail) . '&gt;</p>
</td></tr></table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0fdf4;border-radius:10px;border-left:3px solid #22c55e"><tr><td style="padding:16px 20px">
<p style="color:#6b7280;font-size:12px;font-weight:500;text-transform:uppercase;letter-spacing:0.5px;margin:0 0 8px">Suggestion</p>
<p style="color:#374151;font-size:14px;line-height:1.6;margin:0">' . nl2br(htmlspecialchars($suggestion)) . '</p>
</td></tr></table>
');
    return sendBrevoEmail(SUPPORT_EMAIL, 'CloudCV Support', 'New Suggestion: ' . substr($suggestion, 0, 50) . '...', $html);
}
