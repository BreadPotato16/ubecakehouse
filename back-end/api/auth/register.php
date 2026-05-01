<?php
// back-end/api/auth/register.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';
include_once '../../config/reservation.php';

function sendResponse($response)
{
    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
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

function ensureCustomerContactNumberColumn(PDO $pdo): void
{
    $stmt = $pdo->query("SHOW COLUMNS FROM customers LIKE 'contact_number'");
    if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
        $pdo->exec("ALTER TABLE customers ADD COLUMN contact_number VARCHAR(30) NULL AFTER email");
    }
}

// PHPMailer
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require '../../libs/PHPMAILER/src/Exception.php';
require '../../libs/PHPMAILER/src/PHPMailer.php';
require '../../libs/PHPMAILER/src/SMTP.php';

function emailExistsAcrossAccounts(PDO $pdo, string $email): bool
{
    $queries = [
        "SELECT customer_id AS account_id FROM customers WHERE email = ? LIMIT 1",
        "SELECT account_id FROM staff_accounts WHERE email = ? LIMIT 1",
        "SELECT admin_account_id AS account_id FROM admin_accounts WHERE email = ? LIMIT 1",
    ];

    foreach ($queries as $query) {
        $stmt = $pdo->prepare($query);
        $stmt->execute([$email]);
        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
            return true;
        }
    }

    return false;
}

function sendCustomerVerificationMail(string $email, string $firstName, string $lastName, string $verifyLink): void
{
    $mail = new PHPMailer(true);
    configureAppMailer($mail);
    $mail->addAddress($email, trim($firstName . ' ' . $lastName));
    $mail->isHTML(true);
    $mail->Subject = 'Verify your UbeCakeHouse account';
    $mail->Body    = '
        <h2>Welcome to UbeCakeHouse, ' . htmlspecialchars($firstName) . '!</h2>
        <p>Click the button below to verify your email address.</p>
        <p>This link expires in <strong>15 minutes</strong>.</p>
        <a href="' . $verifyLink . '"
           style="background:#7F77DD;color:#fff;padding:12px 24px;
                  border-radius:8px;text-decoration:none;display:inline-block;">
           Verify Email
        </a>
        <p>If you did not register, ignore this email.</p>
    ';

    $mail->send();
}

