<?php
// back-end/api/admin/profile.php

header('Content-Type: application/json');

include_once '../../config/db_connect.php';
include_once '../../config/app.php';
include_once '../../config/mail.php';
include_once '../../middleware/admin-auth.php';
include_once '../../middleware/account-auth.php';
include_once '../../middleware/admin-activity.php';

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

function profileImageUrl(?string $path): string
{
    $normalized = trim((string) $path);
    if ($normalized === '') {
        return appAssetPath('front-end/developer-profile/default-profile%20pic.jpg');
    }

    return appAssetPath(str_replace('\\', '/', $normalized));
}

function defaultProfileImageUrl(): string
{
    return appAssetPath('front-end/developer-profile/default-profile%20pic.jpg');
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

    $absolutePath = realpath(__DIR__ . '/../../');
    if ($absolutePath === false) {
        return;
    }

    $target = $absolutePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, trim((string) $path));
    if (is_file($target)) {
        @unlink($target);
    }
}

function splitNameParts($fullName) {
    $fullName = trim((string) $fullName);
    if ($fullName === '') {
        return ['', ''];
    }

    $parts = preg_split('/\s+/', $fullName, 2);
    return [$parts[0], $parts[1] ?? ''];
}

function sendVerificationMail(string $email, string $fullName, string $verifyLink): void {
require_once __DIR__ . '/../../libs/PHPMAILER/src/Exception.php';
require_once __DIR__ . '/../../libs/PHPMAILER/src/PHPMailer.php';
require_once __DIR__ . '/../../libs/PHPMAILER/src/SMTP.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    configureAppMailer($mail);
    $mail->addAddress($email, $fullName);
    $mail->isHTML(true);
    $mail->Subject = 'Verify Your New Admin Email';
    $mail->Body = "
        <h2>Verify Your New Email</h2>
        <p>Hello {$fullName},</p>
        <p>Click the button below to verify your new email address for your UbeCakeHouse admin account.</p>
        <p>Your current email will stay active until you verify this change.</p>
        <p>This link expires in <strong>24 hours</strong>.</p>
        <p><a href='{$verifyLink}' style='padding:12px 24px;background:#7F77DD;color:#fff;text-decoration:none;border-radius:8px;display:inline-block;'>Verify New Email</a></p>
    ";

    $mail->send();
}

$accountId = currentAccountId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->prepare("
            SELECT
                aa.admin_account_id,
                aa.email,
                aa.profile_image_path,
                aa.is_active,
                aa.created_at,
                aa.last_login_at,
                r.role_name AS role,
                aa.first_name,
                aa.last_name,
                aa.gender
            FROM admin_accounts aa
            INNER JOIN roles r ON r.role_id = aa.role_id
            WHERE aa.admin_account_id = ?
            LIMIT 1
        ");
        $stmt->execute([$accountId]);
        $profile = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$profile) {
            sendResponse([
                'status' => 'error',
                'message' => 'Admin profile not found.'
            ]);
        }

        $pendingEmailStmt = $pdo->prepare("
            SELECT new_email
            FROM admin_pending_emails
            WHERE admin_account_id = ?
              AND expires > NOW()
            ORDER BY expires DESC
            LIMIT 1
        ");
        $pendingEmailStmt->execute([$accountId]);
        $pendingEmail = $pendingEmailStmt->fetchColumn();

        $profile['profile_image_url'] = profileImageUrl($profile['profile_image_path'] ?? null);
        $profile['pending_email'] = $pendingEmail ? (string) $pendingEmail : null;

        sendResponse([
            'status' => 'success',
            'profile' => $profile
        ]);
    } catch (PDOException $e) {
        sendResponse([
            'status' => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        ]);
    } catch (Throwable $e) {
        sendResponse([
            'status' => 'error',
            'message' => 'Server error: ' . $e->getMessage()
        ]);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);
}

$firstNameInput = trim($_POST['first_name'] ?? '');
$lastNameInput = trim($_POST['last_name'] ?? '');
$fullName = trim($_POST['full_name'] ?? '');
$email = trim($_POST['email'] ?? '');
$gender = normalizeGender($_POST['gender'] ?? '');
$removeProfileImage = isset($_POST['remove_profile_image']) ? (int) $_POST['remove_profile_image'] === 1 : false;

if (($fullName === '' && $firstNameInput === '') || $email === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'First name and email are required.'
    ]);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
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

if ($firstNameInput !== '') {
    $firstName = $firstNameInput;
    $lastName = $lastNameInput;
} else {
    [$firstName, $lastName] = splitNameParts($fullName);
}

if ($firstName === '') {
    sendResponse([
        'status' => 'error',
        'message' => 'First name is required.'
    ]);
}

