<?php

function adminActivityActorName(string $firstName = '', string $lastName = '', string $fallback = 'Admin'): string {
    $fullName = trim($firstName . ' ' . $lastName);
    return $fullName !== '' ? $fullName : $fallback;
}

function logAdminActivity(PDO $pdo, int $adminAccountId, string $actionType, string $actionLabel, string $details = ''): void {
    if ($adminAccountId <= 0) {
        return;
    }

    $stmt = $pdo->prepare("
        INSERT INTO admin_activity_logs (admin_account_id, action_type, action_label, details)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->execute([$adminAccountId, $actionType, $actionLabel, $details !== '' ? $details : null]);
}
