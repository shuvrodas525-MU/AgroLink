<?php
// =====================================================
// Logistics dashboard (SRS FR-15; proposal "Role-Based Dashboards")
//  - counts: to pick up, picked up, on the way, delivered
//  - cash to collect for open COD deliveries
//  - my open tasks and my latest delivered orders
// Status changes stay on logistics/deliveries.php.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['logistics']);

$agent_id = current_user_id();

// ---------- Counts by delivery status ----------
$counts = ['assigned' => 0, 'picked_up' => 0, 'in_transit' => 0, 'delivered' => 0];
$stmt = $conn->prepare('SELECT delivery_status, COUNT(*) AS c FROM deliveries WHERE logistics_user_id = ? GROUP BY delivery_status');
$stmt->bind_param('i', $agent_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    if (isset($counts[$row['delivery_status']])) {
        $counts[$row['delivery_status']] = (int) $row['c'];
    }
}
$stmt->close();

// Delivered this month (a delivered row is never changed again, so updated_at is the delivery time)
$month_start = date('Y-m-01 00:00:00');
$stmt = $conn->prepare(
    "SELECT COUNT(*) AS c FROM deliveries
     WHERE logistics_user_id = ? AND delivery_status = 'delivered' AND updated_at >= ?"
);
$stmt->bind_param('is', $agent_id, $month_start);
$stmt->execute();
$delivered_month = (int) $stmt->get_result()->fetch_assoc()['c'];
$stmt->close();

// Cash to collect on my open COD deliveries
$stmt = $conn->prepare(
    "SELECT COALESCE(SUM(pay.amount), 0) AS s, COUNT(*) AS c
     FROM deliveries d
     JOIN payments pay ON pay.order_id = d.order_id
     WHERE d.logistics_user_id = ?
       AND d.delivery_status IN ('assigned', 'picked_up', 'in_transit')
       AND pay.method = 'cod' AND pay.payment_status = 'pending'"
);
$stmt->bind_param('i', $agent_id);
$stmt->execute();
$cash = $stmt->get_result()->fetch_assoc();
$stmt->close();
$cash_total = (float) $cash['s'];
$cash_count = (int) $cash['c'];

// ---------- My open tasks ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.delivery_address, d.delivery_status,
            f.full_name AS farmer_name, f.business_name, f.address AS farmer_address,
            b.full_name AS buyer_name
     FROM deliveries d
     JOIN orders o ON o.order_id = d.order_id
     JOIN users f  ON f.user_id  = o.farmer_id
     JOIN users b  ON b.user_id  = o.buyer_id
     WHERE d.logistics_user_id = ? AND d.delivery_status IN ('assigned', 'picked_up', 'in_transit')
     ORDER BY FIELD(d.delivery_status, 'in_transit', 'picked_up', 'assigned'), o.order_id
     LIMIT 10"
);
$stmt->bind_param('i', $agent_id);
$stmt->execute();
$tasks = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ---------- My latest delivered orders ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.total_amount, d.updated_at AS delivered_at, b.full_name AS buyer_name
     FROM deliveries d
     JOIN orders o ON o.order_id = d.order_id
     JOIN users b  ON b.user_id  = o.buyer_id
     WHERE d.logistics_user_id = ? AND d.delivery_status = 'delivered'
     ORDER BY d.updated_at DESC
     LIMIT 5"
);
$stmt->bind_param('i', $agent_id);
$stmt->execute();
$recent = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// What the agent should do next for each status
$next_step = [
    'assigned'   => 'Pick up from the farmer',
    'picked_up'  => 'Start the delivery',
    'in_transit' => 'Deliver to the buyer',
];

$history_ready = file_exists(__DIR__ . '/history.php');

$page_title  = 'Logistics Dashboard';
$active_menu = 'dashboard';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="dash-heading">
    <p class="eyebrow mb-1">Logistics dashboard</p>
    <h1>Welcome, <?php echo htmlspecialchars($_SESSION['full_name'] ?? 'Agent'); ?></h1>
    <p><?php echo htmlspecialchars(date('l, d F Y')); ?></p>
</div>

<!-- ========== Counts ========== -->
<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">To pick up</div>
        <div class="earn-value"><?php echo $counts['assigned']; ?></div>
        <div class="earn-sub">assigned to you</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">On the way</div>
        <div class="earn-value"><?php echo $counts['picked_up'] + $counts['in_transit']; ?></div>
        <div class="earn-sub"><?php echo $counts['picked_up']; ?> picked up &middot; <?php echo $counts['in_transit']; ?> in transit</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Delivered</div>
        <div class="earn-value"><?php echo $counts['delivered']; ?></div>
        <div class="earn-sub"><?php echo $delivered_month; ?> this month</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Cash to collect</div>
        <div class="earn-value"><?php echo money($cash_total); ?></div>
        <div class="earn-sub"><?php echo $cash_count; ?> COD order<?php echo ($cash_count === 1) ? '' : 's'; ?></div>
    </div>
</div>

<div class="row g-4">

    <!-- ========== Open tasks ========== -->
    <div class="col-lg-7">
        <div class="dash-card h-100">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="dash-card-title mb-0">My open tasks</div>
                <a class="small text-decoration-none" href="<?php echo BASE_URL; ?>logistics/deliveries.php">Update status &rarr;</a>
            </div>

            <?php if (empty($tasks)): ?>
                <p class="text-muted-ag small mb-0">No open deliveries. New tasks appear here when the admin assigns an order to you.</p>
            <?php else: ?>
                <?php foreach ($tasks as $t): ?>
                    <?php $seller = !empty($t['business_name']) ? $t['business_name'] : $t['farmer_name']; ?>
                    <a class="attention-row has-items" href="<?php echo BASE_URL; ?>logistics/deliveries.php">
                        <i class="bi bi-truck"></i>
                        <span class="attention-text">
                            <strong><?php echo order_number($t['order_id']); ?></strong> &middot;
                            <?php echo htmlspecialchars($next_step[$t['delivery_status']] ?? ''); ?>
                            <span class="d-block small text-muted-ag">
                                <?php echo htmlspecialchars($seller); ?> &rarr; <?php echo htmlspecialchars($t['buyer_name']); ?>,
                                <?php echo htmlspecialchars($t['delivery_address']); ?>
                            </span>
                        </span>
                        <span class="status-badge status-<?php echo htmlspecialchars($t['delivery_status']); ?> ms-auto">
                            <?php echo htmlspecialchars(order_status_label($t['delivery_status'])); ?>
                        </span>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ========== Recently delivered ========== -->
    <div class="col-lg-5">
        <div class="dash-card h-100">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div class="dash-card-title mb-0">Recently delivered</div>
                <?php if ($history_ready): ?>
                    <a class="small text-decoration-none" href="<?php echo BASE_URL; ?>logistics/history.php">History &rarr;</a>
                <?php endif; ?>
            </div>

            <?php if (empty($recent)): ?>
                <p class="text-muted-ag small mb-0">No delivered orders yet.</p>
            <?php else: ?>
                <?php foreach ($recent as $r): ?>
                    <div class="detail-line">
                        <span>
                            <strong><?php echo order_number($r['order_id']); ?></strong>
                            <span class="d-block small text-muted-ag">
                                <?php echo htmlspecialchars($r['buyer_name']); ?> &middot;
                                <?php echo htmlspecialchars(order_format_date($r['delivered_at'])); ?>
                            </span>
                        </span>
                        <span><?php echo money($r['total_amount']); ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>