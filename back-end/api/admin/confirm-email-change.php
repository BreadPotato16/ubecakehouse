<?php
header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../middleware/admin-activity.php';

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
        SELECT ape.admin_account_id, ape.new_email, ape.expires, r.role_name AS role, aa.first_name, aa.last_name, aa.email AS current_email
        FROM admin_pending_emails ape
        INNER JOIN admin_accounts aa ON aa.admin_account_id = ape.admin_account_id
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE ape.token = ? AND ape.expires > NOW()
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

    $accountId = (int) $pending['admin_account_id'];
    $newEmail = strtolower(trim((string) $pending['new_email']));

    $duplicateStmt = $pdo->prepare("
        SELECT admin_account_id
        FROM admin_accounts
        WHERE email = ? AND admin_account_id <> ?
        LIMIT 1
    ");
    $duplicateStmt->execute([$newEmail, $accountId]);

    if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
        $cleanupStmt = $pdo->prepare("DELETE FROM admin_pending_emails WHERE admin_account_id = ?");
        $cleanupStmt->execute([$accountId]);
        $pdo->commit();

        sendResponse([
            'status' => 'error',
            'message' => 'That email address is already in use.'
        ]);
    }

    $updateStmt = $pdo->prepare("
        UPDATE admin_accounts
        SET email = ?
        WHERE admin_account_id = ?
    ");
    $updateStmt->execute([$newEmail, $accountId]);

    logAdminActivity(
        $pdo,
        $accountId,
        'account',
        'Email Changed',
        sprintf(
            '%s verified an email change for the %s account. Email updated from %s to %s.',
            adminActivityActorName(
                trim((string) ($pending['first_name'] ?? '')),
                trim((string) ($pending['last_name'] ?? ''))
            ),
            ($pending['role'] ?? 'admin') === 'superadmin' ? 'super admin' : 'admin',
            strtolower(trim((string) ($pending['current_email'] ?? ''))),
            $newEmail
        )
    );

    $cleanupStmt = $pdo->prepare("DELETE FROM admin_pending_emails WHERE admin_account_id = ?");
    $cleanupStmt->execute([$accountId]);

    $pdo->commit();

    sendResponse([
        'status' => 'success',
        'message' => 'Email successfully verified and updated.',
        'account_id' => (string) $accountId,
        'email' => $newEmail,
        'role' => $pending['role']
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
