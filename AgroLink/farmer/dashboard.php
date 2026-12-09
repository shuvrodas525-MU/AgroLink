<?php
// =====================================================
// Farmer dashboard (SRS FR-05, FR-12; proposal "Role-Based Dashboards")
//  - counts: products, orders, new orders, earnings this month
//  - sales of the last 6 months (CSS bars)
//  - needs attention: new orders, low stock, products in review
//  - new orders with Accept / Reject (handled by farmer/orders.php)
//  - my latest products
// Replaces the temporary farmer dashboard.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['farmer']);

$farmer_id = current_user_id();

// A product with this quantity or less counts as "low stock"
$low_stock_limit = 10;

// ---------- Products ----------
$stmt = $conn->prepare(
    "SELECT COUNT(*) AS total,
            SUM(COALESCE(q.status, 'pending') = 'pending')  AS pending,
            SUM(COALESCE(q.status, 'pending') = 'rejected') AS rejected
     FROM products p
     LEFT JOIN quality_records q ON q.product_id = p.product_id
     WHERE p.farmer_id = ?"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$prod = $stmt->get_result()->fetch_assoc();
$stmt->close();

$products_total    = (int) $prod['total'];
$products_pending  = (int) $prod['pending'];
$products_rejected = (int) $prod['rejected'];

// ---------- Orders ----------
$order_counts = [];
$stmt = $conn->prepare('SELECT order_status, COUNT(*) AS c FROM orders WHERE farmer_id = ? GROUP BY order_status');
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $order_counts[$row['order_status']] = (int) $row['c'];
}
$stmt->close();

$orders_total = array_sum($order_counts);
$orders_new   = $order_counts['pending'] ?? 0;

// Orders placed in the last 7 days
$week_ago = date('Y-m-d H:i:s', strtotime('-7 days'));
$stmt = $conn->prepare('SELECT COUNT(*) AS c FROM orders WHERE farmer_id = ? AND created_at >= ?');
$stmt->bind_param('is', $farmer_id, $week_ago);
$stmt->execute();
$orders_week = (int) $stmt->get_result()->fetch_assoc()['c'];
$stmt->close();

// ---------- Earnings this month (delivered orders; delivery fee not included) ----------
// A delivered order is never changed again, so updated_at is the delivery time.
$month_start = date('Y-m-01 00:00:00');
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(oi.subtotal), 0) AS s
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     WHERE o.farmer_id = ? AND o.order_status = 'delivered' AND o.updated_at >= ?"
);
$stmt->bind_param('is', $farmer_id, $month_start);
$stmt->execute();
$earned_month = (float) $stmt->get_result()->fetch_assoc()['s'];
$stmt->close();

// Minus AgroLink's commission on the same orders
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(commission_amount), 0) AS c
     FROM orders
     WHERE farmer_id = ? AND order_status = 'delivered' AND updated_at >= ?"
);
$stmt->bind_param('is', $farmer_id, $month_start);
$stmt->execute();
$earned_month -= (float) $stmt->get_result()->fetch_assoc()['c'];
$stmt->close();

// ---------- Sales of the last 6 months (orders that are not rejected or cancelled) ----------
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("first day of -$i month"));
    $months[$key] = ['label' => date('M', strtotime($key . '-01')), 'sales' => 0.0];
}
$first_day = array_key_first($months) . '-01 00:00:00';

$stmt = $conn->prepare(
    "SELECT DATE_FORMAT(o.created_at, '%Y-%m') AS ym, COALESCE(SUM(oi.subtotal), 0) AS sales
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     WHERE o.farmer_id = ? AND o.order_status NOT IN ('rejected', 'cancelled') AND o.created_at >= ?
     GROUP BY ym"
);
$stmt->bind_param('is', $farmer_id, $first_day);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    if (isset($months[$row['ym']])) {
        $months[$row['ym']]['sales'] = (float) $row['sales'];
    }
}
$stmt->close();
$max_sales = max(array_column($months, 'sales'));

// ---------- Low stock (active products only) ----------
$stmt = $conn->prepare(
    'SELECT name, quantity, unit
     FROM products
     WHERE farmer_id = ? AND is_active = 1 AND quantity <= ?
     ORDER BY quantity
     LIMIT 3'
);
$stmt->bind_param('id', $farmer_id, $low_stock_limit);
$stmt->execute();
$low_stock = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ---------- New orders (pending) with their items ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.total_amount, o.delivery_fee, o.created_at, b.full_name AS buyer_name, b.business_name
     FROM orders o
     JOIN users b ON b.user_id = o.buyer_id
     WHERE o.farmer_id = ? AND o.order_status = 'pending'
     ORDER BY o.order_id
     LIMIT 5"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$new_orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$items_by_order = [];
