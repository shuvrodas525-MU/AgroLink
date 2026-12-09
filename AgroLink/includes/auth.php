<?php
// =====================================================
// Authentication helpers (sessions and role checks).
// Include this file at the top of any page that needs login:
//   require_once __DIR__ . '/../includes/auth.php';
//   require_role(['farmer']);   // only farmers may open this page
// =====================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!defined('BASE_URL')) {
    define('BASE_URL', '/AgroLink/');
}

// Is somebody logged in?
function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

// ID of the logged-in user (0 if nobody is logged in)
function current_user_id(): int
{
    return (int) ($_SESSION['user_id'] ?? 0);
}

// Role of the logged-in user: farmer, buyer, logistics or admin
function current_role(): string
{
    return $_SESSION['role'] ?? '';
}

// The page each role lands on after login.
// If that page has not been built yet, it falls back to the home page.
function role_home_url(string $role): string
{
    $pages = [
        'buyer'     => 'buyer/dashboard.php',
        'farmer'    => 'farmer/dashboard.php',
         'logistics' => 'logistics/dashboard.php',
        'admin'     => 'admin/dashboard.php',
    ];

    $path = $pages[$role] ?? 'index.php';

    if (!file_exists(dirname(__DIR__) . '/' . $path)) {
        $path = 'index.php';
    }

    return BASE_URL . $path;
}

// Send guests to the login page.
// A user who was deactivated by the admin is logged out at once.
function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: ' . BASE_URL . 'auth/login.php');
        exit;
    }

    global $conn;
    if (isset($conn) && $conn instanceof mysqli) {
        $user_id = current_user_id();
        $stmt = $conn->prepare('SELECT status FROM users WHERE user_id = ?');
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || $row['status'] !== 'active') {
            $_SESSION = [];
            session_regenerate_id(true);
            header('Location: ' . BASE_URL . 'auth/login.php');
            exit;
        }
    }
}

// Allow only the listed roles; everybody else sees an "Access denied" page
function require_role(array $roles): void
{
    require_login();

    if (!in_array(current_role(), $roles, true)) {
        http_response_code(403);
        $page_title = 'Access denied';
        require __DIR__ . '/header.php';
        echo '<div class="container py-5 text-center">'
           . '<h1>Access denied</h1>'
           . '<p class="text-muted-ag">You do not have permission to open this page.</p>'
           . '<a href="' . BASE_URL . 'index.php" class="btn btn-agro">Back to Home</a>'
           . '</div>';
        require __DIR__ . '/footer.php';
        exit;
    }
}