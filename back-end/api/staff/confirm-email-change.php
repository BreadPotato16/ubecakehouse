<?php
// back-end/api/staff/confirm-email-change.php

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

    $pendingStmt = $pdo->prepare("
        SELECT
            spe.account_id,
            spe.new_email,
            sp.first_name,
            sp.last_name,
            sa.email AS current_email
        FROM staff_pending_emails spe
        INNER JOIN staff_accounts sa ON sa.account_id = spe.account_id
        INNER JOIN staff_profiles sp ON sp.account_id = sa.account_id
        WHERE spe.token = ? AND spe.expires > NOW()
        LIMIT 1
    ");
    $pendingStmt->execute([$token]);
    $pending = $pendingStmt->fetch(PDO::FETCH_ASSOC);

    if (!$pending) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        sendResponse([
            'status' => 'error',
            'message' => 'Invalid or expired token.'
        ]);
    }

    $accountId = (int) $pending['account_id'];
    $newEmail = strtolower(trim((string) $pending['new_email']));

    $duplicateStmt = $pdo->prepare("
        SELECT account_id
        FROM staff_accounts
        WHERE email = ? AND account_id <> ?
        LIMIT 1
    ");
    $duplicateStmt->execute([$newEmail, $accountId]);
    if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
        $cleanupStmt = $pdo->prepare("
            DELETE FROM staff_pending_emails
            WHERE account_id = ?
        ");
        $cleanupStmt->execute([$accountId]);
        $pdo->commit();

        sendResponse([
            'status' => 'error',
            'message' => 'That email address is already in use.'
        ]);
    }

    $updateStmt = $pdo->prepare("
        UPDATE staff_accounts
        SET email = ?, is_verified = 1
        WHERE account_id = ?
    ");
    $updateStmt->execute([$newEmail, $accountId]);

    logStaffActivity(
        $pdo,
        $accountId,
        'account',
        'Email Changed',
        sprintf(
            '%s %s verified and changed their staff email from %s to %s.',
            trim((string) ($pending['first_name'] ?? 'Staff')),
            trim((string) ($pending['last_name'] ?? '')),
            strtolower(trim((string) ($pending['current_email'] ?? ''))),
            $newEmail
        )
    );

    $cleanupStmt = $pdo->prepare("
        DELETE FROM staff_pending_emails
        WHERE account_id = ?
    ");
    $cleanupStmt->execute([$accountId]);

    $pdo->commit();

    sendResponse([
        'status' => 'success',
        'message' => 'Email successfully verified and updated.',
        'account_id' => (string) $accountId,
        'email' => $newEmail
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
