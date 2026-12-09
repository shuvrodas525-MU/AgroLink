<?php
// =====================================================
// Farmer: reviews that buyers wrote about my products
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/order_functions.php';
require_role(['farmer']);

$farmer_id = current_user_id();

// ---------- Count and average ----------
$stmt = $conn->prepare(
    "SELECT COUNT(*) AS total, AVG(r.rating) AS average
     FROM reviews r
     JOIN products p ON p.product_id = r.product_id
     WHERE p.farmer_id = ?"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$summary = $stmt->get_result()->fetch_assoc();
$stmt->close();

$total_reviews = (int) $summary['total'];
$average       = ($total_reviews > 0) ? (float) $summary['average'] : 0;

// ---------- How many reviews for each star ----------
$per_star = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
$stmt = $conn->prepare(
    "SELECT r.rating, COUNT(*) AS c
     FROM reviews r
     JOIN products p ON p.product_id = r.product_id
     WHERE p.farmer_id = ?
     GROUP BY r.rating"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $per_star[(int) $row['rating']] = (int) $row['c'];
}
$stmt->close();

// ---------- The reviews (newest first) ----------
$stmt = $conn->prepare(
    "SELECT r.rating, r.comment, r.created_at, p.name AS product_name, b.full_name AS buyer_name
     FROM reviews r
     JOIN products p ON p.product_id = r.product_id
     JOIN users b    ON b.user_id    = r.buyer_id
     WHERE p.farmer_id = ?
     ORDER BY r.review_id DESC
     LIMIT 50"
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$reviews = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title  = 'Reviews';
$active_menu = 'reviews';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Reviews</h1>
<p class="text-muted-ag small mb-4">What buyers say about your products.</p>

<?php if ($total_reviews === 0): ?>
    <div class="empty-box">
        <i class="bi bi-star fs-2 d-block mb-2"></i>
        No reviews yet. Buyers can review a product after their order is delivered.
    </div>
<?php else: ?>
    <div class="row g-4">

        <!-- Summary -->
        <div class="col-lg-4">
            <div class="dash-card">
                <div class="dash-card-title">Overall rating</div>
                <div class="d-flex align-items-end gap-3 mb-3">
                    <div class="rating-big"><?php echo number_format($average, 1); ?></div>
                    <div>
                        <div class="rated-stars">
                            <?php $rounded = (int) round($average); ?>
                            <?php echo str_repeat('&#9733;', $rounded) . str_repeat('&#9734;', 5 - $rounded); ?>
                        </div>
                        <div class="earn-sub"><?php echo $total_reviews; ?> review<?php echo ($total_reviews === 1) ? '' : 's'; ?></div>
                    </div>
                </div>

                <?php foreach ($per_star as $star => $count): ?>
                    <?php $percent = ($total_reviews > 0) ? round($count * 100 / $total_reviews) : 0; ?>
                    <div class="bar-row">
                        <span class="bar-label"><?php echo $star; ?> &#9733;</span>
                        <span class="bar-track"><span class="bar-fill" style="width: <?php echo $percent; ?>%; display: block;"></span></span>
                        <span class="bar-count"><?php echo $count; ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- List -->
        <div class="col-lg-8">
            <div class="dash-card">
                <div class="dash-card-title">Latest reviews</div>
                <?php foreach ($reviews as $r): ?>
                    <div class="review-row">
                        <div class="d-flex justify-content-between flex-wrap gap-1">
                            <div class="fw-semibold"><?php echo htmlspecialchars($r['product_name']); ?></div>
                            <div class="order-sub"><?php echo htmlspecialchars(order_format_date($r['created_at'])); ?></div>
                        </div>
                        <div class="rated-stars">
                            <?php echo str_repeat('&#9733;', (int) $r['rating']) . str_repeat('&#9734;', 5 - (int) $r['rating']); ?>
                        </div>
                        <?php if (!empty($r['comment'])): ?>
                            <div class="small mt-1"><?php echo nl2br(htmlspecialchars($r['comment'])); ?></div>
                        <?php endif; ?>
                        <div class="order-sub mt-1">by <?php echo htmlspecialchars($r['buyer_name']); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>