<?php
// back-end/middleware/admin-auth.php

include_once __DIR__ . '/admin-session.php';
include_once __DIR__ . '/account-auth.php';

requireAccountRoles(['admin', 'superadmin']);
