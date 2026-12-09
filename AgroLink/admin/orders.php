<?php
// =====================================================
// Admin: all orders (SRS FR-13, FR-19)
//  - status tabs and a search box (order no, buyer, farmer)
//  - items, payment and delivery of every order
//  - cancel an order before the pickup starts
//    (the stock is restored and the agent is removed)
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['admin']);

$admin_id = current_user_id();

// ---------- Tabs (fixed lists, so the values are safe to use in SQL) ----------
$tabs = [
    'all'       => ['label' => 'All',                  'statuses' => null],
    'new'       => ['label' => 'New',                  'statuses' => ['pending']],
    'progress'  => ['label' => 'At farmer',            'statuses' => ['accepted', 'preparing', 'ready_for_pickup']],
    'shipping'  => ['label' => 'With delivery',        'statuses' => ['picked_up', 'in_transit']],
    'delivered' => ['label' => 'Delivered',            'statuses' => ['delivered']],
    'closed'    => ['label' => 'Rejected / Cancelled', 'statuses' => ['rejected', 'cancelled']],
];

// Orders that the admin may still cancel (nobody has picked them up yet)
$cancel_order_statuses    = ['pending', 'accepted', 'preparing', 'ready_for_pickup'];
$cancel_delivery_statuses = ['unassigned', 'assigned'];

// Read the tab and the search text (from GET, or from POST after an action)
function read_tab($value, array $tabs)
{
    return (is_string($value) && isset($tabs[$value])) ? $value : 'all';
}
function read_search($value)
{
    return is_string($value) ? mb_substr(trim($value), 0, 60) : '';
}

// ---------- Cancel an order (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action'] ?? '';
    $order_id = (int) ($_POST['order_id'] ?? 0);
    $back_tab = read_tab($_POST['tab'] ?? 'all', $tabs);
    $back_q   = read_search($_POST['q'] ?? '');

    if ($action !== 'cancel' || $order_id <= 0) {
        $_SESSION['flash_error'] = 'Invalid request.';
    } else {
        try {
            $conn->begin_transaction();

            // Lock the order and its delivery row
            $stmt = $conn->prepare(
                "SELECT o.order_status, o.buyer_id, o.farmer_id, d.delivery_status, d.logistics_user_id
                 FROM orders o
                 LEFT JOIN deliveries d ON d.order_id = o.order_id
                 WHERE o.order_id = ?
                 FOR UPDATE"
            );
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                throw new RuntimeException('Order not found.');
            }
            $delivery_status = $row['delivery_status'] ?? 'unassigned';
            if (!in_array($row['order_status'], $cancel_order_statuses, true)
                || !in_array($delivery_status, $cancel_delivery_statuses, true)) {
                throw new RuntimeException('This order can no longer be cancelled.');
            }

            // 1. New order status
            $stmt = $conn->prepare("UPDATE orders SET order_status = 'cancelled' WHERE order_id = ?");
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $stmt->close();

            // 2. History row
            $stmt = $conn->prepare("INSERT INTO order_status_history (order_id, status, changed_by) VALUES (?, 'cancelled', ?)");
            $stmt->bind_param('ii', $order_id, $admin_id);
            $stmt->execute();
            $stmt->close();

            // 3. Give the stock back
            $stmt = $conn->prepare(
                'UPDATE products p
                 JOIN order_items oi ON oi.product_id = p.product_id
                 SET p.quantity = p.quantity + oi.quantity
                 WHERE oi.order_id = ?'
            );
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $stmt->close();

            // 4. Remove the delivery agent, so the order leaves the agent's list
            $stmt = $conn->prepare(
                "UPDATE deliveries SET logistics_user_id = NULL, delivery_status = 'unassigned' WHERE order_id = ?"
            );
            $stmt->bind_param('i', $order_id);
            $stmt->execute();
            $stmt->close();

            // Tell the buyer, the farmer and (if one was assigned) the agent
            $cancel_text = 'Order ' . order_number($order_id) . ' was cancelled by the administrator.';
            notify($conn, (int) $row['buyer_id'], $cancel_text, 'buyer/order_details.php?id=' . $order_id);
            notify($conn, (int) $row['farmer_id'], $cancel_text . ' The stock was returned.', 'farmer/orders.php?tab=closed');
            if (!empty($row['logistics_user_id'])) {
                notify($conn, (int) $row['logistics_user_id'], $cancel_text . ' You do not need to pick it up.', 'logistics/dashboard.php');
            }

            $conn->commit();
            $_SESSION['flash_success'] = 'Order ' . order_number($order_id) . ' was cancelled and the stock was restored.';

        } catch (RuntimeException $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = $e->getMessage();
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = 'Something went wrong. Nothing was changed.';
        }
    }

    // Redirect so that refreshing the page does not repeat the action
    $query = ['tab' => $back_tab];
    if ($back_q !== '') {
        $query['q'] = $back_q;
    }
    header('Location: ' . BASE_URL . 'admin/orders.php?' . http_build_query($query));
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$tab = read_tab($_GET['tab'] ?? 'all', $tabs);
$q   = read_search($_GET['q'] ?? '');

