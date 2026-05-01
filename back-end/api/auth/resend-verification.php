<?php
// back-end/api/auth/resend-verification.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';

// PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '../../libs/PHPMAILER/src/Exception.php';
require '../../libs/PHPMAILER/src/PHPMailer.php';
require '../../libs/PHPMAILER/src/SMTP.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = trim($_POST['email'] ?? '');

    if (empty($email)) {
        sendResponse(array(
            'status' => 'error',
            'message' => 'Email is required.'
        ));
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sendResponse(array(
            'status' => 'error',
            'message' => 'Invalid email format.'
        ));
    }

    try {
        // Check if user exists
        $stmt = $pdo->prepare("
            SELECT customer_id, first_name, last_name, is_verified 
            FROM customers 
            WHERE email = ?
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            sendResponse(array(
                'status' => 'error',
                'message' => 'Email not found.'
            ));
        }

        if ($user['is_verified'] == 1) {
            sendResponse(array(
                'status' => 'error',
                'message' => 'Account already verified. Please log in.'
            ));
        }

        // Delete old tokens
        $stmt = $pdo->prepare("
            DELETE FROM customer_verifications 
            WHERE customer_id = ?
        ");
        $stmt->execute([$user['customer_id']]);

        // Generate new token
        $token = bin2hex(random_bytes(32));
        $expires_at = date('Y-m-d H:i:s', strtotime('+1 hour'));

        // Insert new token
        $stmt = $pdo->prepare("
            INSERT INTO customer_verifications (customer_id, token, expires_at)
            VALUES (?, ?, ?)
        ");
        $stmt->execute([$user['customer_id'], $token, $expires_at]);

        // Verification link
        $verify_link = appBaseUrl('front-end/user/pages/verify.html') . "?token={$token}&email=" . urlencode($email);

        // Send email
        $mail = new PHPMailer(true);
        configureAppMailer($mail);
        $mail->addAddress($email, $user['first_name'] . ' ' . $user['last_name']);

        $mail->isHTML(true);
        $mail->Subject = 'Resend Verification - UbeCakeHouse';
        $mail->Body    = '
            <h2>Hello ' . htmlspecialchars($user['first_name']) . '!</h2>
            <p>Click below to verify your account:</p>
            <a href="' . $verify_link . '">Verify Email</a>
            <p>This link expires in 15 minutes.</p>
        ';

        $mail->send();

        sendResponse(array(
            'status' => 'success',
            'message' => 'Verification email sent successfully.'
        ));

    } catch (Exception $e) {
        sendResponse(array(
            'status' => 'error',
            'message' => 'Failed to send email.'
        ));
    } catch (PDOException $e) {
        sendResponse(array(
            'status' => 'error',
            'message' => 'Database error.'
        ));
    }
}
?>
