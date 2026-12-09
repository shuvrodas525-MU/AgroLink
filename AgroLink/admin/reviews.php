<?php
// =====================================================
// Admin: product reviews (SRS FR-18, FR-19)
//  - rating tabs and a search box (product, buyer, farmer, comment)
//  - delete an unsuitable review (moderation)
// Buyers write reviews on buyer/order_details.php after delivery.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['admin']);

$page_url = BASE_URL . 'admin/reviews.php';

// ---------- Tabs: all, or one star value ----------
$tabs = ['all' => 'All', '5' => '5 stars', '4' => '4 stars', '3' => '3 stars', '2' => '2 stars', '1' => '1 star'];

// Read the tab and the search text (from GET, or from POST after an action)
function read_review_tab($value, array $tabs)
{
    return (is_string($value) && isset($tabs[$value])) ? $value : 'all';
}
function read_review_search($value)
{
    return is_string($value) ? mb_substr(trim($value), 0, 60) : '';
}
function review_page_link($page_url, $tab, $q)
{
    $query = [];
    if ($tab !== 'all') {
        $query['rating'] = $tab;
    }
    if ($q !== '') {
        $query['q'] = $q;
    }
    return $page_url . (empty($query) ? '' : '?' . http_build_query($query));
}

// ---------- Delete a review (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action    = $_POST['action'] ?? '';
    $review_id = (int) ($_POST['review_id'] ?? 0);
    $back_tab  = read_review_tab($_POST['rating'] ?? 'all', $tabs);
    $back_q    = read_review_search($_POST['q'] ?? '');

    if ($action !== 'delete' || $review_id <= 0) {
        $_SESSION['flash_error'] = 'Invalid request.';
    } else {
        $stmt = $conn->prepare('DELETE FROM reviews WHERE review_id = ?');
        $stmt->bind_param('i', $review_id);
        $stmt->execute();
        $deleted = $stmt->affected_rows;
        $stmt->close();

        if ($deleted === 1) {
            $_SESSION['flash_success'] = 'Review deleted.';
        } else {
            $_SESSION['flash_error'] = 'Review not found. It may have been deleted already.';
        }
    }

    // Redirect so that refreshing the page does not repeat the action
    header('Location: ' . review_page_link($page_url, $back_tab, $back_q));
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$tab = read_review_tab($_GET['rating'] ?? 'all', $tabs);
$q   = read_review_search($_GET['q'] ?? '');

// ---------- Counts per star and the overall average ----------
$counts  = array_fill_keys(array_keys($tabs), 0);
$sum     = 0;
$res = $conn->query('SELECT rating, COUNT(*) AS c FROM reviews GROUP BY rating');
while ($row = $res->fetch_assoc()) {
    $counts[(string) (int) $row['rating']] = (int) $row['c'];
    $counts['all'] += (int) $row['c'];
    $sum += (int) $row['rating'] * (int) $row['c'];
}
$average = ($counts['all'] > 0) ? $sum / $counts['all'] : 0;

// ---------- Build the WHERE part ----------
$where  = [];
$types  = '';
$params = [];

if ($tab !== 'all') {
    $where[]  = 'r.rating = ?';
    $types   .= 'i';
    $params[] = (int) $tab;
}
if ($q !== '') {
    $like    = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = '(p.name LIKE ? OR b.full_name LIKE ? OR f.full_name LIKE ? OR f.business_name LIKE ? OR r.comment LIKE ?)';
    $types  .= 'sssss';
    array_push($params, $like, $like, $like, $like, $like);
}
$where_sql = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

