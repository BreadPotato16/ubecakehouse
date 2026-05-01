<?php
// back-end/api/admin/orders/update-status.php

header('Content-Type: application/json');
include_once '../../../middleware/admin-session.php';

include_once '../../../config/db_connect.php';
include_once '../../../config/mail.php';
include_once '../../../middleware/admin-auth.php';
include_once '../../../middleware/admin-activity.php';

require '../../../libs/PHPMAILER/src/Exception.php';
require '../../../libs/PHPMAILER/src/PHPMailer.php';
require '../../../libs/PHPMAILER/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

function normalizeOrderStatus($value): string
{
    $status = strtolower(trim((string) $value));
    if ($status === 'complete') {
        return 'completed';
    }

    return $status;
}

function ensureOrderEnhancementColumns(PDO $pdo): void
{
    $columns = [
        'pickup_datetime' => "ALTER TABLE orders ADD COLUMN pickup_datetime DATETIME NULL AFTER special_request",
        'contact_number' => "ALTER TABLE orders ADD COLUMN contact_number VARCHAR(30) NULL AFTER pickup_datetime",
        'cancellation_requested' => "ALTER TABLE orders ADD COLUMN cancellation_requested TINYINT(1) NOT NULL DEFAULT 0 AFTER contact_number",
        'cancellation_reason' => "ALTER TABLE orders ADD COLUMN cancellation_reason TEXT NULL AFTER cancellation_requested",
        'cancellation_requested_at' => "ALTER TABLE orders ADD COLUMN cancellation_requested_at DATETIME NULL AFTER cancellation_reason"
    ];

    foreach ($columns as $column => $sql) {
        $stmt = $pdo->query("SHOW COLUMNS FROM orders LIKE " . $pdo->quote($column));
        if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec($sql);
        }
    }

    $pdo->exec("
        UPDATE orders
        SET pickup_datetime = DATE_ADD(created_at, INTERVAL 3 DAY)
        WHERE pickup_datetime IS NULL AND created_at IS NOT NULL
    ");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.'], JSON_PRETTY_PRINT);
    exit;
}

$orderId = $_POST['order_id'] ?? '';
$newStatus = normalizeOrderStatus($_POST['status'] ?? '');

if ($orderId === '' || $newStatus === '') {
    echo json_encode(['status' => 'error', 'message' => 'Order ID and status are required.'], JSON_PRETTY_PRINT);
    exit;
}

$allowedStatuses = ['preparing', 'ready', 'completed', 'cancelled', 'cancellation_rejected'];
if (!in_array($newStatus, $allowedStatuses, true)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid status.'], JSON_PRETTY_PRINT);
    exit;
}

