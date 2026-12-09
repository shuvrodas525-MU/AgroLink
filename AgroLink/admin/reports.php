<?php
// =====================================================
// Admin: simple reports (SRS FR-19, FR-20)
//  - sales summary (rejected / cancelled orders are left out)
//  - orders and sales of the last 6 months (CSS bars)
//  - orders by status, top products, top farmers
//  - payment method split
// Sales = value of the products (order_items.subtotal);
// delivery fees are not included. No real money is processed.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['admin']);

// Orders with these statuses do not count as sales
$closed_sql = "('rejected', 'cancelled')";

// ---------- 1. Summary ----------
$summary = $conn->query(
    "SELECT COUNT(DISTINCT o.order_id) AS orders_count,
            COALESCE(SUM(oi.subtotal), 0) AS sales_total,
            COALESCE(SUM(CASE WHEN o.order_status = 'delivered' THEN oi.subtotal END), 0) AS delivered_total,
            COUNT(DISTINCT CASE WHEN o.order_status = 'delivered' THEN o.order_id END) AS delivered_count
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     WHERE o.order_status NOT IN $closed_sql"
)->fetch_assoc();

$orders_count    = (int) $summary['orders_count'];
$sales_total     = (float) $summary['sales_total'];
$delivered_total = (float) $summary['delivered_total'];
$delivered_count = (int) $summary['delivered_count'];
$average_order   = ($orders_count > 0) ? $sales_total / $orders_count : 0;

// AgroLink's commission: earned on delivered orders, expected on open orders
$commission = $conn->query(
    "SELECT COALESCE(SUM(CASE WHEN order_status = 'delivered' THEN commission_amount END), 0) AS earned,
            COALESCE(SUM(CASE WHEN order_status NOT IN ('delivered', 'rejected', 'cancelled') THEN commission_amount END), 0) AS expected
     FROM orders"
)->fetch_assoc();

// ---------- 2. Last 6 months (the months are built in PHP, so empty months show 0) ----------
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("first day of -$i month"));
    $months[$key] = ['label' => date('M Y', strtotime($key . '-01')), 'orders' => 0, 'sales' => 0.0];
}
$first_day = array_key_first($months) . '-01 00:00:00';

$stmt = $conn->prepare(
    "SELECT DATE_FORMAT(o.created_at, '%Y-%m') AS ym,
            COUNT(DISTINCT o.order_id) AS orders_count,
            COALESCE(SUM(oi.subtotal), 0) AS sales
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     WHERE o.order_status NOT IN $closed_sql AND o.created_at >= ?
     GROUP BY ym"
);
$stmt->bind_param('s', $first_day);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    if (isset($months[$row['ym']])) {
        $months[$row['ym']]['orders'] = (int) $row['orders_count'];
        $months[$row['ym']]['sales']  = (float) $row['sales'];
    }
}
$stmt->close();

$max_month_sales = max(array_column($months, 'sales'));

// ---------- 3. Orders by status (all orders) ----------
$status_counts = array_fill_keys(
    ['pending', 'accepted', 'preparing', 'ready_for_pickup', 'picked_up', 'in_transit', 'delivered', 'rejected', 'cancelled'],
    0
);
$res = $conn->query('SELECT order_status, COUNT(*) AS c FROM orders GROUP BY order_status');
while ($row = $res->fetch_assoc()) {
    $status_counts[$row['order_status']] = (int) $row['c'];
}
$all_orders = array_sum($status_counts);

// ---------- 4. Top 5 products by sales value ----------
$top_products = $conn->query(
    "SELECT p.product_id, p.name, p.unit,
            SUM(oi.quantity) AS qty, SUM(oi.subtotal) AS value,
            COUNT(DISTINCT o.order_id) AS orders_count
     FROM order_items oi
     JOIN orders o   ON o.order_id   = oi.order_id
     JOIN products p ON p.product_id = oi.product_id
     WHERE o.order_status NOT IN $closed_sql
     GROUP BY p.product_id, p.name, p.unit
     ORDER BY value DESC
     LIMIT 5"
)->fetch_all(MYSQLI_ASSOC);

// ---------- 5. Top 5 farmers by sales value ----------
$top_farmers = $conn->query(
    "SELECT u.user_id, u.full_name, u.business_name,
            COUNT(DISTINCT o.order_id) AS orders_count, SUM(oi.subtotal) AS value
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     JOIN users u        ON u.user_id   = o.farmer_id
     WHERE o.order_status NOT IN $closed_sql
     GROUP BY u.user_id, u.full_name, u.business_name
     ORDER BY value DESC
     LIMIT 5"
)->fetch_all(MYSQLI_ASSOC);

// ---------- 6. Payment methods (orders that are not closed) ----------
$pay_split = ['cod' => ['count' => 0, 'amount' => 0.0], 'demo_online' => ['count' => 0, 'amount' => 0.0]];
$res = $conn->query(
    "SELECT pay.method, COUNT(*) AS c, SUM(pay.amount) AS amount
     FROM payments pay
     JOIN orders o ON o.order_id = pay.order_id
     WHERE o.order_status NOT IN $closed_sql
     GROUP BY pay.method"
);
while ($row = $res->fetch_assoc()) {
    $pay_split[$row['method']] = ['count' => (int) $row['c'], 'amount' => (float) $row['amount']];
}
$pay_total_count = $pay_split['cod']['count'] + $pay_split['demo_online']['count'];

// Width of a bar in percent (0 when the maximum is 0)
function bar_percent($value, $max)
{
    return ($max > 0) ? round($value * 100 / $max) : 0;
}

