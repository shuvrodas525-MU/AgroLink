<?php
// =====================================================
// Admin: assign a delivery agent to orders that are
// ready for pickup (delivery assignment)
//   unassigned / assigned -> assigned (agent can be changed
//   until the pickup starts)
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_once __DIR__ . '/../includes/notify.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['admin']);

// ---------- Assign an agent (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action'] ?? '';
    $order_id = (int) ($_POST['order_id'] ?? 0);
    $agent_id = (int) ($_POST['agent_id'] ?? 0);
    $back_tab = $_POST['tab'] ?? 'needs';

    if ($action !== 'assign' || $order_id <= 0 || $agent_id <= 0) {
        $_SESSION['flash_error'] = 'Please choose a delivery agent.';
    } else {
        try {
            $conn->begin_transaction();

            // Lock the order and its delivery row
            $stmt = $conn->prepare(
                "SELECT o.order_status, o.buyer_id, d.delivery_status
                 FROM orders o
                 JOIN deliveries d ON d.order_id = o.order_id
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
            if ($row['order_status'] !== 'ready_for_pickup') {
                throw new RuntimeException('Only orders that are ready for pickup can be assigned.');
            }
            if (!in_array($row['delivery_status'], ['unassigned', 'assigned'], true)) {
                throw new RuntimeException('This delivery has already started and cannot be reassigned.');
            }

            // The agent must exist and have the logistics role
            $stmt = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? AND role = 'logistics' AND status = 'active'");
            $stmt->bind_param('i', $agent_id);
            $stmt->execute();
            $agent = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$agent) {
                throw new RuntimeException('Please choose a valid delivery agent.');
            }

            $stmt = $conn->prepare("UPDATE deliveries SET logistics_user_id = ?, delivery_status = 'assigned' WHERE order_id = ?");
            $stmt->bind_param('ii', $agent_id, $order_id);
            $stmt->execute();
            $stmt->close();

            // Tell the agent and the buyer
            notify($conn, $agent_id, 'New delivery task: order ' . order_number($order_id) . '. Please pick it up from the farmer.', 'logistics/deliveries.php');
            notify($conn, (int) $row['buyer_id'], 'A delivery agent was assigned to your order ' . order_number($order_id) . '.', 'buyer/order_details.php?id=' . $order_id);

            $conn->commit();
            $_SESSION['flash_success'] = 'Delivery agent assigned.';

        } catch (RuntimeException $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = $e->getMessage();
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = 'Something went wrong. Nothing was changed.';
        }
    }

    // Redirect so that refreshing the page does not repeat the action
    $allowed_tabs = ['needs', 'assigned', 'active', 'delivered', 'all'];
    $back_tab = in_array($back_tab, $allowed_tabs, true) ? $back_tab : 'needs';
    header('Location: ' . BASE_URL . 'admin/deliveries.php?tab=' . $back_tab);
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Tabs (fixed conditions, no user input is used in SQL) ----------
$tabs = [
    'needs'     => ['label' => 'Needs agent', 'where' => "o.order_status = 'ready_for_pickup' AND d.delivery_status = 'unassigned'"],
    'assigned'  => ['label' => 'Assigned',    'where' => "d.delivery_status = 'assigned'"],
    'active'    => ['label' => 'On the way',  'where' => "d.delivery_status IN ('picked_up', 'in_transit')"],
    'delivered' => ['label' => 'Delivered',   'where' => "d.delivery_status = 'delivered'"],
    'all'       => ['label' => 'All',         'where' => '1 = 1'],
];

$tab = $_GET['tab'] ?? 'needs';
if (!isset($tabs[$tab])) {
    $tab = 'needs';
}

// ---------- Count for each tab ----------
$counts = [];
foreach ($tabs as $key => $def) {
    $res = $conn->query(
        "SELECT COUNT(*) AS c
         FROM orders o
         JOIN deliveries d ON d.order_id = o.order_id
         WHERE " . $def['where']
    );
    $counts[$key] = (int) $res->fetch_assoc()['c'];
}

// ---------- Deliveries of the chosen tab ----------
$res = $conn->query(
    "SELECT o.order_id, o.total_amount, o.order_status, o.delivery_address, o.contact_phone, o.created_at,
            f.full_name AS farmer_name, f.business_name, f.address AS farmer_address,
            b.full_name AS buyer_name,
            d.delivery_status, d.logistics_user_id,
            l.full_name AS agent_name
     FROM orders o
     JOIN users f      ON f.user_id = o.farmer_id
     JOIN users b      ON b.user_id = o.buyer_id
     JOIN deliveries d ON d.order_id = o.order_id
     LEFT JOIN users l ON l.user_id = d.logistics_user_id
     WHERE " . $tabs[$tab]['where'] . "
     ORDER BY o.order_id DESC
     LIMIT 100"
);
$deliveries = $res->fetch_all(MYSQLI_ASSOC);

