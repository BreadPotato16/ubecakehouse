<?php
// back-end/api/staff/reset-password.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../middleware/staff-activity.php';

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

$token = trim($_GET['token'] ?? '');
$newPassword = $_POST['password'] ?? '';

if ($token === '' || $newPassword === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Token and new password are required.'
    ]);
}

if (strlen($newPassword) < 6) {
    sendResponse([
        'status' => 'error',
        'message' => 'Password must be at least 6 characters.'
    ]);
}

try {
    $tokenHash = hash('sha256', $token);

    $stmt = $pdo->prepare("
        SELECT
            apr.reset_id,
            apr.account_id,
            apr.expires_at,
            apr.used_at,
            r.role_name AS role,
            ua.is_active,
            ua.is_verified,
            sp.first_name,
            sp.last_name
        FROM staff_password_resets apr
        INNER JOIN staff_accounts ua ON ua.account_id = apr.account_id
        INNER JOIN roles r ON r.role_id = ua.role_id
        INNER JOIN staff_profiles sp ON sp.account_id = ua.account_id
        WHERE apr.token_hash = ?
        LIMIT 1
    ");
    $stmt->execute([$tokenHash]);
    $reset = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$reset ||
        $reset['role'] !== 'staff' ||
        (int)$reset['is_active'] !== 1 ||
        (int)($reset['is_verified'] ?? 1) !== 1
    ) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid or expired token.'
        ]);
    }

    if (!empty($reset['used_at'])) {
        sendResponse([
            'status' => 'error',
            'message' => 'This reset link has already been used.'
        ]);
    }

    if (strtotime($reset['expires_at']) < time()) {
        $deleteStmt = $pdo->prepare("DELETE FROM staff_password_resets WHERE reset_id = ?");
        $deleteStmt->execute([$reset['reset_id']]);

        sendResponse([
            'status' => 'error',
            'message' => 'Token has expired.'
        ]);
    }

    $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

    $pdo->beginTransaction();

    $updateUserStmt = $pdo->prepare("
            UPDATE staff_accounts
        SET password = ?
        WHERE account_id = ?
    ");
    $updateUserStmt->execute([$hashedPassword, $reset['account_id']]);

    $markUsedStmt = $pdo->prepare("
            UPDATE staff_password_resets
        SET used_at = NOW()
        WHERE reset_id = ?
    ");
    $markUsedStmt->execute([$reset['reset_id']]);

    $cleanupStmt = $pdo->prepare("
        DELETE FROM staff_password_resets
        WHERE account_id = ? AND reset_id <> ?
    ");
    $cleanupStmt->execute([$reset['account_id'], $reset['reset_id']]);

    logStaffActivity(
        $pdo,
        (int) $reset['account_id'],
        'password',
        'Password Reset Completed',
        sprintf(
            '%s %s reset their staff password using a reset link.',
            trim((string) ($reset['first_name'] ?? 'Staff')),
            trim((string) ($reset['last_name'] ?? ''))
        )
    );

    $pdo->commit();

    sendResponse([
        'status' => 'success',
        'message' => 'Password has been reset successfully.'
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
