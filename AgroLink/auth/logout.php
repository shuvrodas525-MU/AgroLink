<?php
// =====================================================
// Logout: remove the session and return to the home page
// =====================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Remove all session data
$_SESSION = [];

// Delete the session cookie from the browser
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}

session_destroy();
header('Location: /AgroLink/index.php');
exit;