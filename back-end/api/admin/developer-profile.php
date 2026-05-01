<?php
// back-end/api/admin/developer-profile.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../middleware/admin-auth.php';
include_once '../../middleware/account-auth.php';

function sendResponse(array $response): void
{
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function profileImageUrl(?string $path): string
{
    $normalized = trim((string) $path);
    if ($normalized === '') {
        return appAssetPath('front-end/developer-profile/default-profile%20pic.jpg');
    }

    return appAssetPath(str_replace('\\', '/', $normalized));
}

requireAccountRoles(['admin', 'superadmin']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

try {
    $stmt = $pdo->query("
        SELECT
            aa.admin_account_id,
            aa.first_name,
            aa.last_name,
            aa.email,
            aa.profile_image_path,
            aa.is_active,
            aa.created_at,
            aa.last_login_at,
            r.role_name AS role
        FROM admin_accounts aa
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE r.role_name = 'superadmin'
        ORDER BY aa.admin_account_id ASC
        LIMIT 1
    ");

    $profile = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$profile) {
        sendResponse([
            'status' => 'error',
            'message' => 'Developer profile not found.'
        ]);
    }

    $profile['profile_image_url'] = profileImageUrl($profile['profile_image_path'] ?? null);

    sendResponse([
        'status' => 'success',
        'profile' => $profile
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
