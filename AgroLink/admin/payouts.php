<?php
// =====================================================
// Admin: farmer payouts (additional feature, Step 50)
// AgroLink keeps its 5% commission and sends the rest of each
// delivered order to the farmer (e.g. by bKash).
//   Due to a farmer = product value - commission
//                     of delivered orders that are not paid out yet
// "Mark paid" records a payout and links those orders to it.
// No real money is sent by this page: the admin sends the money
// outside AgroLink and records it here.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['admin']);

$admin_id = current_user_id();
$page_url = BASE_URL . 'admin/payouts.php';

// Payout methods (fixed list)
$payout_methods = [
    'bkash' => 'bKash',
    'nagad' => 'Nagad',
    'bank'  => 'Bank transfer',
    'cash'  => 'Cash',
];

// ---------- Record a payout (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $farmer_id = (int) ($_POST['farmer_id'] ?? 0);
    $method    = $_POST['method'] ?? '';
    $reference = trim((string) ($_POST['reference'] ?? ''));
    $expected  = (float) ($_POST['expected'] ?? 0);

    if ($farmer_id <= 0 || !is_string($method) || !isset($payout_methods[$method])) {
        $_SESSION['flash_error'] = 'Invalid request.';
    } elseif (strlen($reference) > 100) {
        $_SESSION['flash_error'] = 'The reference can be at most 100 characters.';
    } elseif ($method !== 'cash' && $reference === '') {
        $_SESSION['flash_error'] = 'Please enter the transaction ID or reference of the payment.';
    } else {
        try {
            $conn->begin_transaction();

            // The farmer must exist and be a farmer
            $stmt = $conn->prepare("SELECT full_name FROM users WHERE user_id = ? AND role = 'farmer'");
            $stmt->bind_param('i', $farmer_id);
            $stmt->execute();
            $farmer = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$farmer) {
                throw new RuntimeException('Farmer not found.');
            }

            // Lock the unpaid delivered orders of this farmer
            $stmt = $conn->prepare(
                "SELECT order_id, commission_amount
                 FROM orders
                 WHERE farmer_id = ? AND order_status = 'delivered' AND payout_id IS NULL
                 FOR UPDATE"
            );
            $stmt->bind_param('i', $farmer_id);
            $stmt->execute();
            $orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            if (empty($orders)) {
                throw new RuntimeException('Nothing is due to this farmer. The page has been refreshed.');
            }

            // Product value of the locked orders
            $ids   = array_map(function ($o) { return (int) $o['order_id']; }, $orders);
            $marks = implode(',', array_fill(0, count($ids), '?'));

            $stmt = $conn->prepare("SELECT COALESCE(SUM(subtotal), 0) AS s FROM order_items WHERE order_id IN ($marks)");
            $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
            $stmt->execute();
            $items_total = (float) $stmt->get_result()->fetch_assoc()['s'];
            $stmt->close();

            $commission_total = 0;
            foreach ($orders as $o) {
                $commission_total += (float) $o['commission_amount'];
            }
            $amount = round($items_total - $commission_total, 2);

            // The amount must be the one the admin saw (a new order may have been delivered since)
            if (abs($amount - $expected) > 0.005) {
                throw new RuntimeException('The amount due has changed. Please check the new amount and try again.');
            }
            if ($amount <= 0) {
                throw new RuntimeException('Nothing is due to this farmer.');
            }

            // Save the payout
            $orders_count = count($ids);
            $ref_value    = ($reference === '') ? null : $reference;

            $stmt = $conn->prepare(
                'INSERT INTO farmer_payouts (farmer_id, amount, orders_count, method, reference, paid_by)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('idissi', $farmer_id, $amount, $orders_count, $method, $ref_value, $admin_id);
            $stmt->execute();
            $payout_id = (int) $conn->insert_id;
            $stmt->close();

            // Link the orders to the payout
            $stmt = $conn->prepare("UPDATE orders SET payout_id = ? WHERE order_id IN ($marks) AND payout_id IS NULL");
            $stmt->bind_param('i' . str_repeat('i', count($ids)), $payout_id, ...$ids);
            $stmt->execute();
            if ($stmt->affected_rows !== $orders_count) {
                throw new RuntimeException('These orders were changed by someone else. Nothing was saved.');
            }
            $stmt->close();

            $conn->commit();

            $amount_text = 'BDT ' . number_format($amount, 2);
            notify(
                $conn,
                $farmer_id,
                'AgroLink paid you ' . $amount_text . ' for ' . $orders_count . ' delivered order(s) by ' . $payout_methods[$method] . '.',
                'farmer/earnings.php'
            );

            $_SESSION['flash_success'] = 'Payout of ' . $amount_text . ' to ' . $farmer['full_name'] . ' was recorded.';

        } catch (RuntimeException $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = $e->getMessage();
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = 'Something went wrong. Nothing was saved.';
        }
    }

    header('Location: ' . $page_url);
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Due to each farmer ----------
$due_rows = $conn->query(
    "SELECT u.user_id, u.full_name, u.business_name,
            COUNT(o.order_id)          AS orders_count,
            SUM(t.items_total)         AS sales,
            SUM(o.commission_amount)   AS commission
     FROM orders o
     JOIN users u ON u.user_id = o.farmer_id
     JOIN (SELECT order_id, SUM(subtotal) AS items_total
           FROM order_items GROUP BY order_id) t ON t.order_id = o.order_id
     WHERE o.order_status = 'delivered' AND o.payout_id IS NULL
     GROUP BY u.user_id, u.full_name, u.business_name
     ORDER BY (SUM(t.items_total) - SUM(o.commission_amount)) DESC"
)->fetch_all(MYSQLI_ASSOC);

