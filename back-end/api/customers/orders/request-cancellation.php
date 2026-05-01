<?php
// back-end/api/customers/orders/request-cancellation.php

header('Content-Type: application/json');
include_once '../../../middleware/auth-session.php';
include_once '../../../config/db_connect.php';
include_once '../../../config/mail.php';
include_once '../../../middleware/account-auth.php';

require '../../../libs/PHPMAILER/src/Exception.php';
require '../../../libs/PHPMAILER/src/PHPMailer.php';
require '../../../libs/PHPMAILER/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function ensureOrderEnhancementColumns(PDO $pdo): void
{
    $columns = [
        'pickup_datetime' => "ALTER TABLE orders ADD COLUMN pickup_datetime DATETIME NULL AFTER special_request",
        'contact_number' => "ALTER TABLE orders ADD COLUMN contact_number VARCHAR(30) NULL AFTER pickup_datetime",
        'cancellation_requested' => "ALTER TABLE orders ADD COLUMN cancellation_requested TINYINT(1) NOT NULL DEFAULT 0 AFTER contact_number",
        'cancellation_reason' => "ALTER TABLE orders ADD COLUMN cancellation_reason TEXT NULL AFTER cancellation_requested",
        'cancellation_requested_at' => "ALTER TABLE orders ADD COLUMN cancellation_requested_at DATETIME NULL AFTER cancellation_reason"
    ];

    foreach ($columns as $column => $sql) {
        $stmt = $pdo->query("SHOW COLUMNS FROM orders LIKE " . $pdo->quote($column));
        if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec($sql);
        }
    }

    $pdo->exec("
        UPDATE orders
        SET pickup_datetime = DATE_ADD(created_at, INTERVAL 3 DAY)
        WHERE pickup_datetime IS NULL AND created_at IS NOT NULL
    ");
}

function resolveCustomerId(): int
{
    $sessionRole = currentAccountRole();
    $sessionCustomerId = (int) (currentAccountId() ?? 0);

    if ($sessionRole === 'customer' && $sessionCustomerId > 0) {
        return $sessionCustomerId;
    }

    if (appIsLocalEnvironment()) {
        return (int) ($_POST['customer_id'] ?? 0);
    }

    return 0;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$customerId = resolveCustomerId();
$orderId = (int) ($_POST['order_id'] ?? 0);
$reason = trim((string) ($_POST['reason'] ?? ''));

if ($customerId <= 0 || $orderId <= 0) {
    sendResponse([
        'status' => 'error',
        'message' => 'Unauthorized. Please log in.'
    ]);
}

if ($reason === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Please enter a cancellation reason.'
    ]);
}

try {
    ensureOrderEnhancementColumns($pdo);

    $stmt = $pdo->prepare("
        SELECT o.order_id, o.status, o.cancellation_requested, c.email, c.first_name
        FROM orders o
        INNER JOIN customers c ON c.customer_id = o.customer_id
        WHERE o.order_id = ? AND o.customer_id = ?
        LIMIT 1
    ");
    $stmt->execute([$orderId, $customerId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        sendResponse([
            'status' => 'error',
            'message' => 'Reservation not found.'
        ]);
    }

    if ($order['status'] !== 'payment_confirmed') {
        sendResponse([
            'status' => 'error',
            'message' => 'Cancellation can only be requested while the reservation is confirmed and before preparation starts.'
        ]);
    }

    if ((int) ($order['cancellation_requested'] ?? 0) === 1) {
        sendResponse([
            'status' => 'success',
            'message' => 'Cancellation request is already pending.'
        ]);
    }

    $stmt = $pdo->prepare("
        UPDATE orders
        SET cancellation_requested = 1,
            cancellation_reason = ?,
            cancellation_requested_at = NOW()
        WHERE order_id = ? AND customer_id = ?
    ");
    $stmt->execute([$reason, $orderId, $customerId]);

    try {
        $mail = new PHPMailer(true);
        configureAppMailer($mail);
        $mail->addAddress($order['email'], $order['first_name']);
        $mail->isHTML(true);
        $mail->Subject = 'Cancellation request received';
        $mail->Body = "
            <h2>Hi {$order['first_name']},</h2>
            <p>We received your cancellation request for reservation <strong>CKH-{$orderId}</strong>.</p>
            <p>Staff will review it shortly. Your reservation remains active until the request is approved.</p>
            <p>Thank you.</p>
        ";
        $mail->send();
    } catch (Exception $e) {
        error_log('Cancellation request mailer error: ' . $e->getMessage());
    }

    sendResponse([
        'status' => 'success',
        'message' => 'Cancellation request sent. Staff will review it shortly.'
    ]);
} catch (PDOException $e) {
    $message = 'Database error. Please try again later.';
    if (appIsLocalEnvironment()) {
        $message .= ' ' . $e->getMessage();
    }

    sendResponse([
        'status' => 'error',
        'message' => $message
    ]);
}
