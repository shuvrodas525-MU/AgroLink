<?php
// =====================================================
// Order confirmation page (shown after checkout)
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_role(['buyer']);

$buyer_id  = current_user_id();
$order_ids = array_map('intval', $_SESSION['last_orders'] ?? []);

// Nothing to show (for example the page was opened directly)
if (empty($order_ids)) {
    header('Location: ' . BASE_URL . 'marketplace.php');
    exit;
}

// Load these orders (only the ones that belong to this buyer)
$marks = implode(',', array_fill(0, count($order_ids), '?'));
$types = 'i' . str_repeat('i', count($order_ids));
$params = array_merge([$buyer_id], $order_ids);

$stmt = $conn->prepare(
    "SELECT o.order_id, o.delivery_fee, o.total_amount, o.order_status, o.created_at,
            u.full_name AS farmer_name, u.business_name,
            pay.method, pay.payment_status, pay.transaction_reference
     FROM orders o
     JOIN users u    ON u.user_id   = o.farmer_id
     LEFT JOIN payments pay ON pay.order_id = o.order_id
     WHERE o.buyer_id = ? AND o.order_id IN ($marks)
     ORDER BY o.order_id"
);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

if (empty($orders)) {
    header('Location: ' . BASE_URL . 'marketplace.php');
    exit;
}

// Load the items of these orders
$items_by_order = [];
$item_stmt = $conn->prepare(
    "SELECT oi.order_id, oi.quantity, oi.unit_price, oi.subtotal, p.name, p.unit
     FROM order_items oi
     JOIN products p ON p.product_id = oi.product_id
     WHERE oi.order_id IN ($marks)
     ORDER BY oi.order_item_id"
);
$item_stmt->bind_param(str_repeat('i', count($order_ids)), ...$order_ids);
$item_stmt->execute();
$item_result = $item_stmt->get_result();
while ($row = $item_result->fetch_assoc()) {
    $items_by_order[(int) $row['order_id']][] = $row;
}
$item_stmt->close();

$orders_ready = file_exists(__DIR__ . '/orders.php');

$page_title = 'Order placed';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container py-5" style="max-width: 760px;">

    <div class="success-head">
        <div class="success-icon"><i class="bi bi-check-lg"></i></div>
        <h1 class="mb-2">Order placed</h1>
        <p class="text-muted-ag mb-0">
            Thank you! <?php echo count($orders) === 1 ? 'Your order has' : 'Your ' . count($orders) . ' orders have'; ?>
            been sent to the farmer<?php echo count($orders) === 1 ? '' : 's'; ?>.
        </p>
    </div>

    <?php foreach ($orders as $order): ?>
        <?php
            $oid       = (int) $order['order_id'];
            $seller    = !empty($order['business_name']) ? $order['business_name'] : $order['farmer_name'];
            $is_demo   = ($order['method'] === 'demo_online');
            $items_sum = (float) $order['total_amount'] - (float) $order['delivery_fee'];
        ?>
        <div class="order-summary-card">
            <div class="order-summary-top">
                <div>
                    <div class="order-number">Order #<?php echo str_pad((string) $oid, 5, '0', STR_PAD_LEFT); ?></div>
                    <div class="order-sub">Sold by <?php echo htmlspecialchars($seller); ?></div>
                </div>
                <span class="status-badge status-<?php echo htmlspecialchars($order['order_status']); ?>">
                    <?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $order['order_status']))); ?>
                </span>
            </div>

            <?php foreach ($items_by_order[$oid] ?? [] as $line): ?>
                <div class="order-line">
                    <span>
                        <?php echo htmlspecialchars($line['name']); ?>
                        <span class="text-muted-ag">
                            &times; <?php echo format_number($line['quantity']); ?> <?php echo htmlspecialchars($line['unit']); ?>
                        </span>
                    </span>
                    <span><?php echo money($line['subtotal']); ?></span>
                </div>
            <?php endforeach; ?>

            <div class="order-line">
                <span class="text-muted-ag">Items</span>
                <span><?php echo money($items_sum); ?></span>
            </div>
            <div class="order-line">
                <span class="text-muted-ag">Delivery fee</span>
                <span><?php echo money($order['delivery_fee']); ?></span>
            </div>
            <div class="order-line total">
                <span>Total</span>
                <span><?php echo money($order['total_amount']); ?></span>
            </div>

            <div class="order-sub mt-2">
                Payment:
                <?php echo $is_demo ? 'Demo Online Payment' : 'Cash on Delivery'; ?>
                &middot; <?php echo htmlspecialchars(ucfirst($order['payment_status'] ?? 'pending')); ?>
                <?php if ($is_demo): ?>
                    <span class="demo-tag">Simulated &ndash; no real money</span>
                    <?php if (!empty($order['transaction_reference'])): ?>
                        <br>Reference: <?php echo htmlspecialchars($order['transaction_reference']); ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="d-flex flex-wrap gap-2 justify-content-center mt-4">
        <a href="<?php echo BASE_URL; ?>marketplace.php" class="btn btn-outline-agro">Continue shopping</a>
        <?php if ($orders_ready): ?>
            <a href="<?php echo BASE_URL; ?>buyer/orders.php" class="btn btn-agro">View my orders</a>
        <?php else: ?>
            <span class="btn btn-agro disabled">View my orders (next step)</span>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>