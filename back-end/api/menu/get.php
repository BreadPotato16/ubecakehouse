<?php
// back-end/api/menu/get.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';

function sendResponse($response) {
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function menuImageUrl(?string $path): ?string {
    $normalized = trim((string) $path);
    if ($normalized === '') {
        return null;
    }

    return appAssetPath(str_replace('\\', '/', $normalized));
}

function attachMenuImageUrls(array $items): array {
    return array_map(static function ($item) {
        $imagePath = $item['image_path'] ?? null;
        $item['image_path'] = $imagePath;
        $item['image_url'] = menuImageUrl($imagePath);
        return $item;
    }, $items);
}

try {
    // Fetch active layers
    $stmt = $pdo->prepare("SELECT layer_id, name, price FROM layers WHERE is_active = 1 ORDER BY layer_id ASC");
    $stmt->execute();
    $layers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch active frosting types
    $stmt = $pdo->prepare("SELECT frosting_id, name, price, image_path FROM frosting_types WHERE is_active = 1 ORDER BY frosting_id ASC");
    $stmt->execute();
    $frostings = attachMenuImageUrls($stmt->fetchAll(PDO::FETCH_ASSOC));

    // Fetch active finish styles
    $stmt = $pdo->prepare("SELECT finish_id, name, price, image_path FROM finish_styles WHERE is_active = 1 ORDER BY finish_id ASC");
    $stmt->execute();
    $finishes = attachMenuImageUrls($stmt->fetchAll(PDO::FETCH_ASSOC));

    // Return JSON
    sendResponse([
        'status' => 'success',
        'layers' => $layers,
        'frostings' => $frostings,
        'finishes' => $finishes
    ]);

} catch (PDOException $e) {
    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
