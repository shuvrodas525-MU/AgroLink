<?php
// =====================================================
// Add Product page for farmers (SRS FR-05, FR-06, FR-14)
// A new product starts with quality status "pending".
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/notify.php';
require_role(['farmer']);

$allowed_units = ['kg', 'piece', 'dozen', 'litre', 'bundle'];
$max_image_size = 2 * 1024 * 1024;   // 2 MB
$upload_dir = __DIR__ . '/../uploads/products/';

// ---------- Load categories ----------
$categories = [];
$result = $conn->query('SELECT category_id, category_name FROM categories ORDER BY category_name');
while ($row = $result->fetch_assoc()) {
    $categories[(int) $row['category_id']] = $row['category_name'];
}

// ---------- Success message saved by the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

$errors = [];
$old = [
    'name'          => '',
    'category_id'   => '',
    'unit'          => 'kg',
    'price'         => '',
    'quantity'      => '',
    'min_order_qty' => '1',
    'location'      => '',
    'description'   => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- 1. Read the submitted values ----------
    foreach ($old as $field => $default) {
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

    // ---------- 3. Check the image (optional) ----------
    $image_ext = null;
    $has_image = isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE;

    if ($has_image) {
        $file = $_FILES['image'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'The image could not be uploaded. Please try again.';
        } elseif ($file['size'] > $max_image_size) {
            $errors[] = 'The image must be 2 MB or smaller.';
        } else {
            // Look at the real file content, not just its name
            $info = @getimagesize($file['tmp_name']);
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png'];

            if ($info === false || !isset($types[$info[2]])) {
                $errors[] = 'The image must be a JPG or PNG file.';
            } else {
                $image_ext = $types[$info[2]];
            }
        }
    }

    // ---------- 4. Save everything ----------
    if (empty($errors)) {
        $image_path = null;
        $saved_file = null;

        // Move the uploaded image into uploads/products/ with a random name
        if ($has_image) {
            $new_name   = bin2hex(random_bytes(8)) . '.' . $image_ext;
            $saved_file = $upload_dir . $new_name;

            if (move_uploaded_file($_FILES['image']['tmp_name'], $saved_file)) {
                $image_path = 'uploads/products/' . $new_name;
            } else {
                $errors[] = 'The image could not be saved on the server.';
            }
        }
    }

    if (empty($errors)) {
        $farmer_id   = current_user_id();
        $name        = $old['name'];
        $unit        = $old['unit'];
        $location    = $old['location'];
        $description = ($old['description'] !== '') ? $old['description'] : null;

        try {
            // Both inserts succeed together or neither is saved
            $conn->begin_transaction();

            $stmt = $conn->prepare(
                'INSERT INTO products
                    (farmer_id, category_id, name, description, price, quantity,
                     unit, min_order_qty, location, image_path)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'iissddsdss',
                $farmer_id, $category_id, $name, $description, $price, $quantity,
                $unit, $min_order, $location, $image_path
            );
            $stmt->execute();
            $product_id = $conn->insert_id;
            $stmt->close();

            // Every new product starts with quality status "pending"
            $stmt = $conn->prepare('INSERT INTO quality_records (product_id) VALUES (?)');
            $stmt->bind_param('i', $product_id);
            $stmt->execute();
            $stmt->close();

            // Tell the admins that a new product is waiting for verification
            notify_admins($conn, 'New product "' . $name . '" is waiting for quality verification.', 'admin/quality.php');

            $conn->commit();

            // Redirect so that refreshing the page does not add the product again
            $_SESSION['flash_success'] = 'Product submitted for verification. '
                . 'It will appear in the marketplace after the admin verifies it.';
            header('Location: ' . BASE_URL . 'farmer/product_add.php');
            exit;

        } catch (mysqli_sql_exception $e) {
            $conn->rollback();
            if ($saved_file !== null && file_exists($saved_file)) {
                unlink($saved_file);   // remove the image we just saved
            }
            $errors[] = 'Could not save the product. Please try again.';
        }
    }
}

$page_title  = 'Add Product';
$active_menu = 'add_product';
$extra_scripts = [BASE_URL . 'assets/js/product-form.js'];
require_once __DIR__ . '/../includes/dash_header.php';
?>

<div class="dash-heading">
    <h1>Add a product</h1>
    <p>Listings are checked before they appear in the marketplace.</p>
</div>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>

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
                               placeholder="e.g. Moulvibazar, Sylhet Region"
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
                        <label class="upload-box" id="uploadBox" for="image">
                            <img id="uploadImg" src="" alt="Selected image">
                            <span class="upload-hint">
                                <i class="bi bi-plus-lg d-block fs-5"></i>
                                Add image
                            </span>
                        </label>
                        <input type="file" id="image" name="image" accept="image/jpeg,image/png" class="d-none">
                    </div>
                    <div class="form-hint mt-2" id="imageHint">JPG or PNG, up to 2 MB.</div>
                </div>

                <button type="submit" class="btn btn-agro px-4 py-2">Submit for verification</button>
            </div>
        </div>

        <!-- ========== Side cards ========== -->
        <div class="col-xl-4">
            <div class="dash-card dash-card-cream mb-4">
                <div class="dash-card-title">Verification status</div>

                <div class="v-step done">
                    <span class="v-dot"><i class="bi bi-check-lg"></i></span>
                    <div>
                        <div class="v-title">Submitted</div>
                        <div class="v-text">Waiting for the verifier</div>
                    </div>
                </div>
                <div class="v-step">
                    <span class="v-dot"></span>
                    <div>
                        <div class="v-title">Under review</div>
                        <div class="v-text">Admin checks the details</div>
                    </div>
                </div>
                <div class="v-step">
                    <span class="v-dot"></span>
                    <div>
                        <div class="v-title">Verified or rejected</div>
                        <div class="v-text">You can see the result in My Products</div>
                    </div>
                </div>
            </div>

            <div class="dash-card">
                <div class="dash-card-title">Live preview</div>
                <img id="previewImg" class="preview-img"
                     src="<?php echo BASE_URL; ?>assets/images/market-mix.jpg" alt="Preview">
                <div class="preview-name" id="previewName">Product name</div>
                <div class="preview-meta" id="previewMeta"></div>
            </div>
        </div>

    </div>
</form>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>