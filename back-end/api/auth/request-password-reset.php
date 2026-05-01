<?php
// back-end/api/auth/request-password-reset.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

// PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require '../../libs/PHPMAILER/src/Exception.php';
require '../../libs/PHPMAILER/src/PHPMailer.php';
require '../../libs/PHPMAILER/src/SMTP.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$email = trim($_POST['email'] ?? '');

if (empty($email)) {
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

function createCustomerReset(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare("SELECT customer_id, first_name, last_name, is_verified FROM customers WHERE email = ?");
    $stmt->execute([$email]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer || (int) $customer['is_verified'] !== 1) {
        return null;
    }

    $stmt = $pdo->prepare("DELETE FROM customer_verifications WHERE customer_id = ? AND type = 'reset_password'");
    $stmt->execute([$customer['customer_id']]);

    $token = bin2hex(random_bytes(32));
    $expires_at = date('Y-m-d H:i:s', strtotime('+15 minutes'));

    $stmt = $pdo->prepare("
        INSERT INTO customer_verifications (customer_id, token, expires_at, type)
        VALUES (?, ?, ?, 'reset_password')
    ");
    $stmt->execute([$customer['customer_id'], $token, $expires_at]);

    return [
        'recipient_name' => trim($customer['first_name'] . ' ' . $customer['last_name']),
        'subject' => 'UbeCakeHouse Password Reset',
        'body' => "
            <h2>Hello {$customer['first_name']}</h2>
            <p>You requested a password reset. Click the link below to reset your password.</p>
            <p>This link expires in 15 minutes.</p>
            <a href='" . appBaseUrl("front-end/user/pages/log-in.html") . "?mode=reset&scope=customer&token={$token}' style='padding:12px 24px;background:#7F77DD;color:#fff;text-decoration:none;border-radius:8px;'>Reset Password</a>
            <p>If you did not request this, ignore this email.</p>
        ",
    ];
}

function createStaffReset(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare("
        SELECT
            sa.account_id,
            sa.is_active,
            sa.is_verified,
            sp.first_name,
            sp.last_name,
            sas.status_key AS approval_status
        FROM staff_accounts sa
        INNER JOIN staff_profiles sp ON sp.account_id = sa.account_id
        LEFT JOIN staff_approval_statuses sas ON sas.approval_status_id = sa.approval_status_id
        WHERE sa.email = ?
        LIMIT 1
    ");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$user ||
        (int) $user['is_active'] !== 1 ||
        (int) ($user['is_verified'] ?? 1) !== 1 ||
        ($user['approval_status'] ?? 'pending') !== 'approved'
    ) {
        return null;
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

    return [
        'recipient_name' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
        'subject' => 'UbeCakeHouse Staff Password Reset',
        'body' => "
            <h2>Hello {$user['first_name']}</h2>
            <p>You requested to reset your UbeCakeHouse staff password.</p>
            <p>This link will expire in 15 minutes.</p>
            <p><a href='" . appBaseUrl("front-end/user/pages/log-in.html") . "?mode=reset&scope=staff&token={$plainToken}' style='padding:12px 24px;background:#7F77DD;color:#fff;text-decoration:none;border-radius:8px;display:inline-block;'>Reset Password</a></p>
            <p>If you did not request this, you can safely ignore this email.</p>
        ",
    ];
}

function createAdminReset(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare("
        SELECT
            aa.admin_account_id,
            aa.is_active,
            aa.first_name,
            aa.last_name,
            r.role_name AS role
        FROM admin_accounts aa
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE aa.email = ?
        LIMIT 1
    ");
    $stmt->execute([$email]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account || (int) $account['is_active'] !== 1 || !in_array($account['role'], ['admin', 'superadmin'], true)) {
        return null;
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

    return [
        'recipient_name' => trim($account['first_name'] . ' ' . $account['last_name']),
        'subject' => 'UbeCakeHouse Admin Password Reset',
        'body' => "
            <h2>Hello {$account['first_name']}</h2>
            <p>You requested to reset your UbeCakeHouse {$account['role']} password.</p>
            <p>This link will expire in 15 minutes.</p>
            <p><a href='" . appBaseUrl("front-end/user/pages/log-in.html") . "?mode=reset&scope=admin&token={$plainToken}' style='padding:12px 24px;background:#7F77DD;color:#fff;text-decoration:none;border-radius:8px;display:inline-block;'>Reset Password</a></p>
            <p>If you did not request this, you can safely ignore this email.</p>
        ",
    ];
}

try {
    $emails = array_filter([
        createCustomerReset($pdo, $email),
        createStaffReset($pdo, $email),
        createAdminReset($pdo, $email),
    ]);

    if (!$emails) {
        sendResponse([
            'status' => 'error',
            'message' => 'No eligible account found with that email.'
        ]);
    }

    foreach ($emails as $mailData) {
        $mail = new PHPMailer(true);
        configureAppMailer($mail);
        $mail->addAddress($email, $mailData['recipient_name']);
        $mail->isHTML(true);
        $mail->Subject = $mailData['subject'];
        $mail->Body = $mailData['body'];
        $mail->send();
    }

    sendResponse([
        'status' => 'success',
        'message' => 'Password reset instructions have been sent. Please check your inbox.'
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
