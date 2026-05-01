<?php
// back-end/api/staff/profile.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../middleware/staff-auth.php';
include_once '../../middleware/account-auth.php';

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

$staffId = currentAccountId();

if (!$staffId) {
    sendResponse([
        'status' => 'error',
        'message' => 'Unauthorized. Please log in.'
    ]);
}

try {
    $stmt = $pdo->prepare("
        SELECT
            ua.account_id AS user_id,
            sp.first_name,
            sp.last_name,
            sp.gender,
            ua.email,
            ua.is_verified,
            r.role_name AS role,
            sp.barangay,
            sp.municipality,
            sp.province,
            ua.created_at,
            ua.last_login_at,
            spe.new_email AS pending_email
        FROM staff_accounts ua
        INNER JOIN roles r ON r.role_id = ua.role_id
        INNER JOIN staff_profiles sp ON sp.account_id = ua.account_id
        LEFT JOIN staff_pending_emails spe
            ON spe.account_id = ua.account_id
           AND spe.expires > NOW()
        WHERE ua.account_id = ? AND r.role_name = 'staff'
        LIMIT 1
    ");
    $stmt->execute([$staffId]);
    $staff = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$staff) {
        sendResponse([
            'status' => 'error',
            'message' => 'Staff profile not found.'
        ]);
    }

    sendResponse([
        'status' => 'success',
        'profile' => $staff
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
