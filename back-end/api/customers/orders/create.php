<?php
// back-end/api/orders/create.php

header('Content-Type: application/json');
include_once '../../../middleware/auth-session.php';
include_once '../../../config/db_connect.php';
include_once '../../../config/app.php';
include_once '../../../config/mail.php';
include_once '../../../config/reservation.php';
include_once '../../../middleware/account-auth.php';

require '../../../libs/PHPMAILER/src/Exception.php';
require '../../../libs/PHPMAILER/src/PHPMailer.php';
require '../../../libs/PHPMAILER/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
function sendResponse($response)
{
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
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

function fetchCustomer(PDO $pdo, int $customerId): ?array
{
    $stmt = $pdo->prepare("
        SELECT customer_id, first_name, last_name, email, is_verified
        FROM customers
        WHERE customer_id = ?
        LIMIT 1
    ");
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    return $customer ?: null;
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

function ensureCustomerContactNumberColumn(PDO $pdo): void
{
    $stmt = $pdo->query("SHOW COLUMNS FROM customers LIKE 'contact_number'");
    if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
        $pdo->exec("ALTER TABLE customers ADD COLUMN contact_number VARCHAR(30) NULL AFTER email");
    }
}


function sendPaymentConfirmedMail(array $customer, int $orderId): void
{
    $mail = new PHPMailer(true);
    configureAppMailer($mail);
    $mail->addAddress((string) $customer['email'], trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')));
    $mail->isHTML(true);
    $mail->Subject = 'UbeCakeHouse Payment Confirmed';
    $mail->Body = "
        <h2>Hello {$customer['first_name']},</h2>
        <p>Your payment for Order #{$orderId} has been successfully confirmed.</p>
        <p>Staff will now prepare your cake. You can track your order status on your dashboard.</p>
        <p>Thank you for ordering with UbeCakeHouse!</p>
    ";
    $mail->send();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $customer_id = resolveCustomerId();
    $layer_id    = $_POST['layer_id'] ?? null;
    $frosting_id = $_POST['frosting_id'] ?? null;
    $finish_id   = $_POST['finish_id'] ?? null;
    $payment_method = $_POST['payment_method'] ?? null; // 'gcash' or 'maya'
    $special_request = $_POST['special_request'] ?? '';
    $pickupValidationError = validatePickupDateTime($_POST['pickup_datetime'] ?? '');
    $pickup_datetime = formatPickupDateTimeForDatabase($_POST['pickup_datetime'] ?? '');
    $contact_number = trim((string) ($_POST['contact_number'] ?? ''));

    if (!$customer_id || !$layer_id || !$frosting_id || !$finish_id || !$payment_method || !$pickup_datetime || $contact_number === '') {
        sendResponse(['status' => 'error', 'message' => 'Missing required fields']);
    }

    if ($pickupValidationError !== null) {
        sendResponse(['status' => 'error', 'message' => $pickupValidationError]);
    }

    if (!isValidPhilippineMobileNumber($contact_number)) {
        sendResponse(['status' => 'error', 'message' => 'Enter a valid Philippine mobile number, e.g. 09123456789.']);
    }

    $contact_number = normalizePhilippineMobileNumber($contact_number);

try {
        ensureOrderEnhancementColumns($pdo);
        ensureCustomerContactNumberColumn($pdo);
        $pdo->beginTransaction();

        $customer = fetchCustomer($pdo, (int) $customer_id);
        if (!$customer) {
            sendResponse(['status' => 'error', 'message' => 'Customer not found.']);
        }

        // Get prices
        $stmt = $pdo->prepare("SELECT price FROM layers WHERE layer_id = ?");
        $stmt->execute([$layer_id]);
        $layer = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT price FROM frosting_types WHERE frosting_id = ?");
        $stmt->execute([$frosting_id]);
        $frosting = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT price FROM finish_styles WHERE finish_id = ?");
        $stmt->execute([$finish_id]);
        $finish = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$layer || !$frosting || !$finish) {
            sendResponse(['status' => 'error', 'message' => 'Invalid layer, frosting, or finish ID']);
        }

        $total_price = $layer['price'] + $frosting['price'] + $finish['price'];

        $stmt = $pdo->prepare("
            INSERT INTO orders
                (customer_id, status, payment_method, amount_paid, special_request, pickup_datetime, contact_number)
            VALUES
                (?, 'payment_confirmed', ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$customer_id, $payment_method, $total_price, $special_request, $pickup_datetime, $contact_number]);
        $order_id = $pdo->lastInsertId();

        // Insert order item
        $stmt = $pdo->prepare("INSERT INTO order_items (order_id, layer_id, frosting_id, finish_id, price) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$order_id, $layer_id, $frosting_id, $finish_id, $total_price]);

        $stmt = $pdo->prepare("
            UPDATE customers
            SET contact_number = ?
            WHERE customer_id = ?
        ");
        $stmt->execute([$contact_number, $customer_id]);

        $pdo->commit();

        try {
            sendPaymentConfirmedMail($customer, (int) $order_id);
        } catch (\Throwable $e) {
            error_log('Payment confirmation mail error: ' . $e->getMessage());
        }

        sendResponse([
            'status' => 'success',
            'message' => 'Order created successfully.',
            'order_id' => $order_id,
            'total_amount' => $total_price
        ]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = 'Database error. Please try again later.';
        if (appIsLocalEnvironment()) {
            $message .= ' ' . $e->getMessage();
        }
        sendResponse(['status' => 'error', 'message' => $message]);
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = 'Server error. Please try again later.';
        if (appIsLocalEnvironment()) {
            $message .= ' ' . $e->getMessage();
        }
        sendResponse(['status' => 'error', 'message' => $message]);
    }
}
