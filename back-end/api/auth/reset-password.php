<?php
// back-end/api/auth/reset-password.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';

function sendResponse($response)
{
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Get token from URL
    $token = $_GET['token'] ?? '';
    $new_password = $_POST['password'] ?? '';

    if (empty($token) || empty($new_password)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Token and new password are required.'
        ]);
    }

    if (strlen($new_password) < 6) {
        sendResponse([
            'status' => 'error',
            'message' => 'Password must be at least 6 characters.'
        ]);
    }

    try {
        // Check token validity
        $stmt = $pdo->prepare("
            SELECT cv.customer_id, cv.expires_at
            FROM customer_verifications cv
            WHERE cv.token = ?
        ");
        $stmt->execute([$token]);
        $verification = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$verification) {
            sendResponse([
                'status' => 'error',
                'message' => 'Invalid or expired token.'
            ]);
        }

        // Check if token expired
        if (strtotime($verification['expires_at']) < time()) {
            // Delete expired token
            $stmt = $pdo->prepare("DELETE FROM customer_verifications WHERE token = ?");
            $stmt->execute([$token]);

            sendResponse([
                'status' => 'error',
                'message' => 'Token has expired.'
            ]);
        }

        // Hash new password
        $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);

        // Update customer password
        $stmt = $pdo->prepare("
            UPDATE customers
            SET password = ?
            WHERE customer_id = ?
        ");
        $stmt->execute([$hashed_password, $verification['customer_id']]);

        // Delete token after use
        $stmt = $pdo->prepare("DELETE FROM customer_verifications WHERE token = ?");
        $stmt->execute([$token]);

        sendResponse([
            'status' => 'success',
            'message' => 'Password has been reset successfully.'
        ]);
    } catch (PDOException $e) {
        sendResponse([
            'status' => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    }
} else {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.',
        'method' => $_SERVER['REQUEST_METHOD'],
        'get' => $_GET,
        'post' => $_POST
    ]);
}
