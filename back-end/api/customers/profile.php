<?php
// back-end/api/customers/profile.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';

function sendResponse(array $response): void
{
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function ensureCustomerProfileImageColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $checked = true;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM customers LIKE 'profile_image_path'");
        if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN profile_image_path VARCHAR(255) NULL AFTER gender");
        }
    } catch (PDOException $e) {
        throw $e;
    }
}

function ensureCustomerContactNumberColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $checked = true;
    $stmt = $pdo->query("SHOW COLUMNS FROM customers LIKE 'contact_number'");
    if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
        $pdo->exec("ALTER TABLE customers ADD COLUMN contact_number VARCHAR(30) NULL AFTER email");
    }
}

function customerProfileImageUrl(?string $path): string
{
    $normalized = trim((string) $path);
    if ($normalized === '') {
        return appAssetPath('front-end/developer-profile/default-profile%20pic.jpg');
    }

    return appAssetPath(str_replace('\\', '/', $normalized));
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$customerId = (int) ($_GET['customer_id'] ?? 0);

if ($customerId <= 0) {
    sendResponse([
        'status' => 'error',
        'message' => 'Customer ID is required.'
    ]);
}

try {
    ensureCustomerProfileImageColumn($pdo);
    ensureCustomerContactNumberColumn($pdo);

    $stmt = $pdo->prepare("
        SELECT
            customer_id,
            first_name,
            last_name,
            gender,
            profile_image_path,
            email,
            contact_number,
            is_verified,
            created_at
        FROM customers
        WHERE customer_id = ?
        LIMIT 1
    ");
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        sendResponse([
            'status' => 'error',
            'message' => 'Customer not found.'
        ]);
    }

    $customer['profile_image_url'] = customerProfileImageUrl($customer['profile_image_path'] ?? null);

    sendResponse([
        'status' => 'success',
        'profile' => $customer
    ]);
} catch (PDOException $e) {
    $message = 'Database error. Please try again later.';
    if (function_exists('appIsLocalEnvironment') && appIsLocalEnvironment()) {
        $message .= ' ' . $e->getMessage();
    }

    sendResponse([
        'status' => 'error',
        'message' => $message
    ]);
}
