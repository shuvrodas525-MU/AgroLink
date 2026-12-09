<?php
// =====================================================
// Home page (public). Shows live data from the database:
//  - hero statistics
//  - latest verified products
// =====================================================

$page_title = 'Home';
$active_nav = 'home';

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/header.php';

// ---------- Statistics for the hero section ----------
$count_products = (int) $conn->query(
    "SELECT COUNT(*) AS total
     FROM products p
     JOIN quality_records q ON q.product_id = p.product_id
     WHERE p.is_active = 1 AND q.status = 'verified'"
)->fetch_assoc()['total'];

$count_farmers = (int) $conn->query(
    "SELECT COUNT(*) AS total FROM users WHERE role = 'farmer' AND status = 'active'"
)->fetch_assoc()['total'];

$count_buyers = (int) $conn->query(
    "SELECT COUNT(*) AS total FROM users WHERE role = 'buyer' AND status = 'active'"
)->fetch_assoc()['total'];

// ---------- Options for the search bar ----------
$categories = $conn->query("SELECT category_id, category_name FROM categories ORDER BY category_name");
$locations  = $conn->query(
    "SELECT DISTINCT location FROM products WHERE is_active = 1 ORDER BY location"
);

// ---------- Latest 4 verified products ----------
$latest = $conn->query(
    "SELECT p.product_id, p.name, p.price, p.unit, p.location, p.image_path,
            c.category_name,
            (SELECT AVG(r.rating) FROM reviews r WHERE r.product_id = p.product_id) AS avg_rating
     FROM products p
     JOIN categories c      ON c.category_id = p.category_id
     JOIN quality_records q ON q.product_id  = p.product_id
     WHERE p.is_active = 1 AND q.status = 'verified'
     ORDER BY p.created_at DESC
     LIMIT 4"
);
?>

<!-- ================= HERO ================= -->
<section class="hero">
    <div class="container">
        <p class="hero-eyebrow">FRESH &bull; VERIFIED &bull; DIRECT</p>
        <h1 class="hero-title">Better food starts<br>with a <span>better connection.</span></h1>
        <p class="hero-text">
            AgroLink connects farmers directly with trusted buyers, bringing fresh
            agricultural products from the field to the market with transparency.
        </p>
        <div class="d-flex align-items-center flex-wrap gap-2">
            <a href="<?php echo BASE_URL; ?>marketplace.php" class="btn btn-lime btn-pill btn-lg">Explore Marketplace &rarr;</a>
            <a href="#how-it-works" class="hero-link">See how it works &#8599;</a>
        </div>

        <div class="hero-stats">
            <div>
                <div class="stat-number"><?php echo $count_products; ?></div>
                <div class="stat-label">Fresh products</div>
            </div>
            <div>
                <div class="stat-number"><?php echo $count_farmers; ?></div>
                <div class="stat-label">Local farmers</div>
            </div>
            <div>
                <div class="stat-number"><?php echo $count_buyers; ?></div>
                <div class="stat-label">Registered buyers</div>
            </div>
        </div>
    </div>
</section>

<!-- ================= TAGLINE STRIP ================= -->
<section class="tagline-strip">
    <div class="container d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-1">
        <p class="tagline-main">Fresh produce. Fair prices. <span>Directly connected.</span></p>
        <p class="tagline-side">Built for farmers, retailers, restaurants and growing businesses.</p>
    </div>
</section>