$page_title  = 'Reports';
$active_menu = 'reports';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1">Reports</h1>
        <p class="text-muted-ag small mb-0">
            Sales = value of products in orders that were not rejected or cancelled. Delivery fees are not included.
            Generated <?php echo htmlspecialchars(date('d M Y, h:i A')); ?>.
        </p>
    </div>
    <button type="button" class="btn btn-outline-agro btn-sm-agro no-print" onclick="window.print();">
        <i class="bi bi-printer"></i> Print
    </button>
</div>

<!-- ========== Summary ========== -->
<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">Orders</div>
        <div class="earn-value"><?php echo $orders_count; ?></div>
        <div class="earn-sub">not rejected or cancelled</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Sales value</div>
        <div class="earn-value"><?php echo money($sales_total); ?></div>
        <div class="earn-sub">all open and delivered orders</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Delivered</div>
        <div class="earn-value"><?php echo money($delivered_total); ?></div>
        <div class="earn-sub"><?php echo $delivered_count; ?> order<?php echo ($delivered_count === 1) ? '' : 's'; ?></div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Platform earnings (<?php echo round(COMMISSION_RATE * 100); ?>%)</div>
        <div class="earn-value"><?php echo money($commission['earned']); ?></div>
        <div class="earn-sub">delivered &middot; <?php echo money($commission['expected']); ?> expected</div>
    </div>
</div>

<div class="row g-4">

    <!-- ========== Last 6 months ========== -->
    <div class="col-lg-7">
        <div class="dash-card h-100">
            <div class="dash-card-title">Sales in the last 6 months</div>
            <div class="report-bars">
                <?php foreach ($months as $m): ?>
                    <div class="bar-row">
                        <span class="bar-label"><?php echo htmlspecialchars($m['label']); ?></span>
                        <span class="bar-track"><span class="bar-fill" style="width: <?php echo bar_percent($m['sales'], $max_month_sales); ?>%;"></span></span>
                        <span class="bar-count">
                            <?php echo money($m['sales']); ?>
                            <span class="d-block sub-line"><?php echo $m['orders']; ?> order<?php echo ($m['orders'] === 1) ? '' : 's'; ?></span>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- ========== Orders by status ========== -->
    <div class="col-lg-5">
        <div class="dash-card h-100">
            <div class="dash-card-title">Orders by status (<?php echo $all_orders; ?>)</div>
            <?php foreach ($status_counts as $status => $count): ?>
                <div class="detail-line">
                    <span>
                        <span class="status-badge status-<?php echo htmlspecialchars($status); ?>">
                            <?php echo htmlspecialchars(order_status_label($status)); ?>
                        </span>
                    </span>
                    <strong><?php echo $count; ?></strong>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ========== Top products ========== -->
    <div class="col-lg-6">
        <div class="dash-card p-0 h-100">
            <div class="dash-card-title px-3 pt-3">Top products</div>
            <?php if (empty($top_products)): ?>
                <p class="text-muted-ag small px-3 pb-3 mb-0">No sales yet.</p>
            <?php else: ?>
                <table class="table table-agro order-table admin-order-table mb-0">
                    <thead>
                        <tr><th>Product</th><th>Sold</th><th>Orders</th><th class="text-end">Value</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($top_products as $tp): ?>
                        <tr>
                            <td class="fw-semibold"><?php echo htmlspecialchars($tp['name']); ?></td>
                            <td><?php echo format_number($tp['qty']); ?> <?php echo htmlspecialchars($tp['unit']); ?></td>
                            <td><?php echo (int) $tp['orders_count']; ?></td>
                            <td class="text-end"><strong><?php echo money($tp['value']); ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- ========== Top farmers ========== -->
    <div class="col-lg-6">
        <div class="dash-card p-0 h-100">
            <div class="dash-card-title px-3 pt-3">Top farmers</div>
            <?php if (empty($top_farmers)): ?>
                <p class="text-muted-ag small px-3 pb-3 mb-0">No sales yet.</p>
            <?php else: ?>
                <table class="table table-agro order-table admin-order-table mb-0">
                    <thead>
                        <tr><th>Farmer</th><th>Orders</th><th class="text-end">Value</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($top_farmers as $tf): ?>
                        <tr>
                            <td>
                                <span class="fw-semibold"><?php echo htmlspecialchars(!empty($tf['business_name']) ? $tf['business_name'] : $tf['full_name']); ?></span>
                                <?php if (!empty($tf['business_name'])): ?>
                                    <div class="sub"><?php echo htmlspecialchars($tf['full_name']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?php echo (int) $tf['orders_count']; ?></td>
                            <td class="text-end"><strong><?php echo money($tf['value']); ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- ========== Payment methods ========== -->
    <div class="col-lg-6">
        <div class="dash-card">
            <div class="dash-card-title">Payment methods</div>
            <?php if ($pay_total_count === 0): ?>
                <p class="text-muted-ag small mb-0">No payments yet.</p>
            <?php else: ?>
                <div class="report-bars">
                    <?php foreach (['cod' => 'Cash on Delivery', 'demo_online' => 'Demo online'] as $key => $label): ?>
                        <?php $pct = bar_percent($pay_split[$key]['count'], $pay_total_count); ?>
                        <div class="bar-row">
                            <span class="bar-label wide"><?php echo htmlspecialchars($label); ?></span>
                            <span class="bar-track"><span class="bar-fill" style="width: <?php echo $pct; ?>%;"></span></span>
                            <span class="bar-count">
                                <?php echo $pct; ?>%
                                <span class="d-block sub-line"><?php echo $pay_split[$key]['count']; ?> &middot; <?php echo money($pay_split[$key]['amount']); ?></span>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="form-hint mt-2 mb-0">Demo online payments are simulated. No real money is processed.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>