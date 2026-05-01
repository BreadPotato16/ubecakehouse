<?php
// back-end/api/staff/change-password.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../middleware/staff-auth.php';
include_once '../../middleware/account-auth.php';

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

$staffId = currentAccountId();
$currentPassword = $_POST['current_password'] ?? '';
$newPassword = $_POST['new_password'] ?? '';

if (!$staffId || empty($currentPassword) || empty($newPassword)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Current password and new password are required.'
    ]);
}

if (strlen($newPassword) < 6) {
    sendResponse([
        'status' => 'error',
        'message' => 'New password must be at least 6 characters.'
    ]);
}

try {
    $stmt = $pdo->prepare("
        SELECT ua.password, r.role_name AS role
        FROM staff_accounts ua
        INNER JOIN roles r ON r.role_id = ua.role_id
        WHERE ua.account_id = ?
        LIMIT 1
    ");
    $stmt->execute([$staffId]);
    $staff = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$staff || $staff['role'] !== 'staff') {
        sendResponse([
            'status' => 'error',
            'message' => 'Staff account not found.'
        ]);
    }

    if (!password_verify($currentPassword, $staff['password'])) {
        sendResponse([
            'status' => 'error',
            'message' => 'Current password is incorrect.'
        ]);
    }

    if (password_verify($newPassword, $staff['password'])) {
        sendResponse([
            'status' => 'error',
            'message' => 'New password must be different from your current password.'
        ]);
    }

    $hashedNewPassword = password_hash($newPassword, PASSWORD_DEFAULT);

    $updateStmt = $pdo->prepare("
        UPDATE staff_accounts
        SET password = ?
        WHERE account_id = ?
    ");
    $updateStmt->execute([$hashedNewPassword, $staffId]);

    $activityStmt = $pdo->prepare("
        INSERT INTO staff_activity_logs (account_id, action_type, action_label, details)
        VALUES (?, 'password', 'Password Changed', ?)
    ");
    $activityStmt->execute([
        $staffId,
        sprintf(
            '%s %s changed their staff account password.',
            trim((string) ($_SESSION['first_name'] ?? 'Staff')),
            trim((string) ($_SESSION['last_name'] ?? ''))
        )
    ]);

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
