<?php
// =====================================================
// Farmer: earnings summary
// Sales      = value of the farmer's products in orders (order_items.subtotal)
// Commission = AgroLink's share of each order (orders.commission_amount, 5%)
// Earnings   = sales - commission. The delivery fee is not included.
// Payouts    = money AgroLink has sent to the farmer (farmer_payouts, Step 50)
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['farmer']);

$farmer_id = current_user_id();
$rate_text = round(COMMISSION_RATE * 100) . '%';

// ---------- Sales for each order status ----------
$sum_by_status   = [];
$count_by_status = [];

$stmt = $conn->prepare(
    "SELECT o.order_status, SUM(oi.subtotal) AS total, COUNT(DISTINCT o.order_id) AS orders_count
     FROM orders o
     JOIN order_items oi ON oi.order_id = o.order_id
     WHERE o.farmer_id = ?
     GROUP BY o.order_status"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $sum_by_status[$row['order_status']]   = (float) $row['total'];
    $count_by_status[$row['order_status']] = (int) $row['orders_count'];
}
$stmt->close();

// ---------- Commission for each order status (one value per order) ----------
$commission_by_status = [];

$stmt = $conn->prepare(
    'SELECT order_status, SUM(commission_amount) AS c
     FROM orders
     WHERE farmer_id = ?
     GROUP BY order_status'
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $commission_by_status[$row['order_status']] = (float) $row['c'];
}
$stmt->close();

$in_progress_statuses = ['accepted', 'preparing', 'ready_for_pickup', 'picked_up', 'in_transit'];

$delivered_sales      = $sum_by_status['delivered'] ?? 0;
$delivered_commission = $commission_by_status['delivered'] ?? 0;
$delivered_earnings   = $delivered_sales - $delivered_commission;
$delivered_count      = $count_by_status['delivered'] ?? 0;

$pending_total = ($sum_by_status['pending'] ?? 0) - ($commission_by_status['pending'] ?? 0);
$pending_count = $count_by_status['pending'] ?? 0;

$progress_total = 0;
$progress_count = 0;
foreach ($in_progress_statuses as $status) {
    $progress_total += ($sum_by_status[$status] ?? 0) - ($commission_by_status[$status] ?? 0);
    $progress_count += $count_by_status[$status] ?? 0;
}

// ---------- Payouts: paid to the farmer and still waiting ----------
$stmt = $conn->prepare('SELECT COALESCE(SUM(amount), 0) AS total, COUNT(*) AS c FROM farmer_payouts WHERE farmer_id = ?');
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$paid = $stmt->get_result()->fetch_assoc();
$stmt->close();
$paid_total = (float) $paid['total'];
$paid_count = (int) $paid['c'];

$stmt = $conn->prepare(
    "SELECT COUNT(*) AS c,
            COALESCE(SUM(t.items_total), 0) - COALESCE(SUM(o.commission_amount), 0) AS due
     FROM orders o
     JOIN (SELECT order_id, SUM(subtotal) AS items_total
           FROM order_items GROUP BY order_id) t ON t.order_id = o.order_id
     WHERE o.farmer_id = ? AND o.order_status = 'delivered' AND o.payout_id IS NULL"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$waiting = $stmt->get_result()->fetch_assoc();
$stmt->close();
$waiting_total = round((float) $waiting['due'], 2);
$waiting_count = (int) $waiting['c'];

// ---------- Delivered orders ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.created_at, o.commission_amount, o.payout_id, b.full_name AS buyer_name,
            SUM(oi.subtotal) AS items_total, pay.method, pay.payment_status
     FROM orders o
     JOIN users b        ON b.user_id = o.buyer_id
     JOIN order_items oi ON oi.order_id = o.order_id
     LEFT JOIN payments pay ON pay.order_id = o.order_id
     WHERE o.farmer_id = ? AND o.order_status = 'delivered'
     GROUP BY o.order_id, o.created_at, o.commission_amount, o.payout_id, b.full_name, pay.method, pay.payment_status
     ORDER BY o.order_id DESC
     LIMIT 50"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$delivered = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title  = 'Earnings';
$active_menu = 'earnings';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Earnings</h1>
<p class="text-muted-ag small mb-4">
    Your earnings are the value of your products minus AgroLink's <?php echo $rate_text; ?> commission.
    Delivery fees are not included.
</p>

<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">Your earnings (delivered)</div>
        <div class="earn-value"><?php echo money($delivered_earnings); ?></div>
        <div class="earn-sub">
            <?php echo money($delivered_sales); ?> sales &minus; <?php echo money($delivered_commission); ?> commission
        </div>
    </div>
    <div class="earn-card">
        <div class="earn-label">In progress</div>
        <div class="earn-value"><?php echo money($progress_total); ?></div>
        <div class="earn-sub"><?php echo $progress_count; ?> order<?php echo ($progress_count === 1) ? '' : 's'; ?> &middot; after commission</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Awaiting your approval</div>
        <div class="earn-value"><?php echo money($pending_total); ?></div>
        <div class="earn-sub"><?php echo $pending_count; ?> order<?php echo ($pending_count === 1) ? '' : 's'; ?> &middot; after commission</div>
    </div>
</div>

<!-- ========== Payouts from AgroLink ========== -->
<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">Paid to you</div>
        <div class="earn-value"><?php echo money($paid_total); ?></div>
        <div class="earn-sub"><?php echo $paid_count; ?> payout<?php echo ($paid_count === 1) ? '' : 's'; ?> from AgroLink</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Waiting for payout</div>
        <div class="earn-value"><?php echo money($waiting_total); ?></div>
        <div class="earn-sub"><?php echo $waiting_count; ?> delivered order<?php echo ($waiting_count === 1) ? '' : 's'; ?> &middot; AgroLink will send this</div>
    </div>
</div>

<h2 class="h5 mb-3">Delivered orders</h2>

<?php if (empty($delivered)): ?>
    <div class="empty-box">
        <i class="bi bi-cash-coin fs-2 d-block mb-2"></i>
        No delivered orders yet. Your earnings appear here after an order is delivered.
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table mb-0">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Buyer</th>
                    <th>Payment</th>
                    <th class="text-end">Sales</th>
                    <th class="text-end">Commission (<?php echo $rate_text; ?>)</th>
                    <th class="text-end">You receive</th>
                    <th>Payout</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($delivered as $d): ?>
                <?php $net = (float) $d['items_total'] - (float) $d['commission_amount']; ?>
                <tr>
                    <td>
                        <div class="order-no"><?php echo order_number($d['order_id']); ?></div>
                        <div class="sub"><?php echo htmlspecialchars(order_format_date($d['created_at'])); ?></div>
                    </td>
                    <td><?php echo htmlspecialchars($d['buyer_name']); ?></td>
                    <td>
                        <?php echo htmlspecialchars(payment_method_label($d['method'] ?? 'cod')); ?>
                        <div class="sub"><?php echo htmlspecialchars(ucfirst($d['payment_status'] ?? 'pending')); ?></div>
                    </td>
                    <td class="text-end"><?php echo money($d['items_total']); ?></td>
                    <td class="text-end text-danger">&minus;<?php echo money($d['commission_amount']); ?></td>
                    <td class="text-end"><strong><?php echo money($net); ?></strong></td>
                    <td>
                        <?php if (!empty($d['payout_id'])): ?>
                            <span class="status-badge status-paid">Paid</span>
                            <div class="sub">P-<?php echo str_pad((string) (int) $d['payout_id'], 5, '0', STR_PAD_LEFT); ?></div>
                        <?php else: ?>
                            <span class="status-badge status-pending">Waiting</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>