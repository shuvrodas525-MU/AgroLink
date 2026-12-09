<?php
// =====================================================
// My Products page for farmers (SRS FR-05, FR-14)
// Lists the farmer's own products and lets them
// deactivate or re-activate a listing.
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['farmer']);

$farmer_id = current_user_id();

// ---------- Deactivate / activate (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle') {
    $product_id = (int) ($_POST['product_id'] ?? 0);

    // The farmer_id condition makes sure farmers can only change their own products
    $stmt = $conn->prepare(
        'UPDATE products SET is_active = 1 - is_active
         WHERE product_id = ? AND farmer_id = ?'
    );
    $stmt->bind_param('ii', $product_id, $farmer_id);
    $stmt->execute();

    if ($stmt->affected_rows > 0) {
        $_SESSION['flash_success'] = 'Product status updated.';
    } else {
        $_SESSION['flash_error'] = 'Product not found.';
    }
    $stmt->close();

    header('Location: ' . BASE_URL . 'farmer/products.php');
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// ---------- Load this farmer's products ----------
$stmt = $conn->prepare(
    'SELECT p.product_id, p.name, p.price, p.quantity, p.unit, p.location,
            p.image_path, p.is_active,
            c.category_name,
            q.status AS quality_status, q.grade, q.notes
     FROM products p
     JOIN categories c           ON c.category_id = p.category_id
     LEFT JOIN quality_records q ON q.product_id  = p.product_id
     WHERE p.farmer_id = ?
     ORDER BY p.created_at DESC'
);
$stmt->bind_param('i', $farmer_id);
$stmt->execute();
$products = $stmt->get_result();

// Show 45 instead of 45.00, but keep 45.50 as it is
function format_number($value)
{
    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
}

$edit_page_ready = file_exists(__DIR__ . '/product_edit.php');

$page_title  = 'My Products';
$active_menu = 'products';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
    <div class="dash-heading">
        <h1>My products</h1>
        <p>Manage your listings and see their quality verification status.</p>
    </div>
    <a href="<?php echo BASE_URL; ?>farmer/product_add.php" class="btn btn-agro">
        <i class="bi bi-plus-lg"></i> Add product
    </a>
</div>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="dash-card">
    <?php if ($products->num_rows === 0): ?>
        <div class="text-center py-5 text-muted-ag">
            <i class="bi bi-basket fs-2 d-block mb-2"></i>
            You have not added any products yet.
            <div class="mt-3">
                <a href="<?php echo BASE_URL; ?>farmer/product_add.php" class="btn btn-agro">Add your first product</a>
            </div>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-agro align-middle">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Price</th>
                        <th>Stock</th>
                        <th>Location</th>
                        <th>Quality</th>
                        <th>Listing</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php while ($p = $products->fetch_assoc()): ?>
                    <?php
                        $image = !empty($p['image_path'])
                            ? BASE_URL . $p['image_path']
                            : BASE_URL . 'assets/images/market-mix.jpg';

                        $q_status = $p['quality_status'] ?? 'pending';
                        if ($q_status === 'verified') {
                            $q_text = 'Verified' . (!empty($p['grade']) ? ' · Grade ' . $p['grade'] : '');
                        } elseif ($q_status === 'rejected') {
                            $q_text = 'Rejected';
                        } else {
                            $q_text = 'Pending';
                        }
                    ?>
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <img class="thumb" src="<?php echo htmlspecialchars($image); ?>"
                                     alt="<?php echo htmlspecialchars($p['name']); ?>">
                                <div>
                                    <div class="fw-semibold"><?php echo htmlspecialchars($p['name']); ?></div>
                                    <div class="small text-muted-ag"><?php echo htmlspecialchars($p['category_name']); ?></div>
                                </div>
                            </div>
                        </td>
                        <td>&#2547;<?php echo format_number($p['price']); ?> / <?php echo htmlspecialchars($p['unit']); ?></td>
                        <td><?php echo format_number($p['quantity']); ?> <?php echo htmlspecialchars($p['unit']); ?></td>
                        <td><?php echo htmlspecialchars($p['location']); ?></td>
                        <td>
                            <span class="status-badge status-<?php echo htmlspecialchars($q_status); ?>">
                                <?php echo htmlspecialchars($q_text); ?>
                            </span>
                            <?php if ($q_status === 'rejected' && !empty($p['notes'])): ?>
                                <div class="small text-muted-ag mt-1"><?php echo htmlspecialchars($p['notes']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int) $p['is_active'] === 1): ?>
                                <span class="status-badge status-active">Active</span>
                            <?php else: ?>
                                <span class="status-badge status-inactive">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-2">
                                <?php if ($edit_page_ready): ?>
                                    <a href="<?php echo BASE_URL; ?>farmer/product_edit.php?id=<?php echo (int) $p['product_id']; ?>"
                                       class="btn btn-outline-agro btn-sm-agro">Edit</a>
                                <?php else: ?>
                                    <span class="btn btn-outline-agro btn-sm-agro btn-disabled-look">Edit</span>
                                <?php endif; ?>

                                <form method="post" action="" class="m-0"
                                      onsubmit="return confirm('<?php echo ((int) $p['is_active'] === 1)
                                          ? 'Deactivate this product? It will no longer appear in the marketplace.'
                                          : 'Activate this product again?'; ?>');">
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="product_id" value="<?php echo (int) $p['product_id']; ?>">
                                    <button type="submit" class="btn btn-sm-agro <?php echo ((int) $p['is_active'] === 1) ? 'btn-outline-danger' : 'btn-agro'; ?>">
                                        <?php echo ((int) $p['is_active'] === 1) ? 'Deactivate' : 'Activate'; ?>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php $stmt->close(); ?>
<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>