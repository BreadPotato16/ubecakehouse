<?php
// back-end/api/admin/dashboard.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../middleware/admin-auth.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

try {
    $statsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total_orders,
            SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS orders_today,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_count,
            SUM(CASE WHEN status = 'payment_confirmed' THEN 1 ELSE 0 END) AS pending_count,
            SUM(CASE WHEN status = 'preparing' THEN 1 ELSE 0 END) AS preparing_count,
            SUM(CASE WHEN status = 'ready' THEN 1 ELSE 0 END) AS ready_count
        FROM orders
    ");
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $recentStmt = $pdo->query("
        SELECT
            o.order_id,
            o.status,
            o.payment_method,
            o.amount_paid,
            o.created_at,
            c.first_name,
            c.last_name
        FROM orders o
        INNER JOIN customers c ON c.customer_id = o.customer_id
        ORDER BY o.created_at DESC
        LIMIT 5
    ");
    $recentOrders = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

    sendResponse([
        'status' => 'success',
        'stats' => [
            'total_orders' => (int) ($stats['total_orders'] ?? 0),
            'orders_today' => (int) ($stats['orders_today'] ?? 0),
            'completed_count' => (int) ($stats['completed_count'] ?? 0),
            'pending_count' => (int) ($stats['pending_count'] ?? 0),
            'preparing_count' => (int) ($stats['preparing_count'] ?? 0),
            'ready_count' => (int) ($stats['ready_count'] ?? 0)
        ],
        'recent_orders' => $recentOrders
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