function sendStaffPendingApprovalMail(string $email, string $firstName, string $lastName): void
{
    $mail = new PHPMailer(true);
    configureAppMailer($mail);
    $mail->addAddress($email, trim($firstName . ' ' . $lastName));
    $mail->isHTML(true);
    $mail->Subject = 'UbeCakeHouse Staff Registration Received';
    $mail->Body    = '
        <h2>Hello ' . htmlspecialchars($firstName) . '!</h2>
        <p>Your staff registration has been received successfully.</p>
        <p>Your account is currently <strong>pending admin approval</strong>.</p>
        <p>Please contact your UbeCakeHouse administrator to approve your account before you log in.</p>
        <p>Once approved, you can sign in using the shared UbeCakeHouse login page.</p>
    ';

    $mail->send();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $first_name = trim($_POST['first_name'] ?? '');
    $last_name  = trim($_POST['last_name'] ?? '');
    $email      = trim($_POST['email'] ?? '');
    $contact_number = trim((string) ($_POST['contact_number'] ?? ''));
    $password   = $_POST['password'] ?? '';
    $role       = strtolower(trim($_POST['role'] ?? 'customer'));
    $gender     = normalizeGender($_POST['gender'] ?? '');
    $barangay   = trim($_POST['barangay'] ?? '');
    $municipality = trim($_POST['municipality'] ?? '');
    $province   = trim($_POST['province'] ?? '');

    // Validation
    if (empty($first_name) || empty($last_name) || empty($email) || empty($password)) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'All fields are required.'
        ));
    }

    if (!in_array($role, ['customer', 'staff'], true)) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Invalid registration role.'
        ));
    }

    if ($role === 'staff' && ($barangay === '' || $municipality === '' || $province === '')) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Staff registration requires barangay, municipality, and province.'
        ));
    }

    if ($role === 'customer' && $contact_number === '') {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Contact number is required.'
        ));
    }

    if ($role === 'customer' && !isValidPhilippineMobileNumber($contact_number)) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Enter a valid Philippine mobile number, e.g. 09123456789.'
        ));
    }

    if ($gender === null) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Invalid gender value.'
        ));
    }


    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Invalid email format.'
        ));
    }

    if (strlen($password) < 6) {
        sendResponse(array(
            'status'  => 'error',
            'message' => 'Password must be at least 6 characters.'
        ));
    }

    try {
        if ($role === 'customer') {
            ensureCustomerContactNumberColumn($pdo);

            $stmt = $pdo->prepare("
                SELECT customer_id, is_verified
                FROM customers
                WHERE email = ?
            ");
            $stmt->execute([$email]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare("
                DELETE FROM customers
                WHERE is_verified = 0
                AND created_at < NOW() - INTERVAL 24 HOUR
            ");
            $stmt->execute();

            if ($existing) {
                if ((int) $existing['is_verified'] === 1) {
                    sendResponse(array(
                        'status'  => 'error',
                        'message' => 'Email already registered.'
                    ));
                }

                $stmt = $pdo->prepare("DELETE FROM customer_verifications WHERE customer_id = ?");
                $stmt->execute([$existing['customer_id']]);

                $stmt = $pdo->prepare("DELETE FROM customers WHERE customer_id = ?");
                $stmt->execute([$existing['customer_id']]);
            } elseif (emailExistsAcrossAccounts($pdo, $email)) {
                sendResponse(array(
                    'status'  => 'error',
                    'message' => 'Email already registered.'
                ));
            }

            $stmt = $pdo->prepare("
                INSERT INTO customers
                    (first_name, last_name, gender, email, contact_number, password, is_verified)
                VALUES
                    (?, ?, ?, ?, ?, ?, 0)
            ");
            $stmt->execute([$first_name, $last_name, $gender, $email, normalizePhilippineMobileNumber($contact_number), password_hash($password, PASSWORD_DEFAULT)]);

            $customer_id = $pdo->lastInsertId();
            $token = bin2hex(random_bytes(32));
            $expires_at = date('Y-m-d H:i:s', strtotime('+15 minutes'));

            $stmt = $pdo->prepare("
                INSERT INTO customer_verifications
                    (customer_id, token, expires_at)
                VALUES
                    (?, ?, ?)
            ");
            $stmt->execute([$customer_id, $token, $expires_at]);

            $verify_link = appBaseUrl('front-end/user/pages/verify.html') . "?token={$token}&email=" . urlencode($email) . "&role=customer";
            sendCustomerVerificationMail($email, $first_name, $last_name, $verify_link);

            sendResponse(array(
                'status'  => 'success',
                'role'    => 'customer',
                'message' => 'Registration successful! Please check your email to verify your account.'
            ));
        }

        if (emailExistsAcrossAccounts($pdo, $email)) {
            sendResponse(array(
                'status'  => 'error',
                'message' => 'Email already registered.'
            ));
        }

        $roleStmt = $pdo->prepare("SELECT role_id FROM roles WHERE role_name = 'staff' LIMIT 1");
        $roleStmt->execute();
        $roleId = $roleStmt->fetchColumn();

        $approvalStmt = $pdo->prepare("SELECT approval_status_id FROM staff_approval_statuses WHERE status_key = 'pending' LIMIT 1");
        $approvalStmt->execute();
        $approvalStatusId = $approvalStmt->fetchColumn();

        if (!$roleId || !$approvalStatusId) {
            sendResponse(array(
                'status'  => 'error',
                'message' => 'Staff registration is not configured correctly.'
            ));
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO staff_accounts
                (email, password, role_id, is_active, is_verified, approval_status_id)
            VALUES
                (?, ?, ?, 1, 1, ?)
        ");
        $stmt->execute([$email, password_hash($password, PASSWORD_DEFAULT), $roleId, $approvalStatusId]);

        $accountId = (int) $pdo->lastInsertId();
        $profileStmt = $pdo->prepare("
            INSERT INTO staff_profiles (account_id, first_name, last_name, gender, barangay, municipality, province)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $profileStmt->execute([$accountId, $first_name, $last_name, $gender, $barangay, $municipality, $province]);

        $pdo->commit();

        sendStaffPendingApprovalMail($email, $first_name, $last_name);

        sendResponse(array(
            'status'  => 'success',
            'role'    => 'staff',
            'message' => 'Registration submitted. Please contact your admin to approve your account before logging in.'
        ));
    } catch (Exception $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        sendResponse(array(
            'status'  => 'error',
            'message' => 'Mailer error: ' . $e->getMessage()
        ));
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        sendResponse(array(
            'status'  => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        ));
    }
}
