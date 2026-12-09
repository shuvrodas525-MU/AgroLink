<?php
// =====================================================
// Marketplace (public page) - SRS FR-07, FR-08
// Shows products that are active, in stock and verified.
// Supports keyword search, category / location / price
// filters, sorting and pagination.
// =====================================================

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

$per_page = 6;

// Sort choices: key => [label, ORDER BY part]
$sorts = [
    'newest'     => ['Newest',             'p.created_at DESC, p.product_id DESC'],
    'price_low'  => ['Price: low to high', 'p.price ASC, p.product_id DESC'],
    'price_high' => ['Price: high to low', 'p.price DESC, p.product_id DESC'],
    'rating'     => ['Top rated',          'avg_rating IS NULL, avg_rating DESC, p.product_id DESC'],
];

// ---------- Small helper functions ----------

// Read a text value from the address bar (safe if it is missing or an array)
function get_text($key, $max = 100)
{
    $value = $_GET[$key] ?? '';
    return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
}

// Read a number (0 or more) from the address bar, or null
function get_number($key)
{
    $value = $_GET[$key] ?? '';
    if (!is_string($value) || trim($value) === '') {
        return null;
    }
    $number = filter_var(trim($value), FILTER_VALIDATE_FLOAT);
    return ($number === false || $number < 0) ? null : (float) $number;
}

// Build a marketplace link with some values changed (null removes a value)
function market_url(array $changes = [])
{
    $query = array_merge($_GET, $changes);
    foreach ($query as $key => $value) {
        if ($value === '' || $value === null) {
            unset($query[$key]);
        }
    }
    $text = http_build_query($query);
    return BASE_URL . 'marketplace.php' . ($text !== '' ? '?' . $text : '');
}

// Show 45 instead of 45.00, but keep 45.50 as it is
function format_number($value)
{
    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
}

// ---------- Read the search and filter values ----------
$q           = get_text('q');
$category_id = (int) get_text('category', 10);
$location    = get_text('location');
$min_price   = get_number('min_price');
$max_price   = get_number('max_price');
$sort        = get_text('sort', 20);
$page        = max(1, (int) get_text('page', 6));

if (!isset($sorts[$sort])) {
    $sort = 'newest';
}
if ($min_price !== null && $max_price !== null && $min_price > $max_price) {
    [$min_price, $max_price] = [$max_price, $min_price];
}

// ---------- Build the WHERE part ----------
$from = 'FROM products p
         JOIN categories c      ON c.category_id = p.category_id
         JOIN users u           ON u.user_id     = p.farmer_id
         JOIN quality_records qr ON qr.product_id = p.product_id';

// Only products that are active, in stock and verified
$where  = ["p.is_active = 1", "p.quantity > 0", "qr.status = 'verified'"];
$types  = '';
$params = [];

if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = '(p.name LIKE ? OR p.description LIKE ? OR p.location LIKE ?
                 OR c.category_name LIKE ? OR u.full_name LIKE ? OR u.business_name LIKE ?)';
    for ($i = 0; $i < 6; $i++) {
        $types   .= 's';
        $params[] = $like;
    }
}
if ($category_id > 0) {
    $where[]  = 'p.category_id = ?';
    $types   .= 'i';
    $params[] = $category_id;
}
if ($location !== '') {
    $where[]  = 'p.location = ?';
    $types   .= 's';
    $params[] = $location;
}
if ($min_price !== null) {
    $where[]  = 'p.price >= ?';
    $types   .= 'd';
    $params[] = $min_price;
}
if ($max_price !== null) {
    $where[]  = 'p.price <= ?';
    $types   .= 'd';
    $params[] = $max_price;
}
$where_sql = 'WHERE ' . implode(' AND ', $where);

// ---------- How many products match? ----------
$stmt = $conn->prepare("SELECT COUNT(*) AS total $from $where_sql");
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$total = (int) $stmt->get_result()->fetch_assoc()['total'];
$stmt->close();

$total_pages = max(1, (int) ceil($total / $per_page));
$page        = min($page, $total_pages);
$offset      = ($page - 1) * $per_page;

// ---------- Load the products of this page ----------
$order_sql = $sorts[$sort][1];
$stmt = $conn->prepare(
    "SELECT p.product_id, p.name, p.price, p.unit, p.location, p.image_path,
            c.category_name,
            (SELECT AVG(r.rating) FROM reviews r WHERE r.product_id = p.product_id) AS avg_rating
     $from $where_sql
     ORDER BY $order_sql
     LIMIT ? OFFSET ?"
);
$list_types  = $types . 'ii';
$list_params = array_merge($params, [$per_page, $offset]);
$stmt->bind_param($list_types, ...$list_params);
$stmt->execute();
$products = $stmt->get_result();

