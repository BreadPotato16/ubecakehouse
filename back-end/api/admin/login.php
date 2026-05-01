<?php
// back-end/api/admin/login.php

header('Content-Type: application/json');
include_once '../../middleware/admin-session.php';
include_once '../../config/db_connect.php';
include_once '../../middleware/admin-activity.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function isPasswordHash($value) {
    return is_string($value) && preg_match('/^\$2[aby]\$/', $value) === 1;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$portalRole = strtolower(trim((string) ($_SERVER['HTTP_X_PORTAL_ROLE'] ?? '')));
$isSuperadminPortal = $portalRole === 'superadmin';
$identifier = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';

if ($identifier === '' || $password === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Email and password are required.'
    ]);
}

try {
    $whereClause = 'aa.email = ?';
    $stmt = $pdo->prepare("
        SELECT
            aa.admin_account_id,
            aa.email,
            aa.password,
            aa.is_active,
            aa.is_verified,
            r.role_name AS role,
            aa.first_name,
            aa.last_name
        FROM admin_accounts aa
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE {$whereClause}
        LIMIT 1
    ");
    $stmt->execute([$identifier]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid email or password.'
        ]);
    }

    $isValidPassword = false;
    if (isPasswordHash($account['password'])) {
        $isValidPassword = password_verify($password, $account['password']);
    } elseif (hash_equals((string) $account['password'], (string) $password)) {
        $isValidPassword = true;

        $upgradeStmt = $pdo->prepare("
            UPDATE admin_accounts
            SET password = ?
            WHERE admin_account_id = ?
        ");
        $upgradeStmt->execute([
            password_hash($password, PASSWORD_DEFAULT),
            $account['admin_account_id']
        ]);
    }

    if (!$isValidPassword) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid email or password.'
        ]);
    }

    if (!in_array($account['role'], ['admin', 'superadmin'], true)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Access denied. This login is for admin accounts only.'
        ]);
    }

    if ((int) $account['is_active'] !== 1) {
        sendResponse([
            'status' => 'error',
            'message' => 'Your account has been deactivated.'
        ]);
    }

    session_regenerate_id(true);

    $_SESSION['account_id'] = $account['admin_account_id'];
    $_SESSION['user_id'] = $account['admin_account_id'];
    $_SESSION['role'] = $account['role'];
    $_SESSION['first_name'] = $account['first_name'];
    $_SESSION['last_name'] = $account['last_name'];
    $_SESSION['email'] = $account['email'];
    $lastLoginStmt = $pdo->prepare("
        UPDATE admin_accounts
        SET last_login_at = NOW()
        WHERE admin_account_id = ?
    ");
    $lastLoginStmt->execute([$account['admin_account_id']]);

    logAdminActivity(
        $pdo,
        (int) $account['admin_account_id'],
        'login',
        'Admin Login',
        sprintf(
            '%s signed in to the %s portal.',
            adminActivityActorName(
                trim((string) $account['first_name']),
                trim((string) $account['last_name'])
            ),
            $account['role'] === 'superadmin' ? 'superadmin' : 'admin'
        )
    );

    sendResponse([
        'status' => 'success',
        'message' => 'Login successful.',
        'user' => [
            'id' => $account['admin_account_id'],
            'first_name' => $account['first_name'],
            'last_name' => $account['last_name'],
            'email' => $account['email'],
            'role' => $account['role']
        ]
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
