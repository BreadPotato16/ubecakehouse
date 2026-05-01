<?php
// back-end/api/admin/staff/manage.php

header('Content-Type: application/json');
include_once '../../../middleware/admin-session.php';

include_once '../../../config/db_connect.php';
include_once '../../../config/app.php';
include_once '../../../config/mail.php';
include_once '../../../middleware/admin-auth.php';
include_once '../../../middleware/account-auth.php';
include_once '../../../middleware/admin-activity.php';

function sendResponse($response) {
    global $pdo;

    if (
        isset($response['status']) &&
        $response['status'] === 'error' &&
        isset($pdo) &&
        $pdo instanceof PDO &&
        $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    echo json_encode($response, JSON_PRETTY_PRINT);
    exit;
}

function cleanValue($value) {
    return trim((string) $value);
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

function getApprovalStatusId(PDO $pdo, string $statusKey): ?int {
    $stmt = $pdo->prepare("SELECT approval_status_id FROM staff_approval_statuses WHERE status_key = ? LIMIT 1");
    $stmt->execute([$statusKey]);
    $statusId = $stmt->fetchColumn();

    return $statusId ? (int) $statusId : null;
}

function sendAdminAccountCreatedMail(string $email, string $firstName, string $lastName): void {
require_once __DIR__ . '/../../../libs/PHPMAILER/src/Exception.php';
require_once __DIR__ . '/../../../libs/PHPMAILER/src/PHPMailer.php';
require_once __DIR__ . '/../../../libs/PHPMAILER/src/SMTP.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    configureAppMailer($mail);

    $fullName = trim($firstName . ' ' . $lastName);
    $loginLink = appBaseUrl('front-end/admin/pages/login.html');

    $mail->addAddress($email, $fullName);
    $mail->isHTML(true);
    $mail->Subject = 'Your UbeCakeHouse Admin Account';
    $mail->Body = "
        <h2>Welcome to UbeCakeHouse</h2>
        <p>Hello {$fullName},</p>
        <p>A new admin account has been created for you.</p>
        <p><strong>Email:</strong> {$email}</p>
        <p>You can now sign in here: <a href='{$loginLink}'>{$loginLink}</a></p>
    ";

    $mail->send();
}

function sendStaffAccountCreatedMail(string $email, string $firstName, string $lastName): void {
require_once __DIR__ . '/../../../libs/PHPMAILER/src/Exception.php';
require_once __DIR__ . '/../../../libs/PHPMAILER/src/PHPMailer.php';
require_once __DIR__ . '/../../../libs/PHPMAILER/src/SMTP.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    configureAppMailer($mail);

    $fullName = trim($firstName . ' ' . $lastName);
    $loginLink = appBaseUrl('front-end/staff/pages/login.html');

    $mail->addAddress($email, $fullName);
    $mail->isHTML(true);
    $mail->Subject = 'Your UbeCakeHouse Staff Account';
    $mail->Body = "
        <h2>Welcome to UbeCakeHouse</h2>
        <p>Hello {$fullName},</p>
        <p>A new staff account has been created for you.</p>
        <p><strong>Email:</strong> {$email}</p>
        <p>Your account is already approved and verified. You can sign in immediately.</p>
        <p>Sign in here: <a href='{$loginLink}'>{$loginLink}</a></p>
    ";

    $mail->send();
}

function sendStaffApprovedMail(string $email, string $firstName, string $lastName): void {
require_once __DIR__ . '/../../../libs/PHPMAILER/src/Exception.php';
require_once __DIR__ . '/../../../libs/PHPMAILER/src/PHPMailer.php';
require_once __DIR__ . '/../../../libs/PHPMAILER/src/SMTP.php';

    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    configureAppMailer($mail);

    $fullName = trim($firstName . ' ' . $lastName);
    $loginLink = appBaseUrl('front-end/user/pages/log-in.html') . '?verified=true';

    $mail->addAddress($email, $fullName);
    $mail->isHTML(true);
    $mail->Subject = 'Your UbeCakeHouse Staff Account Has Been Approved';
    $mail->Body = "
        <h2>Staff Account Approved</h2>
        <p>Hello {$fullName},</p>
        <p>Your UbeCakeHouse staff account has been <strong>approved</strong>.</p>
        <p>You can now sign in using your verified email address.</p>
        <p><strong>Email:</strong> {$email}</p>
        <p><a href='{$loginLink}' style='padding:12px 24px;background:#7F77DD;color:#fff;text-decoration:none;border-radius:8px;display:inline-block;'>Sign In</a></p>
    ";

    $mail->send();
}

$viewer = requireAccountRoles(['admin', 'superadmin']);
$viewerRole = $viewer['role'];
$viewerAccountId = $viewer['account_id'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->prepare("
            SELECT *
            FROM (
                SELECT
                    ua.account_id AS account_id,
                    CONCAT('staff-', ua.account_id) AS account_key,
                    'staff' AS account_type,
                    ua.email,
                    ua.is_active,
                    NULL AS revenue_visible,
                    ua.created_at,
                    r.role_name AS role,
                    sp.first_name,
                    sp.last_name,
                    sp.gender,
                    sp.barangay,
                    sp.municipality,
                    sp.province,
                    sas.status_key AS approval_status,
                    sas.status_label AS approval_status_label,
                    ua.approved_at
                FROM staff_accounts ua
                INNER JOIN roles r ON r.role_id = ua.role_id
                INNER JOIN staff_profiles sp ON sp.account_id = ua.account_id
                LEFT JOIN staff_approval_statuses sas ON sas.approval_status_id = ua.approval_status_id
                WHERE r.role_name = 'staff'

                UNION ALL

                SELECT
                    aa.admin_account_id AS account_id,
                    CONCAT('admin-', aa.admin_account_id) AS account_key,
                    'admin' AS account_type,
                    aa.email,
                    aa.is_active,
                    1 AS revenue_visible,
                    aa.created_at,
                    r.role_name AS role,
                    aa.first_name,
                    aa.last_name,
                    aa.gender,
                    NULL AS barangay,
                    NULL AS municipality,
                    NULL AS province,
                    NULL AS approval_status,
                    NULL AS approval_status_label,
                    NULL AS approved_at
                FROM admin_accounts aa
                INNER JOIN roles r ON r.role_id = aa.role_id
                WHERE r.role_name IN ('admin', 'superadmin')
            ) accounts
        ");
        $stmt->execute();
        $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        usort($accounts, static function ($a, $b) {
            return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        });

        sendResponse([
            'status' => 'success',
            'accounts' => $accounts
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

$action = cleanValue($_POST['action'] ?? '');
$role = cleanValue($_POST['role'] ?? 'staff');
$accountId = (int) ($_POST['account_id'] ?? 0);
$firstName = cleanValue($_POST['first_name'] ?? '');
$lastName = cleanValue($_POST['last_name'] ?? '');
$gender = normalizeGender($_POST['gender'] ?? '');
$email = cleanValue($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';
$barangay = cleanValue($_POST['barangay'] ?? '');
$municipality = cleanValue($_POST['municipality'] ?? '');
$province = cleanValue($_POST['province'] ?? '');
$isActive = isset($_POST['is_active']) ? (int) $_POST['is_active'] : 1;
$approvalStatus = strtolower(cleanValue($_POST['approval_status'] ?? 'pending'));

if (!in_array($role, ['staff', 'admin', 'superadmin'], true)) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid role.'
    ]);
}

if ($viewerRole !== 'superadmin' && $role !== 'staff') {
    sendResponse([
        'status' => 'error',
        'message' => 'Only a superadmin can manage admin accounts.'
    ]);
}

if ($viewerRole === 'superadmin' && $role === 'admin') {
    $role = 'admin';
}

if ($gender === null) {
    sendResponse([
        'status' => 'error',
        'message' => 'Invalid gender value.'
    ]);
}

try {
    if ($action === 'create') {
        if ($firstName === '' || $lastName === '' || $email === '' || $password === '') {
            sendResponse([
                'status' => 'error',
                'message' => 'First name, last name, email, and password are required.'
            ]);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            sendResponse([
                'status' => 'error',
                'message' => 'Invalid email format.'
            ]);
        }

        if ($role === 'staff' && !in_array($approvalStatus, ['pending', 'approved', 'rejected'], true)) {
            sendResponse([
                'status' => 'error',
                'message' => 'Invalid approval status.'
            ]);
        }

        if ($role === 'staff' && ($barangay === '' || $municipality === '' || $province === '')) {
            sendResponse([
                'status' => 'error',
                'message' => 'Staff accounts require barangay, municipality, and province.'
            ]);
        }

        if (strlen($password) < 8) {
            sendResponse([
                'status' => 'error',
                'message' => 'Password must be at least 8 characters.'
            ]);
        }

        $pdo->beginTransaction();

        $roleStmt = $pdo->prepare("SELECT role_id FROM roles WHERE role_name = ? LIMIT 1");
        $roleStmt->execute([$role]);
        $roleId = $roleStmt->fetchColumn();

        if ($role === 'staff') {
            $approvalStatusId = getApprovalStatusId($pdo, 'approved');
            if (!$approvalStatusId) {
                sendResponse([
                    'status' => 'error',
                    'message' => 'Approval status is not configured.'
                ]);
            }

            $duplicateStmt = $pdo->prepare("
                SELECT account_id
                FROM staff_accounts
                WHERE email = ?
                LIMIT 1
            ");
            $duplicateStmt->execute([$email]);
            if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
                sendResponse([
                    'status' => 'error',
                    'message' => 'Email already exists.'
                ]);
            }

            $accountStmt = $pdo->prepare("
                INSERT INTO staff_accounts (
                    email,
                    password,
                    role_id,
                    is_active,
                    is_verified,
                    approval_status_id,
                    approved_by_admin_account_id,
                    approved_at
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $accountStmt->execute([
                $email,
                password_hash($password, PASSWORD_DEFAULT),
                $roleId,
                $isActive ? 1 : 0,
                1,
                $approvalStatusId,
                $viewerAccountId
            ]);
            $newAccountId = (int) $pdo->lastInsertId();

            $profileStmt = $pdo->prepare("
                INSERT INTO staff_profiles (account_id, first_name, last_name, gender, barangay, municipality, province)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $profileStmt->execute([$newAccountId, $firstName, $lastName, $gender, $barangay, $municipality, $province]);

            $deleteVerificationStmt = $pdo->prepare("
                DELETE FROM staff_account_verifications
                WHERE account_id = ?
            ");
            $deleteVerificationStmt->execute([$newAccountId]);

            sendStaffAccountCreatedMail($email, $firstName, $lastName);
        } else {
            $duplicateStmt = $pdo->prepare("
                SELECT admin_account_id
                FROM admin_accounts
                WHERE email = ?
                LIMIT 1
            ");
            $duplicateStmt->execute([$email]);
            if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
                sendResponse([
                    'status' => 'error',
                    'message' => 'Email already exists.'
                ]);
            }

            $accountStmt = $pdo->prepare("
            INSERT INTO admin_accounts (first_name, last_name, gender, email, password, role_id, is_active, is_verified)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $accountStmt->execute([$firstName, $lastName, $gender, $email, password_hash($password, PASSWORD_DEFAULT), $roleId, $isActive ? 1 : 0, 1]);
            $newAccountId = (int) $pdo->lastInsertId();
            sendAdminAccountCreatedMail($email, $firstName, $lastName);
        }

        $pdo->commit();

        if ($role === 'admin') {
            logAdminActivity(
                $pdo,
                $viewerAccountId,
                'account',
                'Admin Account Created',
                sprintf(
                    '%s created a new admin account for %s (%s).',
                    adminActivityActorName(
                        trim((string) ($_SESSION['first_name'] ?? '')),
                        trim((string) ($_SESSION['last_name'] ?? '')),
                        'Super Admin'
                    ),
                    adminActivityActorName($firstName, $lastName, 'New Admin'),
                    $email
                )
            );
        } else {
            logAdminActivity(
                $pdo,
                $viewerAccountId,
                'account',
                'Staff Account Created',
                sprintf(
                    '%s created a new staff account for %s (%s).',
                    adminActivityActorName(
                        trim((string) ($_SESSION['first_name'] ?? '')),
                        trim((string) ($_SESSION['last_name'] ?? ''))
                    ),
                    adminActivityActorName($firstName, $lastName, 'New Staff'),
                    $email
                )
            );
        }

        sendResponse([
            'status' => 'success',
            'message' => $role === 'admin'
                ? 'Account created successfully.'
                : 'Staff account created successfully.'
        ]);
    }

    if ($action === 'update') {
        if (!$accountId || $firstName === '' || $lastName === '' || $email === '') {
            sendResponse([
                'status' => 'error',
                'message' => 'Account ID, first name, last name, and email are required.'
            ]);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            sendResponse([
                'status' => 'error',
                'message' => 'Invalid email format.'
            ]);
        }

        if ($role === 'staff') {
            $currentStmt = $pdo->prepare("
                SELECT ua.account_id, r.role_name AS role, sas.status_key AS approval_status
                FROM staff_accounts ua
                INNER JOIN roles r ON r.role_id = ua.role_id
                LEFT JOIN staff_approval_statuses sas ON sas.approval_status_id = ua.approval_status_id
                WHERE ua.account_id = ?
                LIMIT 1
            ");
            $currentStmt->execute([$accountId]);
        } else {
            $currentStmt = $pdo->prepare("
                SELECT aa.admin_account_id AS account_id, r.role_name AS role
                FROM admin_accounts aa
                INNER JOIN roles r ON r.role_id = aa.role_id
                WHERE aa.admin_account_id = ?
                LIMIT 1
            ");
            $currentStmt->execute([$accountId]);
        }
        $current = $currentStmt->fetch(PDO::FETCH_ASSOC);

        if (!$current) {
            sendResponse([
                'status' => 'error',
                'message' => 'Account not found.'
            ]);
        }

        if ($viewerRole !== 'superadmin' && $current['role'] !== 'staff') {
            sendResponse([
                'status' => 'error',
                'message' => 'Only a superadmin can manage admin accounts.'
            ]);
        }

        if ($password !== '' && strlen($password) < 8) {
            sendResponse([
                'status' => 'error',
                'message' => 'Password must be at least 8 characters.'
            ]);
        }

        $pdo->beginTransaction();
        $shouldSendApprovalEmail = false;
        $approvalEmailNotice = '';

        if ($current['role'] === 'staff') {
            $approvalStatusId = getApprovalStatusId($pdo, $approvalStatus);
            if (!$approvalStatusId) {
                sendResponse([
                    'status' => 'error',
                    'message' => 'Approval status is not configured.'
                ]);
            }

            $duplicateStmt = $pdo->prepare("
                SELECT account_id
                FROM staff_accounts
                WHERE email = ? AND account_id <> ?
                LIMIT 1
            ");
            $duplicateStmt->execute([$email, $accountId]);
            if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
                sendResponse([
                    'status' => 'error',
                    'message' => 'Email already exists.'
                ]);
            }

            $accountUpdateStmt = $pdo->prepare("
                UPDATE staff_accounts
                SET email = ?, is_active = ?, approval_status_id = ?, approved_by_admin_account_id = ?, approved_at = CASE WHEN ? = 'approved' THEN NOW() ELSE NULL END
                WHERE account_id = ?
            ");
            $accountUpdateStmt->execute([
                $email,
                $isActive ? 1 : 0,
                $approvalStatusId,
                $approvalStatus === 'approved' ? $viewerAccountId : null,
                $approvalStatus,
                $accountId
            ]);

            if ($password !== '') {
                $passwordStmt = $pdo->prepare("
                    UPDATE staff_accounts
                    SET password = ?
                    WHERE account_id = ?
                ");
                $passwordStmt->execute([password_hash($password, PASSWORD_DEFAULT), $accountId]);
            }

            $profileStmt = $pdo->prepare("
                UPDATE staff_profiles
                SET first_name = ?, last_name = ?, gender = ?, barangay = ?, municipality = ?, province = ?
                WHERE account_id = ?
            ");
            $profileStmt->execute([$firstName, $lastName, $gender, $barangay, $municipality, $province, $accountId]);

            $shouldSendApprovalEmail = (($current['approval_status'] ?? 'pending') !== 'approved' && $approvalStatus === 'approved');
        } else {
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
                    'message' => 'Email already exists.'
                ]);
            }

            $accountUpdateStmt = $pdo->prepare("
                UPDATE admin_accounts
                SET first_name = ?, last_name = ?, gender = ?, email = ?, is_active = ?
                WHERE admin_account_id = ?
            ");
            $accountUpdateStmt->execute([$firstName, $lastName, $gender, $email, $isActive ? 1 : 0, $accountId]);

            if ($password !== '') {
                $passwordStmt = $pdo->prepare("
                    UPDATE admin_accounts
                    SET password = ?
                    WHERE admin_account_id = ?
                ");
                $passwordStmt->execute([password_hash($password, PASSWORD_DEFAULT), $accountId]);
            }
        }

        $pdo->commit();

        if ($shouldSendApprovalEmail) {
            try {
                sendStaffApprovedMail($email, $firstName, $lastName);
            } catch (\PHPMailer\PHPMailer\Exception $mailException) {
                $approvalEmailNotice = ' The account was approved, but the approval email could not be sent.';
            }
        }

        if ($role === 'admin') {
            logAdminActivity(
                $pdo,
                $viewerAccountId,
                'account',
                'Admin Account Updated',
                sprintf(
                    '%s updated the admin account for %s. Status: %s.',
                    adminActivityActorName(
                        trim((string) ($_SESSION['first_name'] ?? '')),
                        trim((string) ($_SESSION['last_name'] ?? '')),
                        'Super Admin'
                    ),
                    adminActivityActorName($firstName, $lastName, 'Admin Account'),
                    $isActive ? 'active' : 'inactive'
                )
            );
        } else {
            logAdminActivity(
                $pdo,
                $viewerAccountId,
                'account',
                'Staff Account Updated',
                sprintf(
                    '%s updated the staff account for %s. Approval: %s. Status: %s.',
                    adminActivityActorName(
                        trim((string) ($_SESSION['first_name'] ?? '')),
                        trim((string) ($_SESSION['last_name'] ?? ''))
                    ),
                    adminActivityActorName($firstName, $lastName, 'Staff Account'),
                    $approvalStatus,
                    $isActive ? 'active' : 'inactive'
                )
            );
        }

        sendResponse([
            'status' => 'success',
            'message' => 'Account updated successfully.' . $approvalEmailNotice
        ]);
    }

    if ($action === 'delete') {
        if (!$accountId) {
            sendResponse([
                'status' => 'error',
                'message' => 'Account ID is required.'
            ]);
        }

        if ($role !== 'staff' && $accountId === $viewerAccountId) {
            sendResponse([
                'status' => 'error',
                'message' => 'You cannot delete your own account.'
            ]);
        }

        if ($role === 'staff') {
            $targetStmt = $pdo->prepare("
                SELECT ua.account_id, r.role_name AS role
                FROM staff_accounts ua
                INNER JOIN roles r ON r.role_id = ua.role_id
                WHERE ua.account_id = ?
                LIMIT 1
            ");
            $targetStmt->execute([$accountId]);
        } else {
            $targetStmt = $pdo->prepare("
                SELECT aa.admin_account_id AS account_id, r.role_name AS role
                FROM admin_accounts aa
                INNER JOIN roles r ON r.role_id = aa.role_id
                WHERE aa.admin_account_id = ?
                LIMIT 1
            ");
            $targetStmt->execute([$accountId]);
        }
        $target = $targetStmt->fetch(PDO::FETCH_ASSOC);

        if (!$target) {
            sendResponse([
                'status' => 'error',
                'message' => 'Account not found.'
            ]);
        }

        if ($viewerRole !== 'superadmin' && $target['role'] !== 'staff') {
            sendResponse([
                'status' => 'error',
                'message' => 'Only a superadmin can delete admin accounts.'
            ]);
        }

        if ($target['role'] === 'superadmin') {
            sendResponse([
                'status' => 'error',
                'message' => 'Super admin accounts cannot be deleted.'
            ]);
        }

        $deleteStmt = $role === 'staff'
            ? $pdo->prepare("DELETE FROM staff_accounts WHERE account_id = ?")
            : $pdo->prepare("DELETE FROM admin_accounts WHERE admin_account_id = ?");
        $deleteStmt->execute([$accountId]);

        if ($role === 'admin') {
            logAdminActivity(
                $pdo,
                $viewerAccountId,
                'account',
                'Admin Account Removed',
                sprintf(
                    '%s removed admin account #%s.',
                    adminActivityActorName(
                        trim((string) ($_SESSION['first_name'] ?? '')),
                        trim((string) ($_SESSION['last_name'] ?? '')),
                        'Super Admin'
                    ),
                    $accountId
                )
            );
        } else {
            logAdminActivity(
                $pdo,
                $viewerAccountId,
                'account',
                'Staff Account Removed',
                sprintf(
                    '%s removed staff account #%s.',
                    adminActivityActorName(
                        trim((string) ($_SESSION['first_name'] ?? '')),
                        trim((string) ($_SESSION['last_name'] ?? ''))
                    ),
                    $accountId
                )
            );
        }

        sendResponse([
            'status' => 'success',
            'message' => 'Account deleted successfully.'
        ]);
    }

    sendResponse([
        'status' => 'error',
        'message' => 'Invalid action.'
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
