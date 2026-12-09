<?php
// =====================================================
// Admin: all product listings (SRS FR-05, FR-19)
//  - quality tabs, category / listing filters and a search box
//  - preview any product and deactivate / activate a listing
// Quality decisions stay on admin/quality.php.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cart_functions.php';
require_role(['admin']);

$page_url = BASE_URL . 'admin/products.php';

// ---------- Filter lists (fixed values) ----------
$quality_tabs = [
    'all'      => 'All',
    'pending'  => 'Pending',
    'verified' => 'Verified',
    'rejected' => 'Rejected',
];
$listing_options = [
    'all'      => 'Any listing',
    'active'   => 'Active only',
    'inactive' => 'Inactive only',
];

// Read the filters from an array (GET, or POST after an action)
function read_product_filters(array $src, array $quality_tabs, array $listing_options)
{
    $quality = $src['quality'] ?? 'all';
    $listing = $src['listing'] ?? 'all';
    $q       = $src['q'] ?? '';

    return [
        'quality'  => (is_string($quality) && isset($quality_tabs[$quality])) ? $quality : 'all',
        'listing'  => (is_string($listing) && isset($listing_options[$listing])) ? $listing : 'all',
        'category' => max(0, (int) (is_string($src['category'] ?? null) ? $src['category'] : 0)),
        'q'        => is_string($q) ? mb_substr(trim($q), 0, 60) : '',
    ];
}

// Build a page link that keeps the filters (empty / default values are left out)
function product_page_link($page_url, array $filters)
{
    $query = [];
    foreach ($filters as $key => $value) {
        if ($value !== '' && $value !== 'all' && $value !== 0) {
            $query[$key] = $value;
        }
    }
    return $page_url . (empty($query) ? '' : '?' . http_build_query($query));
}

// ---------- Deactivate / activate (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action     = $_POST['action'] ?? '';
    $product_id = (int) ($_POST['product_id'] ?? 0);
    $back       = read_product_filters($_POST, $quality_tabs, $listing_options);

    if ($action !== 'toggle' || $product_id <= 0) {
        $_SESSION['flash_error'] = 'Invalid request.';
    } else {
        $stmt = $conn->prepare('SELECT name, is_active FROM products WHERE product_id = ?');
        $stmt->bind_param('i', $product_id);
        $stmt->execute();
        $product = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$product) {
            $_SESSION['flash_error'] = 'Product not found.';
        } else {
            $old_value = (int) $product['is_active'];
            $new_value = 1 - $old_value;

            // The old value in WHERE stops a double click from switching twice
            $stmt = $conn->prepare('UPDATE products SET is_active = ? WHERE product_id = ? AND is_active = ?');
            $stmt->bind_param('iii', $new_value, $product_id, $old_value);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();

            if ($changed === 1) {
                $_SESSION['flash_success'] = '"' . $product['name'] . '" is now ' . ($new_value === 1 ? 'active' : 'inactive') . '.';
            } else {
                $_SESSION['flash_error'] = 'This product was already updated. The page has been refreshed.';
            }
        }
    }

    // Redirect so that refreshing the page does not repeat the action
    header('Location: ' . product_page_link($page_url, $back));
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$filters = read_product_filters($_GET, $quality_tabs, $listing_options);

// ---------- Categories for the drop-down ----------
$categories = [];
$res = $conn->query('SELECT category_id, category_name FROM categories ORDER BY category_name');
while ($row = $res->fetch_assoc()) {
    $categories[(int) $row['category_id']] = $row['category_name'];
}
if (!isset($categories[$filters['category']])) {
    $filters['category'] = 0;
}

// ---------- Count the products for each quality tab ----------
$counts = array_fill_keys(array_keys($quality_tabs), 0);
$res = $conn->query(
    "SELECT COALESCE(q.status, 'pending') AS s, COUNT(*) AS n
     FROM products p
     LEFT JOIN quality_records q ON q.product_id = p.product_id
     GROUP BY s"
);
while ($row = $res->fetch_assoc()) {
    $counts[$row['s']] = (int) $row['n'];
    $counts['all'] += (int) $row['n'];
}

