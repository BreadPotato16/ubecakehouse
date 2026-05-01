<?php
// back-end/api/staff/logout.php

header('Content-Type: application/json');
include_once '../../middleware/staff-session.php';
include_once '../../config/db_connect.php';
include_once '../../middleware/staff-activity.php';

// Check if staff is logged in
if ((!isset($_SESSION['account_id']) && !isset($_SESSION['user_id'])) || ($_SESSION['role'] ?? '') !== 'staff') {
    $response = array(
        'status'  => 'error',
        'message' => 'No active session found.'
    );
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

$accountId = (int) ($_SESSION['account_id'] ?? $_SESSION['user_id']);
$firstName = trim((string) ($_SESSION['first_name'] ?? 'Staff'));
$lastName = trim((string) ($_SESSION['last_name'] ?? ''));

try {
    logStaffActivity(
        $pdo,
        $accountId,
        'logout',
        'Staff Logout',
        sprintf(
            '%s signed out of the staff portal.',
            staffActivityActorName($firstName, $lastName)
        )
    );
} catch (PDOException $e) {
    error_log('Failed to write staff logout activity: ' . $e->getMessage());
}

// Destroy the session
$_SESSION = array();
session_destroy();

$response = array(
    'status'  => 'success',
    'message' => 'Logged out successfully.'
);
echo json_encode($response, JSON_PRETTY_PRINT);
