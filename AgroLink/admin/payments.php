<?php
// =====================================================
// Admin: payment records (SRS FR-16, FR-17, FR-19)
// Read-only list of every payment with summary cards
// and filters. Payments change automatically:
//   - demo_online is "paid" at checkout (simulated)
//   - cod becomes "paid" when the order is delivered
// No real money is processed anywhere in AgroLink.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['admin']);

// Order statuses that close an order without a delivery
$closed_statuses = ['rejected', 'cancelled'];

// ---------- Filters (fixed lists, anything else falls back to "all") ----------
$methods  = ['all' => 'All methods', 'cod' => 'Cash on Delivery', 'demo_online' => 'Demo Online'];
$statuses = ['all' => 'All statuses', 'pending' => 'Pending', 'paid' => 'Paid', 'failed' => 'Failed'];

$method = $_GET['method'] ?? 'all';
if (!is_string($method) || !isset($methods[$method])) {
    $method = 'all';
}
$status = $_GET['status'] ?? 'all';
if (!is_string($status) || !isset($statuses[$status])) {
    $status = 'all';
}

// ---------- Summary cards (all payments, without the filters) ----------
$summary = $conn->query(
    "SELECT
        COUNT(*) AS total_count,
        COALESCE(SUM(CASE WHEN pay.payment_status = 'paid' THEN pay.amount END), 0) AS paid_total,
        SUM(pay.payment_status = 'paid') AS paid_count,
        COALESCE(SUM(CASE WHEN pay.method = 'cod' AND pay.payment_status = 'pending'
                           AND o.order_status NOT IN ('rejected', 'cancelled')
                          THEN pay.amount END), 0) AS cod_due_total,
        SUM(pay.method = 'cod' AND pay.payment_status = 'pending'
            AND o.order_status NOT IN ('rejected', 'cancelled')) AS cod_due_count,
        COALESCE(SUM(CASE WHEN pay.method = 'demo_online' THEN pay.amount END), 0) AS demo_total,
        SUM(pay.method = 'demo_online') AS demo_count
     FROM payments pay
     JOIN orders o ON o.order_id = pay.order_id"
)->fetch_assoc();

$total_count   = (int) $summary['total_count'];
$paid_count    = (int) $summary['paid_count'];
$cod_due_count = (int) $summary['cod_due_count'];
$demo_count    = (int) $summary['demo_count'];

// ---------- Load the payments of the chosen filters ----------
$where  = [];
$types  = '';
$params = [];

if ($method !== 'all') {
    $where[]  = 'pay.method = ?';
    $types   .= 's';
    $params[] = $method;
}
if ($status !== 'all') {
    $where[]  = 'pay.payment_status = ?';
    $types   .= 's';
    $params[] = $status;
}
$where_sql = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

