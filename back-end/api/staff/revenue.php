<?php
// back-end/api/staff/revenue.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../middleware/staff-auth.php';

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
    $dateFrom = trim($_GET['date_from'] ?? '');
    $dateTo = trim($_GET['date_to'] ?? '');
    $datePattern = '/^\d{4}-\d{2}-\d{2}$/';

    if ($dateFrom !== '' && preg_match($datePattern, $dateFrom) !== 1) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid from date.'
        ]);
    }

    if ($dateTo !== '' && preg_match($datePattern, $dateTo) !== 1) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid to date.'
        ]);
    }

    $whereParts = ["payment_method IS NOT NULL"];
    $params = [];

    if ($dateFrom !== '') {
        $whereParts[] = "DATE(created_at) >= ?";
        $params[] = $dateFrom;
    }

    if ($dateTo !== '') {
        $whereParts[] = "DATE(created_at) <= ?";
        $params[] = $dateTo;
    }

    $whereClause = 'WHERE ' . implode(' AND ', $whereParts);

    $summaryStmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(amount_paid), 0) AS total_revenue,
            COALESCE(SUM(CASE WHEN payment_method = 'gcash' THEN amount_paid ELSE 0 END), 0) AS gcash_revenue,
            COALESCE(SUM(CASE WHEN payment_method = 'maya' THEN amount_paid ELSE 0 END), 0) AS maya_revenue,
            COUNT(*) AS transactions
        FROM orders
        {$whereClause}
    ");
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $trendStmt = $pdo->prepare("
        SELECT DATE(created_at) AS period_label, COALESCE(SUM(amount_paid), 0) AS revenue
        FROM orders
        {$whereClause}
        GROUP BY DATE(created_at)
        ORDER BY DATE(created_at) ASC
    ");
    $trendStmt->execute($params);
    $trendRows = $trendStmt->fetchAll(PDO::FETCH_ASSOC);

    $historyQuery = "
        SELECT
            o.order_id,
            o.created_at,
            o.status,
            o.payment_method,
            o.amount_paid,
            c.first_name,
            c.last_name,
            MAX(l.name) AS layer,
            MAX(f.name) AS frosting,
            MAX(fs.name) AS finish
        FROM orders o
        INNER JOIN customers c ON c.customer_id = o.customer_id
        LEFT JOIN order_items oi ON oi.order_id = o.order_id
        LEFT JOIN layers l ON oi.layer_id = l.layer_id
        LEFT JOIN frosting_types f ON oi.frosting_id = f.frosting_id
        LEFT JOIN finish_styles fs ON oi.finish_id = fs.finish_id
        WHERE o.payment_method IS NOT NULL
    ";
    $historyParams = [];

    if ($dateFrom !== '') {
        $historyQuery .= " AND DATE(o.created_at) >= ?";
        $historyParams[] = $dateFrom;
    }

    if ($dateTo !== '') {
        $historyQuery .= " AND DATE(o.created_at) <= ?";
        $historyParams[] = $dateTo;
    }

    $historyQuery .= "
        GROUP BY
            o.order_id,
            o.created_at,
            o.status,
            o.payment_method,
            o.amount_paid,
            c.first_name,
            c.last_name
        ORDER BY o.created_at DESC
    ";
    $historyStmt = $pdo->prepare($historyQuery);
    $historyStmt->execute($historyParams);

    sendResponse([
        'status' => 'success',
        'summary' => [
            'total_revenue' => (float) ($summary['total_revenue'] ?? 0),
            'gcash_revenue' => (float) ($summary['gcash_revenue'] ?? 0),
            'maya_revenue' => (float) ($summary['maya_revenue'] ?? 0),
            'transactions' => (int) ($summary['transactions'] ?? 0)
        ],
        'trend' => $trendRows,
        'transactions' => $historyStmt->fetchAll(PDO::FETCH_ASSOC)
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
