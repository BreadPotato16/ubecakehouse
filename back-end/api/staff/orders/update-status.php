<?php
// back-end/api/staff/orders/update-status.php

header('Content-Type: application/json');
include_once '../../../middleware/staff-session.php';

include_once '../../../config/db_connect.php';
include_once '../../../config/mail.php';
include_once '../../../middleware/staff-auth.php';
include_once '../../../middleware/staff-activity.php';

// PHPMailer must be included at the top, and use statements at the top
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $order_id   = $_POST['order_id'] ?? '';
    $new_status = normalizeOrderStatus($_POST['status'] ?? '');

    // Validation
    if (empty($order_id) || empty($new_status)) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Order ID and status are required.'
        ], JSON_PRETTY_PRINT);
        exit;
    }

    $allowed_statuses = ['preparing', 'ready', 'completed', 'cancelled', 'cancellation_rejected'];

    if (!in_array($new_status, $allowed_statuses)) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Invalid status.'
        ], JSON_PRETTY_PRINT);
        exit;
    }

    try {
        ensureOrderEnhancementColumns($pdo);
        $stmt = $pdo->prepare("
            SELECT o.order_id, o.status, o.cancellation_requested, c.email, c.first_name
            FROM orders o
            JOIN customers c ON o.customer_id = c.customer_id
            WHERE o.order_id = ?
        ");
        $stmt->execute([$order_id]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'Order not found.'
            ], JSON_PRETTY_PRINT);
            exit;
        }

        $valid_transitions = [
            'payment_confirmed' => 'preparing',
            'preparing'         => 'ready',
            'ready'             => 'completed'
        ];

        $isCancellationApproval = $new_status === 'cancelled'
            && $order['status'] === 'payment_confirmed'
            && (int) ($order['cancellation_requested'] ?? 0) === 1;
        $isCancellationRejection = $new_status === 'cancellation_rejected'
            && $order['status'] === 'payment_confirmed'
            && (int) ($order['cancellation_requested'] ?? 0) === 1;

        if (!$isCancellationApproval && !$isCancellationRejection && (!isset($valid_transitions[$order['status']]) ||
            $valid_transitions[$order['status']] !== $new_status)) {
            echo json_encode([
                'status'  => 'error',
                'message' => 'Invalid status transition from ' .
                             $order['status'] . ' to ' . $new_status . '.'
            ], JSON_PRETTY_PRINT);
            exit;
        }

        $accountId = (int) ($_SESSION['account_id'] ?? $_SESSION['user_id'] ?? 0);
        $firstName = trim((string) ($_SESSION['first_name'] ?? 'Staff'));
        $lastName = trim((string) ($_SESSION['last_name'] ?? ''));

        if ($isCancellationRejection) {
            $stmt = $pdo->prepare("
                UPDATE orders
                SET staff_account_id = ?,
                    cancellation_requested = 0,
                    cancellation_reason = NULL,
                    cancellation_requested_at = NULL
                WHERE order_id = ?
            ");
            $stmt->execute([$accountId > 0 ? $accountId : null, $order_id]);
        } else {
            $stmt = $pdo->prepare("
                UPDATE orders
                SET status = ?, staff_account_id = ?,
                    cancellation_requested = CASE WHEN ? = 'cancelled' THEN 0 ELSE cancellation_requested END
                WHERE order_id = ?
            ");
            $stmt->execute([$new_status, $accountId > 0 ? $accountId : null, $new_status, $order_id]);
        }

        if ($accountId > 0) {
            logStaffActivity(
                $pdo,
                $accountId,
                'order',
                'Order Status Updated',
                sprintf(
                    '%s %s updated order CKH-%s from %s to %s.',
                    $firstName,
                    $lastName,
                    $order_id,
                    str_replace('_', ' ', (string) $order['status']),
                    str_replace('_', ' ', (string) $new_status)
                )
            );
        }

        if ($new_status === 'ready') {
            $mail = new PHPMailer(true);

            try {
                configureAppMailer($mail);
                $mail->addAddress($order['email'], $order['first_name']);

                $mail->isHTML(true);
                $mail->Subject = 'Your cake is ready for pickup!';
                $mail->Body    = "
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

        if ($new_status === 'cancelled') {
            $mail = new PHPMailer(true);

            try {
                configureAppMailer($mail);
                $mail->addAddress($order['email'], $order['first_name']);

                $mail->isHTML(true);
                $mail->Subject = 'Your UbeCakeHouse reservation was cancelled';
                $mail->Body    = "
                    <h2>Hi {$order['first_name']},</h2>
                    <p>Your reservation <strong>CKH-{$order_id}</strong> has been cancelled.</p>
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
                $mail->Body    = "
                    <h2>Hi {$order['first_name']},</h2>
                    <p>Your cancellation request for reservation <strong>CKH-{$order_id}</strong> was not approved.</p>
                    <p>Your reservation remains confirmed. Please contact UbeCakeHouse if you have questions.</p>
                    <p>Thank you.</p>
                ";

                $mail->send();

            } catch (Exception $e) {
                error_log('Cancellation rejection mailer error: ' . $e->getMessage());
            }
        }

        echo json_encode([
            'status'  => 'success',
            'message' => $isCancellationRejection ? 'Cancellation request rejected.' : 'Order status updated to ' . $new_status . '.',
            'order_id'    => $order_id,
            'new_status'  => $isCancellationRejection ? $order['status'] : $new_status
        ], JSON_PRETTY_PRINT);

    } catch (PDOException $e) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        ], JSON_PRETTY_PRINT);
    }
}