$stmt = $conn->prepare(
    "SELECT pay.payment_id, pay.order_id, pay.method, pay.amount, pay.payment_status,
            pay.transaction_reference, pay.created_at,
            o.order_status,
            b.full_name AS buyer_name,
            f.full_name AS farmer_name, f.business_name
     FROM payments pay
     JOIN orders o ON o.order_id = pay.order_id
     JOIN users b  ON b.user_id  = o.buyer_id
     JOIN users f  ON f.user_id  = o.farmer_id
     $where_sql
     ORDER BY pay.payment_id DESC
     LIMIT 100"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$payments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title  = 'Payments';
$active_menu = 'payments';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Payments</h1>
<p class="text-muted-ag small mb-4">
    Payment records of all orders. Online payment is a simulation only &ndash; no real money is processed.
</p>

<!-- ========== Summary ========== -->
<div class="earn-grid">
    <div class="earn-card">
        <div class="earn-label">Paid</div>
        <div class="earn-value"><?php echo money($summary['paid_total']); ?></div>
        <div class="earn-sub"><?php echo $paid_count; ?> payment<?php echo ($paid_count === 1) ? '' : 's'; ?></div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Cash to collect (COD)</div>
        <div class="earn-value"><?php echo money($summary['cod_due_total']); ?></div>
        <div class="earn-sub"><?php echo $cod_due_count; ?> open order<?php echo ($cod_due_count === 1) ? '' : 's'; ?></div>
    </div>
    <div class="earn-card">
        <div class="earn-label">Demo online <span class="demo-tag ms-1">Simulated</span></div>
        <div class="earn-value"><?php echo money($summary['demo_total']); ?></div>
        <div class="earn-sub"><?php echo $demo_count; ?> payment<?php echo ($demo_count === 1) ? '' : 's'; ?></div>
    </div>
</div>

<!-- ========== Filters ========== -->
<form method="get" action="" class="admin-search mb-3">
    <select name="method" class="form-select form-select-sm" aria-label="Payment method">
        <?php foreach ($methods as $key => $label): ?>
            <option value="<?php echo $key; ?>" <?php echo ($method === $key) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($label); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <select name="status" class="form-select form-select-sm" aria-label="Payment status">
        <?php foreach ($statuses as $key => $label): ?>
            <option value="<?php echo $key; ?>" <?php echo ($status === $key) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($label); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <button type="submit" class="btn-act">Filter</button>
    <?php if ($method !== 'all' || $status !== 'all'): ?>
        <a class="btn btn-outline-agro btn-sm-agro" href="<?php echo BASE_URL; ?>admin/payments.php">Clear</a>
    <?php endif; ?>
</form>

<?php if (empty($payments)): ?>
    <div class="empty-box">
        <i class="bi bi-wallet2 fs-2 d-block mb-2"></i>
        <?php echo ($total_count === 0) ? 'No payment records yet.' : 'No payments match these filters.'; ?>
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Buyer</th>
                    <th>Farmer</th>
                    <th>Method</th>
                    <th>Reference</th>
                    <th>Amount</th>
                    <th>Payment</th>
                    <th>Order status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($payments as $p): ?>
                <?php
                    $seller    = !empty($p['business_name']) ? $p['business_name'] : $p['farmer_name'];
                    $is_demo   = ($p['method'] === 'demo_online');
                    $is_closed = in_array($p['order_status'], $closed_statuses, true);
                ?>
                <tr>
                    <td>
                        <div class="order-no"><?php echo order_number($p['order_id']); ?></div>
                        <div class="sub"><?php echo htmlspecialchars(order_format_date($p['created_at'])); ?></div>
                    </td>
                    <td><?php echo htmlspecialchars($p['buyer_name']); ?></td>
                    <td><?php echo htmlspecialchars($seller); ?></td>
                    <td>
                        <?php echo $is_demo ? 'Demo online' : 'COD'; ?>
                        <?php if ($is_demo): ?>
                            <div><span class="demo-tag ms-0">Simulated</span></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php echo !empty($p['transaction_reference'])
                            ? htmlspecialchars($p['transaction_reference'])
                            : '<span class="text-muted-ag">&ndash;</span>'; ?>
                    </td>
                    <td><strong><?php echo money($p['amount']); ?></strong></td>
                    <td>
                        <span class="status-badge status-<?php echo htmlspecialchars($p['payment_status']); ?>">
                            <?php echo htmlspecialchars(ucfirst($p['payment_status'])); ?>
                        </span>
                        <?php if ($is_closed && $p['payment_status'] === 'pending'): ?>
                            <div class="sub">Not collected (order <?php echo htmlspecialchars($p['order_status']); ?>)</div>
                        <?php elseif ($is_closed && $is_demo): ?>
                            <div class="sub">Simulated &ndash; nothing to refund</div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="status-badge status-<?php echo htmlspecialchars($p['order_status']); ?>">
                            <?php echo htmlspecialchars(order_status_label($p['order_status'])); ?>
                        </span>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint mt-2 mb-0">
        Showing the newest <?php echo count($payments); ?> payment<?php echo (count($payments) === 1) ? '' : 's'; ?> (maximum 100).
        Statuses change automatically: COD becomes paid when the order is delivered.
    </p>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>