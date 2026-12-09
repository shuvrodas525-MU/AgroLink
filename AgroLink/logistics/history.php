<?php
// =====================================================
// Logistics: my delivery history (SRS FR-15)
// All orders this agent has delivered, newest first,
// with an optional search (order number or buyer name).
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['logistics']);

$agent_id = current_user_id();

$q = $_GET['q'] ?? '';
$q = is_string($q) ? mb_substr(trim($q), 0, 60) : '';

// ---------- Totals (all my delivered orders, without the search) ----------
$stmt = $conn->prepare(
    "SELECT COUNT(*) AS c,
            COALESCE(SUM(CASE WHEN pay.method = 'cod' THEN pay.amount END), 0) AS cod_total
     FROM deliveries d
     LEFT JOIN payments pay ON pay.order_id = d.order_id
     WHERE d.logistics_user_id = ? AND d.delivery_status = 'delivered'"
);
$stmt->bind_param('i', $agent_id);
$stmt->execute();
$totals = $stmt->get_result()->fetch_assoc();
$stmt->close();

$delivered_total = (int) $totals['c'];
$cod_collected   = (float) $totals['cod_total'];

// ---------- Build the WHERE part ----------
$where  = ["d.logistics_user_id = ?", "d.delivery_status = 'delivered'"];
$types  = 'i';
$params = [$agent_id];

if ($q !== '') {
    $number = ltrim(ltrim($q, '#'), '0');
    $like   = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';

    $parts = ['b.full_name LIKE ?', 'o.delivery_address LIKE ?'];
    $types .= 'ss';
    array_push($params, $like, $like);

    if ($number !== '' && ctype_digit($number)) {
        $parts[]  = 'o.order_id = ?';
        $types   .= 'i';
        $params[] = (int) $number;
    }
    $where[] = '(' . implode(' OR ', $parts) . ')';
}

// ---------- Load my delivered orders ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.total_amount, o.delivery_address, d.updated_at AS delivered_at,
            f.full_name AS farmer_name, f.business_name,
            b.full_name AS buyer_name,
            pay.method, pay.payment_status,
            (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.order_id) AS item_count
     FROM deliveries d
     JOIN orders o ON o.order_id = d.order_id
     JOIN users f  ON f.user_id  = o.farmer_id
     JOIN users b  ON b.user_id  = o.buyer_id
     LEFT JOIN payments pay ON pay.order_id = o.order_id
     WHERE " . implode(' AND ', $where) . "
     ORDER BY d.updated_at DESC
     LIMIT 100"
);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title  = 'Delivery History';
$active_menu = 'history';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Delivery history</h1>
<p class="text-muted-ag small mb-4">
    <?php echo $delivered_total; ?> order<?php echo ($delivered_total === 1) ? '' : 's'; ?> delivered
    &middot; <?php echo money($cod_collected); ?> cash collected (COD)
</p>

<!-- Search -->
<form method="get" action="" class="admin-search mb-3">
    <input type="text" name="q" class="form-control form-control-sm" maxlength="60"
           placeholder="Order no, buyer or address"
           value="<?php echo htmlspecialchars($q); ?>">
    <button type="submit" class="btn-act">Search</button>
    <?php if ($q !== ''): ?>
        <a class="btn btn-outline-agro btn-sm-agro" href="<?php echo BASE_URL; ?>logistics/history.php">Clear</a>
    <?php endif; ?>
</form>

<?php if (empty($history)): ?>
    <div class="empty-box">
        <i class="bi bi-clock-history fs-2 d-block mb-2"></i>
        <?php echo ($q !== '') ? 'No delivered orders match your search.' : 'You have not delivered any orders yet.'; ?>
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Delivered</th>
                    <th>Pickup from</th>
                    <th>Delivered to</th>
                    <th>Items</th>
                    <th>Total</th>
                    <th>Payment</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($history as $h): ?>
                <?php $seller = !empty($h['business_name']) ? $h['business_name'] : $h['farmer_name']; ?>
                <tr>
                    <td><div class="order-no"><?php echo order_number($h['order_id']); ?></div></td>
                    <td><span class="sub text-dark"><?php echo htmlspecialchars(order_format_date($h['delivered_at'])); ?></span></td>
                    <td><?php echo htmlspecialchars($seller); ?></td>
                    <td>
                        <?php echo htmlspecialchars($h['buyer_name']); ?>
                        <div class="sub"><?php echo htmlspecialchars($h['delivery_address']); ?></div>
                    </td>
                    <td><?php echo (int) $h['item_count']; ?></td>
                    <td><strong><?php echo money($h['total_amount']); ?></strong></td>
                    <td>
                        <?php echo (($h['method'] ?? '') === 'demo_online') ? 'Demo online' : 'COD'; ?>
                        <div>
                            <span class="status-badge status-<?php echo htmlspecialchars($h['payment_status'] ?? 'pending'); ?>">
                                <?php echo htmlspecialchars(ucfirst($h['payment_status'] ?? 'pending')); ?>
                            </span>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint mt-2 mb-0">Showing <?php echo count($history); ?> order<?php echo (count($history) === 1) ? '' : 's'; ?> (maximum 100).</p>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>