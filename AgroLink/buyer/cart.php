<?php
// =====================================================
// Cart page for buyers (SRS FR-09, FR-10, FR-17)
// Add, change quantity and remove items. The right side
// collects delivery details and the payment method, and
// sends them to buyer/checkout.php.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_role(['buyer']);

$buyer_id = current_user_id();

// ---------- Cart actions (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action     = $_POST['action'] ?? '';
    $product_id = (int) ($_POST['product_id'] ?? 0);

    if ($action === 'add') {
        // Add from the product details page
        $product = cart_find_product($conn, $product_id);
        $qty     = filter_var($_POST['quantity'] ?? '', FILTER_VALIDATE_FLOAT);

        if (!product_is_available($product)) {
            $_SESSION['flash_error'] = 'This product is not available.';
            header('Location: ' . BASE_URL . 'marketplace.php');
            exit;
        }

        $stock    = (float) $product['quantity'];
        $min      = min((float) $product['min_order_qty'], $stock);
        $existing = (float) ($_SESSION['cart'][$product_id] ?? 0);

        if ($qty === false || $qty <= 0) {
            $_SESSION['flash_error'] = 'Please enter a valid quantity.';
        } elseif ($existing == 0 && $qty < $min) {
            $_SESSION['flash_error'] = 'The minimum order is ' . format_number($min) . ' ' . $product['unit'] . '.';
        } else {
            $new_qty = $existing + $qty;
            if ($new_qty > $stock) {
                $new_qty = $stock;
                $_SESSION['flash_success'] = 'Quantity was limited to the available stock.';
            } else {
                $_SESSION['flash_success'] = 'Added to your cart.';
            }
            $_SESSION['cart'][$product_id] = round($new_qty, 2);
        }

    } elseif ($action === 'update') {
        // Change the quantity of an item (typed value, or the - / + buttons)
        $product = cart_find_product($conn, $product_id);
        $typed   = filter_var($_POST['quantity'] ?? '', FILTER_VALIDATE_FLOAT);
        $step    = (float) ($_POST['step'] ?? 0);

        if (!isset($_SESSION['cart'][$product_id])) {
            // nothing to change
        } elseif (!product_is_available($product)) {
            unset($_SESSION['cart'][$product_id]);
            $_SESSION['flash_error'] = 'The product is no longer available and was removed.';
        } else {
            $stock   = (float) $product['quantity'];
            $min     = min((float) $product['min_order_qty'], $stock);
            $current = ($typed === false) ? (float) $_SESSION['cart'][$product_id] : $typed;
            $new_qty = max($min, min($stock, $current + $step));
            $_SESSION['cart'][$product_id] = round($new_qty, 2);
        }

    } elseif ($action === 'remove') {
        unset($_SESSION['cart'][$product_id]);
        $_SESSION['flash_success'] = 'Item removed from your cart.';
    }

    // Redirect so that refreshing the page does not repeat the action
    header('Location: ' . BASE_URL . 'buyer/cart.php');
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Load the cart ----------
$items  = cart_load($conn);
$groups = cart_group_by_farmer($items);
$totals = cart_totals($items, $groups);

// ---------- Buyer details to pre-fill the delivery form ----------
$stmt = $conn->prepare('SELECT address, phone FROM users WHERE user_id = ?');
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$buyer = $stmt->get_result()->fetch_assoc();
$stmt->close();

$checkout_ready = file_exists(__DIR__ . '/checkout.php');
$can_order      = !empty($items) && !$totals['has_problem'] && $checkout_ready;