// ---------- Count the orders for each tab (all orders, without the search) ----------
$per_status = [];
$res = $conn->query('SELECT order_status, COUNT(*) AS c FROM orders GROUP BY order_status');
while ($row = $res->fetch_assoc()) {
    $per_status[$row['order_status']] = (int) $row['c'];
}

$counts = [];
foreach ($tabs as $key => $def) {
    $counts[$key] = ($def['statuses'] === null)
        ? array_sum($per_status)
        : array_sum(array_intersect_key($per_status, array_flip($def['statuses'])));
}

// ---------- Build the WHERE part ----------
$where  = [];
$types  = '';
$params = [];

if ($tabs[$tab]['statuses'] !== null) {
    $where[] = "o.order_status IN ('" . implode("','", $tabs[$tab]['statuses']) . "')";
}

if ($q !== '') {
    // "#00012", "00012" and "12" all find order 12
    $number = ltrim(ltrim($q, '#'), '0');
    $like   = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';

    $parts = ['b.full_name LIKE ?', 'b.email LIKE ?', 'f.full_name LIKE ?', 'f.business_name LIKE ?'];
    $types .= 'ssss';
    array_push($params, $like, $like, $like, $like);

    if ($number !== '' && ctype_digit($number)) {
        $parts[]  = 'o.order_id = ?';
        $types   .= 'i';
        $params[] = (int) $number;
    }
    $where[] = '(' . implode(' OR ', $parts) . ')';
}

$where_sql = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

