<?php
// back-end/api/staff/menu/manage.php

header('Content-Type: application/json');
include_once '../../../middleware/staff-session.php';

include_once '../../../config/db_connect.php';
include_once '../../../middleware/staff-auth.php';
include_once '../../../middleware/staff-activity.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function ensureImageColumn(PDO $pdo, string $table): void {
    $safeTable = str_replace('`', '', $table);
    try {
        $pdo->query("SELECT image_path FROM `{$safeTable}` LIMIT 0");
    } catch (PDOException $e) {
        $pdo->exec("ALTER TABLE `{$safeTable}` ADD COLUMN image_path VARCHAR(255) NULL AFTER price");
    }
}

function isManagedMenuImagePath(?string $path): bool {
    $normalized = strtolower(str_replace('\\', '/', trim((string) $path)));
    return $normalized !== '' && strpos($normalized, 'back-end/uploads/menu-images/') === 0;
}

function removeManagedMenuImage(?string $path): void {
    if (!isManagedMenuImagePath($path)) {
        return;
    }

    $rootPath = realpath(__DIR__ . '/../../../..');
    if ($rootPath === false) {
        return;
    }

    $target = $rootPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, trim((string) $path));
    if (is_file($target)) {
        @unlink($target);
    }
}

function saveMenuImageUpload(string $type): ?string {
    if (!isset($_FILES['image']) || (int) ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $uploadError = (int) ($_FILES['image']['error'] ?? UPLOAD_ERR_OK);
    if ($uploadError !== UPLOAD_ERR_OK) {
        sendResponse([
            'status' => 'error',
            'message' => 'Unable to upload menu image.'
        ]);
    }

    $tmpName = (string) ($_FILES['image']['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid menu image upload.'
        ]);
    }

    if ((int) ($_FILES['image']['size'] ?? 0) > 5 * 1024 * 1024) {
        sendResponse([
            'status' => 'error',
            'message' => 'Menu image must be 5 MB or smaller.'
        ]);
    }

    $imageInfo = @getimagesize($tmpName);
    if ($imageInfo === false) {
        sendResponse([
            'status' => 'error',
            'message' => 'Menu image must be a valid JPG, PNG, GIF, or WebP file.'
        ]);
    }

    $mime = strtolower((string) ($imageInfo['mime'] ?? ''));
    $allowedExtensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp'
    ];

    if (!isset($allowedExtensions[$mime])) {
        sendResponse([
            'status' => 'error',
            'message' => 'Menu image must be a JPG, PNG, GIF, or WebP file.'
        ]);
    }

    $uploadDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Upload folder is not available.'
        ]);
    }

    $menuImageDir = $uploadDir . DIRECTORY_SEPARATOR . 'menu-images';
    if (!is_dir($menuImageDir) && !mkdir($menuImageDir, 0777, true) && !is_dir($menuImageDir)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Unable to prepare the menu image folder.'
        ]);
    }

    $safeType = preg_replace('/[^a-z0-9-]/i', '-', strtolower($type));
    $fileName = sprintf(
        '%s-%s.%s',
        $safeType,
        bin2hex(random_bytes(8)),
        $allowedExtensions[$mime]
    );

    $absoluteTarget = $menuImageDir . DIRECTORY_SEPARATOR . $fileName;
    if (!move_uploaded_file($tmpName, $absoluteTarget)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Failed to save the menu image.'
        ]);
    }

    return 'back-end/uploads/menu-images/' . $fileName;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$action = trim($_POST['action'] ?? '');
$type = trim($_POST['type'] ?? '');
$name = trim($_POST['name'] ?? '');
$price = $_POST['price'] ?? null;
$id = $_POST['id'] ?? null;
$removeImage = isset($_POST['remove_image']) ? (int) $_POST['remove_image'] === 1 : false;

$typeMap = [
    'frosting' => ['table' => 'frosting_types', 'id' => 'frosting_id'],
    'finish' => ['table' => 'finish_styles', 'id' => 'finish_id']
];

if (!isset($typeMap[$type])) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid menu type.'
    ]);
}

$table = $typeMap[$type]['table'];
$idColumn = $typeMap[$type]['id'];
$orderItemsColumnMap = [
    'frosting' => 'frosting_id',
    'finish' => 'finish_id'
];
$orderItemsColumn = $orderItemsColumnMap[$type];
$accountId = (int) ($_SESSION['account_id'] ?? $_SESSION['user_id'] ?? 0);
$actorName = trim((string) ($_SESSION['first_name'] ?? 'Staff') . ' ' . (string) ($_SESSION['last_name'] ?? ''));
$typeLabel = ucfirst($type);

if (($action === 'create' || $action === 'update')) {
    if ($price === null || $price === '') {
        sendResponse([
            'status' => 'error',
            'message' => 'Price is required.'
        ]);
    }

    if (!is_numeric($price) || (float)$price < 0) {
        sendResponse([
            'status' => 'error',
            'message' => 'Price must be a valid non-negative number.'
        ]);
    }

    $price = number_format((float)$price, 2, '.', '');
}