if (!empty($new_orders)) {
    $ids   = array_map(function ($o) { return (int) $o['order_id']; }, $new_orders);
    $marks = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $conn->prepare(
        "SELECT oi.order_id, oi.quantity, p.name, p.unit
         FROM order_items oi
         JOIN products p ON p.product_id = oi.product_id
         WHERE oi.order_id IN ($marks)
         ORDER BY oi.order_item_id"
    );
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $items_by_order[(int) $row['order_id']][] = $row;
    }
    $stmt->close();
}

// ---------- My latest products ----------
$stmt = $conn->prepare(
    "SELECT p.product_id, p.name, p.quantity, p.unit, p.image_path, p.is_active,
            COALESCE(q.status, 'pending') AS quality_status
     FROM products p
     LEFT JOIN quality_records q ON q.product_id = p.product_id
     WHERE p.farmer_id = ?
     ORDER BY p.product_id DESC
     LIMIT 4"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$my_products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$first_name = explode(' ', trim($_SESSION['full_name'] ?? 'Farmer'))[0];

$page_title  = 'Farmer Dashboard';
$active_menu = 'dashboard';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="dash-heading">
    <h1>Welcome back, <?php echo htmlspecialchars($first_name); ?></h1>
    <p><?php echo htmlspecialchars(date('l, d F Y')); ?></p>
</div>

<!-- ========== Counts ========== -->
<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">Total products</div>
        <div class="earn-value"><?php echo $products_total; ?></div>
        <div class="earn-sub"><?php echo $products_pending; ?> pending verification</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Total orders</div>
        <div class="earn-value"><?php echo $orders_total; ?></div>
        <div class="earn-sub">+<?php echo $orders_week; ?> this week</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">New orders</div>
        <div class="earn-value"><?php echo $orders_new; ?></div>
        <div class="earn-sub"><?php echo ($orders_new > 0) ? 'Needs action' : 'Nothing waiting'; ?></div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Earnings</div>
        <div class="earn-value"><?php echo money($earned_month); ?></div>
        <div class="earn-sub">delivered this month</div>
    </div>
</div>

<div class="row g-4">

    <!-- ========== Sales chart ========== -->
    <div class="col-lg-7">
        <div class="dash-card h-100">
            <div class="dash-card-title">Sales, last 6 months</div>
            <div class="report-bars">
                <?php foreach ($months as $m): ?>
                    <div class="bar-row">
                        <span class="bar-label"><?php echo htmlspecialchars($m['label']); ?></span>
                        <span class="bar-track"><span class="bar-fill" style="width: <?php echo ($max_sales > 0) ? round($m['sales'] * 100 / $max_sales) : 0; ?>%;"></span></span>
                        <span class="bar-count"><?php echo money($m['sales']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="form-hint mt-2 mb-0">Product value of your orders (not rejected or cancelled). Delivery fees are not included.</p>
        </div>
    </div>

    <!-- ========== Needs attention ========== -->
    <div class="col-lg-5">
        <div class="dash-card h-100">
            <div class="dash-card-title">Needs attention</div>

            <a class="attention-row <?php echo ($orders_new > 0) ? 'has-items' : ''; ?>" href="<?php echo BASE_URL; ?>farmer/orders.php?tab=new">
                <i class="bi bi-inbox"></i>
                <span class="attention-count"><?php echo $orders_new; ?></span>
                <span class="attention-text">order(s) waiting &ndash; accept or reject</span>
                <i class="bi bi-chevron-right ms-auto"></i>
            </a>

            <?php foreach ($low_stock as $ls): ?>
                <a class="attention-row has-items" href="<?php echo BASE_URL; ?>farmer/products.php">
                    <i class="bi bi-box-seam"></i>
                    <span class="attention-text">
                        <strong><?php echo htmlspecialchars($ls['name']); ?></strong> is low:
                        <?php echo ((float) $ls['quantity'] > 0)
                            ? 'only ' . format_number($ls['quantity']) . ' ' . htmlspecialchars($ls['unit']) . ' left'
                            : 'out of stock'; ?>
                    </span>
                    <i class="bi bi-chevron-right ms-auto"></i>
                </a>
            <?php endforeach; ?>

            <a class="attention-row <?php echo ($products_pending > 0) ? 'has-items' : ''; ?>" href="<?php echo BASE_URL; ?>farmer/products.php">
                <i class="bi bi-patch-check"></i>
                <span class="attention-count"><?php echo $products_pending; ?></span>
                <span class="attention-text">product(s) in review</span>
                <i class="bi bi-chevron-right ms-auto"></i>
            </a>

            <?php if ($products_rejected > 0): ?>
                <a class="attention-row has-items" href="<?php echo BASE_URL; ?>farmer/products.php">
                    <i class="bi bi-x-circle"></i>
                    <span class="attention-count"><?php echo $products_rejected; ?></span>
                    <span class="attention-text">product(s) rejected &ndash; see the note and edit</span>
                    <i class="bi bi-chevron-right ms-auto"></i>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- ========== New orders ========== -->
    <div class="col-12">
        <div class="dash-card p-0">
            <div class="d-flex justify-content-between align-items-center px-3 pt-3">
                <div class="dash-card-title mb-0">New orders</div>
                <a class="small text-decoration-none" href="<?php echo BASE_URL; ?>farmer/orders.php">View all &rarr;</a>
            </div>

            <?php if (empty($new_orders)): ?>
                <p class="text-muted-ag small px-3 py-3 mb-0">No new orders right now.</p>
            <?php else: ?>
                <div class="overflow-auto">
                    <table class="table table-agro order-table admin-order-table mb-0 mt-2">
                        <thead>
                            <tr><th>Order</th><th>Buyer</th><th>Items</th><th>Your items total</th><th></th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($new_orders as $o): ?>
                            <?php
                                $oid   = (int) $o['order_id'];
                                $lines = [];
                                foreach ($items_by_order[$oid] ?? [] as $line) {
                                    $lines[] = $line['name'] . ' ' . format_number($line['quantity']) . ' ' . $line['unit'];
                                }
                            ?>
                            <tr>
                                <td>
                                    <div class="order-no"><?php echo order_number($oid); ?></div>
                                    <div class="sub"><?php echo htmlspecialchars(order_format_date($o['created_at'])); ?></div>
                                </td>
                                <td><?php echo htmlspecialchars(!empty($o['business_name']) ? $o['business_name'] : $o['buyer_name']); ?></td>
                                <td><?php echo htmlspecialchars(implode(', ', $lines)); ?></td>
                                <td><strong><?php echo money((float) $o['total_amount'] - (float) $o['delivery_fee']); ?></strong></td>
                                <td class="text-end">
                                    <!-- The buttons send the same request as the Orders page, which checks everything again -->
                                    <div class="d-inline-flex gap-2">
                                        <form method="post" action="<?php echo BASE_URL; ?>farmer/orders.php" class="m-0">
                                            <input type="hidden" name="order_id" value="<?php echo $oid; ?>">
                                            <input type="hidden" name="action" value="accept">
                                            <input type="hidden" name="tab" value="new">
                                            <button type="submit" class="btn-act">Accept</button>
                                        </form>
                                        <form method="post" action="<?php echo BASE_URL; ?>farmer/orders.php" class="m-0"
                                              onsubmit="return confirm('Reject this order? The stock will be returned.');">
                                            <input type="hidden" name="order_id" value="<?php echo $oid; ?>">
                                            <input type="hidden" name="action" value="reject">
                                            <input type="hidden" name="tab" value="new">
                                            <button type="submit" class="btn-act btn-act-danger">Reject</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ========== My products ========== -->
    <div class="col-12">
        <div class="dash-card">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="dash-card-title mb-0">My products</div>
                <a class="small text-decoration-none" href="<?php echo BASE_URL; ?>farmer/products.php">Manage &rarr;</a>
            </div>

            <?php if (empty($my_products)): ?>
                <p class="text-muted-ag small mb-0">
                    You have not added any products yet.
                    <a href="<?php echo BASE_URL; ?>farmer/product_add.php">Add your first product</a>.
                </p>
            <?php else: ?>
                <div class="row g-3">
                    <?php foreach ($my_products as $mp): ?>
                        <?php
                            $image = !empty($mp['image_path'])
                                ? BASE_URL . $mp['image_path']
                                : BASE_URL . 'assets/images/market-mix.jpg';
                        ?>
                        <div class="col-sm-6 col-xl-3">
                            <div class="mini-product">
                                <img src="<?php echo htmlspecialchars($image); ?>" alt="<?php echo htmlspecialchars($mp['name']); ?>">
                                <div class="mini-product-text">
                                    <div class="fw-semibold text-truncate"><?php echo htmlspecialchars($mp['name']); ?></div>
                                    <div class="sub-line"><?php echo format_number($mp['quantity']); ?> <?php echo htmlspecialchars($mp['unit']); ?> left</div>
                                    <span class="status-badge status-<?php echo htmlspecialchars($mp['quality_status']); ?>">
                                        <?php echo htmlspecialchars(ucfirst($mp['quality_status'])); ?>
                                    </span>
                                    <?php if ((int) $mp['is_active'] === 0): ?>
                                        <span class="status-badge status-inactive">Inactive</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>