$page_title = 'Your cart';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <p class="eyebrow mb-1">Checkout</p>
    <div class="d-flex align-items-baseline flex-wrap gap-3 mb-4">
        <h1 class="mb-0">Your cart</h1>
        <?php if (!empty($items)): ?>
            <span class="text-muted-ag small">
                <?php echo count($items); ?> item<?php echo (count($items) === 1) ? '' : 's'; ?>
                from <?php echo $totals['farmers']; ?> farmer<?php echo ($totals['farmers'] === 1) ? '' : 's'; ?>
            </span>
        <?php endif; ?>
    </div>

    <?php if ($success_message !== ''): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
    <?php endif; ?>
    <?php if ($error_message !== ''): ?>
        <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
    <?php endif; ?>

    <?php if (empty($items)): ?>
        <div class="empty-box">
            <i class="bi bi-cart3 fs-2 d-block mb-2"></i>
            Your cart is empty.
            <div class="mt-3">
                <a href="<?php echo BASE_URL; ?>marketplace.php" class="btn btn-agro">Browse the marketplace</a>
            </div>
        </div>

    <?php else: ?>
    <div class="row g-4">

        <!-- ========== Cart items ========== -->
        <div class="col-lg-8">
            <?php foreach ($groups as $group): ?>
                <div class="cart-group-title">Sold by <?php echo htmlspecialchars($group['name']); ?></div>

                <?php foreach ($group['items'] as $item): ?>
                    <?php
                        $pid   = (int) $item['product_id'];
                        $image = !empty($item['image_path'])
                            ? BASE_URL . $item['image_path']
                            : BASE_URL . 'assets/images/market-mix.jpg';
                        $stock = (float) $item['quantity'];
                        $min   = min((float) $item['min_order_qty'], $stock);
                    ?>
                    <div class="cart-item <?php echo ($item['problem'] !== '') ? 'has-problem' : ''; ?>">
                        <a href="<?php echo BASE_URL; ?>product.php?id=<?php echo $pid; ?>">
                            <img class="cart-thumb" src="<?php echo htmlspecialchars($image); ?>"
                                 alt="<?php echo htmlspecialchars($item['name']); ?>">
                        </a>

                        <div class="cart-info">
                            <div class="cart-name"><?php echo htmlspecialchars($item['name']); ?></div>
                            <div class="cart-meta">
                                <?php echo money($item['unit_price']); ?> / <?php echo htmlspecialchars($item['unit']); ?>
                            </div>
                            <?php if ($item['quality_status'] === 'verified'): ?>
                                <span class="badge-verified"><i class="bi bi-check-lg"></i> Verified</span>
                            <?php endif; ?>
                            <?php if ($item['problem'] !== ''): ?>
                                <div class="cart-problem"><?php echo htmlspecialchars($item['problem']); ?></div>
                            <?php endif; ?>
                        </div>

                        <!-- Quantity: the first (hidden) button makes the Enter key just save the typed value -->
                        <form method="post" action="" class="qty-box sm">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                            <button type="submit" name="step" value="0" class="d-none" tabindex="-1" aria-hidden="true"></button>
                            <button type="submit" name="step" value="-1" aria-label="Decrease">&minus;</button>
                            <input type="number" name="quantity"
                                   value="<?php echo htmlspecialchars(format_number($item['cart_qty'])); ?>"
                                   min="<?php echo htmlspecialchars((string) $min); ?>"
                                   max="<?php echo htmlspecialchars((string) $stock); ?>"
                                   step="0.01" onchange="this.form.submit()">
                            <button type="submit" name="step" value="1" aria-label="Increase">+</button>
                        </form>

                        <div class="cart-price">
                            <div class="amount"><?php echo money($item['subtotal']); ?></div>
                            <form method="post" action="" class="m-0">
                                <input type="hidden" name="action" value="remove">
                                <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                <button type="submit" class="btn btn-link text-danger p-0 small text-decoration-none">Remove</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <div class="note-box mt-3">
                Stock is checked again when you place the order. Quantities above available stock are blocked with a clear message.
            </div>
        </div>

        <!-- ========== Delivery and payment ========== -->
        <div class="col-lg-4">
            <div class="dash-card cart-panel">
                <div class="dash-card-title">Delivery &amp; payment</div>

                <form method="post" action="<?php echo BASE_URL; ?>buyer/checkout.php" id="checkoutForm">
                    <!-- Filled by the demo payment window (Step 51) -->
                    <input type="hidden" name="demo_provider" id="demoProvider" value="">
                    <input type="hidden" name="demo_account" id="demoAccount" value="">

                    <div class="mb-3">
                        <label class="form-label" for="delivery_address">Delivery address</label>
                        <input type="text" class="form-control" id="delivery_address" name="delivery_address"
                               maxlength="255" required placeholder="House 12, Zindabazar, Sylhet"
                               value="<?php echo htmlspecialchars($buyer['address'] ?? ''); ?>">
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="contact_phone">Contact number</label>
                        <input type="text" class="form-control" id="contact_phone" name="contact_phone"
                               maxlength="20" required placeholder="017XXXXXXXX"
                               value="<?php echo htmlspecialchars($buyer['phone'] ?? ''); ?>">
                    </div>

                    <div class="form-label">Payment method</div>
                    <label class="pay-option">
                        <input type="radio" name="payment_method" value="cod" checked>
                        <span>
                            <span class="pay-title d-block">Cash on Delivery</span>
                            <span class="pay-text">Pay when the order arrives</span>
                        </span>
                    </label>
                    <label class="pay-option">
                        <input type="radio" name="payment_method" value="demo_online">
                        <span>
                            <span class="pay-title d-block">Demo Online Payment</span>
                            <span class="pay-text">bKash, Nagad, Rocket or bank. Simulated only &ndash; no real money is charged.</span>
                        </span>
                    </label>

                    <div class="mt-3">
                        <div class="summary-row">
                            <span class="text-muted-ag">Subtotal</span>
                            <span><?php echo money($totals['subtotal']); ?></span>
                        </div>
                        <div class="summary-row">
                            <span class="text-muted-ag">
                                Delivery fee
                                <small>(<?php echo money(DELIVERY_FEE); ?> &times; <?php echo $totals['farmers']; ?> farmer<?php echo ($totals['farmers'] === 1) ? '' : 's'; ?>)</small>
                            </span>
                            <span><?php echo money($totals['delivery_fee']); ?></span>
                        </div>
                        <div class="summary-total">
                            <span>Total</span>
                            <span class="amount"><?php echo money($totals['total']); ?></span>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-agro w-100 py-2 mt-3" <?php echo $can_order ? '' : 'disabled'; ?>>
                        Place Order
                    </button>

                    <?php if ($totals['has_problem']): ?>
                        <div class="form-hint text-danger mt-2">Please fix the items marked in red before placing the order.</div>
                    <?php elseif (!$checkout_ready): ?>
                        <div class="form-hint mt-2">Placing orders is built in the next step.</div>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>

    <!-- ========== Demo payment window (Step 51) ==========
         A simulation of a mobile banking payment. Nothing is sent anywhere:
         after "Pay" the order form is submitted with the chosen provider. -->
    <div class="modal fade" id="demoPayModal" data-bs-backdrop="static" tabindex="-1" aria-labelledby="demoPayTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content demo-pay">

                <!-- Step 1: choose the provider and enter the number -->
                <div id="demoPayForm">
                    <div class="modal-header">
                        <h2 class="modal-title h5" id="demoPayTitle">Online payment <span class="demo-tag ms-1">Demo</span></h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="form-label">Pay with</div>
                        <div class="demo-pay-providers">
                            <label class="demo-pay-provider">
                                <input type="radio" name="demo_pay_provider" value="bkash" checked>
                                <span class="demo-pay-badge pay-bkash">b</span>
                                <span>bKash</span>
                            </label>
                            <label class="demo-pay-provider">
                                <input type="radio" name="demo_pay_provider" value="nagad">
                                <span class="demo-pay-badge pay-nagad">N</span>
                                <span>Nagad</span>
                            </label>
                            <label class="demo-pay-provider">
                                <input type="radio" name="demo_pay_provider" value="rocket">
                                <span class="demo-pay-badge pay-rocket">R</span>
                                <span>Rocket</span>
                            </label>
                            <label class="demo-pay-provider">
                                <input type="radio" name="demo_pay_provider" value="bank">
                                <span class="demo-pay-badge pay-bank"><i class="bi bi-bank"></i></span>
                                <span>Bank</span>
                            </label>
                        </div>

                        <div class="mt-3">
                            <label class="form-label" for="demoPayNumber" id="demoPayNumberLabel">bKash account number</label>
                            <input type="text" class="form-control" id="demoPayNumber" inputmode="numeric"
                                   maxlength="20" autocomplete="off" placeholder="01XXXXXXXXX">
                            <div class="invalid-feedback" id="demoPayError">Please enter a valid number.</div>
                        </div>

                        <div class="mt-3">
                            <label class="form-label" for="demoPayAmount">Amount</label>
                            <input type="text" class="form-control" id="demoPayAmount" readonly
                                   value="BDT <?php echo number_format((float) $totals['total'], 2); ?>">
                        </div>

                        <p class="form-hint mt-3 mb-0">
                            This is a demo. No PIN is needed and no real money is charged.
                        </p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-agro" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-agro" id="demoPayButton">
                            Pay <?php echo money($totals['total']); ?>
                        </button>
                    </div>
                </div>

                <!-- Step 2: processing -->
                <div id="demoPayBusy" class="demo-pay-state d-none">
                    <div class="spinner-border text-success mb-3" role="status" aria-hidden="true"></div>
                    <div class="fw-semibold">Processing payment&hellip;</div>
                </div>

                <!-- Step 3: done -->
                <div id="demoPayDone" class="demo-pay-state d-none">
                    <div class="demo-pay-check"><i class="bi bi-check-lg"></i></div>
                    <div class="h5 mb-1">Payment complete</div>
                    <div class="text-muted-ag small" id="demoPayDoneText"></div>
                    <div class="text-muted-ag small mt-2">Placing your order&hellip;</div>
                </div>

            </div>
        </div>
    </div>

    <script>
    // Demo payment window (Step 51). Runs after Bootstrap is loaded in the footer.
    document.addEventListener('DOMContentLoaded', function () {
        var form      = document.getElementById('checkoutForm');
        var modalEl   = document.getElementById('demoPayModal');
        if (!form || !modalEl || typeof bootstrap === 'undefined') {
            return;
        }

        var modal     = new bootstrap.Modal(modalEl);
        var number    = document.getElementById('demoPayNumber');
        var label     = document.getElementById('demoPayNumberLabel');
        var payButton = document.getElementById('demoPayButton');
        var paid      = false;

        var providers = {
            bkash:  { name: 'bKash',  label: 'bKash account number',  hint: '01XXXXXXXXX',   pattern: /^01[3-9][0-9]{8}$/ },
            nagad:  { name: 'Nagad',  label: 'Nagad account number',  hint: '01XXXXXXXXX',   pattern: /^01[3-9][0-9]{8}$/ },
            rocket: { name: 'Rocket', label: 'Rocket account number', hint: '01XXXXXXXXXX',  pattern: /^01[3-9][0-9]{8,9}$/ },
            bank:   { name: 'Bank',   label: 'Bank account number',   hint: 'Account number', pattern: /^[0-9]{8,20}$/ }
        };

        function chosenProvider() {
            var checked = modalEl.querySelector('input[name="demo_pay_provider"]:checked');
            return checked ? checked.value : 'bkash';
        }

        function showStep(id) {
            ['demoPayForm', 'demoPayBusy', 'demoPayDone'].forEach(function (step) {
                document.getElementById(step).classList.toggle('d-none', step !== id);
            });
        }

        // Change the label and placeholder with the provider
        modalEl.querySelectorAll('input[name="demo_pay_provider"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                var p = providers[chosenProvider()];
                label.textContent  = p.label;
                number.placeholder = p.hint;
                number.classList.remove('is-invalid');
            });
        });

        // Place Order with "Demo Online Payment" opens the window first
        form.addEventListener('submit', function (event) {
            var method = form.querySelector('input[name="payment_method"]:checked');
            if (paid || !method || method.value !== 'demo_online') {
                return;
            }
            event.preventDefault();
            showStep('demoPayForm');
            modal.show();
        });

        payButton.addEventListener('click', function () {
            var key   = chosenProvider();
            var value = number.value.replace(/[\s-]/g, '');

            if (!providers[key].pattern.test(value)) {
                number.classList.add('is-invalid');
                number.focus();
                return;
            }
            number.classList.remove('is-invalid');

            document.getElementById('demoProvider').value = key;
            document.getElementById('demoAccount').value  = value;

            showStep('demoPayBusy');
            setTimeout(function () {
                document.getElementById('demoPayDoneText').textContent =
                    providers[key].name + ' \u00b7 ' + value.slice(0, 3) + '\u2022\u2022\u2022\u2022' + value.slice(-3);
                showStep('demoPayDone');

                setTimeout(function () {
                    paid = true;
                    form.submit();
                }, 1200);
            }, 1500);
        });
    });
    </script>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>