<?php
// =====================================================
// Buyer: my favorite products (additional feature)
//  - POST action=add / remove saves or removes a favorite
//    (sent from the product page or from this page)
//  - GET shows the saved products as cards
// Table: favorites (favorite_id, buyer_id, product_id, created_at)
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_role(['buyer']);

$buyer_id = current_user_id();
$page_url = BASE_URL . 'buyer/favorites.php';

// ---------- Add / remove (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action     = $_POST['action'] ?? '';
    $product_id = (int) ($_POST['product_id'] ?? 0);
    $back       = $_POST['back'] ?? '';

    // Where to go afterwards: only these two places are allowed
    $redirect = ($back === 'product' && $product_id > 0)
        ? BASE_URL . 'product.php?id=' . $product_id
        : $page_url;

    if ($product_id <= 0 || !in_array($action, ['add', 'remove'], true)) {
        $_SESSION['flash_error'] = 'Invalid request.';

    } elseif ($action === 'add') {
        // Only products that are public (active and verified) can be saved
        $stmt = $conn->prepare(
            "SELECT p.name
             FROM products p
             JOIN quality_records q ON q.product_id = p.product_id
             WHERE p.product_id = ? AND p.is_active = 1 AND q.status = 'verified'"
        );
        $stmt->bind_param('i', $product_id);
        $stmt->execute();
        $product = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$product) {
            $_SESSION['flash_error'] = 'This product is not available.';
        } else {
            // INSERT IGNORE: saving the same product twice does nothing (unique key)
            $stmt = $conn->prepare('INSERT IGNORE INTO favorites (buyer_id, product_id) VALUES (?, ?)');
            $stmt->bind_param('ii', $buyer_id, $product_id);
            $stmt->execute();
            $stmt->close();
            $_SESSION['flash_success'] = '"' . $product['name'] . '" was saved to your favorites.';
        }

    } else {
        $stmt = $conn->prepare('DELETE FROM favorites WHERE buyer_id = ? AND product_id = ?');
        $stmt->bind_param('ii', $buyer_id, $product_id);
        $stmt->execute();
        $stmt->close();
        $_SESSION['flash_success'] = 'The product was removed from your favorites.';
    }

    // The product page shows no flash messages (the heart button shows the result),
    // so the message is kept only when we return to this page
    if ($redirect !== $page_url) {
        unset($_SESSION['flash_success'], $_SESSION['flash_error']);
    }

    // Redirect so that refreshing the page does not repeat the action
    header('Location: ' . $redirect);
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Load my favorites (newest first) ----------
$stmt = $conn->prepare(
    "SELECT p.product_id, p.name, p.price, p.unit, p.quantity, p.location, p.image_path, p.is_active,
            c.category_name,
            COALESCE(q.status, 'pending') AS quality_status,
            (SELECT AVG(r.rating) FROM reviews r WHERE r.product_id = p.product_id) AS avg_rating
     FROM favorites f
     JOIN products p             ON p.product_id  = f.product_id
     JOIN categories c           ON c.category_id = p.category_id
     LEFT JOIN quality_records q ON q.product_id  = p.product_id
     WHERE f.buyer_id = ?
     ORDER BY f.favorite_id DESC"
);
$stmt->bind_param('i', $buyer_id);
$stmt->execute();
$favorites = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title = 'My favorites';
$active_nav = '';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container py-5">
    <p class="eyebrow mb-1">My account</p>
    <h1 class="mb-1">My favorites</h1>
    <p class="text-muted-ag small mb-4">
        Products you saved for later. Prices and stock are always the current values.
    </p>

    <?php if ($success_message !== ''): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
    <?php endif; ?>
    <?php if ($error_message !== ''): ?>
        <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
    <?php endif; ?>

    <?php if (empty($favorites)): ?>
        <div class="empty-box">
            <i class="bi bi-heart fs-2 d-block mb-2"></i>
            You have not saved any products yet. Tap <strong>Save to favorites</strong> on a product page.
            <div class="mt-3">
                <a href="<?php echo BASE_URL; ?>marketplace.php" class="btn btn-agro">Browse marketplace</a>
            </div>
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($favorites as $p): ?>
                <?php
                    $pid       = (int) $p['product_id'];
                    $available = ((int) $p['is_active'] === 1)
                                 && $p['quality_status'] === 'verified'
                                 && (float) $p['quantity'] > 0;
                    $image = !empty($p['image_path'])
                        ? BASE_URL . $p['image_path']
                        : BASE_URL . 'assets/images/market-mix.jpg';
                ?>
                <div class="col-12 col-sm-6 col-lg-4 col-xl-3">
                    <div class="product-card">
                        <div class="product-img-wrap">
                            <img src="<?php echo htmlspecialchars($image); ?>" alt="<?php echo htmlspecialchars($p['name']); ?>">
                            <?php if ($available): ?>
                                <span class="quality-tag"><i class="bi bi-check-lg"></i> Quality Verified</span>
                            <?php endif; ?>
                        </div>
                        <div class="product-body">
                            <span class="product-cat"><?php echo htmlspecialchars($p['category_name']); ?></span>
                            <h3 class="product-name h6 mt-1 mb-0"><?php echo htmlspecialchars($p['name']); ?></h3>
                            <span class="product-location"><?php echo htmlspecialchars($p['location']); ?></span>

                            <div class="d-flex justify-content-between align-items-center my-3">
                                <span class="product-price">&#2547;<?php echo format_number($p['price']); ?>
                                    <small>/ <?php echo htmlspecialchars($p['unit']); ?></small></span>
                                <?php if ($p['avg_rating'] !== null): ?>
                                    <span class="product-rating">&#9733; <?php echo number_format((float) $p['avg_rating'], 1); ?></span>
                                <?php endif; ?>
                            </div>

                            <div class="mt-auto d-flex gap-2">
                                <?php if ($available): ?>
                                    <a href="<?php echo BASE_URL; ?>product.php?id=<?php echo $pid; ?>"
                                       class="btn btn-outline-agro flex-grow-1">View Product</a>
                                <?php else: ?>
                                    <span class="btn btn-outline-agro flex-grow-1 btn-disabled-look">Not available now</span>
                                <?php endif; ?>
                                <form method="post" action="<?php echo $page_url; ?>" class="m-0">
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                    <button type="submit" class="btn btn-outline-agro" title="Remove from favorites"
                                            aria-label="Remove from favorites">
                                        <i class="bi bi-heart-fill text-danger"></i>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>