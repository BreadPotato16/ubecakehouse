<?php
// back-end/api/orders/get_single.php

header('Content-Type: application/json');
include_once '../../../middleware/auth-session.php';
include_once '../../../config/db_connect.php';
include_once '../../../config/mail.php';
include_once '../../../middleware/account-auth.php';

function sendResponse($response) {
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
        return (int) ($_GET['customer_id'] ?? 0);
    }

    return 0;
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

$customerId = resolveCustomerId();
$order_id = $_GET['order_id'] ?? null;

if ($customerId <= 0 || !$order_id) {
    sendResponse([
        'status' => 'error',
        'message' => 'Unauthorized. Please log in.'
    ]);
}

try {
    ensureOrderEnhancementColumns($pdo);
    // Get order info
    $stmt = $pdo->prepare("
        SELECT 
            o.*,
            CONCAT(c.first_name, ' ', c.last_name) AS customer_name
        FROM orders o
        JOIN customers c ON o.customer_id = c.customer_id
        WHERE o.order_id = ? AND o.customer_id = ?
    ");
    $stmt->execute([$order_id, $customerId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        sendResponse([
            'status' => 'error',
            'message' => 'Order not found.'
        ]);
    }

    // Get order items
    $stmtItems = $pdo->prepare("
        SELECT 
            l.name AS layer,
            l.price AS layer_price,
            f.name AS frosting,
            f.price AS frosting_price,
            fs.name AS finish,
            fs.price AS finish_price,
            oi.price
        FROM order_items oi
        JOIN layers l ON oi.layer_id = l.layer_id
        JOIN frosting_types f ON oi.frosting_id = f.frosting_id
        JOIN finish_styles fs ON oi.finish_id = fs.finish_id
        WHERE oi.order_id = ?
    ");
    $stmtItems->execute([$order_id]);
    $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

    sendResponse([
        'status' => 'success',
        'order' => [
            'order_id' => $order['order_id'],
            'status' => $order['status'],
            'total_amount' => $order['amount_paid'],
            'created_at' => $order['created_at'],
            'customer_name' => trim((string) ($order['customer_name'] ?? '')),
            'special_request' => $order['special_request'],
            'pickup_datetime' => $order['pickup_datetime'] ?? null,
            'contact_number' => $order['contact_number'] ?? '',
            'cancellation_requested' => (int) ($order['cancellation_requested'] ?? 0),
            'cancellation_reason' => $order['cancellation_reason'] ?? '',
            'cancellation_requested_at' => $order['cancellation_requested_at'] ?? null,
            'items' => $items
        ]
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
