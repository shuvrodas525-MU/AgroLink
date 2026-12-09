<?php
// =====================================================
// Edit Product page for farmers (SRS FR-05)
// A farmer can only edit their own products.
// Changing the name, category, description or image
// sends the product back to quality status "pending".
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['farmer']);

$farmer_id      = current_user_id();
$product_id     = (int) ($_GET['id'] ?? 0);
$allowed_units  = ['kg', 'piece', 'dozen', 'litre', 'bundle'];
$max_image_size = 2 * 1024 * 1024;   // 2 MB
$upload_dir     = __DIR__ . '/../uploads/products/';

// Show 45 instead of 45.00, but keep 45.50 as it is
if (!function_exists('format_number')) {
    function format_number($value)
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}

// ---------- Load the product (only if it belongs to this farmer) ----------
$stmt = $conn->prepare(
    'SELECT p.*, q.status AS quality_status, q.grade, q.notes
     FROM products p
     LEFT JOIN quality_records q ON q.product_id = p.product_id
     WHERE p.product_id = ? AND p.farmer_id = ?'
);
$stmt->bind_param('ii', $product_id, $farmer_id);
$stmt->execute();
$product = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$product) {
    http_response_code(404);
    $page_title  = 'Product not found';
    $active_menu = 'products';
    require_once __DIR__ . '/../includes/dash_header.php';
    echo '<div class="dash-card text-center py-5">'
       . '<h2 class="h4">Product not found</h2>'
       . '<p class="text-muted-ag">This product does not exist or is not yours.</p>'
       . '<a href="' . BASE_URL . 'farmer/products.php" class="btn btn-agro">Back to My Products</a>'
       . '</div>';
    require_once __DIR__ . '/../includes/dash_footer.php';
    exit;
}

// ---------- Load categories ----------
$categories = [];
$result = $conn->query('SELECT category_id, category_name FROM categories ORDER BY category_name');
while ($row = $result->fetch_assoc()) {
    $categories[(int) $row['category_id']] = $row['category_name'];
}

