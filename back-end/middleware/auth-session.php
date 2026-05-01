<?php

if (!function_exists('normalizeAuthScope')) {
    function normalizeAuthScope(?string $scope): string
    {
        $normalized = strtolower(trim((string) $scope));
        if (in_array($normalized, ['customer', 'staff', 'admin', 'superadmin'], true)) {
            return $normalized;
        }

        return 'shared';
    }
}

if (!function_exists('inferAuthScopeFromRequest')) {
    function inferAuthScopeFromRequest(): string
    {
        $portalRole = normalizeAuthScope($_SERVER['HTTP_X_PORTAL_ROLE'] ?? '');
        if ($portalRole !== 'shared') {
            return $portalRole;
        }

        $requestUri = strtolower((string) ($_SERVER['REQUEST_URI'] ?? ''));

        if (strpos($requestUri, '/back-end/api/staff/') !== false) {
            return 'staff';
        }

        if (strpos($requestUri, '/back-end/api/admin/') !== false) {
            return 'admin';
        }

        if (strpos($requestUri, '/back-end/api/customers/') !== false) {
            return 'customer';
        }

        return 'shared';
    }
}

if (!function_exists('authSessionNameForScope')) {
    function authSessionNameForScope(?string $scope): string
    {
        switch (normalizeAuthScope($scope)) {
            case 'customer':
                return 'CAKEHOUSE_CUSTOMER_SESSID';
            case 'staff':
                return 'CAKEHOUSE_STAFF_SESSID';
            case 'admin':
                return 'CAKEHOUSE_ADMIN_SESSID';
            case 'superadmin':
                return 'CAKEHOUSE_SUPERADMIN_SESSID';
            default:
                return 'CAKEHOUSE_AUTH_SESSID';
        }
    }
}

if (!function_exists('bootAuthSession')) {
    function bootAuthSession(?string $scope = null) {
        $sessionName = authSessionNameForScope($scope ?? inferAuthScopeFromRequest());

        if (session_status() === PHP_SESSION_ACTIVE) {
            if (session_name() === $sessionName) {
                return;
            }

            session_write_close();
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_name($sessionName);
            session_start();
        }
    }
}

if (!function_exists('switchAuthSessionScope')) {
    function switchAuthSessionScope(?string $scope): void
    {
        bootAuthSession($scope);
    }
}

bootAuthSession();