// ---------- Categories (with counts) for the filter panel ----------
$categories = [];
$result = $conn->query(
    "SELECT c.category_id, c.category_name, COUNT(p.product_id) AS n
     FROM categories c
     LEFT JOIN products p ON p.category_id = c.category_id
          AND p.is_active = 1 AND p.quantity > 0
          AND EXISTS (SELECT 1 FROM quality_records q
                      WHERE q.product_id = p.product_id AND q.status = 'verified')
     GROUP BY c.category_id, c.category_name
     ORDER BY c.category_name"
);
while ($row = $result->fetch_assoc()) {
    $categories[(int) $row['category_id']] = $row;
}

// ---------- Locations for the filter panel ----------
$locations = [];
$result = $conn->query(
    "SELECT DISTINCT p.location
     FROM products p
     JOIN quality_records q ON q.product_id = p.product_id
     WHERE p.is_active = 1 AND p.quantity > 0 AND q.status = 'verified'
     ORDER BY p.location"
);
while ($row = $result->fetch_assoc()) {
    $locations[] = $row['location'];
}

// ---------- Chips that show the active filters ----------
$chips = [];
if ($q !== '') {
    $chips[] = ['"' . $q . '"', market_url(['q' => null, 'page' => null])];
}
if ($category_id > 0 && isset($categories[$category_id])) {
    $chips[] = [$categories[$category_id]['category_name'], market_url(['category' => null, 'page' => null])];
}
if ($location !== '') {
    $chips[] = [$location, market_url(['location' => null, 'page' => null])];
}
if ($min_price !== null || $max_price !== null) {
    $label = ($min_price !== null ? format_number($min_price) : '0')
           . ' - '
           . ($max_price !== null ? format_number($max_price) : 'any');
    $chips[] = ["\u{09F3} " . $label, market_url(['min_price' => null, 'max_price' => null, 'page' => null])];
}

$page_title = 'Marketplace';
$active_nav = 'marketplace';
require_once __DIR__ . '/includes/header.php';
?>

<!-- ================= TAGLINE STRIP ================= -->
<section class="tagline-strip">
    <div class="container d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-1">
        <p class="tagline-main">Fresh produce. Fair prices. <span>Directly connected.</span></p>
        <p class="tagline-side">Built for farmers, retailers, restaurants and growing businesses.</p>
    </div>
</section>

