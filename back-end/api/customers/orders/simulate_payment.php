<?php
// back-end/simulate_payment.php

header('Content-Type: text/html; charset=utf-8');

include_once '../../../config/db_connect.php';
include_once '../../../config/app.php';
include_once '../../../config/mail.php';
include_once '../../../libs/PHPMAILER/src/PHPMailer.php';
include_once '../../../libs/PHPMAILER/src/SMTP.php';
include_once '../../../libs/PHPMAILER/src/Exception.php';

// PHPMailer namespace
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

// Helper function
function sendMessage($message) {
    echo "<h2>{$message}</h2>";
    exit;
}

if (!appIsLocalEnvironment() || !appFeatureEnabled('ALLOW_SIMULATE_PAYMENT', false)) {
    http_response_code(403);
    sendMessage('This endpoint is disabled.');
}


// Get order_id from URL
if (!isset($_GET['order_id'])) {
    sendMessage("No order ID provided.");
}

$order_id = intval($_GET['order_id']);

try {
    // Fetch order
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        sendMessage("Order not found.");
    }

    // Update order to payment_confirmed
    $stmt = $pdo->prepare("UPDATE orders SET status = 'payment_confirmed' WHERE order_id = ?");
    $stmt->execute([$order_id]);

    // Fetch customer email
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE customer_id = ?");
    $stmt->execute([$order['customer_id']]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        sendMessage("Customer not found.");
    }


    // Send "Payment Confirmed" email
    $mail = new PHPMailer(true);

    try {
        configureAppMailer($mail);
        $mail->addAddress($customer['email'], $customer['first_name'] . ' ' . $customer['last_name']);

        $mail->isHTML(true);
        $mail->Subject = 'UbeCakeHouse Payment Confirmed';
        $mail->Body    = "
            <h2>Hello {$customer['first_name']},</h2>
            <p>Your payment for Order #{$order_id} has been successfully confirmed.</p>
            <p>Staff will now prepare your cake. You can track your order status on your dashboard.</p>
            <p>Thank you for ordering with UbeCakeHouse!</p>
        ";

        $mail->send();
    } catch (Exception $e) {
        sendMessage("Payment confirmed, but email failed to send: {$mail->ErrorInfo}");
    }

    sendMessage("Payment simulated successfully! Order #{$order_id} is now confirmed.");
    
} catch (PDOException $e) {
    $message = 'Database error. Please try again later.';
    if (appIsLocalEnvironment()) {
        $message .= ' ' . $e->getMessage();
    }
    sendMessage($message);
}
