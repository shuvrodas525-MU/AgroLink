<?php
// =====================================================
// Checkout processor (SRS FR-10, FR-11, FR-17)
// Receives the form from buyer/cart.php and creates one
// order per farmer. Everything runs in ONE transaction:
// if any step fails, nothing is saved.
// This page never shows HTML; it always redirects.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['buyer']);

$buyer_id = current_user_id();
$cart_url = BASE_URL . 'buyer/cart.php';

// Only a form submit is accepted
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $cart_url);
    exit;
}

// ---------- 1. Validate the form (server side) ----------
$address = trim($_POST['delivery_address'] ?? '');
$phone   = trim($_POST['contact_phone'] ?? '');
$method  = $_POST['payment_method'] ?? '';

$error = '';
if (strlen($address) < 5 || strlen($address) > 255) {
    $error = 'Please enter a delivery address (5 to 255 characters).';
} elseif (!preg_match('/^[0-9+\-\s]{7,20}$/', $phone)) {
    $error = 'Please enter a valid contact number.';
} elseif (!in_array($method, ['cod', 'demo_online'], true)) {
    $error = 'Please choose a payment method.';
}

// Demo online payment: provider and account number from the payment window (Step 51)
$demo_providers = ['bkash' => 'BKASH', 'nagad' => 'NAGAD', 'rocket' => 'ROCKET', 'bank' => 'BANK'];
$demo_provider  = '';
if ($error === '' && $method === 'demo_online') {
    $demo_provider = $_POST['demo_provider'] ?? '';
    $demo_account  = preg_replace('/[\s-]/', '', (string) ($_POST['demo_account'] ?? ''));

    if (!is_string($demo_provider) || !isset($demo_providers[$demo_provider])) {
        $error = 'Please choose bKash, Nagad, Rocket or bank for the online payment.';
    } elseif ($demo_provider === 'bank' && !preg_match('/^[0-9]{8,20}$/', $demo_account)) {
        $error = 'Please enter a valid bank account number (8 to 20 digits).';
    } elseif ($demo_provider === 'rocket' && !preg_match('/^01[3-9][0-9]{8,9}$/', $demo_account)) {
        $error = 'Please enter a valid Rocket account number.';
    } elseif (in_array($demo_provider, ['bkash', 'nagad'], true) && !preg_match('/^01[3-9][0-9]{8}$/', $demo_account)) {
        $error = 'Please enter a valid ' . ($demo_provider === 'bkash' ? 'bKash' : 'Nagad') . ' account number.';
    }
}

$cart = cart_raw();
if ($error === '' && empty($cart)) {
    $error = 'Your cart is empty.';
}

if ($error !== '') {
    $_SESSION['flash_error'] = $error;
    header('Location: ' . $cart_url);
    exit;
}

// ---------- 2. Save everything in one transaction ----------
$order_ids = [];

