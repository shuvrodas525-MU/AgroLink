<?php
// =====================================================
// Farmer: incoming orders and status updates (SRS FR-11)
// Allowed changes (one step at a time):
//   pending  -> accepted | rejected (stock is restored)
//   accepted -> preparing
//   preparing -> ready_for_pickup
// Later steps (picked_up, in_transit, delivered) belong to logistics.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['farmer']);

$farmer_id = current_user_id();

// ---------- Allowed transitions ----------
$transitions = [
    'accept'   => ['from' => 'pending',   'to' => 'accepted',         'msg' => 'Order accepted.'],
    'reject'   => ['from' => 'pending',   'to' => 'rejected',         'msg' => 'Order rejected and the stock was restored.'],
    'preparing'=> ['from' => 'accepted',  'to' => 'preparing',        'msg' => 'Order marked as preparing.'],
    'ready'    => ['from' => 'preparing', 'to' => 'ready_for_pickup', 'msg' => 'Order is ready for pickup.'],
];

// ---------- Status update (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action'] ?? '';
    $order_id = (int) ($_POST['order_id'] ?? 0);
    $back_tab = $_POST['tab'] ?? 'all';

    if (!isset($transitions[$action]) || $order_id <= 0) {
        $_SESSION['flash_error'] = 'Invalid request.';
    } else {
        $rule = $transitions[$action];

        try {
            $conn->begin_transaction();

            // Lock the order row; it must belong to this farmer
            $stmt = $conn->prepare('SELECT order_status, buyer_id FROM orders WHERE order_id = ? AND farmer_id = ? FOR UPDATE');
            $stmt->bind_param('ii', $order_id, $farmer_id);
            $stmt->execute();
            $current = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$current) {
                throw new RuntimeException('Order not found.');
            }
            if ($current['order_status'] !== $rule['from']) {
                throw new RuntimeException('This order was already updated. The page has been refreshed.');
            }

            // New status
            $stmt = $conn->prepare('UPDATE orders SET order_status = ? WHERE order_id = ?');
            $stmt->bind_param('si', $rule['to'], $order_id);
            $stmt->execute();
            $stmt->close();

            // History
            $stmt = $conn->prepare('INSERT INTO order_status_history (order_id, status, changed_by) VALUES (?, ?, ?)');
            $stmt->bind_param('isi', $order_id, $rule['to'], $farmer_id);
            $stmt->execute();
            $stmt->close();

            // A rejected order gives its stock back
            if ($action === 'reject') {
                $stmt = $conn->prepare(
                    'UPDATE products p
                     JOIN order_items oi ON oi.product_id = p.product_id
                     SET p.quantity = p.quantity + oi.quantity
                     WHERE oi.order_id = ?'
                );
                $stmt->bind_param('i', $order_id);
                $stmt->execute();
                $stmt->close();
            }

            // Tell the buyer; when the order is ready, tell the admins too
            notify($conn, (int) $current['buyer_id'],
                'Your order ' . order_number($order_id) . ' is now: ' . order_status_label($rule['to']) . '.',
                'buyer/order_details.php?id=' . $order_id);
            if ($rule['to'] === 'ready_for_pickup') {
                notify_admins($conn, 'Order ' . order_number($order_id) . ' is ready for pickup. Please assign a delivery agent.', 'admin/deliveries.php?tab=needs');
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
    $allowed_tabs = ['all', 'new', 'progress', 'shipped', 'delivered', 'closed'];
    $back_tab = in_array($back_tab, $allowed_tabs, true) ? $back_tab : 'all';
    header('Location: ' . BASE_URL . 'farmer/orders.php?tab=' . $back_tab);
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Tabs (fixed list, so the values are safe to use in SQL) ----------
$tabs = [
    'all'       => ['label' => 'All',                  'statuses' => null],
    'new'       => ['label' => 'New',                  'statuses' => ['pending']],
    'progress'  => ['label' => 'In progress',          'statuses' => ['accepted', 'preparing', 'ready_for_pickup']],
    'shipped'   => ['label' => 'With delivery',        'statuses' => ['picked_up', 'in_transit']],
    'delivered' => ['label' => 'Delivered',            'statuses' => ['delivered']],
    'closed'    => ['label' => 'Rejected / Cancelled', 'statuses' => ['rejected', 'cancelled']],
];

$tab = $_GET['tab'] ?? 'all';
if (!isset($tabs[$tab])) {
    $tab = 'all';
}

// ---------- Count the orders for each tab ----------
$per_status = [];
$stmt = $conn->prepare('SELECT order_status, COUNT(*) AS c FROM orders WHERE farmer_id = ? GROUP BY order_status');
$stmt->bind_param('i', $farmer_id);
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
$sql = "SELECT o.order_id, o.delivery_fee, o.total_amount, o.order_status, o.created_at,
               o.delivery_address, o.contact_phone,
               b.full_name AS buyer_name,
               pay.method, pay.payment_status
        FROM orders o
        JOIN users b ON b.user_id = o.buyer_id
        LEFT JOIN payments pay ON pay.order_id = o.order_id
        WHERE o.farmer_id = ?";

if ($tabs[$tab]['statuses'] !== null) {
    $sql .= " AND o.order_status IN ('" . implode("','", $tabs[$tab]['statuses']) . "')";
}
$sql .= " ORDER BY o.order_id DESC LIMIT 50";

$stmt = $conn->prepare($sql);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ---------- Load the items of these orders ----------
$items_by_order = [];
if (!empty($orders)) {
    $ids   = array_map(function ($o) { return (int) $o['order_id']; }, $orders);
    $marks = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $conn->prepare(
        "SELECT oi.order_id, oi.quantity, oi.unit_price, oi.subtotal, p.name, p.unit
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

$page_title  = 'Orders';
$active_menu = 'orders';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Orders</h1>
<p class="text-muted-ag small mb-4">Accept new orders and move them forward step by step.</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="ord-tabs">
    <?php foreach ($tabs as $key => $def): ?>
        <a class="ord-tab <?php echo ($tab === $key) ? 'active' : ''; ?>"
           href="<?php echo BASE_URL; ?>farmer/orders.php?tab=<?php echo $key; ?>">
            <?php echo htmlspecialchars($def['label']); ?><span class="count"><?php echo $counts[$key]; ?></span>
        </a>
    <?php endforeach; ?>
</div>

<?php if (empty($orders)): ?>
    <div class="empty-box">
        <i class="bi bi-inbox fs-2 d-block mb-2"></i>
        No orders here yet.
    </div>
<?php else: ?>
    <?php foreach ($orders as $o): ?>
        <?php
            $oid       = (int) $o['order_id'];
            $status    = $o['order_status'];
            $your_part = (float) $o['total_amount'] - (float) $o['delivery_fee'];
        ?>
        <div class="order-summary-card">

            <div class="order-summary-top">
                <div>
                    <div class="order-number"><?php echo order_number($oid); ?></div>
                    <div class="order-sub"><?php echo htmlspecialchars(order_format_date($o['created_at'])); ?></div>
                </div>
                <span class="status-badge status-<?php echo htmlspecialchars($status); ?>">
                    <?php echo htmlspecialchars(order_status_label($status)); ?>
                </span>
            </div>

            <div class="order-buyer mb-2">
                <strong class="text-dark"><?php echo htmlspecialchars($o['buyer_name']); ?></strong>
                &middot; <?php echo htmlspecialchars($o['contact_phone']); ?><br>
                <?php echo htmlspecialchars($o['delivery_address']); ?>
            </div>

            <?php foreach ($items_by_order[$oid] ?? [] as $line): ?>
                <div class="order-line">
                    <span>
                        <?php echo htmlspecialchars($line['name']); ?>
                        <span class="text-muted-ag">&times; <?php echo format_number($line['quantity']); ?> <?php echo htmlspecialchars($line['unit']); ?></span>
                    </span>
                    <span><?php echo money($line['subtotal']); ?></span>
                </div>
            <?php endforeach; ?>

            <div class="order-line total">
                <span>Your items total</span>
                <span><?php echo money($your_part); ?></span>
            </div>

            <div class="order-sub mt-2">
                Payment: <?php echo htmlspecialchars(payment_method_label($o['method'] ?? 'cod')); ?>
                &middot; <?php echo htmlspecialchars(ucfirst($o['payment_status'] ?? 'pending')); ?>
                <?php if (($o['method'] ?? '') === 'demo_online'): ?>
                    <span class="demo-tag">Simulated</span>
                <?php endif; ?>
            </div>

            <?php
                // Which button belongs to this status
                $buttons = [];
                if ($status === 'pending') {
                    $buttons[] = ['accept', 'Accept order', false];
                    $buttons[] = ['reject', 'Reject', true];
                } elseif ($status === 'accepted') {
                    $buttons[] = ['preparing', 'Start preparing', false];
                } elseif ($status === 'preparing') {
                    $buttons[] = ['ready', 'Mark ready for pickup', false];
                }
            ?>

            <?php if (!empty($buttons)): ?>
                <div class="order-actions">
                    <?php foreach ($buttons as $b): ?>
                        <form method="post" action="" class="m-0"
                              <?php echo $b[2] ? 'onsubmit="return confirm(\'Reject this order? The stock will be returned.\');"' : ''; ?>>
                            <input type="hidden" name="order_id" value="<?php echo $oid; ?>">
                            <input type="hidden" name="action" value="<?php echo $b[0]; ?>">
                            <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
                            <button type="submit" class="btn-act <?php echo $b[2] ? 'btn-act-danger' : ''; ?>">
                                <?php echo htmlspecialchars($b[1]); ?>
                            </button>
                        </form>
                    <?php endforeach; ?>
                </div>
            <?php elseif ($status === 'ready_for_pickup'): ?>
                <div class="order-actions">
                    <span class="order-sub">Waiting for a delivery agent to pick this order up.</span>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>