<?php
// back-end/api/admin/change-password.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../middleware/admin-auth.php';
include_once '../../middleware/account-auth.php';
include_once '../../middleware/admin-activity.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function isPasswordHash($value) {
    return is_string($value) && preg_match('/^\$2[aby]\$/', $value) === 1;
}

$accountId = currentAccountId();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$currentPassword = $_POST['current_password'] ?? '';
$newPassword = $_POST['new_password'] ?? '';

if ($currentPassword === '' || $newPassword === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Current password and new password are required.'
    ]);
}

if (strlen($newPassword) < 8) {
    sendResponse([
        'status' => 'error',
        'message' => 'New password must be at least 8 characters.'
    ]);
}

try {
    $stmt = $pdo->prepare("
        SELECT aa.password, r.role_name AS role
        FROM admin_accounts aa
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE aa.admin_account_id = ?
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account || !in_array($account['role'], ['admin', 'superadmin'], true)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Admin account not found.'
        ]);
    }

    $currentMatches = isPasswordHash($account['password'])
        ? password_verify($currentPassword, $account['password'])
        : hash_equals((string) $account['password'], (string) $currentPassword);

    if (!$currentMatches) {
        sendResponse([
            'status' => 'error',
            'message' => 'Current password is incorrect.'
        ]);
    }

    $newMatchesCurrent = isPasswordHash($account['password'])
        ? password_verify($newPassword, $account['password'])
        : hash_equals((string) $account['password'], (string) $newPassword);

    if ($newMatchesCurrent) {
        sendResponse([
            'status' => 'error',
            'message' => 'New password must be different from your current password.'
        ]);
    }

    $updateStmt = $pdo->prepare("
        UPDATE admin_accounts
        SET password = ?
        WHERE admin_account_id = ?
    ");
    $updateStmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), $accountId]);

    logAdminActivity(
        $pdo,
        $accountId,
        'password',
        'Password Changed',
        sprintf(
            '%s changed their account password from the %s portal.',
            adminActivityActorName(
                trim((string) ($_SESSION['first_name'] ?? '')),
                trim((string) ($_SESSION['last_name'] ?? ''))
            ),
            ($account['role'] ?? 'admin') === 'superadmin' ? 'superadmin' : 'admin'
        )
    );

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
