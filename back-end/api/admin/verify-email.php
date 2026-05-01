<?php
header('Content-Type: application/json');

include_once '../../config/db_connect.php';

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
if ($token === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Verification token missing.'
    ]);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT admin_account_id
        FROM admin_account_verifications
        WHERE token = ? AND expires_at > NOW()
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $verification = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$verification) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        sendResponse([
            'status' => 'error',
            'message' => 'Invalid or expired verification link.'
        ]);
    }

    $accountId = (int) $verification['admin_account_id'];

    $updateStmt = $pdo->prepare("
        UPDATE admin_accounts
        SET is_verified = 1
        WHERE admin_account_id = ?
    ");
    $updateStmt->execute([$accountId]);

    $deleteStmt = $pdo->prepare("
        DELETE FROM admin_account_verifications
        WHERE admin_account_id = ?
    ");
    $deleteStmt->execute([$accountId]);

    $pdo->commit();

    sendResponse([
        'status' => 'success',
        'message' => 'Email verified successfully.',
        'account_id' => (string) $accountId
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