<section class="container py-5">
    <p class="eyebrow mb-1">The marketplace</p>
    <h1 class="mb-4">Shop what&rsquo;s fresh.</h1>

    <!-- One form holds the search bar and the filter panel -->
    <form method="get" action="<?php echo BASE_URL; ?>marketplace.php">

        <!-- Search bar -->
        <div class="search-panel mb-4">
            <div class="row g-2">
                <div class="col-12 col-md">
                    <input type="text" name="q" class="form-control" maxlength="100"
                           placeholder="Search products, farmers or locations"
                           value="<?php echo htmlspecialchars($q); ?>">
                </div>
                <div class="col-8 col-md-auto">
                    <select name="sort" class="form-select" onchange="this.form.submit()" aria-label="Sort">
                        <?php foreach ($sorts as $key => $info): ?>
                            <option value="<?php echo $key; ?>" <?php echo ($sort === $key) ? 'selected' : ''; ?>>
                                Sort: <?php echo htmlspecialchars($info[0]); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-4 col-md-auto">
                    <button type="submit" class="btn btn-agro w-100">Search</button>
                </div>
            </div>
        </div>

        <div class="row g-4">

            <!-- ========== Filter panel ========== -->
            <div class="col-lg-3">
                <div class="filter-panel">
                    <div class="filter-head">
                        <h2>Filters</h2>
                        <a href="<?php echo BASE_URL; ?>marketplace.php">Clear all</a>
                    </div>

                    <div class="filter-group">
                        <div class="filter-group-title">Category</div>
                        <label class="filter-option">
                            <input type="radio" name="category" value="" <?php echo ($category_id === 0) ? 'checked' : ''; ?>>
                            All categories
                        </label>
                        <?php foreach ($categories as $id => $cat): ?>
                            <label class="filter-option">
                                <input type="radio" name="category" value="<?php echo $id; ?>"
                                    <?php echo ($category_id === $id) ? 'checked' : ''; ?>>
                                <?php echo htmlspecialchars($cat['category_name']); ?>
                                <span class="n"><?php echo (int) $cat['n']; ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="filter-group">
                        <div class="filter-group-title">Price (&#2547;)</div>
                        <div class="price-row">
                            <input type="number" name="min_price" min="0" step="1" placeholder="Min"
                                   value="<?php echo $min_price !== null ? htmlspecialchars(format_number($min_price)) : ''; ?>">
                            <span>&ndash;</span>
                            <input type="number" name="max_price" min="0" step="1" placeholder="Max"
                                   value="<?php echo $max_price !== null ? htmlspecialchars(format_number($max_price)) : ''; ?>">
                        </div>
                    </div>

                    <div class="filter-group">
                        <div class="filter-group-title">Location</div>
                        <label class="filter-option">
                            <input type="radio" name="location" value="" <?php echo ($location === '') ? 'checked' : ''; ?>>
                            Any location
                        </label>
                        <?php foreach ($locations as $loc): ?>
                            <label class="filter-option">
                                <input type="radio" name="location" value="<?php echo htmlspecialchars($loc); ?>"
                                    <?php echo ($location === $loc) ? 'checked' : ''; ?>>
                                <?php echo htmlspecialchars($loc); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <button type="submit" class="btn btn-agro w-100">Apply filters</button>
                </div>
            </div>

            <!-- ========== Results ========== -->
            <div class="col-lg-9">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <strong class="small me-2">
                        <?php echo $total; ?> product<?php echo ($total === 1) ? '' : 's'; ?> found
                    </strong>
                    <?php foreach ($chips as $chip): ?>
                        <a class="chip" href="<?php echo htmlspecialchars($chip[1]); ?>">
                            <?php echo htmlspecialchars($chip[0]); ?> <i class="bi bi-x"></i>
                        </a>
                    <?php endforeach; ?>
                </div>

                <?php if ($total === 0): ?>
                    <div class="empty-box">
                        <i class="bi bi-search fs-2 d-block mb-2"></i>
                        No products match your search.
                        <div class="mt-3">
                            <a href="<?php echo BASE_URL; ?>marketplace.php" class="btn btn-agro">Clear all filters</a>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="row g-4">
                        <?php while ($p = $products->fetch_assoc()): ?>
                            <?php
                                $price = (float) $p['price'];
                                $image = !empty($p['image_path'])
                                    ? BASE_URL . $p['image_path']
                                    : BASE_URL . 'assets/images/market-mix.jpg';
                            ?>
                            <div class="col-12 col-sm-6 col-xl-4">
                                <div class="product-card">
                                    <div class="product-img-wrap">
                                        <img src="<?php echo htmlspecialchars($image); ?>"
                                             alt="<?php echo htmlspecialchars($p['name']); ?>">
                                        <span class="quality-tag"><i class="bi bi-check-lg"></i> Quality Verified</span>
                                    </div>
                                    <div class="product-body">
                                        <span class="product-cat"><?php echo htmlspecialchars($p['category_name']); ?></span>
                                        <h3 class="product-name h6 mt-1 mb-0"><?php echo htmlspecialchars($p['name']); ?></h3>
                                        <span class="product-location"><?php echo htmlspecialchars($p['location']); ?></span>

                                        <div class="d-flex justify-content-between align-items-center my-3">
                                            <span class="product-price">&#2547;<?php echo format_number($price); ?>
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

                    <?php if ($total_pages > 1): ?>
                        <nav class="mt-5" aria-label="Pages">
                            <ul class="pagination page-agro justify-content-center flex-wrap">
                                <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?php echo htmlspecialchars(market_url(['page' => ($page - 1 > 1) ? $page - 1 : null])); ?>">&lsaquo;</a>
                                </li>
                                <?php for ($n = max(1, $page - 2); $n <= min($total_pages, $page + 2); $n++): ?>
                                    <li class="page-item <?php echo ($n === $page) ? 'active' : ''; ?>">
                                        <a class="page-link" href="<?php echo htmlspecialchars(market_url(['page' => ($n > 1) ? $n : null])); ?>"><?php echo $n; ?></a>
                                    </li>
                                <?php endfor; ?>
                                <li class="page-item <?php echo ($page >= $total_pages) ? 'disabled' : ''; ?>">
                                    <a class="page-link" href="<?php echo htmlspecialchars(market_url(['page' => $page + 1])); ?>">&rsaquo;</a>
                                </li>
                            </ul>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </form>
</section>

<?php $stmt->close(); ?>
<?php require_once __DIR__ . '/includes/footer.php'; ?>