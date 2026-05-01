<?php
// back-end/api/admin/orders/get.php

header('Content-Type: application/json');
include_once '../../../middleware/admin-session.php';

include_once '../../../config/db_connect.php';
include_once '../../../middleware/admin-auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method'], JSON_PRETTY_PRINT);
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
    $filter = trim($_GET['status'] ?? 'all');
    $dateFrom = trim($_GET['date_from'] ?? '');
    $dateTo = trim($_GET['date_to'] ?? '');
    $allowedStatuses = ['payment_confirmed', 'preparing', 'ready', 'completed', 'cancelled', 'awaiting_payment'];
    $datePattern = '/^\d{4}-\d{2}-\d{2}$/';

    if ($dateFrom !== '' && preg_match($datePattern, $dateFrom) !== 1) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid from date.'], JSON_PRETTY_PRINT);
        exit;
    }

    if ($dateTo !== '' && preg_match($datePattern, $dateTo) !== 1) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid to date.'], JSON_PRETTY_PRINT);
        exit;
    }

    $query = "
        SELECT
            o.order_id,
            o.status,
            o.payment_method,
            o.amount_paid,
            o.special_request,
            o.pickup_datetime,
            o.contact_number,
            o.cancellation_requested,
            o.cancellation_reason,
            o.cancellation_requested_at,
            o.created_at,
            o.staff_account_id,
            c.first_name,
            c.last_name,
            c.email,
            sp.first_name AS staff_first_name,
            sp.last_name AS staff_last_name,
            sa.email AS staff_email
        FROM orders o
        INNER JOIN customers c ON c.customer_id = o.customer_id
        LEFT JOIN staff_accounts sa ON sa.account_id = o.staff_account_id
        LEFT JOIN staff_profiles sp ON sp.account_id = sa.account_id
    ";

    $params = [];
    $conditions = [];
    if ($filter !== 'all' && in_array($filter, $allowedStatuses, true)) {
        $conditions[] = "o.status = ?";
        $params[] = $filter;
    }

    if ($dateFrom !== '') {
        $conditions[] = "DATE(o.created_at) >= ?";
        $params[] = $dateFrom;
    }

    if ($dateTo !== '') {
        $conditions[] = "DATE(o.created_at) <= ?";
        $params[] = $dateTo;
    }

    if ($conditions) {
        $query .= " WHERE " . implode(' AND ', $conditions);
    }

    $query .= " ORDER BY o.created_at DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$orders) {
        echo json_encode([
            'status' => 'success',
            'orders' => []
        ], JSON_PRETTY_PRINT);
        exit;
    }

    $orderIds = array_column($orders, 'order_id');
    $inQuery = implode(',', array_fill(0, count($orderIds), '?'));

    $itemStmt = $pdo->prepare("
        SELECT oi.order_id, l.name AS layer, f.name AS frosting, fs.name AS finish, oi.price
        FROM order_items oi
        INNER JOIN layers l ON l.layer_id = oi.layer_id
        INNER JOIN frosting_types f ON f.frosting_id = oi.frosting_id
        INNER JOIN finish_styles fs ON fs.finish_id = oi.finish_id
        WHERE oi.order_id IN ($inQuery)
    ");
    $itemStmt->execute($orderIds);
    $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

    $itemsByOrder = [];
    foreach ($items as $item) {
        $itemsByOrder[$item['order_id']][] = $item;
    }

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
