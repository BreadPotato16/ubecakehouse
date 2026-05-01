<?php
// config/db.php

include_once __DIR__ . '/env.php';

date_default_timezone_set('Asia/Manila');

$host = getenv('DB_HOST') !== false && getenv('DB_HOST') !== '' ? getenv('DB_HOST') : 'localhost';
$db   = getenv('DB_NAME') !== false && getenv('DB_NAME') !== '' ? getenv('DB_NAME') : 'cakehouse_db';
$user = getenv('DB_USER') !== false && getenv('DB_USER') !== '' ? getenv('DB_USER') : 'root';
$pass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';

try {
    // Create PDO connection
    $pdo = new PDO("mysql:host=$host;dbname=$db", $user, $pass);
    
    // Set error mode to exception (so errors show up nicely)
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("SET time_zone = '+08:00'");
    
    
    // Connection successful
    // echo "Connected successfully"; // uncomment to test
} catch (PDOException $e) {
    // Show simple error message and stop execution
    die("Database connection failed: " . $e->getMessage());
}
