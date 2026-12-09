<?php
// =====================================================
// Layout for dashboard pages: opens the page and draws the sidebar.
// Before including this file, a page must set:
//   $page_title   -> text for the browser tab
//   $active_menu  -> key of the menu item to highlight (e.g. 'dashboard')
// The page must close the layout with includes/dash_footer.php
// =====================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!defined('BASE_URL')) {
    define('BASE_URL', '/AgroLink/');
}

$page_title  = $page_title ?? 'Dashboard';
$active_menu = $active_menu ?? '';

$user_name = $_SESSION['full_name'] ?? '';
$user_role = $_SESSION['role'] ?? '';

// Initials for the avatar, e.g. "Rahim Mia" -> "RM"
$initials = '';
foreach (array_slice(explode(' ', trim($user_name)), 0, 2) as $part) {
    $initials .= mb_strtoupper(mb_substr($part, 0, 1));
}

// Sidebar menu for each role: key => [label, page path]
$menus = [
    'farmer' => [
        'dashboard'   => ['Dashboard',   'farmer/dashboard.php'],
        'products'    => ['My Products', 'farmer/products.php'],
        'add_product' => ['Add Product', 'farmer/product_add.php'],
        'orders'      => ['Orders',      'farmer/orders.php'],
        'earnings'    => ['Earnings',    'farmer/earnings.php'],
        'reviews'     => ['Reviews',     'farmer/reviews.php'],
        'profile'     => ['Profile',     'farmer/profile.php'],
    ],
    'logistics' => [
        'dashboard'  => ['Dashboard',  'logistics/dashboard.php'],
        'deliveries' => ['Deliveries', 'logistics/deliveries.php'],
        'history'    => ['History',    'logistics/history.php'],
        'profile'    => ['Profile',    'logistics/profile.php'],
    ],
    'admin' => [
        'overview'   => ['Overview',   'admin/dashboard.php'],
        'users'      => ['Users',      'admin/users.php'],
        'products'   => ['Products',   'admin/products.php'],
        'quality'    => ['Quality',    'admin/quality.php'],
        'orders'     => ['Orders',     'admin/orders.php'],
        'deliveries' => ['Deliveries', 'admin/deliveries.php'],
        'payments'   => ['Payments',   'admin/payments.php'],
        'payouts'    => ['Payouts',    'admin/payouts.php'],
        'categories' => ['Categories', 'admin/categories.php'],
        'reviews'    => ['Reviews',    'admin/reviews.php'],
        'reports'    => ['Reports',    'admin/reports.php'],
        'profile'    => ['Profile',    'admin/profile.php'],
    ],
];
$menu_items = $menus[$user_role] ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo htmlspecialchars($page_title); ?> | AgroLink</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>assets/css/style.css" rel="stylesheet">
</head>
<body class="dash-body">

<div class="dash-wrap">

    <aside class="dash-sidebar">
        <div class="dash-top">
            <a class="dash-brand" href="<?php echo BASE_URL; ?>index.php">
                <span class="brand-mark">A</span> AgroLink
            </a>
            <button class="dash-toggler d-lg-none" type="button"
                    data-bs-toggle="collapse" data-bs-target="#dashMenu"
                    aria-controls="dashMenu" aria-expanded="false" aria-label="Toggle menu">
                <i class="bi bi-list"></i>
            </button>
        </div>

        <div class="collapse d-lg-flex dash-menu-wrap" id="dashMenu">
            <nav class="dash-menu">
                <?php foreach ($menu_items as $key => $item): ?>
                    <?php
                        $label  = $item[0];
                        $path   = $item[1];
                        $exists = file_exists(dirname(__DIR__) . '/' . $path);
                    ?>
                    <?php if ($exists): ?>
                        <a class="dash-link <?php echo ($key === $active_menu) ? 'active' : ''; ?>"
                           href="<?php echo BASE_URL . $path; ?>"><?php echo htmlspecialchars($label); ?></a>
                    <?php else: ?>
                        <span class="dash-link disabled" title="Coming soon"><?php echo htmlspecialchars($label); ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>

            <div class="dash-user">
                <?php
                    // Profile photo (if the user uploaded one), otherwise the initials
                    require_once __DIR__ . '/avatar.php';
                    $avatar_src = avatar_url($conn ?? null, $_SESSION['user_id'] ?? 0);
                ?>
                <?php if ($avatar_src !== null): ?>
                    <span class="avatar-circle has-photo"><img src="<?php echo htmlspecialchars($avatar_src); ?>" alt=""></span>
                <?php else: ?>
                    <span class="avatar-circle"><?php echo htmlspecialchars($initials); ?></span>
                <?php endif; ?>
                <div>
                    <div class="dash-user-name"><?php echo htmlspecialchars($user_name); ?></div>
                    <div class="dash-user-role"><?php echo htmlspecialchars(ucfirst($user_role)); ?></div>
                </div>
                <?php
                    // Bell with the number of unread notifications
                    $bell_count = 0;
                    if (isset($conn) && $conn instanceof mysqli) {
                        require_once __DIR__ . '/notify.php';
                        $bell_count = notify_unread_count($conn, (int) ($_SESSION['user_id'] ?? 0));
                    }
                ?>
                <a class="dash-bell" href="<?php echo BASE_URL . htmlspecialchars($user_role); ?>/notifications.php" title="Notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($bell_count > 0): ?>
                        <span class="cart-badge"><?php echo $bell_count; ?></span>
                    <?php endif; ?>
                </a>
                <a class="dash-logout" href="<?php echo BASE_URL; ?>auth/logout.php" title="Logout">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </div>
    </aside>

    <div class="dash-content">
        <div class="dash-inner">