<?php
// =====================================================
// Shared header (navbar) for all pages.
// Before including this file, a page may set:
//   $page_title  -> text shown in the browser tab
//   $active_nav  -> 'home', 'marketplace' or 'orders' (highlights that link)
// =====================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!defined('BASE_URL')) {
    define('BASE_URL', '/AgroLink/');
}

$page_title = $page_title ?? 'AgroLink';
$active_nav = $active_nav ?? '';

// Who is logged in? (the session is filled by the login page later)
$is_logged_in = isset($_SESSION['user_id']);
$user_name    = $_SESSION['full_name'] ?? '';
$user_role    = $_SESSION['role'] ?? '';

// Initials for the avatar circle, e.g. "Rahim Mia" -> "RM"
$initials = '';
foreach (array_slice(explode(' ', trim($user_name)), 0, 2) as $part) {
    $initials .= mb_strtoupper(mb_substr($part, 0, 1));
}

// Where "Dashboard" leads for each role
$dashboard_links = [
    'buyer'     => 'buyer/dashboard.php',
    'farmer'    => 'farmer/dashboard.php',
    'logistics' => 'logistics/dashboard.php',
    'admin'     => 'admin/dashboard.php',
];
$dashboard_url = BASE_URL . ($dashboard_links[$user_role] ?? 'index.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo htmlspecialchars($page_title); ?> | AgroLink</title>

    <!-- Bootstrap 5 and Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

    <!-- Fonts used in the UI design -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">

    <!-- Our own stylesheet -->
    <link href="<?php echo BASE_URL; ?>assets/css/style.css" rel="stylesheet">

    <!-- Navbar scroll effect -->
    <script src="<?php echo BASE_URL; ?>assets/js/navbar.js" defer></script>
</head>
<body>

<nav class="navbar navbar-expand-lg agro-navbar" id="siteNav">
    <div class="container">
        <a class="navbar-brand" href="<?php echo BASE_URL; ?>index.php">
            <span class="brand-mark">A</span> AgroLink
        </a>

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse"
                data-bs-target="#mainNav" aria-controls="mainNav"
                aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav mx-auto mb-2 mb-lg-0 nav-pill-group">
                <li class="nav-item">
                    <a class="nav-link <?php echo $active_nav === 'home' ? 'active' : ''; ?>"
                       href="<?php echo BASE_URL; ?>index.php">Home</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo $active_nav === 'marketplace' ? 'active' : ''; ?>"
                       href="<?php echo BASE_URL; ?>marketplace.php">Marketplace</a>
                </li>

                <?php if (!$is_logged_in): ?>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo BASE_URL; ?>index.php#how-it-works">How It Works</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo BASE_URL; ?>index.php#about">About</a>
                    </li>
                <?php elseif ($user_role === 'buyer'): ?>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $active_nav === 'orders' ? 'active' : ''; ?>"
                           href="<?php echo BASE_URL; ?>buyer/orders.php">Orders</a>
                    </li>
                <?php else: ?>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $dashboard_url; ?>">Dashboard</a>
                    </li>
                <?php endif; ?>
            </ul>

            <div class="d-flex align-items-center gap-3">
                <?php if (!$is_logged_in): ?>
                    <a href="<?php echo BASE_URL; ?>auth/login.php" class="btn btn-nav-login">Login</a>
                    <a href="<?php echo BASE_URL; ?>auth/register.php" class="btn btn-lime btn-pill btn-nav-cta">
                        Get Started <i class="bi bi-arrow-right"></i>
                    </a>
                <?php else: ?>
                    <?php if ($user_role === 'buyer'): ?>
                        <a href="<?php echo BASE_URL; ?>buyer/cart.php" class="nav-icon-link" title="Cart">
                            <i class="bi bi-cart3"></i>
                            <?php
                                $cart_items_count = is_array($_SESSION['cart'] ?? null) ? count($_SESSION['cart']) : 0;
                                if ($cart_items_count > 0):
                            ?>
                                <span class="cart-badge"><?php echo $cart_items_count; ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endif; ?>

                    <?php
                        // Bell with the number of unread notifications
                        $bell_count = 0;
                        if (isset($conn) && $conn instanceof mysqli) {
                            require_once __DIR__ . '/notify.php';
                            $bell_count = notify_unread_count($conn, (int) $_SESSION['user_id']);
                        }
                    ?>
                    <a href="<?php echo BASE_URL . htmlspecialchars($user_role); ?>/notifications.php" class="nav-icon-link" title="Notifications">
                        <i class="bi bi-bell"></i>
                        <?php if ($bell_count > 0): ?>
                            <span class="cart-badge"><?php echo $bell_count; ?></span>
                        <?php endif; ?>
                    </a>

                    <div class="dropdown">
                        <?php
                            // Profile photo (if the user uploaded one), otherwise the initials
                            require_once __DIR__ . '/avatar.php';
                            $avatar_src = avatar_url($conn ?? null, $_SESSION['user_id']);
                        ?>
                        <button class="avatar-circle <?php echo ($avatar_src !== null) ? 'has-photo' : ''; ?>" type="button" data-bs-toggle="dropdown"
                                aria-expanded="false" title="<?php echo htmlspecialchars($user_name); ?>">
                            <?php if ($avatar_src !== null): ?>
                                <img src="<?php echo htmlspecialchars($avatar_src); ?>" alt="">
                            <?php else: ?>
                                <?php echo htmlspecialchars($initials); ?>
                            <?php endif; ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><span class="dropdown-item-text small text-muted">
                                <?php echo htmlspecialchars($user_name); ?>
                                (<?php echo htmlspecialchars(ucfirst($user_role)); ?>)
                            </span></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="<?php echo $dashboard_url; ?>">Dashboard</a></li>
                            <li><a class="dropdown-item" href="<?php echo BASE_URL . htmlspecialchars($user_role); ?>/profile.php">My profile</a></li>
                            <?php if ($user_role === 'buyer'): ?>
                                <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>buyer/favorites.php">My favorites</a></li>
                            <?php endif; ?>
                            <li><a class="dropdown-item" href="<?php echo BASE_URL; ?>auth/logout.php">Logout</a></li>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>

<main>