// ---------- Load the reviews (newest first) ----------
$stmt = $conn->prepare(
    "SELECT r.review_id, r.order_id, r.rating, r.comment, r.created_at,
            p.product_id, p.name AS product_name,
            b.full_name AS buyer_name, b.email AS buyer_email,
            f.full_name AS farmer_name, f.business_name
     FROM reviews r
     JOIN products p ON p.product_id = r.product_id
     JOIN users b    ON b.user_id    = r.buyer_id
     JOIN users f    ON f.user_id    = p.farmer_id
     $where_sql
     ORDER BY r.review_id DESC
     LIMIT 200"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$reviews = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title  = 'Reviews';
$active_menu = 'reviews';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Reviews</h1>
<p class="text-muted-ag small mb-4">
    <?php if ($counts['all'] > 0): ?>
        <?php echo $counts['all']; ?> review<?php echo ($counts['all'] === 1) ? '' : 's'; ?>
        &middot; average <strong><?php echo number_format($average, 1); ?></strong> &#9733;.
    <?php endif; ?>
    Delete a review only if it is unsuitable (for example rude or spam).
</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="ord-tabs">
    <?php foreach ($tabs as $key => $label): ?>
        <a class="ord-tab <?php echo ($tab === (string) $key) ? 'active' : ''; ?>"
           href="<?php echo htmlspecialchars(review_page_link($page_url, (string) $key, $q)); ?>">
            <?php echo htmlspecialchars($label); ?><span class="count"><?php echo $counts[$key]; ?></span>
        </a>
    <?php endforeach; ?>
</div>

<!-- Search -->
<form method="get" action="<?php echo $page_url; ?>" class="admin-search mb-3">
    <?php if ($tab !== 'all'): ?>
        <input type="hidden" name="rating" value="<?php echo htmlspecialchars($tab); ?>">
    <?php endif; ?>
    <input type="text" name="q" class="form-control form-control-sm" maxlength="60"
           placeholder="Product, buyer, farmer or comment"
           value="<?php echo htmlspecialchars($q); ?>">
    <button type="submit" class="btn-act">Search</button>
    <?php if ($q !== ''): ?>
        <a class="btn btn-outline-agro btn-sm-agro" href="<?php echo htmlspecialchars(review_page_link($page_url, $tab, '')); ?>">Clear</a>
    <?php endif; ?>
</form>

<?php if (empty($reviews)): ?>
    <div class="empty-box">
        <i class="bi bi-star fs-2 d-block mb-2"></i>
        <?php echo ($counts['all'] === 0) ? 'No reviews yet. Buyers can review a product after their order is delivered.' : 'No reviews match these filters.'; ?>
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Rating</th>
                    <th style="min-width: 240px;">Comment</th>
                    <th>Buyer</th>
                    <th>Order</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($reviews as $r): ?>
                <?php
                    $rating = (int) $r['rating'];
                    $seller = !empty($r['business_name']) ? $r['business_name'] : $r['farmer_name'];
                ?>
                <tr>
                    <td>
                        <a class="fw-semibold text-decoration-none" target="_blank"
                           href="<?php echo BASE_URL; ?>product.php?id=<?php echo (int) $r['product_id']; ?>">
                            <?php echo htmlspecialchars($r['product_name']); ?>
                        </a>
                        <div class="sub">by <?php echo htmlspecialchars($seller); ?></div>
                    </td>
                    <td>
                        <span class="rated-stars"><?php echo str_repeat('&#9733;', $rating) . str_repeat('&#9734;', 5 - $rating); ?></span>
                    </td>
                    <td>
                        <?php if (!empty($r['comment'])): ?>
                            <?php echo nl2br(htmlspecialchars($r['comment'])); ?>
                        <?php else: ?>
                            <span class="text-muted-ag">No comment</span>
                        <?php endif; ?>
                        <div class="sub"><?php echo htmlspecialchars(order_format_date($r['created_at'])); ?></div>
                    </td>
                    <td>
                        <?php echo htmlspecialchars($r['buyer_name']); ?>
                        <div class="sub"><?php echo htmlspecialchars($r['buyer_email']); ?></div>
                    </td>
                    <td><span class="order-no"><?php echo order_number($r['order_id']); ?></span></td>
                    <td class="text-end">
                        <form method="post" action="<?php echo $page_url; ?>" class="m-0"
                              onsubmit="return confirm('Delete this review? This cannot be undone.');">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="review_id" value="<?php echo (int) $r['review_id']; ?>">
                            <input type="hidden" name="rating" value="<?php echo htmlspecialchars($tab); ?>">
                            <input type="hidden" name="q" value="<?php echo htmlspecialchars($q); ?>">
                            <button type="submit" class="btn-act btn-act-danger">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint mt-2 mb-0">Showing <?php echo count($reviews); ?> review<?php echo (count($reviews) === 1) ? '' : 's'; ?> (maximum 200).</p>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>