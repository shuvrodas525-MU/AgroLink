<?php
// =====================================================
// Admin dashboard (SRS FR-19, FR-20)
//  - basic counts for users, products and orders
//  - "needs attention" list with links to the right page
//  - the latest orders and quick links
// Replaces the temporary admin dashboard.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['admin']);

// ---------- Users ----------
$users = ['farmer' => 0, 'buyer' => 0, 'logistics' => 0, 'admin' => 0];
$res = $conn->query("SELECT role, COUNT(*) AS c FROM users GROUP BY role");
while ($row = $res->fetch_assoc()) {
    $users[$row['role']] = (int) $row['c'];
}
$users_total    = array_sum($users);
$users_inactive = (int) $conn->query("SELECT COUNT(*) AS c FROM users WHERE status = 'inactive'")->fetch_assoc()['c'];

// ---------- Products ----------
$products = $conn->query(
    "SELECT COUNT(*) AS total,
            SUM(p.is_active = 1) AS active,
            SUM(COALESCE(q.status, 'pending') = 'verified') AS verified,
            SUM(COALESCE(q.status, 'pending') = 'pending')  AS pending,
            SUM(p.is_active = 1 AND p.quantity > 0 AND q.status = 'verified') AS public_count
     FROM products p
     LEFT JOIN quality_records q ON q.product_id = p.product_id"
)->fetch_assoc();
$products_total   = (int) $products['total'];
$products_pending = (int) $products['pending'];
$products_public  = (int) $products['public_count'];

// ---------- Orders ----------
$order_counts = [];
$res = $conn->query('SELECT order_status, COUNT(*) AS c FROM orders GROUP BY order_status');
while ($row = $res->fetch_assoc()) {
    $order_counts[$row['order_status']] = (int) $row['c'];
}
$orders_total     = array_sum($order_counts);
$orders_delivered = $order_counts['delivered'] ?? 0;
$orders_closed    = ($order_counts['rejected'] ?? 0) + ($order_counts['cancelled'] ?? 0);
$orders_open      = $orders_total - $orders_delivered - $orders_closed;
$orders_new       = $order_counts['pending'] ?? 0;

// Sales = product value of orders that are not rejected or cancelled (delivery fees excluded)
$sales_total = (float) $conn->query(
    "SELECT COALESCE(SUM(oi.subtotal), 0) AS s
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     WHERE o.order_status NOT IN ('rejected', 'cancelled')"
)->fetch_assoc()['s'];

// AgroLink's commission on delivered orders
$platform_earned = (float) $conn->query(
    "SELECT COALESCE(SUM(commission_amount), 0) AS s FROM orders WHERE order_status = 'delivered'"
)->fetch_assoc()['s'];

// ---------- Needs attention ----------
$needs_agent = (int) $conn->query(
    "SELECT COUNT(*) AS c
     FROM orders o
     JOIN deliveries d ON d.order_id = o.order_id
     WHERE o.order_status = 'ready_for_pickup' AND d.delivery_status = 'unassigned'"
)->fetch_assoc()['c'];

$cod_due = (float) $conn->query(
    "SELECT COALESCE(SUM(pay.amount), 0) AS s
     FROM payments pay
     JOIN orders o ON o.order_id = pay.order_id
     WHERE pay.method = 'cod' AND pay.payment_status = 'pending'
       AND o.order_status NOT IN ('rejected', 'cancelled')"
)->fetch_assoc()['s'];

$attention = [
    ['icon' => 'bi-patch-check', 'count' => $products_pending, 'text' => 'product(s) waiting for quality verification', 'link' => 'admin/quality.php'],
    ['icon' => 'bi-truck',       'count' => $needs_agent,      'text' => 'order(s) ready for pickup without an agent',   'link' => 'admin/deliveries.php?tab=needs'],
    ['icon' => 'bi-hourglass',   'count' => $orders_new,       'text' => 'new order(s) waiting for the farmer',          'link' => 'admin/orders.php?tab=new'],
    ['icon' => 'bi-person-x',    'count' => $users_inactive,   'text' => 'inactive user account(s)',                     'link' => 'admin/users.php'],
];

// ---------- Latest 5 orders ----------
$latest = $conn->query(
    "SELECT o.order_id, o.total_amount, o.order_status, o.created_at,
            b.full_name AS buyer_name, f.full_name AS farmer_name, f.business_name
     FROM orders o
     JOIN users b ON b.user_id = o.buyer_id
     JOIN users f ON f.user_id = o.farmer_id
     ORDER BY o.order_id DESC
     LIMIT 5"
)->fetch_all(MYSQLI_ASSOC);

