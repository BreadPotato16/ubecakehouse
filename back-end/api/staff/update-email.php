<?php
// back-end/api/staff/update-email.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';
include_once '../../middleware/staff-auth.php';
include_once '../../middleware/account-auth.php';
include_once '../../middleware/staff-activity.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '../../libs/PHPMAILER/src/Exception.php';
require '../../libs/PHPMAILER/src/PHPMailer.php';
require '../../libs/PHPMAILER/src/SMTP.php';

function sendResponse($response) {
    global $pdo;

    if (
        isset($response['status']) &&
        $response['status'] === 'error' &&
        isset($pdo) &&
        $pdo instanceof PDO &&
        $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$staffId = currentAccountId();
if (!$staffId) {
    sendResponse([
        'status' => 'error',
        'message' => 'Unauthorized. Please log in.'
    ]);
}

$newEmail = strtolower(trim($_POST['email'] ?? ''));
if ($newEmail === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Email is required.'
    ]);
}

if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid email format.'
    ]);
}

try {
    $pdo->beginTransaction();

    $staffStmt = $pdo->prepare("
        SELECT
            ua.account_id,
            ua.email,
            sp.first_name,
            sp.last_name,
            r.role_name AS role
        FROM staff_accounts ua
        INNER JOIN staff_profiles sp ON sp.account_id = ua.account_id
        INNER JOIN roles r ON r.role_id = ua.role_id
        WHERE ua.account_id = ?
        LIMIT 1
    ");
    $staffStmt->execute([$staffId]);
    $staff = $staffStmt->fetch(PDO::FETCH_ASSOC);

    if (!$staff || ($staff['role'] ?? '') !== 'staff') {
        sendResponse([
            'status' => 'error',
            'message' => 'Staff profile not found.'
        ]);
    }

    $currentEmail = strtolower(trim((string) ($staff['email'] ?? '')));
    if (strcasecmp($newEmail, $currentEmail) === 0) {
        sendResponse([
            'status' => 'success',
            'message' => 'Your email is already up to date.',
            'email_changed' => false,
            'current_email' => $currentEmail
        ]);
    }

    $duplicateStmt = $pdo->prepare("
        SELECT account_id
        FROM staff_accounts
        WHERE email = ? AND account_id <> ?
        LIMIT 1
    ");
    $duplicateStmt->execute([$newEmail, $staffId]);
    if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
        sendResponse([
            'status' => 'error',
            'message' => 'That email address is already in use.'
        ]);
    }

    $cleanupPendingStmt = $pdo->prepare("
        DELETE FROM staff_pending_emails
        WHERE account_id = ?
    ");
    $cleanupPendingStmt->execute([$staffId]);

    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime('+24 hours'));

    $insertPendingStmt = $pdo->prepare("
        INSERT INTO staff_pending_emails (account_id, new_email, token, expires)
        VALUES (?, ?, ?, ?)
    ");
    $insertPendingStmt->execute([$staffId, $newEmail, $token, $expires]);

    $verifyLink = appBaseUrl('front-end/staff/pages/verify-email-change.html') . '?token=' . urlencode($token);

    $mail = new PHPMailer(true);
    configureAppMailer($mail);

    $fullName = trim((string) ($staff['first_name'] ?? '') . ' ' . (string) ($staff['last_name'] ?? ''));
    $mail->addAddress($newEmail, $fullName);
    $mail->isHTML(true);
    $mail->Subject = 'Verify Your New Staff Email';
    $mail->Body = "
        <h2>Verify Your New Email</h2>
        <p>Hello {$fullName},</p>
        <p>Click the button below to verify your new staff email address.</p>
        <p>Your current email stays active until verification is complete.</p>
        <p>This link expires in <strong>24 hours</strong>.</p>
        <p><a href='{$verifyLink}' style='padding:12px 24px;background:#7F77DD;color:#fff;text-decoration:none;border-radius:8px;display:inline-block;'>Verify New Email</a></p>
    ";
    $mail->send();

    logStaffActivity(
        $pdo,
        $staffId,
        'account',
        'Email Change Requested',
        sprintf(
            '%s requested to change their staff email from %s to %s.',
            $fullName !== '' ? $fullName : 'A staff member',
            $currentEmail,
            $newEmail
        )
    );

    $pdo->commit();

    sendResponse([
        'status' => 'success',
        'message' => 'Please verify your new email address through the link we sent.',
        'email_changed' => true,
        'pending_email' => $newEmail
    ]);
} catch (Exception $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Mailer error: ' . $e->getMessage()
    ]);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
