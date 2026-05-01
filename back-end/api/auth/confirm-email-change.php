<?php
// back-end/api/auth/confirm-email-change.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';

// Send JSON response and exit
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

$token = trim($_GET['token'] ?? '');
if (!$token) {
    sendResponse([
        'status' => 'error',
        'message' => 'Verification token missing.'
    ]);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT * FROM customer_pending_emails
        WHERE token = ? AND expires > NOW()
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $pending = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pending) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        sendResponse([
            'status' => 'error',
            'message' => 'Invalid or expired token.'
        ]);
    }

    $customer_id = $pending['customer_id'];
    $new_email   = strtolower(trim($pending['new_email']));

    $stmt = $pdo->prepare("
        SELECT customer_id
        FROM customers
        WHERE email = ? AND customer_id <> ?
        LIMIT 1
    ");
    $stmt->execute([$new_email, $customer_id]);

    if ($stmt->fetch(PDO::FETCH_ASSOC)) {
        $stmt = $pdo->prepare("
            DELETE FROM customer_pending_emails
            WHERE customer_id = ?
        ");
        $stmt->execute([$customer_id]);
        $pdo->commit();

        sendResponse([
            'status' => 'error',
            'message' => 'That email address is already in use.'
        ]);
    }

    $stmt = $pdo->prepare("
        UPDATE customers
        SET email = ?
        WHERE customer_id = ?
    ");
    $stmt->execute([$new_email, $customer_id]);

    $stmt = $pdo->prepare("
        DELETE FROM customer_pending_emails
        WHERE customer_id = ?
    ");
    $stmt->execute([$customer_id]);

    $pdo->commit();

    sendResponse([
        'status' => 'success',
        'message' => 'Email successfully verified and updated.',
        'customer_id' => (string) $customer_id,
        'email' => $new_email
    ]);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
