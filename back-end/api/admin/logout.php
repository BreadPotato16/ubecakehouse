<?php
// back-end/api/admin/logout.php

header('Content-Type: application/json');
include_once '../../middleware/admin-session.php';
include_once '../../config/db_connect.php';
include_once '../../middleware/admin-activity.php';

if ((!isset($_SESSION['account_id']) && !isset($_SESSION['user_id'])) || !in_array($_SESSION['role'] ?? '', ['admin', 'superadmin'], true)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'No active admin session found.'
    ], JSON_PRETTY_PRINT);
    exit;
}

$accountId = (int) ($_SESSION['account_id'] ?? $_SESSION['user_id']);
$firstName = trim((string) ($_SESSION['first_name'] ?? 'Admin'));
$lastName = trim((string) ($_SESSION['last_name'] ?? ''));

try {
    logAdminActivity(
        $pdo,
        $accountId,
        'logout',
        'Admin Logout',
        sprintf(
            '%s signed out of the %s portal.',
            adminActivityActorName($firstName, $lastName),
            ($_SESSION['role'] ?? '') === 'superadmin' ? 'superadmin' : 'admin'
        )
    );
} catch (PDOException $e) {
    error_log('Failed to write admin logout activity: ' . $e->getMessage());
}

$_SESSION = [];
session_destroy();

echo json_encode([
    'status' => 'success',
    'message' => 'Logged out successfully.'
], JSON_PRETTY_PRINT);
