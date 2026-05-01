<?php
// back-end/api/auth/log-in.php

header('Content-Type: application/json');
include_once '../../middleware/auth-session.php';
include_once '../../config/db_connect.php';
include_once '../../middleware/admin-activity.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function isPasswordHash($value) {
    return is_string($value) && preg_match('/^\$2[aby]\$/', $value) === 1;
}

function verifyStoredPassword(PDO $pdo, string $table, string $idColumn, int $id, string $storedPassword, string $submittedPassword): bool
{
    if (isPasswordHash($storedPassword)) {
        return password_verify($submittedPassword, $storedPassword);
    }

    if (!hash_equals((string) $storedPassword, (string) $submittedPassword)) {
        return false;
    }

    $stmt = $pdo->prepare("UPDATE {$table} SET password = ? WHERE {$idColumn} = ?");
    $stmt->execute([password_hash($submittedPassword, PASSWORD_DEFAULT), $id]);

    return true;
}

function sessionScopeForRole(string $role): string
{
    if (in_array($role, ['customer', 'staff', 'admin', 'superadmin'], true)) {
        return $role;
    }

    return 'shared';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$email = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';

if ($email === '' || $password === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'Email and password are required.'
    ]);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid email format.'
    ]);
}

try {
    $candidates = [];

    $adminStmt = $pdo->prepare("
        SELECT
            aa.admin_account_id AS account_id,
            aa.email,
            aa.password,
            aa.is_active,
            aa.is_verified,
            aa.first_name,
            aa.last_name,
            r.role_name AS role
        FROM admin_accounts aa
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE aa.email = ?
    ");
    $adminStmt->execute([$email]);
    foreach ($adminStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['account_type'] = 'admin';
        $candidates[] = $row;
    }

    $staffStmt = $pdo->prepare("
        SELECT
            sa.account_id,
            sa.email,
            sa.password,
            sa.is_active,
            sa.is_verified,
            sas.status_key AS approval_status,
            sp.first_name,
            sp.last_name,
            r.role_name AS role
        FROM staff_accounts sa
        INNER JOIN roles r ON r.role_id = sa.role_id
        INNER JOIN staff_profiles sp ON sp.account_id = sa.account_id
        LEFT JOIN staff_approval_statuses sas ON sas.approval_status_id = sa.approval_status_id
        WHERE sa.email = ?
    ");
    $staffStmt->execute([$email]);
    foreach ($staffStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['account_type'] = 'staff';
        $candidates[] = $row;
    }

    $customerStmt = $pdo->prepare("
        SELECT
            customer_id AS account_id,
            email,
            password,
            first_name,
            last_name,
            is_verified
        FROM customers
        WHERE email = ?
    ");
    $customerStmt->execute([$email]);
    foreach ($customerStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['role'] = 'customer';
        $row['account_type'] = 'customer';
        $candidates[] = $row;
    }

    if (!$candidates) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid email or password.'
        ]);
    }

    $matched = [];

    foreach ($candidates as $candidate) {
        $isMatch = false;

        if ($candidate['account_type'] === 'admin') {
            $isMatch = verifyStoredPassword($pdo, 'admin_accounts', 'admin_account_id', (int) $candidate['account_id'], (string) $candidate['password'], $password);
        } elseif ($candidate['account_type'] === 'staff') {
            $isMatch = verifyStoredPassword($pdo, 'staff_accounts', 'account_id', (int) $candidate['account_id'], (string) $candidate['password'], $password);
        } else {
            $isMatch = verifyStoredPassword($pdo, 'customers', 'customer_id', (int) $candidate['account_id'], (string) $candidate['password'], $password);
        }

        if ($isMatch) {
            $matched[] = $candidate;
        }
    }

    if (!$matched) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid email or password.'
        ]);
    }

    usort($matched, static function ($left, $right) {
        $priority = [
            'superadmin' => 1,
            'admin' => 2,
            'staff' => 3,
            'customer' => 4,
        ];

        return ($priority[$left['role']] ?? 99) <=> ($priority[$right['role']] ?? 99);
    });

    $account = $matched[0];

    if ($account['role'] === 'customer' && (int) $account['is_verified'] !== 1) {
        sendResponse([
            'status' => 'error',
            'message' => 'Please verify your email before logging in.'
        ]);
    }

    if ($account['role'] === 'staff') {
        if ((int) ($account['is_verified'] ?? 1) !== 1) {
            sendResponse([
                'status' => 'error',
                'message' => 'Please verify your email before logging in.'
            ]);
        }

        if (($account['approval_status'] ?? 'pending') === 'pending') {
            sendResponse([
                'status' => 'error',
                'message' => 'Your staff registration is still pending admin approval. Please contact your admin.'
            ]);
        }

        if (($account['approval_status'] ?? '') === 'rejected') {
            sendResponse([
                'status' => 'error',
                'message' => 'Your staff registration was not approved. Please contact your admin.'
            ]);
        }

        if ((int) $account['is_active'] !== 1) {
            sendResponse([
                'status' => 'error',
                'message' => 'Your account has been deactivated. Contact your administrator.'
            ]);
        }
    }

    if (in_array($account['role'], ['admin', 'superadmin'], true) && (int) $account['is_active'] !== 1) {
        sendResponse([
            'status' => 'error',
            'message' => 'Your account has been deactivated.'
        ]);
    }

    switchAuthSessionScope(sessionScopeForRole((string) $account['role']));
    session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['account_id'] = (int) $account['account_id'];
    $_SESSION['user_id'] = (int) $account['account_id'];
    $_SESSION['role'] = $account['role'];
    $_SESSION['first_name'] = $account['first_name'];
    $_SESSION['last_name'] = $account['last_name'];
    $_SESSION['email'] = $account['email'];

    if ($account['role'] === 'customer') {
        $_SESSION['customer_id'] = (int) $account['account_id'];
    }

    if (in_array($account['role'], ['admin', 'superadmin'], true)) {
        $lastLoginStmt = $pdo->prepare("
            UPDATE admin_accounts
            SET last_login_at = NOW()
            WHERE admin_account_id = ?
        ");
        $lastLoginStmt->execute([(int) $account['account_id']]);

        logAdminActivity(
            $pdo,
            (int) $account['account_id'],
            'login',
            'Admin Login',
            sprintf(
                '%s signed in through the shared portal as %s.',
                adminActivityActorName(
                    trim((string) $account['first_name']),
                    trim((string) $account['last_name'])
                ),
                $account['role']
            )
        );
    } elseif ($account['role'] === 'staff') {
        $lastLoginStmt = $pdo->prepare("
            UPDATE staff_accounts
            SET last_login_at = NOW()
            WHERE account_id = ?
        ");
        $lastLoginStmt->execute([(int) $account['account_id']]);

        $activityStmt = $pdo->prepare("
            INSERT INTO staff_activity_logs (account_id, action_type, action_label, details)
            VALUES (?, 'login', 'Staff Login', ?)
        ");
        $activityStmt->execute([
            (int) $account['account_id'],
            sprintf(
                '%s %s logged in to the shared portal.',
                trim((string) $account['first_name']),
                trim((string) $account['last_name'])
            )
        ]);
    }

    sendResponse([
        'status' => 'success',
        'message' => 'Login successful.',
        'user' => [
            'id' => (int) $account['account_id'],
            'email' => $account['email'],
            'first_name' => $account['first_name'],
            'last_name' => $account['last_name'],
            'role' => $account['role'],
        ]
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
