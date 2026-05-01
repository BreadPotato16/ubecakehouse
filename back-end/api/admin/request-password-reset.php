<?php
// back-end/api/admin/request-password-reset.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';
include_once '../../middleware/admin-activity.php';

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
            aa.admin_account_id,
            aa.is_active,
            r.role_name AS role,
            aa.first_name,
            aa.last_name
        FROM admin_accounts aa
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE aa.email = ?
        LIMIT 1
    ");
    $stmt->execute([$email]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account || !in_array($account['role'], ['admin', 'superadmin'], true) || (int) $account['is_active'] !== 1) {
        sendResponse([
            'status' => 'error',
            'message' => 'No active admin account found with that email.'
        ]);
    }

    $deleteStmt = $pdo->prepare("
        DELETE FROM admin_password_resets
        WHERE admin_account_id = ? AND used_at IS NULL
    ");
    $deleteStmt->execute([$account['admin_account_id']]);

    $plainToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $plainToken);
    $expiresAt = date('Y-m-d H:i:s', strtotime('+15 minutes'));

    $insertStmt = $pdo->prepare("
        INSERT INTO admin_password_resets (admin_account_id, token_hash, expires_at)
        VALUES (?, ?, ?)
    ");
    $insertStmt->execute([$account['admin_account_id'], $tokenHash, $expiresAt]);

    logAdminActivity(
        $pdo,
        (int) $account['admin_account_id'],
        'password',
        'Password Reset Requested',
        sprintf(
            '%s requested a password reset link for the %s account.',
            adminActivityActorName(
                trim((string) ($account['first_name'] ?? '')),
                trim((string) ($account['last_name'] ?? ''))
            ),
            ($account['role'] ?? 'admin') === 'superadmin' ? 'superadmin' : 'admin'
        )
    );

    $resetLink = appBaseUrl('front-end/admin/pages/login.html') . '?token=' . urlencode($plainToken);

    $mail = new PHPMailer(true);
    configureAppMailer($mail);
    $mail->addAddress($email, trim($account['first_name'] . ' ' . $account['last_name']));
    $mail->isHTML(true);
    $mail->Subject = 'UbeCakeHouse Admin Password Reset';
    $mail->Body = "
        <h2>Hello {$account['first_name']}</h2>
        <p>You requested to reset your UbeCakeHouse admin password.</p>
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
