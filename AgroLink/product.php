<?php
// =====================================================
// Product details page (public) - SRS FR-08
// Shows product, seller, quality report and reviews.
// Only active and verified products are public. The owner
// farmer and admins may preview other products.
// =====================================================

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

// Show 45 instead of 45.00, but keep 45.50 as it is
if (!function_exists('format_number')) {
    function format_number($value)
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}

$product_id = (int) ($_GET['id'] ?? 0);

// ---------- Load the product with its category, seller and quality record ----------
$stmt = $conn->prepare(
    "SELECT p.*, c.category_name,
            u.full_name AS farmer_name, u.business_name, u.created_at AS farmer_joined,
            COALESCE(qr.status, 'pending') AS quality_status,
            qr.grade, qr.notes, qr.verified_at,
            v.full_name AS verifier_name,
            (SELECT AVG(r.rating) FROM reviews r WHERE r.product_id = p.product_id) AS avg_rating,
            (SELECT COUNT(*) FROM reviews r WHERE r.product_id = p.product_id) AS review_count,
            (SELECT COUNT(*) FROM products p2
             WHERE p2.farmer_id = p.farmer_id AND p2.is_active = 1) AS listing_count
     FROM products p
     JOIN categories c           ON c.category_id = p.category_id
     JOIN users u                ON u.user_id     = p.farmer_id
     LEFT JOIN quality_records qr ON qr.product_id = p.product_id
     LEFT JOIN users v           ON v.user_id     = qr.verifier_id
     WHERE p.product_id = ?"
);
$stmt->bind_param('i', $product_id);
$stmt->execute();
$product = $stmt->get_result()->fetch_assoc();
$stmt->close();

// ---------- Who may see this product? ----------
$is_public  = $product
    && (int) $product['is_active'] === 1
    && $product['quality_status'] === 'verified';
$is_owner   = $product && is_logged_in() && current_user_id() === (int) $product['farmer_id'];
$is_admin   = is_logged_in() && current_role() === 'admin';
$can_see    = $product && ($is_public || $is_owner || $is_admin);

if (!$can_see) {
    http_response_code(404);
    $page_title = 'Product not found';
    $active_nav = 'marketplace';
    require_once __DIR__ . '/includes/header.php';
    echo '<div class="container py-5 text-center">'
       . '<h1>Product not available</h1>'
       . '<p class="text-muted-ag">This product does not exist or is not available right now.</p>'
       . '<a href="' . BASE_URL . 'marketplace.php" class="btn btn-agro">Back to Marketplace</a>'
       . '</div>';
    require_once __DIR__ . '/includes/footer.php';
    exit;
}

// ---------- Load the latest reviews ----------
$stmt = $conn->prepare(
    'SELECT r.rating, r.comment, r.created_at, b.full_name, b.business_name
     FROM reviews r
     JOIN users b ON b.user_id = r.buyer_id
     WHERE r.product_id = ?
     ORDER BY r.created_at DESC
     LIMIT 10'
);
$stmt->bind_param('i', $product_id);
$stmt->execute();
$reviews = $stmt->get_result();
$stmt->close();

// ---------- Values used in the page ----------
$image = !empty($product['image_path'])
    ? BASE_URL . $product['image_path']
    : BASE_URL . 'assets/images/market-mix.jpg';

$price     = (float) $product['price'];
$stock     = (float) $product['quantity'];
$unit      = $product['unit'];
$min_order = min((float) $product['min_order_qty'], $stock);
$status    = $product['quality_status'];

$seller_name = !empty($product['business_name']) ? $product['business_name'] : $product['farmer_name'];
$seller_initials = '';
foreach (array_slice(explode(' ', trim($seller_name)), 0, 2) as $part) {
    $seller_initials .= mb_strtoupper(mb_substr($part, 0, 1));
}

$review_count = (int) $product['review_count'];

// Can the current visitor order this product?
$is_buyer  = is_logged_in() && current_role() === 'buyer';
$can_order = $is_public && $stock > 0;
$cart_ready = file_exists(__DIR__ . '/buyer/cart.php');

