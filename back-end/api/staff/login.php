<?php
// back-end/api/staff/login.php

header('Content-Type: application/json');
include_once '../../middleware/staff-session.php';
include_once '../../config/db_connect.php';
include_once '../../middleware/staff-activity.php';

function isPasswordHash($value) {
    return is_string($value) && preg_match('/^\$2[aby]\$/', $value) === 1;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    // Validation
    if (empty($email) || empty($password)) {
        $response = array(
            'status'  => 'error',
            'message' => 'Email and password are required.'
        );
        echo json_encode($response, JSON_PRETTY_PRINT);
        exit;
    }

    try {
        // Find staff account by email
        $stmt = $pdo->prepare("
            SELECT
                ua.account_id,
                ua.password,
                ua.is_active,
                ua.is_verified,
                r.role_name AS role,
                sp.first_name,
                sp.last_name
            FROM staff_accounts ua
            INNER JOIN roles r ON r.role_id = ua.role_id
            INNER JOIN staff_profiles sp ON sp.account_id = ua.account_id
            WHERE ua.email = ?
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // Email not found
        if (!$user) {
            $response = array(
                'status'  => 'error',
                'message' => 'Invalid email or password.'
            );

        // Wrong password
        } else {
            $storedPassword = $user['password'];
            $isValidPassword = false;

            if (isPasswordHash($storedPassword)) {
                $isValidPassword = password_verify($password, $storedPassword);
            } elseif (hash_equals((string)$storedPassword, (string)$password)) {
                $isValidPassword = true;

                // Upgrade legacy plain-text passwords to a secure hash after a successful login.
                $upgradeStmt = $pdo->prepare("
                    UPDATE staff_accounts
                    SET password = ?
                    WHERE account_id = ?
                ");
                $upgradeStmt->execute([
                    password_hash($password, PASSWORD_DEFAULT),
                    $user['account_id']
                ]);
            }

            if (!$isValidPassword) {
                $response = array(
                    'status'  => 'error',
                    'message' => 'Invalid email or password.'
                );

            // Not a staff account
            } elseif ($user['role'] !== 'staff') {
                $response = array(
                    'status'  => 'error',
                    'message' => 'Access denied. This login is for staff only.'
                );

            // Account deactivated by admin
            } elseif ($user['is_active'] != 1) {
                $response = array(
                    'status'  => 'error',
                    'message' => 'Your account has been deactivated. Contact your administrator.'
                );

            // Account email must be verified first
            } elseif ((int)($user['is_verified'] ?? 1) !== 1) {
                $response = array(
                    'status'  => 'error',
                    'message' => 'Please verify your email address before logging in.'
                );

            // All good
            } else {
                session_regenerate_id(true);

                $_SESSION['account_id'] = $user['account_id'];
                $_SESSION['user_id']    = $user['account_id'];
                $_SESSION['first_name'] = $user['first_name'];
                $_SESSION['last_name']  = $user['last_name'];
                $_SESSION['role']       = $user['role'];
                $_SESSION['last_login_at'] = date('Y-m-d H:i:s');

                $lastLoginStmt = $pdo->prepare("
                    UPDATE staff_accounts
                    SET last_login_at = NOW()
                    WHERE account_id = ?
                ");
                $lastLoginStmt->execute([$user['account_id']]);

                logStaffActivity(
                    $pdo,
                    (int) $user['account_id'],
                    'login',
                    'Staff Login',
                    sprintf(
                        '%s signed in to the staff portal.',
                        staffActivityActorName(
                            trim((string) $user['first_name']),
                            trim((string) $user['last_name'])
                        )
                    )
                );

                $response = array(
                    'status'  => 'success',
                    'message' => 'Login successful.',
                    'user'    => array(
                        'id'         => $user['account_id'],
                        'first_name' => $user['first_name'],
                        'last_name'  => $user['last_name'],
                        'role'       => $user['role']
                    )
                );
            }
        }

    } catch (PDOException $e) {
        $response = array(
            'status'  => 'error',
            'message' => 'Database error: ' . $e->getMessage()
        );
    }

    echo json_encode($response, JSON_PRETTY_PRINT);
}
