<?php
// back-end/api/staff/request-password-reset.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';
include_once '../../middleware/staff-activity.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '../../libs/PHPMAILER/src/Exception.php';
require '../../libs/PHPMAILER/src/PHPMailer.php';
require '../../libs/PHPMAILER/src/SMTP.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$email = trim($_POST['email'] ?? '');

if ($email === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Email is required.'
    ]);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid email format.'
    ]);
}

try {
    $stmt = $pdo->prepare("
        SELECT
            ua.account_id,
            sp.first_name,
            sp.last_name,
            r.role_name AS role,
            ua.is_active,
            ua.is_verified
        FROM staff_accounts ua
        INNER JOIN roles r ON r.role_id = ua.role_id
        INNER JOIN staff_profiles sp ON sp.account_id = ua.account_id
        WHERE ua.email = ?
        LIMIT 1
    ");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$user ||
        $user['role'] !== 'staff' ||
        (int)$user['is_active'] !== 1 ||
        (int)($user['is_verified'] ?? 1) !== 1
    ) {
        sendResponse([
            'status' => 'error',
            'message' => 'No active and verified staff account found with that email.'
        ]);
    }

    $deleteStmt = $pdo->prepare("
        DELETE FROM staff_password_resets
        WHERE account_id = ? AND used_at IS NULL
    ");
    $deleteStmt->execute([$user['account_id']]);

    $plainToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $plainToken);
    $expiresAt = date('Y-m-d H:i:s', strtotime('+15 minutes'));

    $insertStmt = $pdo->prepare("
        INSERT INTO staff_password_resets (account_id, token_hash, expires_at)
        VALUES (?, ?, ?)
    ");
    $insertStmt->execute([$user['account_id'], $tokenHash, $expiresAt]);

    logStaffActivity(
        $pdo,
        (int) $user['account_id'],
        'password',
        'Password Reset Requested',
        sprintf(
            '%s %s requested a staff password reset email.',
            trim((string) ($user['first_name'] ?? 'Staff')),
            trim((string) ($user['last_name'] ?? ''))
        )
    );

    $resetLink = appBaseUrl('front-end/staff/pages/reset-password.html') . '?token=' . urlencode($plainToken);

    $mail = new PHPMailer(true);
    configureAppMailer($mail);
    $mail->addAddress($email, trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
    $mail->isHTML(true);
    $mail->Subject = 'UbeCakeHouse Staff Password Reset';
    $mail->Body = "
        <h2>Hello {$user['first_name']}</h2>
        <p>You requested to reset your UbeCakeHouse staff password.</p>
        <p>This link will expire in 15 minutes.</p>
        <p><a href='{$resetLink}' style='padding:12px 24px;background:#7F77DD;color:#fff;text-decoration:none;border-radius:8px;display:inline-block;'>Reset Password</a></p>
        <p>If you did not request this, you can safely ignore this email.</p>
    ";

    $mail->send();

    sendResponse([
        'status' => 'success',
        'message' => 'Password reset email sent. Please check your inbox.'
    ]);
} catch (Exception $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Mailer error: ' . $e->getMessage()
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