// ---------- Available delivery agents ----------
$res = $conn->query("SELECT user_id, full_name, business_name, email FROM users WHERE role = 'logistics' AND status = 'active' ORDER BY full_name");
$agents = $res->fetch_all(MYSQLI_ASSOC);

$page_title  = 'Deliveries';
$active_menu = 'deliveries';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Deliveries</h1>
<p class="text-muted-ag small mb-4">Assign a delivery agent to orders that are ready for pickup.</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="ord-tabs">
    <?php foreach ($tabs as $key => $def): ?>
        <a class="ord-tab <?php echo ($tab === $key) ? 'active' : ''; ?>"
           href="<?php echo BASE_URL; ?>admin/deliveries.php?tab=<?php echo $key; ?>">
            <?php echo htmlspecialchars($def['label']); ?><span class="count"><?php echo $counts[$key]; ?></span>
        </a>
    <?php endforeach; ?>
</div>

<?php if (empty($deliveries)): ?>
    <div class="empty-box">
        <i class="bi bi-truck fs-2 d-block mb-2"></i>
        No deliveries here yet.
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table mb-0">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Pickup from</th>
                    <th>Deliver to</th>
                    <th>Total</th>
                    <th>Delivery</th>
                    <th style="min-width: 240px;">Agent</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($deliveries as $d): ?>
                <?php
                    $oid      = (int) $d['order_id'];
                    $seller   = !empty($d['business_name']) ? $d['business_name'] : $d['farmer_name'];
                    $can_edit = ($d['order_status'] === 'ready_for_pickup'
                                 && in_array($d['delivery_status'], ['unassigned', 'assigned'], true));
                ?>
                <tr>
                    <td>
                        <div class="order-no"><?php echo order_number($oid); ?></div>
                        <div class="sub"><?php echo htmlspecialchars(order_format_date($d['created_at'])); ?></div>
                    </td>
                    <td>
                        <?php echo htmlspecialchars($seller); ?>
                        <?php if (!empty($d['farmer_address'])): ?>
                            <div class="sub"><?php echo htmlspecialchars($d['farmer_address']); ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php echo htmlspecialchars($d['buyer_name']); ?>
                        <div class="sub">
                            <?php echo htmlspecialchars($d['delivery_address']); ?><br>
                            <?php echo htmlspecialchars($d['contact_phone']); ?>
                        </div>
                    </td>
                    <td><strong><?php echo money($d['total_amount']); ?></strong></td>
                    <td>
                        <span class="status-badge status-<?php echo htmlspecialchars($d['delivery_status']); ?>">
                            <?php echo htmlspecialchars(order_status_label($d['delivery_status'])); ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($can_edit): ?>
                            <form method="post" action="" class="d-flex gap-2 m-0">
                                <input type="hidden" name="action" value="assign">
                                <input type="hidden" name="order_id" value="<?php echo $oid; ?>">
                                <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
                                <select name="agent_id" class="form-select form-select-sm" required>
                                    <option value="">Choose agent</option>
                                    <?php foreach ($agents as $a): ?>
                                        <?php
                                            $agent_label = $a['full_name'];
                                            if (!empty($a['business_name']) && $a['business_name'] !== $a['full_name']) {
                                                $agent_label .= ' (' . $a['business_name'] . ')';
                                            }
                                            $agent_label .= ' - ' . $a['email'];
                                        ?>
                                        <option value="<?php echo (int) $a['user_id']; ?>"
                                            <?php echo ((int) $d['logistics_user_id'] === (int) $a['user_id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($agent_label); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn-act">
                                    <?php echo ($d['delivery_status'] === 'assigned') ? 'Reassign' : 'Assign'; ?>
                                </button>
                            </form>
                        <?php else: ?>
                            <?php echo !empty($d['agent_name']) ? htmlspecialchars($d['agent_name']) : '<span class="text-muted-ag">Not assigned</span>'; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if (empty($agents)): ?>
        <div class="note-box mt-3">No logistics users are registered yet. Register one with the "Logistics" role to assign deliveries.</div>
    <?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>