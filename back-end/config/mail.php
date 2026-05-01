<?php

include_once __DIR__ . '/env.php';

use PHPMailer\PHPMailer\PHPMailer;

function appEnv(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }

    return $value;
}

function appIsLocalEnvironment(): bool
{
    $appEnv = strtolower((string) appEnv('APP_ENV', ''));
    if (in_array($appEnv, ['local', 'development', 'dev'], true)) {
        return true;
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $serverName = strtolower((string) ($_SERVER['SERVER_NAME'] ?? ''));
    $remoteAddr = strtolower((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

    foreach ([$host, $serverName, $remoteAddr] as $value) {
        if (in_array($value, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
    }

    return false;
}

function appFeatureEnabled(string $key, bool $default = false): bool
{
    $value = strtolower((string) appEnv($key, $default ? '1' : '0'));
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function configureAppMailer(PHPMailer $mail): void
{
    $host = appEnv('UBECAKEHOUSE_SMTP_HOST', 'smtp.gmail.com');
    $port = (int) appEnv('UBECAKEHOUSE_SMTP_PORT', '587');
    $username = appEnv('UBECAKEHOUSE_SMTP_USERNAME');
    $password = appEnv('UBECAKEHOUSE_SMTP_PASSWORD');
    $fromEmail = appEnv('UBECAKEHOUSE_SMTP_FROM_EMAIL', $username);
    $fromName = appEnv('UBECAKEHOUSE_SMTP_FROM_NAME', 'UbeCakeHouse');
    $secure = strtolower((string) appEnv('UBECAKEHOUSE_SMTP_SECURE', 'tls'));

    if ($username === null || $password === null || $fromEmail === null) {
        throw new RuntimeException('Mailer is not configured. Set the UBECAKEHOUSE_SMTP_* environment variables.');
    }

    $mail->isSMTP();
    $mail->Host = $host;
    $mail->SMTPAuth = true;
    $mail->Username = $username;
    $mail->Password = $password;
    $mail->Port = $port;
    $mail->SMTPSecure = $secure === 'ssl'
        ? PHPMailer::ENCRYPTION_SMTPS
        : PHPMailer::ENCRYPTION_STARTTLS;
    $mail->setFrom($fromEmail, $fromName);
}