$due_total = 0;
foreach ($due_rows as $r) {
    $due_total += round((float) $r['sales'] - (float) $r['commission'], 2);
}

// ---------- Summary ----------
$paid = $conn->query(
    'SELECT COALESCE(SUM(amount), 0) AS total, COUNT(*) AS c FROM farmer_payouts'
)->fetch_assoc();

$commission_earned = (float) $conn->query(
    "SELECT COALESCE(SUM(commission_amount), 0) AS s FROM orders WHERE order_status = 'delivered'"
)->fetch_assoc()['s'];

// ---------- Payout history ----------
$history = $conn->query(
    "SELECT p.payout_id, p.amount, p.orders_count, p.method, p.reference, p.created_at,
            f.full_name AS farmer_name, f.business_name, a.full_name AS admin_name
     FROM farmer_payouts p
     JOIN users f ON f.user_id = p.farmer_id
     JOIN users a ON a.user_id = p.paid_by
     ORDER BY p.payout_id DESC
     LIMIT 50"
)->fetch_all(MYSQLI_ASSOC);

$page_title  = 'Payouts';
$active_menu = 'payouts';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Farmer payouts</h1>
<p class="text-muted-ag small mb-4">
    AgroLink keeps <?php echo round(COMMISSION_RATE * 100); ?>% of each delivered order and pays the rest to the farmer.
    Send the money by bKash, Nagad or bank, then record it here. This page does not send money by itself.
</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<!-- ========== Summary ========== -->
<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">Due to farmers</div>
        <div class="earn-value"><?php echo money($due_total); ?></div>
        <div class="earn-sub"><?php echo count($due_rows); ?> farmer<?php echo (count($due_rows) === 1) ? '' : 's'; ?> waiting</div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Paid out</div>
        <div class="earn-value"><?php echo money($paid['total']); ?></div>
        <div class="earn-sub"><?php echo (int) $paid['c']; ?> payout<?php echo ((int) $paid['c'] === 1) ? '' : 's'; ?></div>
    </div>
    <div class="earn-card">
        <div class="earn-label">AgroLink commission</div>
        <div class="earn-value"><?php echo money($commission_earned); ?></div>
        <div class="earn-sub">from delivered orders</div>
    </div>
