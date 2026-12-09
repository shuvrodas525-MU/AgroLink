<?php
// =====================================================
// Buyer: details and tracking of one order (SRS FR-11, FR-12)
// Only the buyer who placed the order can open it.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['buyer']);

$buyer_id = current_user_id();
$order_id = (int) ($_GET['id'] ?? 0);

// ---------- Save a review (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review') {
    $product_id = (int) ($_POST['product_id'] ?? 0);
    $rating     = (int) ($_POST['rating'] ?? 0);
    $comment    = trim($_POST['comment'] ?? '');

    if ($rating < 1 || $rating > 5) {
        $_SESSION['flash_error'] = 'Please choose a star rating from 1 to 5.';
    } elseif (mb_strlen($comment) > 500) {
        $_SESSION['flash_error'] = 'Your comment is too long (500 characters at most).';
    } else {
        try {
            $conn->begin_transaction();

            // The order must belong to this buyer and be delivered
            $stmt = $conn->prepare('SELECT order_status FROM orders WHERE order_id = ? AND buyer_id = ? FOR UPDATE');
            $stmt->bind_param('ii', $order_id, $buyer_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                throw new RuntimeException('Order not found.');
            }
            if ($row['order_status'] !== 'delivered') {
                throw new RuntimeException('You can review items only after the order is delivered.');
            }

            // The product must be part of this order
            $stmt = $conn->prepare('SELECT 1 FROM order_items WHERE order_id = ? AND product_id = ?');
            $stmt->bind_param('ii', $order_id, $product_id);
            $stmt->execute();
            $in_order = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$in_order) {
                throw new RuntimeException('This product is not part of the order.');
            }

            // One review for each product of each order
            $stmt = $conn->prepare('SELECT 1 FROM reviews WHERE order_id = ? AND product_id = ?');
            $stmt->bind_param('ii', $order_id, $product_id);
            $stmt->execute();
            $already = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($already) {
                throw new RuntimeException('You have already reviewed this item.');
            }

            $comment_value = ($comment === '') ? null : $comment;
            $stmt = $conn->prepare(
                'INSERT INTO reviews (order_id, buyer_id, product_id, rating, comment) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('iiiis', $order_id, $buyer_id, $product_id, $rating, $comment_value);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
            $_SESSION['flash_success'] = 'Thank you! Your review was saved.';

        } catch (RuntimeException $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = $e->getMessage();
        } catch (Throwable $e) {
            $conn->rollback();
            $_SESSION['flash_error'] = 'Something went wrong. Your review was not saved.';
        }
    }

    // Redirect so that refreshing the page does not send the review again
    header('Location: ' . BASE_URL . 'buyer/order_details.php?id=' . $order_id);
    exit;
}

// ---------- The order (must belong to this buyer) ----------
$stmt = $conn->prepare(
    "SELECT o.*, u.full_name AS farmer_name, u.business_name, u.phone AS farmer_phone
     FROM orders o
     JOIN users u ON u.user_id = o.farmer_id
     WHERE o.order_id = ? AND o.buyer_id = ?"
);
$stmt->bind_param('ii', $order_id, $buyer_id);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();
$stmt->close();

$page_title = 'Order details';
$active_nav = 'orders';

