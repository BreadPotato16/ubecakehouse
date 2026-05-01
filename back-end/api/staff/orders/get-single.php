<?php
// back-end/api/staff/orders/get-single.php

header('Content-Type: application/json');
include_once '../../../middleware/staff-session.php';
include_once '../../../config/db_connect.php';
include_once '../../../middleware/staff-auth.php';

$order_id = $_GET['order_id'] ?? null;
if (!$order_id) {
    echo json_encode(['status'=>'error','message'=>'Order ID required'], JSON_PRETTY_PRINT);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT o.order_id, o.status, o.payment_method, o.amount_paid, o.special_request, o.created_at,
               o.staff_account_id,
               c.first_name, c.last_name, c.email,
               sp.first_name AS staff_first_name, sp.last_name AS staff_last_name, sa.email AS staff_email,
               l.name AS layer_name, f.name AS frosting_name, fs.name AS finish_name
        FROM orders o
        JOIN customers c ON o.customer_id = c.customer_id
        LEFT JOIN staff_accounts sa ON o.staff_account_id = sa.account_id
        LEFT JOIN staff_profiles sp ON sa.account_id = sp.account_id
        JOIN order_items oi ON o.order_id = oi.order_id
        JOIN layers l ON oi.layer_id = l.layer_id
        JOIN frosting_types f ON oi.frosting_id = f.frosting_id
        JOIN finish_styles fs ON oi.finish_id = fs.finish_id
        WHERE o.order_id = ?
    ");
    $stmt->execute([$order_id]);
    $order = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$order) {
        echo json_encode(['status'=>'error','message'=>'Order not found'], JSON_PRETTY_PRINT);
        exit;
    }

    echo json_encode(['status'=>'success','order'=>$order], JSON_PRETTY_PRINT);

} catch(PDOException $e) {
    echo json_encode(['status'=>'error','message'=>'Database error: '.$e->getMessage()], JSON_PRETTY_PRINT);
}
