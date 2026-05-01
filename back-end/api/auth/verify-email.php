<?php
// back-end/api/auth/verify-email.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {

    $token = trim($_GET['token'] ?? '');

    if (empty($token)) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Token is required.'
        ));
    }

    try {
        $stmt = $pdo->prepare("
            SELECT cv.verification_id, cv.customer_id, cv.expires_at, c.is_verified
            FROM customer_verifications cv
            JOIN customers c ON cv.customer_id = c.customer_id
            WHERE cv.token = ?
        ");
        $stmt->execute([$token]);
        $verification = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$verification) {
            sendResponse(array(
                'status'  => 'error',
                'message' => 'Invalid verification link.'
            ));
        }

        if ($verification['is_verified'] == 1) {
            sendResponse(array(
                'status'  => 'error',
                'message' => 'Email already verified. Please log in.'
            ));
        }

        if (strtotime($verification['expires_at']) < time()) {
            $stmt = $pdo->prepare("DELETE FROM customer_verifications WHERE verification_id = ?");
            $stmt->execute([$verification['verification_id']]);

            sendResponse(array(
                'status'  => 'error',
                'message' => 'Verification link expired. Please request a new one.'
            ));
        }

        // Transaction
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("UPDATE customers SET is_verified = 1 WHERE customer_id = ?");
        $stmt->execute([$verification['customer_id']]);

        $stmt = $pdo->prepare("DELETE FROM customer_verifications WHERE verification_id = ?");
        $stmt->execute([$verification['verification_id']]);

        $pdo->commit();

        sendResponse(array(
            'status'  => 'success',
            'message' => 'Email verified successfully! You can now log in.'
        ));

    } catch (PDOException $e) {
        $pdo->rollBack();

        sendResponse(array(
            'status'  => 'error',
            'message' => 'Something went wrong. Please try again.'
        ));
    }
}
