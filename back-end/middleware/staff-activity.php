<?php

function staffActivityActorName(string $firstName = '', string $lastName = '', string $fallback = 'Staff'): string {
    $fullName = trim($firstName . ' ' . $lastName);
    return $fullName !== '' ? $fullName : $fallback;
}

function logStaffActivity(PDO $pdo, int $accountId, string $actionType, string $actionLabel, string $details = ''): void {
    if ($accountId <= 0) {
        return;
    }

    $stmt = $pdo->prepare("
        INSERT INTO staff_activity_logs (account_id, action_type, action_label, details)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->execute([$accountId, $actionType, $actionLabel, $details !== '' ? $details : null]);
}
