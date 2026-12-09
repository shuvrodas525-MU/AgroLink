<?php
// =====================================================
// Buyer: list of my orders (SRS FR-12)
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['buyer']);

$buyer_id = current_user_id();

// ---------- Tabs (fixed list, so the values are safe to use in SQL) ----------
$tabs = [
    'all'       => ['label' => 'All',                  'statuses' => null],
    'active'    => ['label' => 'Active',               'statuses' => ['pending', 'accepted', 'preparing', 'ready_for_pickup', 'picked_up', 'in_transit']],
    'delivered' => ['label' => 'Delivered',            'statuses' => ['delivered']],
    'closed'    => ['label' => 'Rejected / Cancelled', 'statuses' => ['rejected', 'cancelled']],
];

$tab = $_GET['tab'] ?? 'all';
if (!isset($tabs[$tab])) {
    $tab = 'all';
}

// ---------- Count the orders for each tab ----------
$per_status = [];
$stmt = $conn->prepare('SELECT order_status, COUNT(*) AS c FROM orders WHERE buyer_id = ? GROUP BY order_status');
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $per_status[$row['order_status']] = (int) $row['c'];
}
$stmt->close();

$counts = [];
foreach ($tabs as $key => $def) {
    $counts[$key] = ($def['statuses'] === null)
        ? array_sum($per_status)
        : array_sum(array_intersect_key($per_status, array_flip($def['statuses'])));
}

// ---------- Load the orders of the chosen tab ----------
$sql = "SELECT o.order_id, o.total_amount, o.order_status, o.created_at,
               u.full_name, u.business_name,
               (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.order_id) AS item_count,
               pay.method, pay.payment_status
        FROM orders o
        JOIN users u ON u.user_id = o.farmer_id
        LEFT JOIN payments pay ON pay.order_id = o.order_id
        WHERE o.buyer_id = ?";

if ($tabs[$tab]['statuses'] !== null) {
    $sql .= " AND o.order_status IN ('" . implode("','", $tabs[$tab]['statuses']) . "')";
}
$sql .= " ORDER BY o.order_id DESC LIMIT 100";

$stmt = $conn->prepare($sql);
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title = 'My orders';
$active_nav = 'orders';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <p class="eyebrow mb-1">My account</p>
    <h1 class="mb-4">My orders</h1>

    <div class="ord-tabs">
        <?php foreach ($tabs as $key => $def): ?>
            <a class="ord-tab <?php echo ($tab === $key) ? 'active' : ''; ?>"
               href="<?php echo BASE_URL; ?>buyer/orders.php?tab=<?php echo $key; ?>">
                <?php echo htmlspecialchars($def['label']); ?><span class="count"><?php echo $counts[$key]; ?></span>
            </a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($orders)): ?>
        <div class="empty-box">
            <i class="bi bi-bag fs-2 d-block mb-2"></i>
            No orders here yet.
            <div class="mt-3">
                <a href="<?php echo BASE_URL; ?>marketplace.php" class="btn btn-agro">Browse the marketplace</a>
            </div>
        </div>
    <?php else: ?>
        <div class="dash-card p-0 overflow-auto">
            <table class="table table-agro order-table mb-0">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Seller</th>
                        <th>Items</th>
                        <th>Total</th>
                        <th>Payment</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($orders as $o): ?>
                    <?php $seller = !empty($o['business_name']) ? $o['business_name'] : $o['full_name']; ?>
                    <tr>
                        <td>
                            <div class="order-no"><?php echo order_number($o['order_id']); ?></div>
                            <div class="sub"><?php echo htmlspecialchars(order_format_date($o['created_at'])); ?></div>
                        </td>
                        <td><?php echo htmlspecialchars($seller); ?></td>
                        <td><?php echo (int) $o['item_count']; ?></td>
                        <td><strong><?php echo money($o['total_amount']); ?></strong></td>
                        <td>
                            <?php echo ($o['method'] === 'demo_online') ? 'Demo online' : 'COD'; ?>
                            <div class="sub"><?php echo htmlspecialchars(ucfirst($o['payment_status'] ?? 'pending')); ?></div>
                        </td>
                        <td>
                            <span class="status-badge status-<?php echo htmlspecialchars($o['order_status']); ?>">
                                <?php echo htmlspecialchars(order_status_label($o['order_status'])); ?>
                            </span>
                        </td>
                        <td class="text-end">
                            <a class="btn-sm-agro" href="<?php echo BASE_URL; ?>buyer/order_details.php?id=<?php echo (int) $o['order_id']; ?>">View</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>