$quick_links = [
    ['Users',      'admin/users.php',      'bi-people'],
    ['Products',   'admin/products.php',   'bi-basket'],
    ['Orders',     'admin/orders.php',     'bi-receipt'],
    ['Payments',   'admin/payments.php',   'bi-wallet2'],
    ['Categories', 'admin/categories.php', 'bi-tags'],
    ['Reviews',    'admin/reviews.php',    'bi-star'],
    ['Reports',    'admin/reports.php',    'bi-bar-chart'],
];

$page_title  = 'Admin Dashboard';
$active_menu = 'overview';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="dash-heading">
    <p class="eyebrow mb-1">Admin dashboard</p>
    <h1>Welcome, <?php echo htmlspecialchars($_SESSION['full_name'] ?? 'Admin'); ?></h1>
    <p>An overview of users, products and orders on AgroLink.</p>
</div>

<!-- ========== Counts ========== -->
<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">Users</div>
        <div class="earn-value"><?php echo $users_total; ?></div>
        <div class="earn-sub">
            <?php echo $users['farmer']; ?> farmers &middot; <?php echo $users['buyer']; ?> buyers &middot;
            <?php echo $users['logistics']; ?> logistics
        </div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Products</div>
        <div class="earn-value"><?php echo $products_total; ?></div>
        <div class="earn-sub"><?php echo $products_public; ?> in marketplace &middot; <?php echo $products_pending; ?> pending</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Orders</div>
        <div class="earn-value"><?php echo $orders_total; ?></div>
        <div class="earn-sub">
            <?php echo $orders_open; ?> open &middot; <?php echo $orders_delivered; ?> delivered &middot;
            <?php echo $orders_closed; ?> closed
        </div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Sales value</div>
        <div class="earn-value"><?php echo money($sales_total); ?></div>
        <div class="earn-sub"><?php echo money($platform_earned); ?> our earnings &middot; <?php echo money($cod_due); ?> COD to collect</div>
    </div>
</div>

<div class="row g-4">

    <!-- ========== Needs attention ========== -->
    <div class="col-lg-5">
        <div class="dash-card h-100">
            <div class="dash-card-title">Needs attention</div>
            <?php foreach ($attention as $a): ?>
                <a class="attention-row <?php echo ($a['count'] > 0) ? 'has-items' : ''; ?>"
                   href="<?php echo BASE_URL . $a['link']; ?>">
                    <i class="bi <?php echo $a['icon']; ?>"></i>
                    <span class="attention-count"><?php echo $a['count']; ?></span>
                    <span class="attention-text"><?php echo htmlspecialchars($a['text']); ?></span>
                    <i class="bi bi-chevron-right ms-auto"></i>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ========== Latest orders ========== -->
    <div class="col-lg-7">
        <div class="dash-card p-0 h-100">
            <div class="d-flex justify-content-between align-items-center px-3 pt-3">
                <div class="dash-card-title mb-0">Latest orders</div>
                <a class="small text-decoration-none" href="<?php echo BASE_URL; ?>admin/orders.php">View all &rarr;</a>
            </div>
            <?php if (empty($latest)): ?>
                <p class="text-muted-ag small px-3 py-3 mb-0">No orders yet.</p>
            <?php else: ?>
                <table class="table table-agro order-table admin-order-table mb-0 mt-2">
                    <thead>
                        <tr><th>Order</th><th>Buyer</th><th>Farmer</th><th>Total</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($latest as $o): ?>
                        <tr>
                            <td>
                                <div class="order-no"><?php echo order_number($o['order_id']); ?></div>
                                <div class="sub"><?php echo htmlspecialchars(date('d M', strtotime($o['created_at']))); ?></div>
                            </td>
                            <td><?php echo htmlspecialchars($o['buyer_name']); ?></td>
                            <td><?php echo htmlspecialchars(!empty($o['business_name']) ? $o['business_name'] : $o['farmer_name']); ?></td>
                            <td><strong><?php echo money($o['total_amount']); ?></strong></td>
                            <td>
                                <span class="status-badge status-<?php echo htmlspecialchars($o['order_status']); ?>">
                                    <?php echo htmlspecialchars(order_status_label($o['order_status'])); ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- ========== Quick links ========== -->
    <div class="col-12">
        <div class="dash-card">
            <div class="dash-card-title">Manage</div>
            <div class="quick-links">
                <?php foreach ($quick_links as $link): ?>
                    <a class="quick-link" href="<?php echo BASE_URL . $link[1]; ?>">
                        <i class="bi <?php echo $link[2]; ?>"></i> <?php echo htmlspecialchars($link[0]); ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>