try {
    ensureImageColumn($pdo, $table);

    if ($action === 'create') {
        if ($name === '') {
            sendResponse([
                'status' => 'error',
                'message' => 'Name is required.'
            ]);
        }

        $stmt = $pdo->prepare("SELECT {$idColumn}, is_active FROM {$table} WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $stmt->execute([$name]);
        $existingItem = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existingItem) {
            if ((int) ($existingItem['is_active'] ?? 1) === 0) {
                $newImagePath = saveMenuImageUpload($type);
                if ($newImagePath === null) {
                    sendResponse([
                        'status' => 'error',
                        'message' => 'Image is required when adding a menu item.'
                    ]);
                }

                $stmt = $pdo->prepare("UPDATE {$table} SET name = ?, price = ?, image_path = ?, is_active = 1 WHERE {$idColumn} = ?");
                $stmt->execute([$name, $price, $newImagePath, $existingItem[$idColumn]]);

                logStaffActivity(
                    $pdo,
                    $accountId,
                    'account',
                    'Menu Item Restored',
                    sprintf('%s restored %s menu item "%s" priced at %s.', $actorName !== '' ? $actorName : 'A staff member', strtolower($typeLabel), $name, $price)
                );

                sendResponse([
                    'status' => 'success',
                    'message' => 'Item restored successfully.'
                ]);
            }

            sendResponse([
                'status' => 'error',
                'message' => 'That item already exists.'
            ]);
        }

        $newImagePath = saveMenuImageUpload($type);
        if ($newImagePath === null) {
            sendResponse([
                'status' => 'error',
                'message' => 'Image is required when adding a menu item.'
            ]);
        }

        $stmt = $pdo->prepare("INSERT INTO {$table} (name, price, image_path, is_active) VALUES (?, ?, ?, 1)");
        $stmt->execute([$name, $price, $newImagePath]);

        logStaffActivity(
            $pdo,
            $accountId,
            'account',
            'Menu Item Created',
            sprintf('%s created %s menu item "%s" priced at %s.', $actorName !== '' ? $actorName : 'A staff member', strtolower($typeLabel), $name, $price)
        );

        sendResponse([
            'status' => 'success',
            'message' => 'Item added successfully.'
        ]);
    }

    if ($action === 'update') {
        if (!$id || $name === '') {
            sendResponse([
                'status' => 'error',
                'message' => 'Item ID, name, and price are required.'
            ]);
        }

        $stmt = $pdo->prepare("SELECT {$idColumn} FROM {$table} WHERE LOWER(name) = LOWER(?) AND {$idColumn} <> ? LIMIT 1");
        $stmt->execute([$name, $id]);
        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
            sendResponse([
                'status' => 'error',
                'message' => 'That item already exists.'
            ]);
        }

        $stmt = $pdo->prepare("SELECT image_path FROM {$table} WHERE {$idColumn} = ? LIMIT 1");
        $stmt->execute([$id]);
        $currentItem = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$currentItem) {
            sendResponse([
                'status' => 'error',
                'message' => 'Item not found.'
            ]);
        }

        $currentImagePath = $currentItem['image_path'] ?? null;
        $newImagePath = saveMenuImageUpload($type);
        $finalImagePath = $currentImagePath;

        if ($newImagePath !== null) {
            $finalImagePath = $newImagePath;
        } elseif ($removeImage) {
            $finalImagePath = null;
        }

        if (trim((string) $finalImagePath) === '') {
            sendResponse([
                'status' => 'error',
                'message' => 'Image is required for active frosting and finish menu items.'
            ]);
        }

        $stmt = $pdo->prepare("UPDATE {$table} SET name = ?, price = ?, image_path = ? WHERE {$idColumn} = ?");
        $stmt->execute([$name, $price, $finalImagePath, $id]);

        if (($newImagePath !== null || $removeImage) && isManagedMenuImagePath($currentImagePath)) {
            removeManagedMenuImage($currentImagePath);
        }

        logStaffActivity(
            $pdo,
            $accountId,
            'account',
            'Menu Item Updated',
            sprintf('%s updated %s menu item #%s to "%s" priced at %s.', $actorName !== '' ? $actorName : 'A staff member', strtolower($typeLabel), $id, $name, $price)
        );

        sendResponse([
            'status' => 'success',
            'message' => 'Item updated successfully.'
        ]);
    }

    if ($action === 'delete') {
        if (!$id) {
            sendResponse([
                'status' => 'error',
                'message' => 'Item ID is required.'
            ]);
        }

        $stmt = $pdo->prepare("SELECT name, image_path, is_active FROM {$table} WHERE {$idColumn} = ? LIMIT 1");
        $stmt->execute([$id]);
        $existingItem = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existingItem) {
            sendResponse([
                'status' => 'error',
                'message' => 'Item not found.'
            ]);
        }

        if ((int) ($existingItem['is_active'] ?? 1) === 0) {
            sendResponse([
                'status' => 'success',
                'message' => 'Item removed successfully.'
            ]);
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE {$orderItemsColumn} = ?");
        $stmt->execute([$id]);
        $usageCount = (int) $stmt->fetchColumn();

        if ($usageCount > 0) {
            $stmt = $pdo->prepare("UPDATE {$table} SET is_active = 0 WHERE {$idColumn} = ?");
            $stmt->execute([$id]);

            logStaffActivity(
                $pdo,
                $accountId,
                'account',
                'Menu Item Removed',
                sprintf(
                    '%s removed %s menu item #%s ("%s") from the active menu because it is referenced by %d order(s).',
                    $actorName !== '' ? $actorName : 'A staff member',
                    strtolower($typeLabel),
                    $id,
                    $existingItem['name'] ?? '',
                    $usageCount
                )
            );

            sendResponse([
                'status' => 'success',
                'message' => 'Item removed from the active menu successfully.'
            ]);
        }

        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE {$idColumn} = ?");
        $stmt->execute([$id]);

        removeManagedMenuImage($existingItem['image_path'] ?? null);

        logStaffActivity(
            $pdo,
            $accountId,
            'account',
            'Menu Item Deleted',
            sprintf('%s deleted %s menu item #%s ("%s").', $actorName !== '' ? $actorName : 'A staff member', strtolower($typeLabel), $id, $existingItem['name'] ?? '')
        );

        sendResponse([
            'status' => 'success',
            'message' => 'Item deleted successfully.'
        ]);
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Invalid action.'
    ]);
} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
