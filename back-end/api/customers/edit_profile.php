<?php
// back-end/api/customers/edit_profile.php

header('Content-Type: application/json');
include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';
include_once '../../config/reservation.php';

// PHPMailer from GitHub (no Composer)
require '../../libs/PHPMAILER/src/PHPMailer.php';
require '../../libs/PHPMAILER/src/SMTP.php';
require '../../libs/PHPMAILER/src/Exception.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Send JSON response and exit
function sendResponse($response) {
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

function ensureCustomerProfileImageColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $checked = true;
    $stmt = $pdo->query("SHOW COLUMNS FROM customers LIKE 'profile_image_path'");
    if (!$stmt || !$stmt->fetch(PDO::FETCH_ASSOC)) {
        $pdo->exec("ALTER TABLE customers ADD COLUMN profile_image_path VARCHAR(255) NULL AFTER gender");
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

function isManagedProfileImagePath(?string $path): bool
{
    $normalized = strtolower(str_replace('\\', '/', trim((string) $path)));
    return $normalized !== '' && strpos($normalized, 'back-end/uploads/profile-images/') === 0;
}

function removeManagedProfileImage(?string $path): void
{
    if (!isManagedProfileImagePath($path)) {
        return;
    }

    $root = realpath(__DIR__ . '/../../');
    if ($root === false) {
        return;
    }

    $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, trim((string) $path));
    if (is_file($target)) {
        @unlink($target);
    }
}

function handleCustomerProfileImageUpload(int $customerId, ?string $currentPath): ?string
{
    if (!isset($_FILES['profile_image']) || (int) ($_FILES['profile_image']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return $currentPath;
    }

    $uploadError = (int) ($_FILES['profile_image']['error'] ?? UPLOAD_ERR_OK);
    if ($uploadError !== UPLOAD_ERR_OK) {
        sendResponse([
            'status' => 'error',
            'message' => 'Unable to upload profile image.'
        ]);
    }

    $tmpName = (string) ($_FILES['profile_image']['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Invalid profile image upload.'
        ]);
    }

    if ((int) ($_FILES['profile_image']['size'] ?? 0) > 5 * 1024 * 1024) {
        sendResponse([
            'status' => 'error',
            'message' => 'Profile image must be 5 MB or smaller.'
        ]);
    }

    $imageInfo = @getimagesize($tmpName);
    if ($imageInfo === false) {
        sendResponse([
            'status' => 'error',
            'message' => 'Profile image must be a valid JPG, PNG, GIF, or WebP file.'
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
            'message' => 'Profile image must be a JPG, PNG, GIF, or WebP file.'
        ]);
    }

    $uploadDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Upload folder is not available.'
        ]);
    }

    $profileImageDir = $uploadDir . DIRECTORY_SEPARATOR . 'profile-images';
    if (!is_dir($profileImageDir) && !mkdir($profileImageDir, 0777, true) && !is_dir($profileImageDir)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Unable to prepare the upload folder.'
        ]);
    }

    $extension = $allowedExtensions[$mime];
    $fileName = sprintf('customer-%s-%s.%s', $customerId, bin2hex(random_bytes(8)), $extension);
    $absoluteTarget = $profileImageDir . DIRECTORY_SEPARATOR . $fileName;

    if (!move_uploaded_file($tmpName, $absoluteTarget)) {
        sendResponse([
            'status' => 'error',
            'message' => 'Failed to save the profile image.'
        ]);
    }

    if (isManagedProfileImagePath($currentPath)) {
        removeManagedProfileImage($currentPath);
    }

    return 'back-end/uploads/profile-images/' . $fileName;
}

// Ensure the request method is POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

// Retrieve input values from POST
$customer_id = $_POST['customer_id'] ?? null;
$first_name  = trim($_POST['first_name'] ?? '');
$last_name   = trim($_POST['last_name'] ?? '');
$new_email   = strtolower(trim($_POST['email'] ?? ''));
$contact_number = trim((string) ($_POST['contact_number'] ?? ''));
$gender      = normalizeGender($_POST['gender'] ?? '');
$remove_profile_image = isset($_POST['remove_profile_image']) ? (int) $_POST['remove_profile_image'] === 1 : false;

// Validate required fields
if (!$customer_id || empty($first_name) || empty($last_name)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Customer ID, first name, and last name are required.'
    ]);
}

