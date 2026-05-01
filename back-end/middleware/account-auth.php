<?php
// back-end/middleware/account-auth.php

include_once __DIR__ . '/auth-session.php';
include_once __DIR__ . '/../config/db_connect.php';

function currentAccountId() {
    return $_SESSION['account_id'] ?? $_SESSION['user_id'] ?? null;
}

function currentAccountRole() {
    return $_SESSION['role'] ?? null;
}

function clearCurrentAuthSession(): void {
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function isCurrentAccountStillAllowed(PDO $pdo, int $accountId, string $role): bool {
    if ($role === 'staff') {
        $stmt = $pdo->prepare("
            SELECT 1
            FROM staff_accounts
            WHERE account_id = ? AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$accountId]);
        return (bool) $stmt->fetchColumn();
    }

    if ($role === 'admin' || $role === 'superadmin') {
        $stmt = $pdo->prepare("
            SELECT 1
            FROM admin_accounts aa
            INNER JOIN roles r ON r.role_id = aa.role_id
            WHERE aa.admin_account_id = ? AND aa.is_active = 1 AND r.role_name = ?
            LIMIT 1
        ");
        $stmt->execute([$accountId, $role]);
        return (bool) $stmt->fetchColumn();
    }

    return true;
}

function requireAccountRoles(array $allowedRoles) {
    global $pdo;

    $accountId = currentAccountId();
    $role = currentAccountRole();

    if (!$accountId || !$role || !in_array($role, $allowedRoles, true)) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Unauthorized. Please log in.'
        ], JSON_PRETTY_PRINT);
        exit;
    }

    if ($pdo instanceof PDO && !isCurrentAccountStillAllowed($pdo, (int) $accountId, (string) $role)) {
        clearCurrentAuthSession();
        echo json_encode([
            'status' => 'error',
            'message' => 'Unauthorized. Please log in.'
        ], JSON_PRETTY_PRINT);
        exit;
    }

    return [
        'account_id' => (int) $accountId,
        'role' => $role
    ];
}
