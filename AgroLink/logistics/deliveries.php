<?php
// =====================================================
// Logistics: my assigned deliveries and status updates
// Allowed changes (one step at a time):
//   assigned   -> picked_up
//   picked_up  -> in_transit
//   in_transit -> delivered   (a COD payment becomes "paid")
// The order status and the delivery status change together.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['logistics']);

$agent_id = current_user_id();

// ---------- Allowed transitions ----------
$transitions = [
    'pickup'  => ['d_from' => 'assigned',   'o_from' => 'ready_for_pickup', 'to' => 'picked_up',  'msg' => 'Marked as picked up.'],
    'transit' => ['d_from' => 'picked_up',  'o_from' => 'picked_up',        'to' => 'in_transit', 'msg' => 'Delivery started.'],
    'deliver' => ['d_from' => 'in_transit', 'o_from' => 'in_transit',       'to' => 'delivered',  'msg' => 'Order delivered. Well done!'],
];

// ---------- Status update (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action'] ?? '';
    $order_id = (int) ($_POST['order_id'] ?? 0);

    if (!isset($transitions[$action]) || $order_id <= 0) {
        $_SESSION['flash_error'] = 'Invalid request.';
    } else {
        $rule = $transitions[$action];

        try {
            $conn->begin_transaction();

            // Lock the order and delivery; the delivery must be assigned to this agent
            $stmt = $conn->prepare(
                "SELECT o.order_status, o.buyer_id, o.farmer_id, d.delivery_status
                 FROM orders o
                 JOIN deliveries d ON d.order_id = o.order_id
                 WHERE o.order_id = ? AND d.logistics_user_id = ?
                 FOR UPDATE"
            );
            $stmt->bind_param('ii', $order_id, $agent_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                throw new RuntimeException('Delivery not found.');
            }
            if ($row['delivery_status'] !== $rule['d_from'] || $row['order_status'] !== $rule['o_from']) {
                throw new RuntimeException('This delivery was already updated. The page has been refreshed.');
            }

            // Delivery status
            $stmt = $conn->prepare('UPDATE deliveries SET delivery_status = ? WHERE order_id = ?');
            $stmt->bind_param('si', $rule['to'], $order_id);
            $stmt->execute();
            $stmt->close();

            // Order status
            $stmt = $conn->prepare('UPDATE orders SET order_status = ? WHERE order_id = ?');
            $stmt->bind_param('si', $rule['to'], $order_id);
            $stmt->execute();
            $stmt->close();

            // History
            $stmt = $conn->prepare('INSERT INTO order_status_history (order_id, status, changed_by) VALUES (?, ?, ?)');
            $stmt->bind_param('isi', $order_id, $rule['to'], $agent_id);
            $stmt->execute();
            $stmt->close();

            // Cash on Delivery: the cash is collected when the order is delivered
            if ($action === 'deliver') {
                $stmt = $conn->prepare(
                    "UPDATE payments SET payment_status = 'paid'
                     WHERE order_id = ? AND method = 'cod' AND payment_status = 'pending'"
                );
                $stmt->bind_param('i', $order_id);
                $stmt->execute();
                $stmt->close();
            }

            // Tell the buyer; when the order is delivered, tell the farmer too
            notify($conn, (int) $row['buyer_id'],
                'Your order ' . order_number($order_id) . ' is now: ' . order_status_label($rule['to']) . '.',
                'buyer/order_details.php?id=' . $order_id);
            if ($action === 'deliver') {
                notify($conn, (int) $row['farmer_id'], 'Order ' . order_number($order_id) . ' was delivered to the buyer.', 'farmer/orders.php?tab=delivered');
            }

            $conn->commit();
            $_SESSION['flash_success'] = $rule['msg'];

        } catch (RuntimeException $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = $e->getMessage();
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = 'Something went wrong. Nothing was changed.';
        }
    }

    // Redirect so that refreshing the page does not repeat the action
    header('Location: ' . BASE_URL . 'logistics/deliveries.php');
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- My active deliveries ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.total_amount, o.order_status, o.delivery_address, o.contact_phone, o.created_at,
            f.full_name AS farmer_name, f.business_name, f.address AS farmer_address, f.phone AS farmer_phone,
            b.full_name AS buyer_name,
            d.delivery_status,
            pay.method, pay.payment_status
     FROM orders o
     JOIN deliveries d ON d.order_id = o.order_id
     JOIN users f      ON f.user_id = o.farmer_id
     JOIN users b      ON b.user_id = o.buyer_id
     LEFT JOIN payments pay ON pay.order_id = o.order_id
     WHERE d.logistics_user_id = ?
       AND d.delivery_status IN ('assigned', 'picked_up', 'in_transit')
     ORDER BY o.order_id"
);
$stmt->bind_param('i', $agent_id);
$stmt->execute();
$deliveries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Count by status for the summary line
$by_status = ['assigned' => 0, 'picked_up' => 0, 'in_transit' => 0];
foreach ($deliveries as $d) {
    $by_status[$d['delivery_status']]++;
}