// Has this buyer saved the product to favorites?
$is_favorite = false;
if ($is_buyer) {
    $stmt = $conn->prepare('SELECT 1 FROM favorites WHERE buyer_id = ? AND product_id = ?');
    $buyer_id = current_user_id();
    $stmt->bind_param('ii', $buyer_id, $product_id);
    $stmt->execute();
    $is_favorite = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
}
$page_title = $product['name'];
$active_nav = 'marketplace';
require_once __DIR__ . '/includes/header.php';
?>

<div class="container py-4">

    <?php if (!$is_public): ?>
        <div class="alert alert-warning">
            This listing is not public yet (quality status: <?php echo htmlspecialchars(ucfirst($status)); ?>
            <?php echo ((int) $product['is_active'] === 0) ? ', deactivated' : ''; ?>).
            Only you and the administrators can see this preview.
        </div>
    <?php endif; ?>

    <!-- Breadcrumb -->
    <div class="crumbs">
        <a href="<?php echo BASE_URL; ?>marketplace.php">Marketplace</a> /
        <a href="<?php echo BASE_URL; ?>marketplace.php?category=<?php echo (int) $product['category_id']; ?>">
            <?php echo htmlspecialchars($product['category_name']); ?></a> /
        <?php echo htmlspecialchars($product['name']); ?>
    </div>

    <div class="row g-5">

        <!-- ========== Image ========== -->
        <div class="col-lg-6">
            <div class="detail-img-wrap">
                <img src="<?php echo htmlspecialchars($image); ?>" alt="<?php echo htmlspecialchars($product['name']); ?>">
                <?php if ($status === 'verified'): ?>
                    <span class="quality-tag"><i class="bi bi-check-lg"></i> Quality Verified</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- ========== Details ========== -->
        <div class="col-lg-6">
            <span class="eyebrow"><?php echo htmlspecialchars($product['category_name']); ?></span>
            <h1 class="detail-name"><?php echo htmlspecialchars($product['name']); ?></h1>

            <div class="small mb-3">
                <?php if ($review_count > 0): ?>
                    <strong>&#9733; <?php echo number_format((float) $product['avg_rating'], 1); ?></strong>
                    <span class="text-muted-ag">(<?php echo $review_count; ?> review<?php echo ($review_count === 1) ? '' : 's'; ?>)</span>
                <?php else: ?>
                    <span class="text-muted-ag">No reviews yet</span>
                <?php endif; ?>
                <span class="text-muted-ag"> &middot; <?php echo htmlspecialchars($product['location']); ?></span>
            </div>

            <div class="detail-price mb-3">&#2547;<?php echo format_number($price); ?>
                <small>/ <?php echo htmlspecialchars($unit); ?></small></div>

            <div class="d-flex flex-wrap gap-2 mb-3">
                <?php if ($status === 'verified'): ?>
                    <span class="info-pill green">
                        <i class="bi bi-check-lg"></i> Verified<?php echo !empty($product['grade']) ? ' &middot; Grade ' . htmlspecialchars($product['grade']) : ''; ?>
                    </span>
                <?php else: ?>
                    <span class="info-pill outline"><?php echo htmlspecialchars(ucfirst($status)); ?></span>
                <?php endif; ?>

                <?php if ($stock > 0): ?>
                    <span class="info-pill outline"><?php echo format_number($stock); ?> <?php echo htmlspecialchars($unit); ?> in stock</span>
                <?php else: ?>
                    <span class="info-pill outline text-danger">Out of stock</span>
                <?php endif; ?>
            </div>

            <?php if (!empty($product['description'])): ?>
                <p class="text-muted-ag small"><?php echo nl2br(htmlspecialchars($product['description'])); ?></p>
            <?php endif; ?>

            <!-- ===== Order box ===== -->
            <?php if (!$can_order): ?>
                <div class="note-box mb-3">
                    <?php echo ($stock <= 0 && $is_public) ? 'This product is out of stock.' : 'This product cannot be ordered right now.'; ?>
                </div>

            <?php elseif (!is_logged_in()): ?>
                <div class="note-box mb-3">
                    Please log in as a buyer to order this product.
                    <div class="mt-2">
                        <a href="<?php echo BASE_URL; ?>auth/login.php" class="btn btn-agro btn-sm-agro">Log in</a>
                        <a href="<?php echo BASE_URL; ?>auth/register.php" class="btn btn-outline-agro btn-sm-agro">Create account</a>
                    </div>
                </div>

            <?php elseif (!$is_buyer): ?>
                <div class="note-box mb-3">Only buyers can place orders.</div>

            <?php else: ?>
                <form method="post" action="<?php echo BASE_URL; ?>buyer/cart.php" class="mb-3">
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="product_id" value="<?php echo (int) $product['product_id']; ?>">

                    <div id="orderBox"
                         data-price="<?php echo htmlspecialchars((string) $price); ?>"
                         data-min="<?php echo htmlspecialchars((string) $min_order); ?>"
                         data-max="<?php echo htmlspecialchars((string) $stock); ?>">

                        <div class="small fw-semibold mb-2">Quantity</div>
                        <div class="d-flex align-items-center flex-wrap gap-3 mb-3">
                            <div class="qty-box">
                                <button type="button" id="qtyMinus" aria-label="Decrease">&minus;</button>
                                <input type="number" id="quantity" name="quantity"
                                       value="<?php echo htmlspecialchars(format_number($min_order)); ?>"
                                       min="<?php echo htmlspecialchars((string) $min_order); ?>"
                                       max="<?php echo htmlspecialchars((string) $stock); ?>"
                                       step="0.01">
                                <button type="button" id="qtyPlus" aria-label="Increase">+</button>
                            </div>
                            <span class="small text-muted-ag">
                                <?php echo htmlspecialchars($unit); ?> &middot;
                                minimum order <?php echo format_number($min_order); ?> <?php echo htmlspecialchars($unit); ?>
                            </span>
                        </div>

                        <div class="d-flex align-items-baseline gap-3 mb-3">
                            <span class="small text-muted-ag">Total</span>
                            <span class="fs-4 fw-bold" id="orderTotal"></span>
                        </div>
                    </div>

                    <?php if ($cart_ready): ?>
                        <div class="d-flex gap-2">
                            <button type="submit" name="go" value="cart" class="btn btn-agro px-4 py-2">Add to Cart</button>
                            <button type="submit" name="go" value="checkout" class="btn btn-lime px-4 py-2">Buy Now</button>
                        </div>
                    <?php else: ?>
                        <div class="d-flex gap-2">
                            <span class="btn btn-agro px-4 py-2 btn-disabled-look">Add to Cart</span>
                            <span class="btn btn-lime px-4 py-2 btn-disabled-look">Buy Now</span>
                        </div>
                        <div class="form-hint mt-2">The cart is built in the next step.</div>
                    <?php endif; ?>
                </form>
               <?php endif; ?>

            <!-- ===== Save to favorites (buyers only) ===== -->
            <?php if ($is_buyer && $is_public): ?>
                <form method="post" action="<?php echo BASE_URL; ?>buyer/favorites.php" class="mb-3">
                    <input type="hidden" name="action" value="<?php echo $is_favorite ? 'remove' : 'add'; ?>">
                    <input type="hidden" name="product_id" value="<?php echo (int) $product['product_id']; ?>">
                    <input type="hidden" name="back" value="product">
                    <button type="submit" class="btn btn-outline-agro btn-sm-agro">
                        <?php if ($is_favorite): ?>
                            <i class="bi bi-heart-fill text-danger"></i> Saved to favorites
                        <?php else: ?>
                            <i class="bi bi-heart"></i> Save to favorites
                        <?php endif; ?>
                    </button>
                </form>
            <?php endif; ?>

            <!-- ===== Seller card ===== -->
            <div class="seller-card">
                <span class="seller-avatar"><?php echo htmlspecialchars($seller_initials); ?></span>
                <div>
                    <div class="fw-semibold"><?php echo htmlspecialchars($seller_name); ?></div>
                    <div class="small text-muted-ag">
                        <?php if (!empty($product['business_name'])): ?>
                            <?php echo htmlspecialchars($product['farmer_name']); ?> &middot;
                        <?php endif; ?>
                        Joined <?php echo date('Y', strtotime($product['farmer_joined'])); ?> &middot;
                        <?php echo (int) $product['listing_count']; ?> listing<?php echo ((int) $product['listing_count'] === 1) ? '' : 's'; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ========== Tabs ========== -->
    <div class="mt-5">
        <ul class="nav detail-tabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-description"
                        type="button" role="tab">Description</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-quality"
                        type="button" role="tab">Quality report</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-reviews"
                        type="button" role="tab">Reviews (<?php echo $review_count; ?>)</button>
            </li>
        </ul>

        <div class="tab-content pt-4">

            <!-- Description -->
            <div class="tab-pane fade show active" id="tab-description" role="tabpanel">
                <div class="dash-card">
                    <?php if (!empty($product['description'])): ?>
                        <p class="mb-0"><?php echo nl2br(htmlspecialchars($product['description'])); ?></p>
                    <?php else: ?>
                        <p class="mb-0 text-muted-ag">The farmer has not added a description.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Quality report -->
            <div class="tab-pane fade" id="tab-quality" role="tabpanel">
                <div class="dash-card" style="max-width: 560px;">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div class="dash-card-title mb-0">Quality report</div>
                        <span class="status-badge status-<?php echo htmlspecialchars($status); ?>">
                            <?php echo htmlspecialchars(ucfirst($status)); ?>
                        </span>
                    </div>

                    <?php if ($status === 'pending'): ?>
                        <p class="small text-muted-ag mb-0">This product has not been checked yet.</p>
                    <?php else: ?>
                        <div class="report-row">
                            <span>Grade</span>
                            <strong><?php echo !empty($product['grade']) ? htmlspecialchars($product['grade']) : '-'; ?></strong>
                        </div>
                        <div class="report-row">
                            <span>Checked by</span>
                            <strong><?php echo !empty($product['verifier_name']) ? htmlspecialchars($product['verifier_name']) : '-'; ?></strong>
                        </div>
                        <div class="report-row">
                            <span>Date</span>
                            <strong><?php echo !empty($product['verified_at']) ? date('d M Y', strtotime($product['verified_at'])) : '-'; ?></strong>
                        </div>
                        <div class="report-row">
                            <span>Notes</span>
                            <strong><?php echo !empty($product['notes']) ? htmlspecialchars($product['notes']) : '-'; ?></strong>
                        </div>
                    <?php endif; ?>
                    <p class="form-hint mt-3 mb-0">The result is recorded by the verifier. The system does not test products itself.</p>
                </div>
            </div>

            <!-- Reviews -->
            <div class="tab-pane fade" id="tab-reviews" role="tabpanel">
                <div style="max-width: 640px;">
                    <?php if ($reviews->num_rows === 0): ?>
                        <div class="empty-box">No reviews yet. Buyers can review a product after their order is delivered.</div>
                    <?php else: ?>
                        <?php while ($r = $reviews->fetch_assoc()): ?>
                            <div class="review-item">
                                <div class="d-flex justify-content-between">
                                    <strong class="small">
                                        <?php echo htmlspecialchars(!empty($r['business_name']) ? $r['business_name'] : $r['full_name']); ?>
                                    </strong>
                                    <span class="stars">
                                        <?php echo str_repeat('&#9733;', (int) $r['rating']) . str_repeat('&#9734;', 5 - (int) $r['rating']); ?>
                                    </span>
                                </div>
                                <?php if (!empty($r['comment'])): ?>
                                    <div class="small text-muted-ag mt-1"><?php echo nl2br(htmlspecialchars($r['comment'])); ?></div>
                                <?php endif; ?>
                                <div class="form-hint mt-1"><?php echo date('d M Y', strtotime($r['created_at'])); ?></div>
                            </div>
                        <?php endwhile; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="<?php echo BASE_URL; ?>assets/js/product-detail.js"></script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>