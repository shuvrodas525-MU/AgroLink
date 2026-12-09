<?php
// =====================================================
// Cart helper functions (the cart is stored in the session).
//   $_SESSION['cart'] = [ product_id => quantity, ... ]
// Used by buyer/cart.php and, later, buyer/checkout.php
// =====================================================

// Delivery fee for each farmer's order (BDT)
if (!defined('DELIVERY_FEE')) {
    define('DELIVERY_FEE', 120);
}

// AgroLink commission: 5% of the product value of each order.
// It is taken from the farmer's sales; the buyer pays the normal price.
if (!defined('COMMISSION_RATE')) {
    define('COMMISSION_RATE', 0.05);
}

// Commission for a product total, e.g. 1000 -> 50.00
if (!function_exists('commission_for')) {
    function commission_for($items_total)
    {
        return round((float) $items_total * COMMISSION_RATE, 2);
    }
}

// Show 45 instead of 45.00, but keep 45.50 as it is
if (!function_exists('format_number')) {
    function format_number($value)
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}

// Money text with the Taka sign, e.g. &#2547;3,560
function money($value)
{
    $text = number_format((float) $value, 2, '.', ',');
    if (substr($text, -3) === '.00') {
        $text = substr($text, 0, -3);
    }
    return '&#2547;' . $text;
}

// The raw cart from the session
function cart_raw()
{
    $cart = $_SESSION['cart'] ?? [];
    return is_array($cart) ? $cart : [];
}

// Number of different products in the cart
function cart_count()
{
    return count(cart_raw());
}

// Load one product with the data needed for the cart (or null)
function cart_find_product(mysqli $conn, $product_id)
{
    $stmt = $conn->prepare(
        "SELECT p.product_id, p.name, p.price, p.quantity, p.unit, p.min_order_qty,
                p.is_active, COALESCE(qr.status, 'pending') AS quality_status
         FROM products p
         LEFT JOIN quality_records qr ON qr.product_id = p.product_id
         WHERE p.product_id = ?"
    );
    $stmt->bind_param('i', $product_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

// Can this product be bought right now?
function product_is_available($product)
{
    return $product
        && (int) $product['is_active'] === 1
        && $product['quality_status'] === 'verified'
        && (float) $product['quantity'] > 0;
}

// Load every cart item with its current price, stock and a "problem" text
function cart_load(mysqli $conn)
{
    $cart = cart_raw();
    if (empty($cart)) {
        return [];
    }

    $ids   = array_map('intval', array_keys($cart));
    $marks = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $conn->prepare(
        "SELECT p.product_id, p.farmer_id, p.name, p.price, p.quantity, p.unit,
                p.min_order_qty, p.image_path, p.is_active,
                u.full_name AS farmer_name, u.business_name,
                COALESCE(qr.status, 'pending') AS quality_status
         FROM products p
         JOIN users u                 ON u.user_id     = p.farmer_id
         LEFT JOIN quality_records qr ON qr.product_id = p.product_id
         WHERE p.product_id IN ($marks)
         ORDER BY u.user_id, p.name"
    );
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $result = $stmt->get_result();

    $items = [];
    $found = [];
    while ($row = $result->fetch_assoc()) {
        $pid   = (int) $row['product_id'];
        $found[] = $pid;

        $qty   = (float) $cart[$pid];
        $stock = (float) $row['quantity'];
        $price = (float) $row['price'];
        $min   = min((float) $row['min_order_qty'], max($stock, 0));

        $problem = '';
        if (!product_is_available($row)) {
            $problem = 'This product is no longer available. Please remove it.';
        } elseif ($qty > $stock) {
            $problem = 'Only ' . format_number($stock) . ' ' . $row['unit'] . ' left. Please reduce the quantity.';
        } elseif ($qty < $min) {
            $problem = 'Minimum order is ' . format_number($min) . ' ' . $row['unit'] . '.';
        }

        $row['cart_qty']   = $qty;
        $row['unit_price'] = $price;
        $row['subtotal']   = round($qty * $price, 2);
        $row['problem']    = $problem;
        $items[] = $row;
    }
    $stmt->close();

    // Remove products that do not exist any more
    foreach ($ids as $id) {
        if (!in_array($id, $found, true)) {
            unset($_SESSION['cart'][$id]);
        }
    }

    return $items;
}

// Group the cart items by farmer: farmer_id => [name, items]
function cart_group_by_farmer(array $items)
{
    $groups = [];
    foreach ($items as $item) {
        $farmer_id = (int) $item['farmer_id'];
        if (!isset($groups[$farmer_id])) {
            $groups[$farmer_id] = [
                'name'  => !empty($item['business_name']) ? $item['business_name'] : $item['farmer_name'],
                'items' => [],
            ];
        }
        $groups[$farmer_id]['items'][] = $item;
    }
    return $groups;
}

// Subtotal, delivery fee, total and whether any item has a problem
function cart_totals(array $items, array $groups)
{
    $subtotal    = 0;
    $has_problem = false;
    foreach ($items as $item) {
        $subtotal += $item['subtotal'];
        if ($item['problem'] !== '') {
            $has_problem = true;
        }
    }

    $delivery_fee = DELIVERY_FEE * count($groups);

    return [
        'subtotal'     => $subtotal,
        'farmers'      => count($groups),
        'delivery_fee' => $delivery_fee,
        'total'        => $subtotal + $delivery_fee,
        'has_problem'  => $has_problem,
    ];
}