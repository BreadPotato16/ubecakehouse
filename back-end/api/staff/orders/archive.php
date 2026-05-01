<?php
// back-end/api/staff/orders/archive.php

header('Content-Type: application/json');
include_once '../../../middleware/staff-session.php';

include_once '../../../config/db_connect.php';
include_once '../../../middleware/staff-auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    echo json_encode(['status'=>'error','message'=>'Invalid request method'], JSON_PRETTY_PRINT);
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

try {
    ensureOrderEnhancementColumns($pdo);
    // Optional filters: start_date and end_date in YYYY-MM-DD format
    $start_date = $_GET['start_date'] ?? null;
    $end_date   = $_GET['end_date'] ?? null;

    // Base query for completed orders
    $query = "
        SELECT o.order_id, o.status, o.payment_method, o.amount_paid, o.special_request, o.pickup_datetime,
               o.contact_number, o.cancellation_requested, o.cancellation_reason, o.cancellation_requested_at, o.created_at,
               o.staff_account_id,
               c.first_name, c.last_name, c.email,
               sp.first_name AS staff_first_name,
               sp.last_name AS staff_last_name,
               sa.email AS staff_email
        FROM orders o
        JOIN customers c ON o.customer_id = c.customer_id
        LEFT JOIN staff_accounts sa ON o.staff_account_id = sa.account_id
        LEFT JOIN staff_profiles sp ON sa.account_id = sp.account_id
        WHERE o.status IN ('completed', 'cancelled')
    ";

    $params = [];

    // Add date filter if provided
    if ($start_date && $end_date) {
        $query .= " AND DATE(o.created_at) BETWEEN ? AND ?";
        $params[] = $start_date;
        $params[] = $end_date;
    } elseif ($start_date) {
        $query .= " AND DATE(o.created_at) >= ?";
        $params[] = $start_date;
    } elseif ($end_date) {
        $query .= " AND DATE(o.created_at) <= ?";
        $params[] = $end_date;
    }

    $query .= " ORDER BY o.created_at DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$orders) {
        echo json_encode([
            'status' => 'success',
            'message' => 'No completed orders found.',
            'orders' => []
        ], JSON_PRETTY_PRINT);
        exit;
    }

    // Fetch items for each order
    $orderIds = array_column($orders, 'order_id');
    $inQuery = implode(',', array_fill(0, count($orderIds), '?'));

    $stmtItems = $pdo->prepare("
        SELECT
            oi.order_id,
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
        WHERE oi.order_id IN ($inQuery)
    ");
    $stmtItems->execute($orderIds);
    $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

    // Group items by order_id
    $itemsByOrder = [];
    foreach ($items as $item) {
        $itemsByOrder[$item['order_id']][] = $item;
    }

    // Attach items to orders
    foreach ($orders as &$order) {
        $order['items'] = $itemsByOrder[$order['order_id']] ?? [];
    }

    echo json_encode([
        'status' => 'success',
        'count' => count($orders),
        'orders' => $orders
    ], JSON_PRETTY_PRINT);

} catch (PDOException $e) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ], JSON_PRETTY_PRINT);
}
