<?php
// back-end/api/admin/customers/manage.php

header('Content-Type: application/json');

include_once '../../../middleware/admin-session.php';
include_once '../../../config/db_connect.php';
include_once '../../../middleware/admin-auth.php';
include_once '../../../middleware/account-auth.php';
include_once '../../../middleware/admin-activity.php';

function sendResponse(array $response): void
{
    global $pdo;

    if (
        isset($response['status']) &&
        $response['status'] === 'error' &&
        isset($pdo) &&
        $pdo instanceof PDO &&
        $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function cleanValue($value): string
{
    return trim((string) $value);
}

function normalizeGender($value): ?string
{
    $gender = strtolower(trim((string) $value));
    if ($gender === '') {
        return 'prefer_not_to_say';
    }

    return in_array($gender, ['male', 'female', 'prefer_not_to_say'], true)
        ? $gender
        : null;
}

function emailExistsAcrossAccounts(PDO $pdo, string $email, int $excludeCustomerId = 0): bool
{
    $customerStmt = $pdo->prepare("
        SELECT customer_id
        FROM customers
        WHERE email = ?
          AND customer_id <> ?
        LIMIT 1
    ");
    $customerStmt->execute([$email, $excludeCustomerId]);
    if ($customerStmt->fetch(PDO::FETCH_ASSOC)) {
        return true;
    }

    $staffStmt = $pdo->prepare("
        SELECT account_id
        FROM staff_accounts
        WHERE email = ?
        LIMIT 1
    ");
    $staffStmt->execute([$email]);
    if ($staffStmt->fetch(PDO::FETCH_ASSOC)) {
        return true;
    }

    $adminStmt = $pdo->prepare("
        SELECT admin_account_id
        FROM admin_accounts
        WHERE email = ?
        LIMIT 1
    ");
    $adminStmt->execute([$email]);

    return (bool) $adminStmt->fetch(PDO::FETCH_ASSOC);
}

$viewer = requireAccountRoles(['admin', 'superadmin']);
$viewerAccountId = (int) $viewer['account_id'];
$viewerRole = (string) $viewer['role'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->query("
            SELECT
                c.customer_id,
                c.first_name,
                c.last_name,
                c.gender,
                c.email,
                c.is_verified,
                c.created_at,
                COUNT(o.order_id) AS order_count
            FROM customers c
            LEFT JOIN orders o ON o.customer_id = c.customer_id
            GROUP BY
                c.customer_id,
                c.first_name,
                c.last_name,
                c.gender,
                c.email,
                c.is_verified,
                c.created_at
            ORDER BY c.created_at DESC, c.customer_id DESC
        ");

        sendResponse([
            'status' => 'success',
            'customers' => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ]);
    } catch (PDOException $e) {
        sendResponse([
            'status' => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$action = cleanValue($_POST['action'] ?? '');
$customerId = (int) ($_POST['customer_id'] ?? 0);
$firstName = cleanValue($_POST['first_name'] ?? '');
$lastName = cleanValue($_POST['last_name'] ?? '');
$gender = normalizeGender($_POST['gender'] ?? '');
$email = strtolower(cleanValue($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? '');
$isVerified = isset($_POST['is_verified']) ? (int) $_POST['is_verified'] : 1;

if (!in_array($isVerified, [0, 1], true)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid verification status.'
    ]);
}

if ($gender === null) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid gender value.'
    ]);
}

try {
    if ($action === 'create') {
        if ($firstName === '' || $lastName === '' || $email === '' || $password === '') {
            sendResponse([
                'status' => 'error',
                'message' => 'First name, last name, email, and password are required.'
            ]);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            sendResponse([
                'status' => 'error',
                'message' => 'Invalid email format.'
            ]);
        }

        if (strlen($password) < 6) {
            sendResponse([
                'status' => 'error',
                'message' => 'Password must be at least 6 characters.'
            ]);
        }

        if (emailExistsAcrossAccounts($pdo, $email)) {
            sendResponse([
                'status' => 'error',
                'message' => 'Email already registered.'
            ]);
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO customers (first_name, last_name, gender, email, password, is_verified)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $firstName,
            $lastName,
            $gender,
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            $isVerified
        ]);

        $newCustomerId = (int) $pdo->lastInsertId();
        $pdo->commit();

        logAdminActivity(
            $pdo,
            $viewerAccountId,
            'account',
            'Customer Account Created',
            sprintf(
                '%s created customer account #%s for %s (%s). Verification: %s.',
                adminActivityActorName(
                    trim((string) ($_SESSION['first_name'] ?? '')),
                    trim((string) ($_SESSION['last_name'] ?? '')),
                    $viewerRole === 'superadmin' ? 'Super Admin' : 'Admin'
                ),
                $newCustomerId,
                adminActivityActorName($firstName, $lastName, 'Customer'),
                $email,
                $isVerified === 1 ? 'verified' : 'pending'
            )
        );

        sendResponse([
            'status' => 'success',
            'message' => 'Customer created successfully.'
        ]);
    }

    if ($action === 'update') {
        if (!$customerId || $firstName === '' || $lastName === '' || $email === '') {
            sendResponse([
                'status' => 'error',
                'message' => 'Customer ID, first name, last name, and email are required.'
            ]);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            sendResponse([
                'status' => 'error',
                'message' => 'Invalid email format.'
            ]);
        }

        if ($password !== '' && strlen($password) < 6) {
            sendResponse([
                'status' => 'error',
                'message' => 'Password must be at least 6 characters.'
            ]);
        }

        $currentStmt = $pdo->prepare("
            SELECT customer_id
            FROM customers
            WHERE customer_id = ?
            LIMIT 1
        ");
        $currentStmt->execute([$customerId]);
        $currentCustomer = $currentStmt->fetch(PDO::FETCH_ASSOC);

        if (!$currentCustomer) {
            sendResponse([
                'status' => 'error',
                'message' => 'Customer not found.'
            ]);
        }

        if (emailExistsAcrossAccounts($pdo, $email, $customerId)) {
            sendResponse([
                'status' => 'error',
                'message' => 'Email already registered.'
            ]);
        }

        $pdo->beginTransaction();

        $updateStmt = $pdo->prepare("
            UPDATE customers
            SET first_name = ?, last_name = ?, gender = ?, email = ?, is_verified = ?
            WHERE customer_id = ?
        ");
        $updateStmt->execute([$firstName, $lastName, $gender, $email, $isVerified, $customerId]);

        if ($password !== '') {
            $passwordStmt = $pdo->prepare("
                UPDATE customers
                SET password = ?
                WHERE customer_id = ?
            ");
            $passwordStmt->execute([password_hash($password, PASSWORD_DEFAULT), $customerId]);
        }

        $cleanupPendingEmailStmt = $pdo->prepare("
            DELETE FROM customer_pending_emails
            WHERE customer_id = ?
        ");
        $cleanupPendingEmailStmt->execute([$customerId]);

        if ($isVerified === 1) {
            $cleanupVerificationStmt = $pdo->prepare("
                DELETE FROM customer_verifications
                WHERE customer_id = ?
                  AND type = 'verify_email'
            ");
            $cleanupVerificationStmt->execute([$customerId]);
        }

        $pdo->commit();

        logAdminActivity(
            $pdo,
            $viewerAccountId,
            'account',
            'Customer Account Updated',
            sprintf(
                '%s updated customer account #%s for %s. Verification: %s.',
                adminActivityActorName(
                    trim((string) ($_SESSION['first_name'] ?? '')),
                    trim((string) ($_SESSION['last_name'] ?? '')),
                    $viewerRole === 'superadmin' ? 'Super Admin' : 'Admin'
                ),
                $customerId,
                adminActivityActorName($firstName, $lastName, 'Customer'),
                $isVerified === 1 ? 'verified' : 'pending'
            )
        );

        sendResponse([
            'status' => 'success',
            'message' => 'Customer updated successfully.'
        ]);
    }

    if ($action === 'delete') {
        if (!$customerId) {
            sendResponse([
                'status' => 'error',
                'message' => 'Customer ID is required.'
            ]);
        }

        $customerStmt = $pdo->prepare("
            SELECT customer_id, first_name, last_name, email
            FROM customers
            WHERE customer_id = ?
            LIMIT 1
        ");
        $customerStmt->execute([$customerId]);
        $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

        if (!$customer) {
            sendResponse([
                'status' => 'error',
                'message' => 'Customer not found.'
            ]);
        }

        $orderCountStmt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM orders
            WHERE customer_id = ?
        ");
        $orderCountStmt->execute([$customerId]);
        $orderCount = (int) $orderCountStmt->fetchColumn();

        if ($orderCount > 0) {
            sendResponse([
                'status' => 'error',
                'message' => 'This customer has existing orders and cannot be deleted.'
            ]);
        }

        $pdo->beginTransaction();

        $deletePendingEmailStmt = $pdo->prepare("
            DELETE FROM customer_pending_emails
            WHERE customer_id = ?
        ");
        $deletePendingEmailStmt->execute([$customerId]);

        $deleteVerificationStmt = $pdo->prepare("
            DELETE FROM customer_verifications
            WHERE customer_id = ?
        ");
        $deleteVerificationStmt->execute([$customerId]);

        $deleteCustomerStmt = $pdo->prepare("
            DELETE FROM customers
            WHERE customer_id = ?
        ");
        $deleteCustomerStmt->execute([$customerId]);

        $pdo->commit();

        logAdminActivity(
            $pdo,
            $viewerAccountId,
            'account',
            'Customer Account Removed',
            sprintf(
                '%s removed customer account #%s for %s (%s).',
                adminActivityActorName(
                    trim((string) ($_SESSION['first_name'] ?? '')),
                    trim((string) ($_SESSION['last_name'] ?? '')),
                    $viewerRole === 'superadmin' ? 'Super Admin' : 'Admin'
                ),
                $customerId,
                adminActivityActorName((string) $customer['first_name'], (string) $customer['last_name'], 'Customer'),
                (string) $customer['email']
            )
        );

        sendResponse([
            'status' => 'success',
            'message' => 'Customer deleted successfully.'
        ]);
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Invalid action.'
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