// ---------- Build the WHERE part ----------
$where  = [];
$types  = '';
$params = [];

if ($filters['quality'] !== 'all') {
    $where[]  = "COALESCE(q.status, 'pending') = ?";
    $types   .= 's';
    $params[] = $filters['quality'];
}
if ($filters['listing'] !== 'all') {
    $where[] = ($filters['listing'] === 'active') ? 'p.is_active = 1' : 'p.is_active = 0';
}
if ($filters['category'] > 0) {
    $where[]  = 'p.category_id = ?';
    $types   .= 'i';
    $params[] = $filters['category'];
}
if ($filters['q'] !== '') {
    $like    = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['q']) . '%';
    $where[] = '(p.name LIKE ? OR p.location LIKE ? OR u.full_name LIKE ? OR u.business_name LIKE ?)';
    $types  .= 'ssss';
    array_push($params, $like, $like, $like, $like);
}
$where_sql = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

// ---------- Load the products (newest first) ----------
$stmt = $conn->prepare(
    "SELECT p.product_id, p.name, p.price, p.quantity, p.unit, p.location,
            p.image_path, p.is_active, p.created_at,
            c.category_name,
            u.full_name AS farmer_name, u.business_name, u.status AS farmer_status,
            COALESCE(q.status, 'pending') AS quality_status, q.grade
     FROM products p
     JOIN categories c           ON c.category_id = p.category_id
     JOIN users u                ON u.user_id     = p.farmer_id
     LEFT JOIN quality_records q ON q.product_id  = p.product_id
     $where_sql
     ORDER BY p.product_id DESC
     LIMIT 200"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$has_filter = ($filters['listing'] !== 'all' || $filters['category'] > 0 || $filters['q'] !== '');

$page_title  = 'Products';
$active_menu = 'products';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Products</h1>
<p class="text-muted-ag small mb-4">
    All listings from all farmers. Quality decisions are made on the
    <a href="<?php echo BASE_URL; ?>admin/quality.php">Quality</a> page.
</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<!-- Quality tabs (they keep the other filters) -->
<div class="ord-tabs">
    <?php foreach ($quality_tabs as $key => $label): ?>
        <a class="ord-tab <?php echo ($filters['quality'] === $key) ? 'active' : ''; ?>"
           href="<?php echo htmlspecialchars(product_page_link($page_url, array_merge($filters, ['quality' => $key]))); ?>">
            <?php echo htmlspecialchars($label); ?><span class="count"><?php echo $counts[$key]; ?></span>
        </a>
    <?php endforeach; ?>
</div>

<!-- Filters -->
<form method="get" action="<?php echo $page_url; ?>" class="admin-search admin-search-wide mb-3">
    <input type="hidden" name="quality" value="<?php echo htmlspecialchars($filters['quality']); ?>">
    <input type="text" name="q" class="form-control form-control-sm" maxlength="60"
           placeholder="Product, farmer or location"
           value="<?php echo htmlspecialchars($filters['q']); ?>">
    <select name="category" class="form-select form-select-sm" aria-label="Category">
        <option value="0">All categories</option>
        <?php foreach ($categories as $id => $cat_name): ?>
            <option value="<?php echo $id; ?>" <?php echo ($filters['category'] === $id) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($cat_name); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <select name="listing" class="form-select form-select-sm" aria-label="Listing">
        <?php foreach ($listing_options as $key => $label): ?>
            <option value="<?php echo $key; ?>" <?php echo ($filters['listing'] === $key) ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($label); ?>
            </option>
        <?php endforeach; ?>
    </select>
    <button type="submit" class="btn-act">Filter</button>
    <?php if ($has_filter): ?>
        <a class="btn btn-outline-agro btn-sm-agro"
           href="<?php echo htmlspecialchars(product_page_link($page_url, ['quality' => $filters['quality']])); ?>">Clear</a>
    <?php endif; ?>
</form>

<?php if (empty($products)): ?>
    <div class="empty-box">
        <i class="bi bi-basket fs-2 d-block mb-2"></i>
        <?php echo $has_filter ? 'No products match these filters.' : 'No products here yet.'; ?>
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Farmer</th>
                    <th>Price</th>
                    <th>Stock</th>
                    <th>Location</th>
                    <th>Quality</th>
                    <th>Listing</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($products as $p): ?>
                <?php
                    $pid       = (int) $p['product_id'];
                    $is_active = ((int) $p['is_active'] === 1);
                    $seller    = !empty($p['business_name']) ? $p['business_name'] : $p['farmer_name'];
                    $image     = !empty($p['image_path'])
                        ? BASE_URL . $p['image_path']
                        : BASE_URL . 'assets/images/market-mix.jpg';
                    $q_status  = $p['quality_status'];
                    $q_text    = ucfirst($q_status)
                        . (($q_status === 'verified' && !empty($p['grade'])) ? ' · ' . $p['grade'] : '');
                ?>
                <tr>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <img class="thumb admin-thumb" src="<?php echo htmlspecialchars($image); ?>"
                                 alt="<?php echo htmlspecialchars($p['name']); ?>">
                            <div>
                                <div class="fw-semibold"><?php echo htmlspecialchars($p['name']); ?></div>
                                <div class="sub"><?php echo htmlspecialchars($p['category_name']); ?> &middot; ID <?php echo $pid; ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <?php echo htmlspecialchars($seller); ?>
                        <?php if ($p['farmer_status'] !== 'active'): ?>
                            <div><span class="status-badge status-inactive">Farmer inactive</span></div>
                        <?php endif; ?>
                    </td>
                    <td><?php echo money($p['price']); ?> <span class="sub">/ <?php echo htmlspecialchars($p['unit']); ?></span></td>
                    <td>
                        <?php if ((float) $p['quantity'] > 0): ?>
                            <?php echo format_number($p['quantity']); ?> <?php echo htmlspecialchars($p['unit']); ?>
                        <?php else: ?>
                            <span class="text-danger">Out of stock</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="sub"><?php echo htmlspecialchars($p['location']); ?></span></td>
                    <td>
                        <span class="status-badge status-<?php echo htmlspecialchars($q_status); ?>">
                            <?php echo htmlspecialchars($q_text); ?>
                        </span>
                    </td>
                    <td>
                        <span class="status-badge status-<?php echo $is_active ? 'active' : 'inactive'; ?>">
                            <?php echo $is_active ? 'Active' : 'Inactive'; ?>
                        </span>
                    </td>
                    <td class="text-end">
                        <div class="d-inline-flex gap-2">
                            <a class="btn btn-outline-agro btn-sm-agro" target="_blank"
                               href="<?php echo BASE_URL; ?>product.php?id=<?php echo $pid; ?>">View</a>
                            <form method="post" action="<?php echo $page_url; ?>" class="m-0"
                                  onsubmit="return confirm('<?php echo $is_active
                                      ? 'Deactivate this listing? It will be hidden from the marketplace.'
                                      : 'Activate this listing again?'; ?>');">
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                <input type="hidden" name="quality" value="<?php echo htmlspecialchars($filters['quality']); ?>">
                                <input type="hidden" name="listing" value="<?php echo htmlspecialchars($filters['listing']); ?>">
                                <input type="hidden" name="category" value="<?php echo (int) $filters['category']; ?>">
                                <input type="hidden" name="q" value="<?php echo htmlspecialchars($filters['q']); ?>">
                                <button type="submit" class="btn-act <?php echo $is_active ? 'btn-act-danger' : ''; ?>">
                                    <?php echo $is_active ? 'Deactivate' : 'Activate'; ?>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint mt-2 mb-0">
        Showing <?php echo count($products); ?> product<?php echo (count($products) === 1) ? '' : 's'; ?> (maximum 200).
        A product is visible in the marketplace only when it is active, in stock and verified.
    </p>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>