// ---------- Items of these orders ----------
$items_by_order = [];
if (!empty($deliveries)) {
    $ids   = array_map(function ($d) { return (int) $d['order_id']; }, $deliveries);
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

$page_title  = 'Deliveries';
$active_menu = 'deliveries';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">My deliveries</h1>
<p class="text-muted-ag small mb-4">
    <?php echo $by_status['assigned']; ?> to pick up &middot;
    <?php echo $by_status['picked_up']; ?> picked up &middot;
    <?php echo $by_status['in_transit']; ?> on the way
</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<?php if (empty($deliveries)): ?>
    <div class="empty-box">
        <i class="bi bi-truck fs-2 d-block mb-2"></i>
        No deliveries assigned to you right now.
    </div>
<?php else: ?>
    <?php foreach ($deliveries as $d): ?>
        <?php
            $oid       = (int) $d['order_id'];
            $dstatus   = $d['delivery_status'];
            $seller    = !empty($d['business_name']) ? $d['business_name'] : $d['farmer_name'];
            $cash_due  = (($d['method'] ?? 'cod') === 'cod' && ($d['payment_status'] ?? 'pending') === 'pending');

            // Which button belongs to this status
            $button = null;
            if ($dstatus === 'assigned')       { $button = ['pickup',  'Mark picked up', false]; }
            elseif ($dstatus === 'picked_up')  { $button = ['transit', 'Start delivery', false]; }
            elseif ($dstatus === 'in_transit') { $button = ['deliver', 'Mark delivered', true]; }
        ?>
        <div class="order-summary-card">

            <div class="order-summary-top">
                <div>
                    <div class="order-number"><?php echo order_number($oid); ?></div>
                    <div class="order-sub"><?php echo htmlspecialchars(order_format_date($d['created_at'])); ?></div>
                </div>
                <span class="status-badge status-<?php echo htmlspecialchars($dstatus); ?>">
                    <?php echo htmlspecialchars(order_status_label($dstatus)); ?>
                </span>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <div class="route-label">Pickup from</div>
                    <div class="fw-semibold"><?php echo htmlspecialchars($seller); ?></div>
                    <div class="order-buyer">
                        <?php echo htmlspecialchars($d['farmer_address'] ?? ''); ?>
                        <?php if (!empty($d['farmer_phone'])): ?><br><?php echo htmlspecialchars($d['farmer_phone']); ?><?php endif; ?>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="route-label">Deliver to</div>
                    <div class="fw-semibold"><?php echo htmlspecialchars($d['buyer_name']); ?></div>
                    <div class="order-buyer">
                        <?php echo htmlspecialchars($d['delivery_address']); ?><br>
                        <?php echo htmlspecialchars($d['contact_phone']); ?>
                    </div>
                </div>
            </div>

            <?php foreach ($items_by_order[$oid] ?? [] as $line): ?>
                <div class="order-line">
                    <span><?php echo htmlspecialchars($line['name']); ?></span>
                    <span class="text-muted-ag"><?php echo format_number($line['quantity']); ?> <?php echo htmlspecialchars($line['unit']); ?></span>
                </div>
            <?php endforeach; ?>

            <div class="order-actions">
                <?php if ($cash_due): ?>
                    <span class="cash-note">Cash to collect: <?php echo money($d['total_amount']); ?></span>
                <?php else: ?>
                    <span class="paid-note">Already paid<?php echo (($d['method'] ?? '') === 'demo_online') ? ' (demo)' : ''; ?></span>
                <?php endif; ?>

                <?php if ($button): ?>
                    <form method="post" action="" class="m-0 ms-auto"
                          <?php echo $button[2] ? 'onsubmit="return confirm(\'Mark this order as delivered?\');"' : ''; ?>>
                        <input type="hidden" name="order_id" value="<?php echo $oid; ?>">
                        <input type="hidden" name="action" value="<?php echo $button[0]; ?>">
                        <button type="submit" class="btn-act"><?php echo htmlspecialchars($button[1]); ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>