try {
    $currentStmt = $pdo->prepare("
        SELECT aa.email, aa.profile_image_path, r.role_name AS role
        FROM admin_accounts aa
        INNER JOIN roles r ON r.role_id = aa.role_id
        WHERE aa.admin_account_id = ?
        LIMIT 1
    ");
    $currentStmt->execute([$accountId]);
    $current = $currentStmt->fetch(PDO::FETCH_ASSOC);

    if (!$current) {
        sendResponse([
            'status' => 'error',
            'message' => 'Admin profile not found.'
        ]);
    }

    $duplicateStmt = $pdo->prepare("
        SELECT admin_account_id
        FROM admin_accounts
        WHERE email = ? AND admin_account_id <> ?
        LIMIT 1
    ");
    $duplicateStmt->execute([$email, $accountId]);
    if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
        sendResponse([
            'status' => 'error',
            'message' => 'That email is already in use.'
        ]);
    }

    $pdo->beginTransaction();

    $newProfileImagePath = $current['profile_image_path'] ?? null;
    $uploadedTempFile = null;

    if (($current['role'] ?? '') === 'superadmin') {
        if ($removeProfileImage && isManagedProfileImagePath($newProfileImagePath)) {
            removeManagedProfileImage($newProfileImagePath);
            $newProfileImagePath = null;
        }

        if (isset($_FILES['profile_image']) && (int) ($_FILES['profile_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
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
            $fileName = sprintf(
                'superadmin-%s-%s.%s',
                (int) $accountId,
                bin2hex(random_bytes(8)),
                $extension
            );

            $absoluteTarget = $profileImageDir . DIRECTORY_SEPARATOR . $fileName;
            if (!move_uploaded_file($tmpName, $absoluteTarget)) {
                sendResponse([
                    'status' => 'error',
                    'message' => 'Failed to save the profile image.'
                ]);
            }

            if (isManagedProfileImagePath($newProfileImagePath)) {
                removeManagedProfileImage($newProfileImagePath);
            }

            $uploadedTempFile = $absoluteTarget;
            $newProfileImagePath = 'back-end/uploads/profile-images/' . $fileName;
        }
    }

    $profileStmt = $pdo->prepare("
        UPDATE admin_accounts
        SET first_name = ?, last_name = ?, gender = ?, profile_image_path = ?
        WHERE admin_account_id = ?
    ");
    $profileStmt->execute([$firstName, $lastName, $gender, $newProfileImagePath, $accountId]);

    $emailChanged = strcasecmp($email, (string) $current['email']) !== 0;
    $pendingEmail = null;

    if ($emailChanged) {
        $cleanupStmt = $pdo->prepare("
            DELETE FROM admin_pending_emails
            WHERE admin_account_id = ?
        ");
        $cleanupStmt->execute([$accountId]);

        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', strtotime('+24 hours'));

        $pendingStmt = $pdo->prepare("
            INSERT INTO admin_pending_emails (admin_account_id, new_email, token, expires)
            VALUES (?, ?, ?, ?)
        ");
        $pendingStmt->execute([$accountId, $email, $token, $expiresAt]);

        $portalFolder = ($current['role'] ?? '') === 'superadmin' ? 'superadmin' : 'admin';
        $pendingEmail = $email;
        $verifyLink = appBaseUrl("front-end/{$portalFolder}/pages/verify-email-change.html") . '?token=' . urlencode($token);
        sendVerificationMail($email, trim($firstName . ' ' . $lastName), $verifyLink);
    } else {
        $accountStmt = $pdo->prepare("
            UPDATE admin_accounts
            SET email = ?
            WHERE admin_account_id = ?
        ");
        $accountStmt->execute([$email, $accountId]);
    }

    $pdo->commit();

    $_SESSION['first_name'] = $firstName;
    $_SESSION['last_name'] = $lastName;
    if (!$emailChanged) {
        $_SESSION['email'] = $email;
    }
    logAdminActivity(
        $pdo,
        (int) $accountId,
        'account',
        'Profile Updated',
        sprintf(
            '%s updated their profile details.%s',
            adminActivityActorName($firstName, $lastName),
            $emailChanged ? ' A new email address is waiting for verification.' : ''
        )
    );

    sendResponse([
        'status' => 'success',
        'message' => $emailChanged
            ? 'Profile updated. Please verify your new email address through the link we sent.'
            : 'Profile updated successfully.',
        'profile' => [
            'account_id' => $accountId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => $gender,
            'email' => $emailChanged ? $current['email'] : $email,
            'profile_image_path' => $newProfileImagePath,
            'profile_image_url' => profileImageUrl($newProfileImagePath),
            'pending_email' => $pendingEmail
        ],
        'email_changed' => $emailChanged,
        'pending_email' => $pendingEmail
    ]);
} catch (\PHPMailer\PHPMailer\Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Mailer error: ' . $e->getMessage()
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Server error: ' . $e->getMessage()
    ]);
}
