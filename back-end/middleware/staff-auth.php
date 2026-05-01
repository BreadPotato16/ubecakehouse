<?php
// back-end/middleware/staff-auth.php

include_once __DIR__ . '/staff-session.php';
include_once __DIR__ . '/account-auth.php';

requireAccountRoles(['staff']);
