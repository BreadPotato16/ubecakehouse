<?php
// back-end/api/customers/change_password.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

// Get inputs
$customer_id      = $_POST['customer_id'] ?? null;
$current_password = $_POST['current_password'] ?? '';
$new_password     = $_POST['new_password'] ?? '';

if (!$customer_id || empty($current_password) || empty($new_password)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Customer ID, current password, and new password are required.'
    ]);
}

if (strlen($new_password) < 6) {
    sendResponse([
        'status' => 'error',
        'message' => 'New password must be at least 6 characters.'
    ]);
}

try {
    // Get current hashed password
    $stmt = $pdo->prepare("
        SELECT password
        FROM customers
        WHERE customer_id = ?
    ");
    $stmt->execute([$customer_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        sendResponse([
            'status' => 'error',
            'message' => 'User not found.'
        ]);
    }

    // Verify current password
    if (!password_verify($current_password, $user['password'])) {
        sendResponse([
            'status' => 'error',
            'message' => 'Current password is incorrect.'
        ]);
    }

    // Hash new password
    $hashed_new_password = password_hash($new_password, PASSWORD_DEFAULT);

    // Update password
    $stmt = $pdo->prepare("
        UPDATE customers
        SET password = ?
        WHERE customer_id = ?
    ");
    $stmt->execute([$hashed_new_password, $customer_id]);

    sendResponse([
        'status' => 'success',
        'message' => 'Password changed successfully.'
    ]);

} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}