</div>

<!-- ========== Due now ========== -->
<h2 class="h5 mb-3">Due now</h2>

<?php if (empty($due_rows)): ?>
    <div class="empty-box mb-4">
        <i class="bi bi-check2-circle fs-2 d-block mb-2"></i>
        Every farmer has been paid. New amounts appear here when orders are delivered.
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto mb-4">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>Farmer</th>
                    <th class="text-end">Orders</th>
                    <th class="text-end">Sales</th>
                    <th class="text-end">Commission</th>
                    <th class="text-end">To pay</th>
                    <th>Record payment</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($due_rows as $r): ?>
                <?php
                    $fid    = (int) $r['user_id'];
                    $to_pay = round((float) $r['sales'] - (float) $r['commission'], 2);
                    $seller = !empty($r['business_name']) ? $r['business_name'] : $r['full_name'];
                ?>
                <tr>
                    <td>
                        <div class="fw-semibold"><?php echo htmlspecialchars($seller); ?></div>
                        <div class="sub"><?php echo htmlspecialchars($r['full_name']); ?></div>
                    </td>
                    <td class="text-end"><?php echo (int) $r['orders_count']; ?></td>
                    <td class="text-end"><?php echo money($r['sales']); ?></td>
                    <td class="text-end text-danger">&minus;<?php echo money($r['commission']); ?></td>
                    <td class="text-end"><strong><?php echo money($to_pay); ?></strong></td>
                    <td>
                        <form method="post" action="" class="payout-form"
                              onsubmit="return confirm('Record a payout of BDT <?php echo number_format($to_pay, 2); ?> to <?php echo htmlspecialchars(addslashes($r['full_name']), ENT_QUOTES); ?>?');">
                            <input type="hidden" name="farmer_id" value="<?php echo $fid; ?>">
                            <input type="hidden" name="expected" value="<?php echo number_format($to_pay, 2, '.', ''); ?>">
                            <select name="method" class="form-select form-select-sm" aria-label="Payout method">
                                <?php foreach ($payout_methods as $key => $label): ?>
                                    <option value="<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="text" name="reference" class="form-control form-control-sm"
                                   maxlength="100" placeholder="Transaction ID" aria-label="Transaction ID">
                            <button type="submit" class="btn-act">Mark paid</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<!-- ========== History ========== -->
<h2 class="h5 mb-3">Payout history</h2>

<?php if (empty($history)): ?>
    <div class="empty-box">
        <i class="bi bi-clock-history fs-2 d-block mb-2"></i>
        No payouts recorded yet.
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>Payout</th>
                    <th>Farmer</th>
                    <th>Method</th>
                    <th>Reference</th>
                    <th class="text-end">Orders</th>
                    <th class="text-end">Amount</th>
                    <th>Recorded by</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($history as $h): ?>
                <tr>
                    <td>
                        <div class="order-no">P-<?php echo str_pad((string) (int) $h['payout_id'], 5, '0', STR_PAD_LEFT); ?></div>
                        <div class="sub"><?php echo htmlspecialchars(order_format_date($h['created_at'])); ?></div>
                    </td>
                    <td><?php echo htmlspecialchars(!empty($h['business_name']) ? $h['business_name'] : $h['farmer_name']); ?></td>
                    <td><?php echo htmlspecialchars($payout_methods[$h['method']] ?? $h['method']); ?></td>
                    <td>
                        <?php echo !empty($h['reference'])
                            ? htmlspecialchars($h['reference'])
                            : '<span class="text-muted-ag">&ndash;</span>'; ?>
                    </td>
                    <td class="text-end"><?php echo (int) $h['orders_count']; ?></td>
                    <td class="text-end"><strong><?php echo money($h['amount']); ?></strong></td>
                    <td><?php echo htmlspecialchars($h['admin_name']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>