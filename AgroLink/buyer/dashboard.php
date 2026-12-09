<?php
// =====================================================
// Buyer dashboard (SRS FR-12, FR-18; proposal "Role-Based Dashboards")
//  - counts: all, active and delivered orders, order value
//  - latest orders with their status
//  - delivered items that are still waiting for a review
// Replaces the temporary buyer dashboard. Uses the public layout.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['buyer']);

$buyer_id = current_user_id();

$active_statuses = ['pending', 'accepted', 'preparing', 'ready_for_pickup', 'picked_up', 'in_transit'];

// ---------- Counts ----------
$order_counts = [];
$stmt = $conn->prepare('SELECT order_status, COUNT(*) AS c FROM orders WHERE buyer_id = ? GROUP BY order_status');
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $order_counts[$row['order_status']] = (int) $row['c'];
}
$stmt->close();

$orders_total     = array_sum($order_counts);
$orders_active    = array_sum(array_intersect_key($order_counts, array_flip($active_statuses)));
$orders_delivered = $order_counts['delivered'] ?? 0;

// Value of orders that were not rejected or cancelled (delivery fees included)
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(total_amount), 0) AS s
     FROM orders
     WHERE buyer_id = ? AND order_status NOT IN ('rejected', 'cancelled')"
);
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$order_value = (float) $stmt->get_result()->fetch_assoc()['s'];
$stmt->close();

// ---------- Latest 5 orders ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.total_amount, o.order_status, o.created_at,
            u.full_name AS farmer_name, u.business_name,
            (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.order_id) AS item_count
     FROM orders o
     JOIN users u ON u.user_id = o.farmer_id
     WHERE o.buyer_id = ?
     ORDER BY o.order_id DESC
     LIMIT 5"
);
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$latest = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ---------- Delivered items without a review ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, p.name, o.updated_at
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     JOIN products p     ON p.product_id = oi.product_id
     LEFT JOIN reviews r ON r.order_id = oi.order_id AND r.product_id = oi.product_id
     WHERE o.buyer_id = ? AND o.order_status = 'delivered' AND r.review_id IS NULL
     ORDER BY o.order_id DESC
     LIMIT 5"
);
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$to_review = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$cart_items = cart_count();
$first_name = explode(' ', trim($_SESSION['full_name'] ?? 'Buyer'))[0];

$page_title = 'Buyer Dashboard';
$active_nav = '';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">

    <div class="d-flex justify-content-between align-items-end flex-wrap gap-3 mb-4">
        <div>
            <p class="eyebrow mb-1">Buyer dashboard</p>
            <h1 class="mb-0">Welcome, <?php echo htmlspecialchars($first_name); ?></h1>
        </div>
        <div class="d-flex gap-2">
            <a href="<?php echo BASE_URL; ?>marketplace.php" class="btn btn-agro">Browse marketplace</a>
            <a href="<?php echo BASE_URL; ?>buyer/cart.php" class="btn btn-outline-agro">
                <i class="bi bi-cart3"></i> Cart (<?php echo $cart_items; ?>)
            </a>
        </div>
    </div>

    <!-- ========== Counts ========== -->
    <div class="earn-grid">
        <div class="earn-card">
            <div class="earn-label">Total orders</div>
            <div class="earn-value"><?php echo $orders_total; ?></div>
            <div class="earn-sub">since you joined</div>
        </div>
        <div class="earn-card">
            <div class="earn-label">Active orders</div>
            <div class="earn-value"><?php echo $orders_active; ?></div>
            <div class="earn-sub">on the way to you</div>
        </div>
        <div class="earn-card">
            <div class="earn-label">Delivered</div>
            <div class="earn-value"><?php echo $orders_delivered; ?></div>
            <div class="earn-sub">completed orders</div>
        </div>
        <div class="earn-card">
            <div class="earn-label">Order value</div>
            <div class="earn-value"><?php echo money($order_value); ?></div>
            <div class="earn-sub">incl. delivery fees</div>
        </div>
    </div>

    <div class="row g-4">

        <!-- ========== Latest orders ========== -->
        <div class="col-lg-8">
            <div class="dash-card p-0 h-100">
                <div class="d-flex justify-content-between align-items-center px-3 pt-3">
                    <div class="dash-card-title mb-0">Latest orders</div>
                    <a class="small text-decoration-none" href="<?php echo BASE_URL; ?>buyer/orders.php">View all &rarr;</a>
                </div>

                <?php if (empty($latest)): ?>
                    <p class="text-muted-ag small px-3 py-3 mb-0">
                        You have not placed any orders yet.
                        <a href="<?php echo BASE_URL; ?>marketplace.php">Start shopping</a>.
                    </p>
                <?php else: ?>
                    <div class="overflow-auto">
                        <table class="table table-agro order-table mb-0 mt-2">
                            <thead>
                                <tr><th>Order</th><th>Seller</th><th>Items</th><th>Total</th><th>Status</th><th></th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($latest as $o): ?>
                                <tr>
                                    <td>
                                        <div class="order-no"><?php echo order_number($o['order_id']); ?></div>
                                        <div class="sub"><?php echo htmlspecialchars(date('d M Y', strtotime($o['created_at']))); ?></div>
                                    </td>
                                    <td><?php echo htmlspecialchars(!empty($o['business_name']) ? $o['business_name'] : $o['farmer_name']); ?></td>
                                    <td><?php echo (int) $o['item_count']; ?></td>
                                    <td><strong><?php echo money($o['total_amount']); ?></strong></td>
                                    <td>
                                        <span class="status-badge status-<?php echo htmlspecialchars($o['order_status']); ?>">
                                            <?php echo htmlspecialchars(order_status_label($o['order_status'])); ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <a class="btn btn-outline-agro btn-sm-agro"
                                           href="<?php echo BASE_URL; ?>buyer/order_details.php?id=<?php echo (int) $o['order_id']; ?>">Track</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ========== Waiting for a review ========== -->
        <div class="col-lg-4">
            <div class="dash-card h-100">
                <div class="dash-card-title">Rate your delivered orders</div>

                <?php if (empty($to_review)): ?>
                    <p class="text-muted-ag small mb-0">
                        Nothing to review right now. The review form opens once an order is marked Delivered.
                    </p>
                <?php else: ?>
                    <?php foreach ($to_review as $tr): ?>
                        <a class="attention-row has-items"
                           href="<?php echo BASE_URL; ?>buyer/order_details.php?id=<?php echo (int) $tr['order_id']; ?>">
                            <i class="bi bi-star"></i>
                            <span class="attention-text">
                                <strong><?php echo htmlspecialchars($tr['name']); ?></strong>
                                <span class="d-block small text-muted-ag">
                                    Order <?php echo order_number($tr['order_id']); ?> &middot;
                                    delivered <?php echo htmlspecialchars(date('d M', strtotime($tr['updated_at']))); ?>
                                </span>
                            </span>
                            <i class="bi bi-chevron-right ms-auto"></i>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>