<?php
// =====================================================
// Quality Verification page for admins (SRS FR-14)
// The admin sets a product's quality status to
// verified or rejected, with a grade and notes.
// The system does not test products itself.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['admin']);

$admin_id = current_user_id();
$filters  = ['pending', 'verified', 'rejected', 'all'];
$grades   = ['A', 'B', 'C'];

// Show 45 instead of 45.00, but keep 45.50 as it is
if (!function_exists('format_number')) {
    function format_number($value)
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}

// Which tab is open?
$filter = $_GET['status'] ?? 'pending';
if (!in_array($filter, $filters, true)) {
    $filter = 'pending';
}

// ---------- Save a decision (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review') {

    $back = $_POST['filter'] ?? 'pending';
    if (!in_array($back, $filters, true)) {
        $back = 'pending';
    }

    $product_id = (int) ($_POST['product_id'] ?? 0);
    $decision   = $_POST['decision'] ?? '';
    $grade      = trim($_POST['grade'] ?? '');
    $notes      = trim($_POST['notes'] ?? '');
    $error      = '';

    if (!in_array($decision, ['verify', 'reject'], true)) {
        $error = 'Invalid action.';
    } elseif (strlen($notes) > 255) {
        $error = 'Notes must be 255 characters or less.';
    } elseif ($decision === 'verify' && !in_array($grade, $grades, true)) {
        $error = 'Please choose a grade before verifying.';
    } elseif ($decision === 'reject' && $notes === '') {
        $error = 'Please write a note explaining why the product is rejected.';
    }

    if ($error === '') {
        $status      = ($decision === 'verify') ? 'verified' : 'rejected';
        $grade_value = ($decision === 'verify') ? $grade : null;
        $notes_value = ($notes !== '') ? $notes : null;

        try {
            // product_id is UNIQUE, so this updates the existing record
            $stmt = $conn->prepare(
                'INSERT INTO quality_records
                    (product_id, verifier_id, status, grade, notes, verified_at)
                 VALUES (?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                    verifier_id = VALUES(verifier_id),
                    status      = VALUES(status),
                    grade       = VALUES(grade),
                    notes       = VALUES(notes),
                    verified_at = VALUES(verified_at)'
            );
            $stmt->bind_param('iisss', $product_id, $admin_id, $status, $grade_value, $notes_value);
            $stmt->execute();
            $stmt->close();

            // Tell the farmer about the decision
            $stmt = $conn->prepare('SELECT farmer_id, name FROM products WHERE product_id = ?');
            $stmt->bind_param('i', $product_id);
            $stmt->execute();
            $owner = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($owner) {
                if ($status === 'verified') {
                    notify($conn, (int) $owner['farmer_id'],
                        'Your product "' . $owner['name'] . '" was verified (grade ' . $grade_value . ') and is now in the marketplace.',
                        'farmer/products.php');
                } else {
                    notify($conn, (int) $owner['farmer_id'],
                        'Your product "' . $owner['name'] . '" was rejected: ' . $notes_value . ' Please edit it.',
                        'farmer/product_edit.php?id=' . $product_id);
                }
            }

            $_SESSION['flash_success'] = ($status === 'verified')
                ? 'Product verified.'
                : 'Product rejected.';
        } catch (mysqli_sql_exception $e) {
            $_SESSION['flash_error'] = 'Product not found.';
        }
    } else {
        $_SESSION['flash_error'] = $error;
    }

    header('Location: ' . BASE_URL . 'admin/quality.php?status=' . $back);
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Counts for the tabs ----------
$counts = ['pending' => 0, 'verified' => 0, 'rejected' => 0];
$result = $conn->query(
    "SELECT COALESCE(q.status, 'pending') AS s, COUNT(*) AS n
     FROM products p
     LEFT JOIN quality_records q ON q.product_id = p.product_id
     GROUP BY s"
);
while ($row = $result->fetch_assoc()) {
    $counts[$row['s']] = (int) $row['n'];
}
$counts['all'] = $counts['pending'] + $counts['verified'] + $counts['rejected'];

// ---------- Load the products for the open tab ----------
$sql = "SELECT p.product_id, p.name, p.quantity, p.unit, p.image_path, p.is_active,
               p.created_at, c.category_name,
               u.full_name AS farmer_name, u.business_name,
               COALESCE(q.status, 'pending') AS quality_status,
               q.grade, q.notes, q.verified_at,
               v.full_name AS verifier_name
        FROM products p
        JOIN categories c           ON c.category_id = p.category_id
        JOIN users u                ON u.user_id     = p.farmer_id
        LEFT JOIN quality_records q ON q.product_id  = p.product_id
        LEFT JOIN users v           ON v.user_id     = q.verifier_id";

if ($filter !== 'all') {
    $sql .= " WHERE COALESCE(q.status, 'pending') = ?";
}
$sql .= ' ORDER BY p.created_at DESC';

$stmt = $conn->prepare($sql);
if ($filter !== 'all') {
    $stmt->bind_param('s', $filter);
}
$stmt->execute();
$products = $stmt->get_result();

$tab_labels = [
    'pending'  => 'Pending',
    'verified' => 'Verified',
    'rejected' => 'Rejected',
    'all'      => 'All',
];

$page_title  = 'Quality Verification';
$active_menu = 'quality';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="dash-heading">
    <p class="eyebrow mb-1">Quality verification</p>
    <h1>Product queue</h1>
    <p>Check each listing, then record the result with a grade and a note.</p>
</div>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="filter-tabs">
    <?php foreach ($tab_labels as $key => $label): ?>
        <a class="filter-tab <?php echo ($filter === $key) ? 'active' : ''; ?>"
           href="<?php echo BASE_URL; ?>admin/quality.php?status=<?php echo $key; ?>">
            <?php echo $label; ?><span class="count">(<?php echo $counts[$key]; ?>)</span>
        </a>
    <?php endforeach; ?>
</div>

<div class="dash-card mb-3 p-0">
    <?php if ($products->num_rows === 0): ?>
        <div class="text-center py-5 text-muted-ag">
            <i class="bi bi-patch-check fs-2 d-block mb-2"></i>
            No products in this list.
        </div>
    <?php else: ?>
        <div class="table-responsive px-3 py-2">
            <table class="table quality-table">
                <colgroup>
                    <col style="width: 25%">
                    <col style="width: 15%">
                    <col style="width: 14%">
                    <col style="width: 11%">
                    <col style="width: 20%">
                    <col style="width: 15%">
                </colgroup>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Farmer</th>
                        <th>Status</th>
                        <th>Grade</th>
                        <th>Note</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php while ($p = $products->fetch_assoc()): ?>
                    <?php
                        $pid   = (int) $p['product_id'];
                        $image = !empty($p['image_path'])
                            ? BASE_URL . $p['image_path']
                            : BASE_URL . 'assets/images/market-mix.jpg';
                        $status  = $p['quality_status'];
                        $sub_line = $p['category_name'] . ' · '
                            . format_number($p['quantity']) . ' ' . $p['unit'] . ' · '
                            . date('d M', strtotime($p['created_at']));
                    ?>
                    <tr>
                        <!-- Product -->
                        <td>
                            <div class="q-product">
                                <img class="q-thumb" src="<?php echo htmlspecialchars($image); ?>"
                                     alt="<?php echo htmlspecialchars($p['name']); ?>">
                                <div class="q-product-text">
                                    <div class="q-name truncate" title="<?php echo htmlspecialchars($p['name']); ?>">
                                        <?php echo htmlspecialchars($p['name']); ?>
                                    </div>
                                    <div class="q-sub truncate" title="<?php echo htmlspecialchars($sub_line); ?>">
                                        <?php echo htmlspecialchars($sub_line); ?>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <!-- Farmer -->
                        <td>
                            <div class="truncate" title="<?php echo htmlspecialchars($p['farmer_name']); ?>">
                                <?php echo htmlspecialchars($p['farmer_name']); ?>
                            </div>
                            <?php if (!empty($p['business_name'])): ?>
                                <div class="q-sub truncate" title="<?php echo htmlspecialchars($p['business_name']); ?>">
                                    <?php echo htmlspecialchars($p['business_name']); ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <!-- Status -->
                        <td>
                            <span class="status-badge status-<?php echo htmlspecialchars($status); ?>">
                                <?php echo htmlspecialchars(ucfirst($status)); ?>
                            </span>
                            <?php if ((int) $p['is_active'] === 0): ?>
                                <span class="status-badge status-inactive">Inactive</span>
                            <?php endif; ?>
                            <?php if ($status !== 'pending' && !empty($p['verifier_name'])): ?>
                                <?php
                                    $by_line = 'by ' . $p['verifier_name'];
                                    if (!empty($p['verified_at'])) {
                                        $by_line .= ' · ' . date('d M', strtotime($p['verified_at']));
                                    }
                                ?>
                                <div class="q-sub truncate mt-1" title="<?php echo htmlspecialchars($by_line); ?>">
                                    <?php echo htmlspecialchars($by_line); ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <!-- Grade -->
                        <td>
                            <select name="grade" class="q-select" form="review-<?php echo $pid; ?>" aria-label="Grade">
                                <option value="">Grade</option>
                                <?php foreach ($grades as $g): ?>
                                    <option value="<?php echo $g; ?>"
                                        <?php echo (($p['grade'] ?? '') === $g) ? 'selected' : ''; ?>>
                                        Grade <?php echo $g; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>

                        <!-- Note -->
                        <td>
                            <input type="text" name="notes" class="q-input"
                                   maxlength="255" placeholder="Add note"
                                   form="review-<?php echo $pid; ?>"
                                   value="<?php echo htmlspecialchars($p['notes'] ?? ''); ?>">
                        </td>

                        <!-- Action: one form per product, fields above are linked with form="review-ID" -->
                        <td>
                            <form id="review-<?php echo $pid; ?>" method="post" action="" class="q-actions">
                                <input type="hidden" name="action" value="review">
                                <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
                                <input type="hidden" name="product_id" value="<?php echo $pid; ?>">
                                <button type="submit" name="decision" value="verify"
                                        class="btn btn-agro q-btn">Verify</button>
                                <button type="submit" name="decision" value="reject"
                                        class="btn btn-outline-danger q-btn">Reject</button>
                            </form>
                        </td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="note-box">
    The verifier records the result. The system does not test products itself.
</div>

<?php $stmt->close(); ?>
<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>