<!-- ================= MARKETPLACE PREVIEW ================= -->
<section class="container py-5">
    <div class="d-flex justify-content-between align-items-end mb-3">
        <div>
            <p class="eyebrow mb-1">The marketplace</p>
            <h2 class="mb-0">Shop what&rsquo;s fresh.</h2>
        </div>
        <a href="<?php echo BASE_URL; ?>marketplace.php" class="small fw-semibold text-decoration-none">View all products &rarr;</a>
    </div>

    <!-- Search bar (sends the visitor to the marketplace page) -->
    <form action="<?php echo BASE_URL; ?>marketplace.php" method="get" class="search-panel mb-4">
        <div class="row g-2">
            <div class="col-12 col-md">
                <input type="text" name="q" class="form-control" placeholder="Search products, farmers or locations">
            </div>
            <div class="col-6 col-md-auto">
                <select name="category" class="form-select">
                    <option value="">All Categories</option>
                    <?php while ($cat = $categories->fetch_assoc()): ?>
                        <option value="<?php echo (int) $cat['category_id']; ?>">
                            <?php echo htmlspecialchars($cat['category_name']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="col-6 col-md-auto">
                <select name="location" class="form-select">
                    <option value="">Any Location</option>
                    <?php while ($loc = $locations->fetch_assoc()): ?>
                        <option value="<?php echo htmlspecialchars($loc['location']); ?>">
                            <?php echo htmlspecialchars($loc['location']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="col-12 col-md-auto">
                <button type="submit" class="btn btn-agro w-100">Filter</button>
            </div>
        </div>
    </form>

    <?php if ($latest->num_rows === 0): ?>
        <div class="empty-box">
            <i class="bi bi-basket fs-2 d-block mb-2"></i>
            No verified products yet. Products appear here after a farmer lists them and the admin verifies them.
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php while ($p = $latest->fetch_assoc()): ?>
                <?php
                    // Show 45 instead of 45.00, but keep 45.50 as it is
                    $price = (float) $p['price'];
                    $price_text = ($price == floor($price)) ? number_format($price, 0) : number_format($price, 2);
                    $image = !empty($p['image_path'])
                        ? BASE_URL . $p['image_path']
                        : BASE_URL . 'assets/images/market-mix.jpg';
                ?>
                <div class="col-12 col-sm-6 col-lg-3">
                    <div class="product-card">
                        <div class="product-img-wrap">
                            <img src="<?php echo htmlspecialchars($image); ?>" alt="<?php echo htmlspecialchars($p['name']); ?>">
                            <span class="quality-tag"><i class="bi bi-check-lg"></i> Quality Verified</span>
                        </div>
                        <div class="product-body">
                            <span class="product-cat"><?php echo htmlspecialchars($p['category_name']); ?></span>
                            <h3 class="product-name font-serif-off"><?php echo htmlspecialchars($p['name']); ?></h3>
                            <span class="product-location"><?php echo htmlspecialchars($p['location']); ?></span>

                            <div class="d-flex justify-content-between align-items-center my-3">
                                <span class="product-price">&#2547;<?php echo $price_text; ?>
                                    <small>/ <?php echo htmlspecialchars($p['unit']); ?></small></span>
                                <?php if ($p['avg_rating'] !== null): ?>
                                    <span class="product-rating">&#9733; <?php echo number_format((float) $p['avg_rating'], 1); ?></span>
                                <?php endif; ?>
                            </div>

                            <a href="<?php echo BASE_URL; ?>product.php?id=<?php echo (int) $p['product_id']; ?>"
                               class="btn btn-outline-agro w-100 mt-auto">View Product</a>
                        </div>
                    </div>
                </div>
            <?php endwhile; ?>
        </div>
    <?php endif; ?>
</section>

<!-- ================= HOW IT WORKS ================= -->
<section class="process-section" id="how-it-works">
    <div class="container">
        <div class="text-center mb-5">
            <p class="eyebrow mb-1">Simple process</p>
            <h2>From farm to buyer.</h2>
        </div>
        <div class="row g-4">
            <div class="col-6 col-lg-3">
                <div class="process-step">
                    <span class="step-no">01</span>
                    <h3>Farmer lists</h3>
                    <p>Farmers add products, quantity, price and location.</p>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="process-step">
                    <span class="step-no">02</span>
                    <h3>Quality verified</h3>
                    <p>Products receive a clear verification status.</p>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="process-step">
                    <span class="step-no">03</span>
                    <h3>Buyer orders</h3>
                    <p>Buyers discover, compare and place orders.</p>
                </div>
            </div>
            <div class="col-6 col-lg-3">
                <div class="process-step">
                    <span class="step-no">04</span>
                    <h3>Delivered</h3>
                    <p>Logistics partners manage the delivery journey.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ================= WHY AGROLINK ================= -->
<section class="why-section" id="about">
    <div class="container">
        <div class="row g-5 align-items-center">
            <div class="col-lg-6">
                <p class="eyebrow mb-1">Why AgroLink</p>
                <h2 class="mb-3">A marketplace built around trust.</h2>
                <p class="text-muted-ag small mb-4">
                    AgroLink brings farmers and buyers into one organized digital marketplace,
                    helping both sides make better decisions with clear product, quality and
                    order information.
                </p>

                <div class="why-point">
                    <span class="why-no">01</span>
                    <div><strong>Direct farmer connection</strong>
                        <p>Reduce unnecessary middlemen.</p></div>
                </div>
                <div class="why-point">
                    <span class="why-no">02</span>
                    <div><strong>Quality transparency</strong>
                        <p>See verification status before ordering.</p></div>
                </div>
                <div class="why-point">
                    <span class="why-no">03</span>
                    <div><strong>Organized delivery</strong>
                        <p>Keep orders and delivery information together.</p></div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="why-image">
                    <img src="<?php echo BASE_URL; ?>assets/images/fruit-market.jpg" alt="Fresh produce at a market">
                    <div class="why-caption">
                        <strong>Fresh from the market</strong>
                        <span>Real produce. Real people. Real connection.</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>