try {
    ensureOrderEnhancementColumns($pdo);
    $stmt = $pdo->prepare("
        SELECT o.order_id, o.status, o.cancellation_requested, c.email, c.first_name
        FROM orders o
        INNER JOIN customers c ON c.customer_id = o.customer_id
        WHERE o.order_id = ?
        LIMIT 1
    ");
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        echo json_encode(['status' => 'error', 'message' => 'Order not found.'], JSON_PRETTY_PRINT);
        exit;
    }

    $validTransitions = [
        'payment_confirmed' => 'preparing',
        'preparing' => 'ready',
        'ready' => 'completed'
    ];

    $isCancellationApproval = $newStatus === 'cancelled'
        && $order['status'] === 'payment_confirmed'
        && (int) ($order['cancellation_requested'] ?? 0) === 1;
    $isCancellationRejection = $newStatus === 'cancellation_rejected'
        && $order['status'] === 'payment_confirmed'
        && (int) ($order['cancellation_requested'] ?? 0) === 1;

    if (!$isCancellationApproval && !$isCancellationRejection && (!isset($validTransitions[$order['status']]) || $validTransitions[$order['status']] !== $newStatus)) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid status transition from ' . $order['status'] . ' to ' . $newStatus . '.'
        ], JSON_PRETTY_PRINT);
        exit;
    }

    if ($isCancellationRejection) {
        $updateStmt = $pdo->prepare("
            UPDATE orders
            SET cancellation_requested = 0,
                cancellation_reason = NULL,
                cancellation_requested_at = NULL
            WHERE order_id = ?
        ");
        $updateStmt->execute([$orderId]);
    } else {
        $updateStmt = $pdo->prepare("
            UPDATE orders
            SET status = ?,
                cancellation_requested = CASE WHEN ? = 'cancelled' THEN 0 ELSE cancellation_requested END
            WHERE order_id = ?
        ");
        $updateStmt->execute([$newStatus, $newStatus, $orderId]);
    }

    $accountId = (int) ($_SESSION['account_id'] ?? $_SESSION['user_id'] ?? 0);
    $firstName = trim((string) ($_SESSION['first_name'] ?? 'Admin'));
    $lastName = trim((string) ($_SESSION['last_name'] ?? ''));
    logAdminActivity(
        $pdo,
        $accountId,
        'order',
        'Order Status Updated',
        sprintf(
            '%s updated order CKH-%s status from %s to %s.',
            adminActivityActorName($firstName, $lastName),
            $orderId,
            str_replace('_', ' ', (string) $order['status']),
            str_replace('_', ' ', (string) $newStatus)
        )
    );

    if ($newStatus === 'ready') {
        $mail = new PHPMailer(true);
        try {
            configureAppMailer($mail);
            $mail->addAddress($order['email'], $order['first_name']);
            $mail->isHTML(true);
            $mail->Subject = 'Your cake is ready for pickup!';
            $mail->Body = "
                <h2>Hi {$order['first_name']}!</h2>
                <p>Great news — your cake is ready for pickup!</p>
                <p>Please come to our bakery to pick it up.</p>
                <p>Thank you for choosing <strong>UbeCakeHouse</strong>!</p>
            ";
            $mail->send();
        } catch (Exception $e) {
            error_log('Mailer error: ' . $e->getMessage());
        }
    }

    if ($newStatus === 'cancelled') {
        $mail = new PHPMailer(true);
        try {
            configureAppMailer($mail);
            $mail->addAddress($order['email'], $order['first_name']);
            $mail->isHTML(true);
            $mail->Subject = 'Your UbeCakeHouse reservation was cancelled';
            $mail->Body = "
                <h2>Hi {$order['first_name']},</h2>
                <p>Your reservation <strong>CKH-{$orderId}</strong> has been cancelled.</p>
                <p>Your payment has been refunded. Please allow the payment provider to process the refund.</p>
                <p>If you have questions, please contact UbeCakeHouse.</p>
                <p>Thank you.</p>
            ";
            $mail->send();
        } catch (Exception $e) {
            error_log('Cancellation mailer error: ' . $e->getMessage());
        }
    }

    if ($isCancellationRejection) {
        $mail = new PHPMailer(true);
        try {
            configureAppMailer($mail);
            $mail->addAddress($order['email'], $order['first_name']);
            $mail->isHTML(true);
            $mail->Subject = 'Your cancellation request was not approved';
            $mail->Body = "
                <h2>Hi {$order['first_name']},</h2>
                <p>Your cancellation request for reservation <strong>CKH-{$orderId}</strong> was not approved.</p>
                <p>Your reservation remains confirmed. Please contact UbeCakeHouse if you have questions.</p>
                <p>Thank you.</p>
            ";
            $mail->send();
        } catch (Exception $e) {
            error_log('Cancellation rejection mailer error: ' . $e->getMessage());
        }
    }

    echo json_encode([
        'status' => 'success',
        'message' => $isCancellationRejection ? 'Cancellation request rejected.' : 'Order status updated successfully.',
        'order_id' => $orderId,
        'new_status' => $isCancellationRejection ? $order['status'] : $newStatus
    ], JSON_PRETTY_PRINT);
} catch (PDOException $e) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ], JSON_PRETTY_PRINT);
}
