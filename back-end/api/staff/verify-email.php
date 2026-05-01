<?php
// back-end/api/staff/verify-email.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../middleware/staff-activity.php';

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
        SELECT account_id
        FROM staff_account_verifications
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

    $accountId = (int) $verification['account_id'];

    $staffStmt = $pdo->prepare("
        SELECT sp.first_name, sp.last_name
        FROM staff_accounts sa
        INNER JOIN staff_profiles sp ON sp.account_id = sa.account_id
        WHERE sa.account_id = ?
        LIMIT 1
    ");
    $staffStmt->execute([$accountId]);
    $staff = $staffStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $updateStmt = $pdo->prepare("
        UPDATE staff_accounts
        SET is_verified = 1
        WHERE account_id = ?
    ");
    $updateStmt->execute([$accountId]);

    logStaffActivity(
        $pdo,
        $accountId,
        'account',
        'Email Verified',
        sprintf(
            '%s %s verified their staff email address.',
            trim((string) ($staff['first_name'] ?? 'Staff')),
            trim((string) ($staff['last_name'] ?? ''))
        )
    );

    $cleanupStmt = $pdo->prepare("
        DELETE FROM staff_account_verifications
        WHERE account_id = ?
    ");
    $cleanupStmt->execute([$accountId]);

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
