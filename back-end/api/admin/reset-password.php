<?php
// back-end/api/admin/reset-password.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../middleware/admin-activity.php';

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

if (strlen($newPassword) < 8) {
    sendResponse([
        'status' => 'error',
        'message' => 'Password must be at least 8 characters.'
    ]);
}

try {
    $tokenHash = hash('sha256', $token);

    $stmt = $pdo->prepare("
        SELECT
            apr.reset_id,
            apr.admin_account_id,
            apr.expires_at,
            apr.used_at,
            aa.is_active,
            r.role_name AS role,
            aa.first_name,
            aa.last_name
        FROM admin_password_resets apr
        INNER JOIN admin_accounts aa ON aa.admin_account_id = apr.admin_account_id
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE apr.token_hash = ?
        LIMIT 1
    ");
    $stmt->execute([$tokenHash]);
    $reset = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$reset || !in_array($reset['role'], ['admin', 'superadmin'], true) || (int) $reset['is_active'] !== 1) {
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
        $deleteStmt = $pdo->prepare("DELETE FROM admin_password_resets WHERE reset_id = ?");
        $deleteStmt->execute([$reset['reset_id']]);

        sendResponse([
            'status' => 'error',
            'message' => 'Token has expired.'
        ]);
    }

    $pdo->beginTransaction();

    $updateStmt = $pdo->prepare("
        UPDATE admin_accounts
        SET password = ?
        WHERE admin_account_id = ?
    ");
    $updateStmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), $reset['admin_account_id']]);

    $usedStmt = $pdo->prepare("
        UPDATE admin_password_resets
        SET used_at = NOW()
        WHERE reset_id = ?
    ");
    $usedStmt->execute([$reset['reset_id']]);

    $cleanupStmt = $pdo->prepare("
        DELETE FROM admin_password_resets
        WHERE admin_account_id = ? AND reset_id <> ?
    ");
    $cleanupStmt->execute([$reset['admin_account_id'], $reset['reset_id']]);

    logAdminActivity(
        $pdo,
        (int) $reset['admin_account_id'],
        'password',
        'Password Reset Completed',
        sprintf(
            '%s completed a password reset using a secure reset link for the %s account.',
            adminActivityActorName(
                trim((string) ($reset['first_name'] ?? '')),
                trim((string) ($reset['last_name'] ?? ''))
            ),
            ($reset['role'] ?? 'admin') === 'superadmin' ? 'superadmin' : 'admin'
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