if (!$order) {
    http_response_code(404);
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="container py-5"><div class="empty-box">Order not found.'
       . '<div class="mt-3"><a class="btn btn-agro" href="' . BASE_URL . 'buyer/orders.php">Back to my orders</a></div></div></div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

// ---------- Items ----------
$stmt = $conn->prepare(
    "SELECT oi.quantity, oi.unit_price, oi.subtotal,
            p.product_id, p.name, p.unit, p.image_path
     FROM order_items oi
     JOIN products p ON p.product_id = oi.product_id
     WHERE oi.order_id = ?
     ORDER BY oi.order_item_id"
);
$stmt->bind_param('i', $order_id);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// ---------- My reviews for this order (product_id => rating, comment) ----------
$my_reviews = [];
$stmt = $conn->prepare('SELECT product_id, rating, comment FROM reviews WHERE order_id = ?');
$stmt->bind_param('i', $order_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $my_reviews[(int) $row['product_id']] = $row;
}
$stmt->close();

$can_review = ($order['order_status'] === 'delivered');

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Payment ----------
$stmt = $conn->prepare('SELECT method, amount, payment_status, transaction_reference FROM payments WHERE order_id = ?');
$stmt->bind_param('i', $order_id);
$stmt->execute();
$payment = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ---------- Delivery ----------
$stmt = $conn->prepare(
    "SELECT d.delivery_status, l.full_name AS agent_name
     FROM deliveries d
     LEFT JOIN users l ON l.user_id = d.logistics_user_id
     WHERE d.order_id = ?"
);
$stmt->bind_param('i', $order_id);
$stmt->execute();
$delivery = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ---------- Status history (the latest time of each status) ----------
$history = [];
$stmt = $conn->prepare('SELECT status, changed_at FROM order_status_history WHERE order_id = ? ORDER BY history_id');
$stmt->bind_param('i', $order_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $history[] = $row;
}
$stmt->close();

$status_time = [];
foreach ($history as $h) {
    $status_time[$h['status']] = $h['changed_at'];
}

// ---------- Tracker position ----------
$steps       = order_tracker_steps();
$step_keys   = array_keys($steps);
$current_pos = array_search($order['order_status'], $step_keys, true);   // false for rejected / cancelled
$is_closed   = in_array($order['order_status'], ['rejected', 'cancelled'], true);

$seller      = !empty($order['business_name']) ? $order['business_name'] : $order['farmer_name'];
$items_total = (float) $order['total_amount'] - (float) $order['delivery_fee'];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">

    <a href="<?php echo BASE_URL; ?>buyer/orders.php" class="small text-decoration-none">&larr; Back to my orders</a>

    <?php if ($success_message !== ''): ?>
        <div class="alert alert-success mt-3 mb-0"><?php echo htmlspecialchars($success_message); ?></div>
    <?php endif; ?>
    <?php if ($error_message !== ''): ?>
        <div class="alert alert-danger mt-3 mb-0"><?php echo htmlspecialchars($error_message); ?></div>
    <?php endif; ?>

    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mt-2 mb-4">
        <div>
            <p class="eyebrow mb-1">Order</p>
            <h1 class="mb-1"><?php echo order_number($order['order_id']); ?></h1>
            <div class="text-muted-ag small">Placed on <?php echo htmlspecialchars(order_format_date($order['created_at'])); ?></div>
        </div>
        <span class="status-badge status-<?php echo htmlspecialchars($order['order_status']); ?>">
            <?php echo htmlspecialchars(order_status_label($order['order_status'])); ?>
        </span>
    </div>

    <!-- ========== Tracker ========== -->
    <div class="dash-card mb-4">
        <div class="dash-card-title">Order progress</div>

        <?php if ($is_closed): ?>
            <div class="closed-banner">
                This order was <strong><?php echo htmlspecialchars(strtolower(order_status_label($order['order_status']))); ?></strong>
                <?php if (isset($status_time[$order['order_status']])): ?>
                    on <?php echo htmlspecialchars(order_format_date($status_time[$order['order_status']])); ?>
                <?php endif; ?>.
            </div>
        <?php else: ?>
            <div class="tracker-scroll">
                <ol class="tracker">
                    <?php foreach ($step_keys as $i => $key): ?>
                        <?php
                            $class = '';
                            if ($current_pos !== false) {
                                if ($i < $current_pos)       { $class = 'done'; }
                                elseif ($i === $current_pos) { $class = 'current'; }
                            }
                        ?>
                        <li class="<?php echo $class; ?>">
                            <div class="dot">
                                <?php echo ($class === 'done') ? '<i class="bi bi-check-lg"></i>' : ($i + 1); ?>
                            </div>
                            <?php echo htmlspecialchars($steps[$key]); ?>
                            <?php if (isset($status_time[$key])): ?>
                                <span class="when"><?php echo htmlspecialchars(date('d M, h:i A', strtotime($status_time[$key]))); ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($can_review): ?>
        <div class="dash-card mb-4">
            <div class="dash-card-title">Rate your items</div>

            <?php foreach ($items as $line): ?>
                <?php
                    $pid    = (int) $line['product_id'];
                    $review = $my_reviews[$pid] ?? null;
                ?>
                <div class="review-row">
                    <div class="fw-semibold mb-1"><?php echo htmlspecialchars($line['name']); ?></div>

                    <?php if ($review): ?>
                        <div class="rated-stars">
                            <?php echo str_repeat('&#9733;', (int) $review['rating']) . str_repeat('&#9734;', 5 - (int) $review['rating']); ?>
                        </div>
                        <?php if (!empty($review['comment'])): ?>
                            <div class="small text-muted-ag mt-1"><?php echo nl2br(htmlspecialchars($review['comment'])); ?></div>
                        <?php endif; ?>
                        <div class="order-sub mt-1">Thank you for your review.</div>

                    <?php else: ?>
                        <form method="post" action="">
                            <input type="hidden" name="action" value="review">
                            <input type="hidden" name="product_id" value="<?php echo $pid; ?>">

                            <div class="rate-stars mb-2">
                                <?php for ($star = 5; $star >= 1; $star--): ?>
                                    <input type="radio" name="rating" id="star-<?php echo $pid; ?>-<?php echo $star; ?>" value="<?php echo $star; ?>">
                                    <label for="star-<?php echo $pid; ?>-<?php echo $star; ?>" title="<?php echo $star; ?> star<?php echo ($star === 1) ? '' : 's'; ?>">&#9733;</label>
                                <?php endfor; ?>
                            </div>

                            <textarea name="comment" class="form-control mb-2" rows="2" maxlength="500"
                                      placeholder="Share your experience (optional)"></textarea>
                            <button type="submit" class="btn-act">Submit review</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">

        <!-- ========== Items and totals ========== -->
        <div class="col-lg-8">
            <div class="dash-card mb-4">
                <div class="dash-card-title">Items from <?php echo htmlspecialchars($seller); ?></div>

                <?php foreach ($items as $line): ?>
                    <?php
                        $image = !empty($line['image_path'])
                            ? BASE_URL . $line['image_path']
                            : BASE_URL . 'assets/images/market-mix.jpg';
                    ?>
                    <div class="order-item-row">
                        <img src="<?php echo htmlspecialchars($image); ?>" alt="">
                        <div class="flex-grow-1">
                            <a class="text-decoration-none fw-semibold"
                               href="<?php echo BASE_URL; ?>product.php?id=<?php echo (int) $line['product_id']; ?>">
                                <?php echo htmlspecialchars($line['name']); ?>
                            </a>
                            <div class="small text-muted-ag">
                                <?php echo format_number($line['quantity']); ?> <?php echo htmlspecialchars($line['unit']); ?>
                                &times; <?php echo money($line['unit_price']); ?>
                            </div>
                        </div>
                        <strong><?php echo money($line['subtotal']); ?></strong>
                    </div>
                <?php endforeach; ?>

                <div class="mt-3">
                    <div class="detail-line"><span class="label">Items</span><span><?php echo money($items_total); ?></span></div>
                    <div class="detail-line"><span class="label">Delivery fee</span><span><?php echo money($order['delivery_fee']); ?></span></div>
                    <div class="detail-line fw-bold"><span>Total</span><span><?php echo money($order['total_amount']); ?></span></div>
                </div>
            </div>

            <div class="dash-card">
                <div class="dash-card-title">Status history</div>
                <ul class="history-list">
                    <?php foreach ($history as $h): ?>
                        <li>
                            <span><?php echo htmlspecialchars(order_status_label($h['status'])); ?></span>
                            <span class="text-muted-ag"><?php echo htmlspecialchars(order_format_date($h['changed_at'])); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>

        <!-- ========== Delivery, payment, seller ========== -->
        <div class="col-lg-4">
            <div class="dash-card mb-4">
                <div class="dash-card-title">Delivery</div>
                <div class="detail-line"><span class="label">Address</span><span class="text-end"><?php echo htmlspecialchars($order['delivery_address']); ?></span></div>
                <div class="detail-line"><span class="label">Contact</span><span><?php echo htmlspecialchars($order['contact_phone']); ?></span></div>
                <div class="detail-line">
                    <span class="label">Delivery status</span>
                    <span><?php echo htmlspecialchars(order_status_label($delivery['delivery_status'] ?? 'unassigned')); ?></span>
                </div>
                <div class="detail-line">
                    <span class="label">Delivery agent</span>
                    <span><?php echo !empty($delivery['agent_name']) ? htmlspecialchars($delivery['agent_name']) : 'Not assigned yet'; ?></span>
                </div>
            </div>

            <div class="dash-card mb-4">
                <div class="dash-card-title">Payment</div>
                <?php if ($payment): ?>
                    <div class="detail-line"><span class="label">Method</span><span><?php echo htmlspecialchars(payment_method_label($payment['method'])); ?></span></div>
                    <div class="detail-line"><span class="label">Amount</span><span><?php echo money($payment['amount']); ?></span></div>
                    <div class="detail-line"><span class="label">Status</span><span><?php echo htmlspecialchars(ucfirst($payment['payment_status'])); ?></span></div>
                    <?php if ($payment['method'] === 'demo_online'): ?>
                        <div class="detail-line">
                            <span class="label">Reference</span>
                            <span><?php echo htmlspecialchars($payment['transaction_reference'] ?? ''); ?></span>
                        </div>
                        <span class="demo-tag ms-0">Simulated &ndash; no real money</span>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="text-muted-ag small">No payment record.</div>
                <?php endif; ?>
            </div>

            <div class="dash-card">
                <div class="dash-card-title">Seller</div>
                <div class="detail-line"><span class="label">Name</span><span><?php echo htmlspecialchars($seller); ?></span></div>
                <?php if (!empty($order['farmer_phone'])): ?>
                    <div class="detail-line"><span class="label">Phone</span><span><?php echo htmlspecialchars($order['farmer_phone']); ?></span></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>