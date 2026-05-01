<?php

function appScheme(): string
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off') {
        return 'https';
    }

    $forwardedProto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    if ($forwardedProto !== '') {
        return $forwardedProto;
    }

    return 'http';
}

function appHost(): string
{
    return (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
}

function appBasePath(): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    foreach (['/back-end/', '/front-end/'] as $marker) {
        $position = strpos($scriptName, $marker);
        if ($position !== false) {
            $basePath = substr($scriptName, 0, $position);
            return rtrim($basePath, '/');
        }
    }

    $requestUri = str_replace('\\', '/', (string) ($_SERVER['REQUEST_URI'] ?? ''));
    foreach (['/back-end/', '/front-end/'] as $marker) {
        $position = strpos($requestUri, $marker);
        if ($position !== false) {
            $basePath = substr($requestUri, 0, $position);
            return rtrim($basePath, '/');
        }
    }

    return '';
}

function appBaseUrl(string $path = ''): string
{
    $baseUrl = appScheme() . '://' . appHost() . appBasePath();
    if ($path === '') {
        return rtrim($baseUrl, '/');
    }

    return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
}

function appAssetPath(string $path = ''): string
{
    $basePath = appBasePath();
    if ($path === '') {
        return $basePath === '' ? '/' : $basePath;
    }

    return ($basePath === '' ? '' : $basePath) . '/' . ltrim($path, '/');
}
