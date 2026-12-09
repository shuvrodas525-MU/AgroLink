<?php
// =====================================================
// Database connection for AgroLink (XAMPP default settings)
// Usage in other pages: require_once __DIR__ . '/../config/db.php';
// =====================================================

$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';            // XAMPP default password is empty
$db_name = 'agrolink';

// Make mysqli throw exceptions so errors can be caught below
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
    $conn->set_charset('utf8mb4');   // supports all characters, including the Taka sign
} catch (mysqli_sql_exception $e) {
    http_response_code(500);
    die('Database connection failed. Please make sure MySQL is running in XAMPP '
        . 'and the "agrolink" database exists.');
}