try {
    $conn->begin_transaction();

    // 2a. Lock every product row (lowest id first, to avoid deadlocks)
    //     and check it again with the real database values.
    $product_ids = array_map('intval', array_keys($cart));
    sort($product_ids);

    $lock_stmt = $conn->prepare(
        "SELECT p.product_id, p.farmer_id, p.name, p.price, p.quantity, p.unit,
                p.min_order_qty, p.is_active,
                COALESCE(qr.status, 'pending') AS quality_status
         FROM products p
         LEFT JOIN quality_records qr ON qr.product_id = p.product_id
         WHERE p.product_id = ?
         FOR UPDATE"
    );

    $by_farmer = [];   // farmer_id => list of lines
    foreach ($product_ids as $pid) {
        $lock_stmt->bind_param('i', $pid);
        $lock_stmt->execute();
        $product = $lock_stmt->get_result()->fetch_assoc();

        if (!product_is_available($product)) {
            throw new RuntimeException('A product in your cart is no longer available. Please review your cart.');
        }

        $qty   = (float) $cart[$pid];
        $stock = (float) $product['quantity'];
        $min   = min((float) $product['min_order_qty'], $stock);

        if ($qty <= 0 || $qty > $stock) {
            throw new RuntimeException('Not enough stock for "' . $product['name'] . '". Please reduce the quantity.');
        }
        if ($qty < $min) {
            throw new RuntimeException('Minimum order for "' . $product['name'] . '" is ' . format_number($min) . ' ' . $product['unit'] . '.');
        }

        $by_farmer[(int) $product['farmer_id']][] = [
            'product_id' => $pid,
            'qty'        => $qty,
            'price'      => (float) $product['price'],
            'subtotal'   => round($qty * (float) $product['price'], 2),
        ];
    }
    $lock_stmt->close();

    // 2b. Prepare the insert statements once
    $order_stmt = $conn->prepare(
        "INSERT INTO orders (buyer_id, farmer_id, delivery_address, contact_phone, delivery_fee, total_amount, order_status)
         VALUES (?, ?, ?, ?, ?, ?, 'pending')"
    );
    $item_stmt = $conn->prepare(
        "INSERT INTO order_items (order_id, product_id, quantity, unit_price, subtotal)
         VALUES (?, ?, ?, ?, ?)"
    );
    $stock_stmt = $conn->prepare(
        "UPDATE products SET quantity = quantity - ? WHERE product_id = ? AND quantity >= ?"
    );
    $history_stmt = $conn->prepare(
        "INSERT INTO order_status_history (order_id, status, changed_by) VALUES (?, 'pending', ?)"
    );
    $delivery_stmt = $conn->prepare(
        "INSERT INTO deliveries (order_id) VALUES (?)"
    );
    $payment_stmt = $conn->prepare(
        "INSERT INTO payments (order_id, method, amount, payment_status, transaction_reference)
         VALUES (?, ?, ?, ?, ?)"
    );

    // 2c. One order for each farmer
    $delivery_fee = (float) DELIVERY_FEE;

    foreach ($by_farmer as $farmer_id => $lines) {
        $items_total = 0;
        foreach ($lines as $line) {
            $items_total += $line['subtotal'];
        }
        $order_total = $items_total + $delivery_fee;

        // orders
        $order_stmt->bind_param('iissdd', $buyer_id, $farmer_id, $address, $phone, $delivery_fee, $order_total);
        $order_stmt->execute();
        $order_id    = (int) $conn->insert_id;
        $order_ids[] = $order_id;

        // order_items and stock
        foreach ($lines as $line) {
            $item_stmt->bind_param('iiddd', $order_id, $line['product_id'], $line['qty'], $line['price'], $line['subtotal']);
            $item_stmt->execute();

            $stock_stmt->bind_param('did', $line['qty'], $line['product_id'], $line['qty']);
            $stock_stmt->execute();
            if ($stock_stmt->affected_rows !== 1) {
                throw new RuntimeException('Stock changed while placing the order. Please try again.');
            }
        }

        // status history, delivery, payment
        $history_stmt->bind_param('ii', $order_id, $buyer_id);
        $history_stmt->execute();

        $delivery_stmt->bind_param('i', $order_id);
        $delivery_stmt->execute();

        if ($method === 'demo_online') {
            // Simulated payment only. No real money is charged.
            $pay_status = 'paid';
            // The reference shows the provider, e.g. BKASH-3F9A21BC
            $reference  = $demo_providers[$demo_provider] . '-' . strtoupper(bin2hex(random_bytes(4)));
        } else {
            $pay_status = 'pending';
            $reference  = null;
        }
        $payment_stmt->bind_param('isdss', $order_id, $method, $order_total, $pay_status, $reference);
        $payment_stmt->execute();

        // Tell the farmer about the new order
        notify($conn, $farmer_id, 'New order ' . order_number($order_id) . ' is waiting for you to accept or reject.', 'farmer/orders.php?tab=new');
    }

    $conn->commit();

} catch (RuntimeException $e) {
    // A problem we know about: show its message
    $conn->rollback();
    $_SESSION['flash_error'] = $e->getMessage();
    header('Location: ' . $cart_url);
    exit;

} catch (Throwable $e) {
    // Anything else: show a generic message only
    $conn->rollback();
    $_SESSION['flash_error'] = 'Something went wrong while placing your order. Nothing was saved. Please try again.';
    header('Location: ' . $cart_url);
    exit;
}

// ---------- 3. Success: empty the cart and show the confirmation ----------
$_SESSION['cart']        = [];
$_SESSION['last_orders'] = $order_ids;

header('Location: ' . BASE_URL . 'buyer/order_success.php');
exit;