if ($new_email !== '' && !filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid email format.'
    ]);
}

if ($gender === null) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid gender value.'
    ]);
}

if ($contact_number !== '' && !isValidPhilippineMobileNumber($contact_number)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Enter a valid Philippine mobile number, e.g. 09123456789.'
    ]);
}

$contact_number = $contact_number === '' ? '' : normalizePhilippineMobileNumber($contact_number);

try {
    ensureCustomerProfileImageColumn($pdo);
    ensureCustomerContactNumberColumn($pdo);
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT customer_id, email, profile_image_path
        FROM customers
        WHERE customer_id = ?
        LIMIT 1
    ");
    $stmt->execute([$customer_id]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        sendResponse([
            'status' => 'error',
            'message' => 'Customer not found.'
        ]);
    }

    $current_email = strtolower(trim($customer['email']));
    $profile_image_path = $customer['profile_image_path'] ?? null;

    if ($remove_profile_image && isManagedProfileImagePath($profile_image_path)) {
        removeManagedProfileImage($profile_image_path);
        $profile_image_path = null;
    }

    $profile_image_path = handleCustomerProfileImageUpload((int) $customer_id, $profile_image_path);

    $stmt = $pdo->prepare("
        UPDATE customers
        SET first_name = ?, last_name = ?, gender = ?, profile_image_path = ?, contact_number = ?
        WHERE customer_id = ?
    ");
    $stmt->execute([$first_name, $last_name, $gender, $profile_image_path, $contact_number, $customer_id]);

    $email_changed = false;
    $response = [
        'status' => 'success',
        'message' => 'Profile updated successfully.',
        'email_changed' => false,
        'current_email' => $current_email,
        'contact_number' => $contact_number,
        'profile_image_path' => $profile_image_path,
        'profile_image_url' => customerProfileImageUrl($profile_image_path)
    ];

    if ($new_email !== '' && strcasecmp($new_email, $current_email) !== 0) {
        $stmt = $pdo->prepare("
            SELECT customer_id
            FROM customers
            WHERE email = ? AND customer_id <> ?
            LIMIT 1
        ");
        $stmt->execute([$new_email, $customer_id]);

        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            sendResponse([
                'status' => 'error',
                'message' => 'That email address is already in use.'
            ]);
        }

        $stmt = $pdo->prepare("
            DELETE FROM customer_pending_emails
            WHERE customer_id = ?
        ");
        $stmt->execute([$customer_id]);

        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+24 hours'));

        $stmt = $pdo->prepare("
            INSERT INTO customer_pending_emails
            (customer_id, new_email, token, expires)
            VALUES (?, ?, ?, ?)
        ");
        $stmt->execute([$customer_id, $new_email, $token, $expires]);

        $mail = new PHPMailer(true);
        try {
            $verify_link = appBaseUrl('front-end/user/pages/verify-email-change.html') . '?token=' . urlencode($token);

            configureAppMailer($mail);
            $mail->addAddress($new_email, $first_name . ' ' . $last_name);

            $mail->isHTML(true);
            $mail->Subject = 'Verify Your New Email';
            $mail->Body    = '
                <h2>Verify Your New Email</h2>
                <p>Hi ' . htmlspecialchars($first_name) . ',</p>
                <p>Click the button below to verify your new email address.</p>
                <p>Your current email will stay active until you verify this change.</p>
                <p>This link expires in <strong>24 hours</strong>.</p>
                <a href="' . $verify_link . '" 
                   style="background:#7F77DD;color:#fff;padding:12px 24px;
                          border-radius:8px;text-decoration:none;display:inline-block;">
                   Verify New Email
                </a>
            ';

            $mail->send();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            sendResponse([
                'status' => 'error',
                'message' => 'Failed to send verification email: ' . $mail->ErrorInfo
            ]);
        }

        $email_changed = true;
        $response['email_changed'] = true;
        $response['pending_email'] = $new_email;
        $response['message'] = 'Profile updated. Please verify your new email address.';
    }

    $pdo->commit();

    sendResponse($response);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $message = 'Database error. Please try again later.';
    if (appIsLocalEnvironment()) {
        $message .= ' ' . $e->getMessage();
    }

    sendResponse([
        'status' => 'error',
        'message' => $message
    ]);
}