// ---------- Start with the saved values ----------
$errors = [];
$old = [
    'name'          => $product['name'],
    'category_id'   => (string) $product['category_id'],
    'unit'          => $product['unit'],
    'price'         => format_number($product['price']),
    'quantity'      => format_number($product['quantity']),
    'min_order_qty' => format_number($product['min_order_qty']),
    'location'      => $product['location'],
    'description'   => (string) ($product['description'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- 1. Read the submitted values ----------
    foreach ($old as $field => $value) {
        $old[$field] = trim($_POST[$field] ?? '');
    }

    // ---------- 2. Validate on the server ----------
    if (strlen($old['name']) < 2 || strlen($old['name']) > 120) {
        $errors[] = 'Product name must be between 2 and 120 characters.';
    }

    $category_id = (int) $old['category_id'];
    if (!isset($categories[$category_id])) {
        $errors[] = 'Please choose a category.';
    }

    if (!in_array($old['unit'], $allowed_units, true)) {
        $errors[] = 'Please choose a valid unit.';
    }

    $price = filter_var($old['price'], FILTER_VALIDATE_FLOAT);
    if ($price === false || $price <= 0 || $price > 1000000) {
        $errors[] = 'Price must be a number greater than 0.';
    }

    $quantity = filter_var($old['quantity'], FILTER_VALIDATE_FLOAT);
    if ($quantity === false || $quantity <= 0 || $quantity > 1000000) {
        $errors[] = 'Available quantity must be a number greater than 0.';
    }

    $min_order = filter_var($old['min_order_qty'], FILTER_VALIDATE_FLOAT);
    if ($min_order === false || $min_order <= 0) {
        $errors[] = 'Minimum order quantity must be a number greater than 0.';
    } elseif ($quantity !== false && $min_order > $quantity) {
        $errors[] = 'Minimum order quantity cannot be more than the available quantity.';
    }

    if (strlen($old['location']) < 2 || strlen($old['location']) > 100) {
        $errors[] = 'Location must be between 2 and 100 characters.';
    }

    if (strlen($old['description']) > 1000) {
        $errors[] = 'Description must be 1000 characters or less.';
    }

    // ---------- 3. Check the new image (optional) ----------
    $image_ext = null;
    $has_new_image = isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE;

    if ($has_new_image) {
        $file = $_FILES['image'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'The image could not be uploaded. Please try again.';
        } elseif ($file['size'] > $max_image_size) {
            $errors[] = 'The image must be 2 MB or smaller.';
        } else {
            $info  = @getimagesize($file['tmp_name']);
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png'];

            if ($info === false || !isset($types[$info[2]])) {
                $errors[] = 'The image must be a JPG or PNG file.';
            } else {
                $image_ext = $types[$info[2]];
            }
        }
    }

    // ---------- 4. Save the new image file ----------
    $image_path = $product['image_path'];   // keep the old image by default
    $saved_file = null;

    if (empty($errors) && $has_new_image) {
        $new_name   = bin2hex(random_bytes(8)) . '.' . $image_ext;
        $saved_file = $upload_dir . $new_name;

        if (move_uploaded_file($_FILES['image']['tmp_name'], $saved_file)) {
            $image_path = 'uploads/products/' . $new_name;
        } else {
            $saved_file = null;
            $errors[]   = 'The image could not be saved on the server.';
        }
    }

    // ---------- 5. Update the database ----------
    if (empty($errors)) {
        $name        = $old['name'];
        $unit        = $old['unit'];
        $location    = $old['location'];
        $description = ($old['description'] !== '') ? $old['description'] : null;

        // Did something change that needs a new quality check?
        $needs_reverify =
            $name !== $product['name']
            || $category_id !== (int) $product['category_id']
            || $old['description'] !== (string) ($product['description'] ?? '')
            || $saved_file !== null;

        try {
            // All updates succeed together or none is saved
            $conn->begin_transaction();

            $stmt = $conn->prepare(
                'UPDATE products
                 SET category_id = ?, name = ?, description = ?, price = ?, quantity = ?,
                     unit = ?, min_order_qty = ?, location = ?, image_path = ?
                 WHERE product_id = ? AND farmer_id = ?'
            );
            $stmt->bind_param(
                'issddsdssii',
                $category_id, $name, $description, $price, $quantity,
                $unit, $min_order, $location, $image_path,
                $product_id, $farmer_id
            );
            $stmt->execute();
            $stmt->close();

            if ($needs_reverify) {
                $stmt = $conn->prepare(
                    "UPDATE quality_records
                     SET status = 'pending', grade = NULL, notes = NULL,
                         verifier_id = NULL, verified_at = NULL
                     WHERE product_id = ?"
                );
                $stmt->bind_param('i', $product_id);
                $stmt->execute();
                $stmt->close();

                // Tell the admins that the product must be checked again
                notify_admins($conn, 'Product "' . $name . '" was changed and needs quality verification again.', 'admin/quality.php');
            }

            $conn->commit();

            // Remove the old image file after a successful replacement
            if ($saved_file !== null && !empty($product['image_path'])) {
                $old_file = $upload_dir . basename($product['image_path']);
                if (is_file($old_file)) {
                    unlink($old_file);
                }
            }

            $_SESSION['flash_success'] = $needs_reverify
                ? 'Product updated. Because key details changed, it needs verification again.'
                : 'Product updated.';
            header('Location: ' . BASE_URL . 'farmer/products.php');
            exit;

        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            if ($saved_file !== null && file_exists($saved_file)) {
                unlink($saved_file);   // remove the image we just saved
            }
            $errors[] = 'Could not update the product. Please try again.';
        }
    }
}

// ---------- Values for the page ----------
$current_image = !empty($product['image_path'])
    ? BASE_URL . $product['image_path']
    : BASE_URL . 'assets/images/market-mix.jpg';

$q_status = $product['quality_status'] ?? 'pending';
if ($q_status === 'verified') {
    $q_text = 'Verified' . (!empty($product['grade']) ? ' · Grade ' . $product['grade'] : '');
} elseif ($q_status === 'rejected') {
    $q_text = 'Rejected';
} else {
    $q_text = 'Pending';
}

$page_title    = 'Edit Product';
$active_menu   = 'products';
$extra_scripts = [BASE_URL . 'assets/js/product-form.js'];
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="dash-heading">
    <h1>Edit product</h1>
    <p>Changing the name, category, description or image sends the product for verification again.</p>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <ul class="mb-0 ps-3">
            <?php foreach ($errors as $error): ?>
                <li><?php echo htmlspecialchars($error); ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="post" action="" enctype="multipart/form-data">
    <div class="row g-4">

        <!-- ========== Form ========== -->
        <div class="col-xl-8">
            <div class="dash-card">
                <div class="dash-card-title">Product details</div>

                <div class="mb-3">
                    <label class="form-label" for="name">Product name</label>
                    <input type="text" class="form-control" id="name" name="name"
                           maxlength="120" required
                           value="<?php echo htmlspecialchars($old['name']); ?>">
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="category_id">Category</label>
                        <select class="form-select" id="category_id" name="category_id" required>
                            <option value="">Choose a category</option>
                            <?php foreach ($categories as $id => $cat_name): ?>
                                <option value="<?php echo $id; ?>"
                                    <?php echo ((int) $old['category_id'] === $id) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cat_name); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="unit">Unit</label>
                        <select class="form-select" id="unit" name="unit">
                            <?php foreach ($allowed_units as $u): ?>
                                <option value="<?php echo $u; ?>"
                                    <?php echo ($old['unit'] === $u) ? 'selected' : ''; ?>>
                                    <?php echo $u; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="price">Price per unit (&#2547;)</label>
                        <input type="number" class="form-control" id="price" name="price"
                               min="0.01" step="0.01" required
                               value="<?php echo htmlspecialchars($old['price']); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="quantity">Available quantity</label>
                        <input type="number" class="form-control" id="quantity" name="quantity"
                               min="0.01" step="0.01" required
                               value="<?php echo htmlspecialchars($old['quantity']); ?>">
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-8">
                        <label class="form-label" for="location">Location</label>
                        <input type="text" class="form-control" id="location" name="location"
                               maxlength="100" required list="location_list"
                               value="<?php echo htmlspecialchars($old['location']); ?>">
                        <datalist id="location_list">
                            <option value="Sylhet Region">
                            <option value="Moulvibazar">
                            <option value="Sunamganj">
                            <option value="Habiganj">
                            <option value="Bogura">
                        </datalist>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="min_order_qty">Minimum order</label>
                        <input type="number" class="form-control" id="min_order_qty" name="min_order_qty"
                               min="0.01" step="0.01" required
                               value="<?php echo htmlspecialchars($old['min_order_qty']); ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="description">Description</label>
                    <textarea class="form-control" id="description" name="description"
                              rows="4" maxlength="1000"><?php echo htmlspecialchars($old['description']); ?></textarea>
                </div>

                <div class="mb-4">
                    <label class="form-label">Product image</label>
                    <div>
                        <label class="upload-box <?php echo !empty($product['image_path']) ? 'has-image' : ''; ?>"
                               id="uploadBox" for="image">
                            <img id="uploadImg"
                                 src="<?php echo !empty($product['image_path']) ? htmlspecialchars($current_image) : ''; ?>"
                                 alt="Selected image">
                            <span class="upload-hint">
                                <i class="bi bi-plus-lg d-block fs-5"></i>
                                Add image
                            </span>
                        </label>
                        <input type="file" id="image" name="image" accept="image/jpeg,image/png" class="d-none">
                    </div>
                    <div class="form-hint mt-2" id="imageHint">
                        JPG or PNG, up to 2 MB. Leave it as it is to keep the current image.
                    </div>
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-agro px-4 py-2">Save changes</button>
                    <a href="<?php echo BASE_URL; ?>farmer/products.php" class="btn btn-outline-agro px-4 py-2">Cancel</a>
                </div>
            </div>
        </div>

        <!-- ========== Side cards ========== -->
        <div class="col-xl-4">
            <div class="dash-card dash-card-cream mb-4">
                <div class="dash-card-title">Quality status</div>
                <span class="status-badge status-<?php echo htmlspecialchars($q_status); ?>">
                    <?php echo htmlspecialchars($q_text); ?>
                </span>
                <?php if (!empty($product['notes'])): ?>
                    <p class="small text-muted-ag mt-2 mb-0">
                        Verifier note: <?php echo htmlspecialchars($product['notes']); ?>
                    </p>
                <?php endif; ?>
                <p class="small text-muted-ag mt-3 mb-0">
                    Price, stock, unit, location and minimum order can be changed without a new check.
                </p>
            </div>

            <div class="dash-card">
                <div class="dash-card-title">Live preview</div>
                <img id="previewImg" class="preview-img"
                     src="<?php echo htmlspecialchars($current_image); ?>" alt="Preview">
                <div class="preview-name" id="previewName">Product name</div>
                <div class="preview-meta" id="previewMeta"
                     data-status="<?php echo htmlspecialchars($q_text); ?>"></div>
            </div>
        </div>

    </div>
</form>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>