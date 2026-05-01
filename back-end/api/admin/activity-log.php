<?php
// back-end/api/admin/activity-log.php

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
    $viewerRole = currentAccountRole();
    $search = trim($_GET['search'] ?? '');
    $type = trim($_GET['type'] ?? 'all');
    $dateFrom = trim($_GET['date_from'] ?? '');
    $dateTo = trim($_GET['date_to'] ?? '');
    $allowedTypes = ['login', 'logout', 'order', 'password', 'account'];
    $datePattern = '/^\d{4}-\d{2}-\d{2}$/';

    if (!in_array($type, array_merge(['all'], $allowedTypes), true)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid activity type.'
        ]);
    }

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

    $needle = '%' . $search . '%';

    $staffQuery = "
        SELECT
            al.log_id,
            al.action_type,
            al.action_label,
            al.details,
            al.created_at,
            'staff' AS role_type,
            sp.first_name,
            sp.last_name
        FROM staff_activity_logs al
        LEFT JOIN staff_accounts ua ON ua.account_id = al.account_id
        LEFT JOIN staff_profiles sp ON sp.account_id = al.account_id
        WHERE (? = 'all' OR al.action_type = ?)
          AND (? = '' OR sp.first_name LIKE ? OR sp.last_name LIKE ? OR al.action_label LIKE ? OR al.details LIKE ?)
          AND (? = '' OR DATE(al.created_at) >= ?)
          AND (? = '' OR DATE(al.created_at) <= ?)
    ";

    $adminQuery = "
        SELECT
            al.log_id,
            al.action_type,
            al.action_label,
            al.details,
            al.created_at,
            COALESCE(r.role_name, 'admin') AS role_type,
            aa.first_name,
            aa.last_name
        FROM admin_activity_logs al
        LEFT JOIN admin_accounts aa ON aa.admin_account_id = al.admin_account_id
        LEFT JOIN roles r ON r.role_id = aa.role_id
        WHERE (? = 'all' OR al.action_type = ?)
          AND (? = '' OR aa.first_name LIKE ? OR aa.last_name LIKE ? OR al.action_label LIKE ? OR al.details LIKE ?)
          AND (? = '' OR DATE(al.created_at) >= ?)
          AND (? = '' OR DATE(al.created_at) <= ?)
          AND (? = 1 OR COALESCE(r.role_name, '') <> 'superadmin')
    ";

    $query = "SELECT * FROM ( {$staffQuery} UNION ALL {$adminQuery} ) logs ORDER BY created_at DESC, log_id DESC";

    $params = [
        $type, $type, $search, $needle, $needle, $needle, $needle, $dateFrom, $dateFrom, $dateTo, $dateTo,
        $type, $type, $search, $needle, $needle, $needle, $needle, $dateFrom, $dateFrom, $dateTo, $dateTo, $viewerRole === 'superadmin' ? 1 : 0
    ];

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);

    sendResponse([
        'status' => 'success',
        'activities' => $stmt->fetchAll(PDO::FETCH_ASSOC)
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