// ---------- Load the orders (newest first) ----------
$stmt = $conn->prepare(
    "SELECT o.order_id, o.delivery_fee, o.total_amount, o.order_status, o.created_at,
            o.delivery_address, o.contact_phone,
            b.full_name AS buyer_name, b.email AS buyer_email,
            f.full_name AS farmer_name, f.business_name,
            pay.method, pay.payment_status, pay.transaction_reference,
            d.delivery_status, l.full_name AS agent_name, l.email AS agent_email
     FROM orders o
     JOIN users b           ON b.user_id = o.buyer_id
     JOIN users f           ON f.user_id = o.farmer_id
     LEFT JOIN payments pay ON pay.order_id = o.order_id
     LEFT JOIN deliveries d ON d.order_id = o.order_id
     LEFT JOIN users l      ON l.user_id = d.logistics_user_id
     $where_sql
     ORDER BY o.order_id DESC
     LIMIT 100"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ---------- Load the items of these orders ----------
$items_by_order = [];
if (!empty($orders)) {
    $ids   = array_map(function ($o) { return (int) $o['order_id']; }, $orders);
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

$page_title  = 'Orders';
$active_menu = 'orders';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Orders</h1>
<p class="text-muted-ag small mb-4">All orders on AgroLink. Orders can be cancelled until the pickup starts.</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="ord-tabs">
    <?php foreach ($tabs as $key => $def): ?>
        <?php
            $tab_query = ['tab' => $key];
            if ($q !== '') {
                $tab_query['q'] = $q;
            }
        ?>
        <a class="ord-tab <?php echo ($tab === $key) ? 'active' : ''; ?>"
           href="<?php echo BASE_URL; ?>admin/orders.php?<?php echo htmlspecialchars(http_build_query($tab_query)); ?>">
            <?php echo htmlspecialchars($def['label']); ?><span class="count"><?php echo $counts[$key]; ?></span>
        </a>
    <?php endforeach; ?>
</div>

<!-- Search -->
<form method="get" action="" class="admin-search mb-3">
    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
    <input type="text" name="q" class="form-control form-control-sm" maxlength="60"
           placeholder="Order no, buyer or farmer"
           value="<?php echo htmlspecialchars($q); ?>">
    <button type="submit" class="btn-act">Search</button>
    <?php if ($q !== ''): ?>
        <a class="btn btn-outline-agro btn-sm-agro" href="<?php echo BASE_URL; ?>admin/orders.php?tab=<?php echo $tab; ?>">Clear</a>
    <?php endif; ?>
</form>

<?php if (empty($orders)): ?>
    <div class="empty-box">
        <i class="bi bi-receipt fs-2 d-block mb-2"></i>
        <?php echo ($q !== '') ? 'No orders match your search.' : 'No orders here yet.'; ?>
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Buyer</th>
                    <th>Farmer</th>
                    <th>Items</th>
                    <th>Total</th>
                    <th>Payment</th>
                    <th>Delivery</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($orders as $o): ?>
                <?php
                    $oid        = (int) $o['order_id'];
                    $seller     = !empty($o['business_name']) ? $o['business_name'] : $o['farmer_name'];
                    $d_status   = $o['delivery_status'] ?? 'unassigned';
                    $can_cancel = in_array($o['order_status'], $cancel_order_statuses, true)
                                  && in_array($d_status, $cancel_delivery_statuses, true);
                ?>
                <tr>
                    <td>
                        <div class="order-no"><?php echo order_number($oid); ?></div>
                        <div class="sub"><?php echo htmlspecialchars(order_format_date($o['created_at'])); ?></div>
                    </td>
                    <td>
                        <?php echo htmlspecialchars($o['buyer_name']); ?>
                        <div class="sub"><?php echo htmlspecialchars($o['buyer_email']); ?></div>
                    </td>
                    <td><?php echo htmlspecialchars($seller); ?></td>
                    <td>
                        <?php foreach ($items_by_order[$oid] ?? [] as $line): ?>
                            <div class="sub text-dark">
                                <?php echo htmlspecialchars($line['name']); ?>
                                &times; <?php echo format_number($line['quantity']); ?> <?php echo htmlspecialchars($line['unit']); ?>
                            </div>
                        <?php endforeach; ?>
                    </td>
                    <td>
                        <strong><?php echo money($o['total_amount']); ?></strong>
                        <div class="sub">incl. fee <?php echo money($o['delivery_fee']); ?></div>
                    </td>
                    <td>
                        <?php echo ($o['method'] === 'demo_online') ? 'Demo online' : 'COD'; ?>
                        <div>
                            <span class="status-badge status-<?php echo htmlspecialchars($o['payment_status'] ?? 'pending'); ?>">
                                <?php echo htmlspecialchars(ucfirst($o['payment_status'] ?? 'pending')); ?>
                            </span>
                        </div>
                    </td>
                    <td>
                        <span class="status-badge status-<?php echo htmlspecialchars($d_status); ?>">
                            <?php echo htmlspecialchars(order_status_label($d_status)); ?>
                        </span>
                        <?php if (!empty($o['agent_name'])): ?>
                            <div class="sub" title="<?php echo htmlspecialchars($o['agent_email'] ?? ''); ?>">
                                <?php echo htmlspecialchars($o['agent_name']); ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="status-badge status-<?php echo htmlspecialchars($o['order_status']); ?>">
                            <?php echo htmlspecialchars(order_status_label($o['order_status'])); ?>
                        </span>
                    </td>
                    <td class="text-end">
                        <?php if ($can_cancel): ?>
                            <form method="post" action="" class="m-0"
                                  onsubmit="return confirm('Cancel order <?php echo order_number($oid); ?>? The stock will be returned to the farmer.');">
                                <input type="hidden" name="action" value="cancel">
                                <input type="hidden" name="order_id" value="<?php echo $oid; ?>">
                                <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
                                <input type="hidden" name="q" value="<?php echo htmlspecialchars($q); ?>">
                                <button type="submit" class="btn-act btn-act-danger">Cancel</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint mt-2 mb-0">Showing the newest <?php echo count($orders); ?> order<?php echo (count($orders) === 1) ? '' : 's'; ?> (maximum 100).</p>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>
