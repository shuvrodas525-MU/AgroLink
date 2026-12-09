<?php
// =====================================================
// Admin: product categories (SRS FR-19)
//  - add a category
//  - edit the name and description of a category
//  - delete a category only when no product uses it
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['admin']);

$page_url = BASE_URL . 'admin/categories.php';

// ---------- Save (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action      = $_POST['action'] ?? '';
    $category_id = (int) ($_POST['category_id'] ?? 0);
    $name        = trim(is_string($_POST['category_name'] ?? null) ? $_POST['category_name'] : '');
    $description = trim(is_string($_POST['description'] ?? null) ? $_POST['description'] : '');
    $redirect    = $page_url;

    if ($action === 'add' || $action === 'update') {
        // ----- Validate -----
        $error = '';
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) {
            $error = 'Category name must be between 2 and 60 characters.';
        } elseif (mb_strlen($description) > 255) {
            $error = 'Description must be 255 characters or less.';
        } elseif ($action === 'update' && $category_id <= 0) {
            $error = 'Invalid request.';
        }

        // The same name may not be used twice (the check ignores upper/lower case)
        if ($error === '') {
            $stmt = $conn->prepare('SELECT category_id FROM categories WHERE category_name = ? AND category_id <> ?');
            $stmt->bind_param('si', $name, $category_id);
            $stmt->execute();
            if ($stmt->get_result()->fetch_assoc()) {
                $error = 'A category with this name already exists.';
            }
            $stmt->close();
        }

        if ($error === '') {
            $desc_value = ($description !== '') ? $description : null;
            try {
                if ($action === 'add') {
                    $stmt = $conn->prepare('INSERT INTO categories (category_name, description) VALUES (?, ?)');
                    $stmt->bind_param('ss', $name, $desc_value);
                    $stmt->execute();
                    $stmt->close();
                    $_SESSION['flash_success'] = 'Category "' . $name . '" was added.';
                } else {
                    $stmt = $conn->prepare('UPDATE categories SET category_name = ?, description = ? WHERE category_id = ?');
                    $stmt->bind_param('ssi', $name, $desc_value, $category_id);
                    $stmt->execute();
                    $stmt->close();
                    $_SESSION['flash_success'] = 'Category "' . $name . '" was saved.';
                }
            } catch (mysqli_sql_exception $e) {
                $error = 'Could not save the category. Please try again.';
            }
        }

        if ($error !== '') {
            // Keep the typed values so the form can show them again
            $_SESSION['flash_error']  = $error;
            $_SESSION['old_category'] = ['category_name' => $name, 'description' => $description];
            if ($action === 'update') {
                $redirect = $page_url . '?edit=' . $category_id;
            }
        }

    } elseif ($action === 'delete' && $category_id > 0) {
        // ----- Delete only an unused category -----
        $stmt = $conn->prepare('SELECT COUNT(*) AS n FROM products WHERE category_id = ?');
        $stmt->bind_param('i', $category_id);
        $stmt->execute();
        $used = (int) $stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();

        if ($used > 0) {
            $_SESSION['flash_error'] = 'This category is used by ' . $used . ' product' . ($used === 1 ? '' : 's') . ' and cannot be deleted.';
        } else {
            try {
                $stmt = $conn->prepare('DELETE FROM categories WHERE category_id = ?');
                $stmt->bind_param('i', $category_id);
                $stmt->execute();
                $deleted = $stmt->affected_rows;
                $stmt->close();

                $_SESSION[$deleted === 1 ? 'flash_success' : 'flash_error'] =
                    ($deleted === 1) ? 'Category deleted.' : 'Category not found.';
            } catch (mysqli_sql_exception $e) {
                // The foreign key blocks the delete if a product was added meanwhile
                $_SESSION['flash_error'] = 'This category is in use and cannot be deleted.';
            }
        }

    } else {
        $_SESSION['flash_error'] = 'Invalid request.';
    }

    // Redirect so that refreshing the page does not repeat the action
    header('Location: ' . $redirect);
    exit;
}

// ---------- Messages and old values from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
$old             = $_SESSION['old_category'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['old_category']);

// ---------- Load the categories with their product counts ----------
$res = $conn->query(
    "SELECT c.category_id, c.category_name, c.description,
            COUNT(p.product_id) AS product_count,
            SUM(p.is_active = 1) AS active_count
     FROM categories c
     LEFT JOIN products p ON p.category_id = c.category_id
     GROUP BY c.category_id, c.category_name, c.description
     ORDER BY c.category_name"
);
$categories = $res->fetch_all(MYSQLI_ASSOC);

// ---------- Edit mode (?edit=ID) ----------
$edit = null;
$edit_id = (int) ($_GET['edit'] ?? 0);
if ($edit_id > 0) {
    foreach ($categories as $c) {
        if ((int) $c['category_id'] === $edit_id) {
            $edit = $c;
            break;
        }
    }
}

// Values shown in the form
if ($old !== null) {
    $form_name = $old['category_name'];
    $form_desc = $old['description'];
} elseif ($edit !== null) {
    $form_name = $edit['category_name'];
    $form_desc = (string) ($edit['description'] ?? '');
} else {
    $form_name = '';
    $form_desc = '';
}

$page_title  = 'Categories';
$active_menu = 'categories';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Categories</h1>
<p class="text-muted-ag small mb-4">Categories group the products in the marketplace. A category in use cannot be deleted.</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="row g-4">

    <!-- ========== List ========== -->
    <div class="col-lg-8">
        <?php if (empty($categories)): ?>
            <div class="empty-box">
                <i class="bi bi-tags fs-2 d-block mb-2"></i>
                No categories yet. Add the first one on the right.
            </div>
        <?php else: ?>
            <div class="dash-card p-0 overflow-auto">
                <table class="table table-agro order-table admin-order-table mb-0">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Products</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($categories as $c): ?>
                        <?php
                            $cid   = (int) $c['category_id'];
                            $count = (int) $c['product_count'];
                        ?>
                        <tr <?php echo ($edit !== null && $cid === (int) $edit['category_id']) ? 'class="table-active"' : ''; ?>>
                            <td>
                                <div class="fw-semibold"><?php echo htmlspecialchars($c['category_name']); ?></div>
                                <?php if (!empty($c['description'])): ?>
                                    <div class="sub"><?php echo htmlspecialchars($c['description']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php echo $count; ?>
                                <?php if ($count > 0): ?>
                                    <div class="sub"><?php echo (int) $c['active_count']; ?> active</div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-2">
                                    <a class="btn btn-outline-agro btn-sm-agro" href="<?php echo $page_url; ?>?edit=<?php echo $cid; ?>">Edit</a>
                                    <?php if ($count === 0): ?>
                                        <form method="post" action="<?php echo $page_url; ?>" class="m-0"
                                              onsubmit="return confirm('Delete this category?');">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="category_id" value="<?php echo $cid; ?>">
                                            <button type="submit" class="btn-act btn-act-danger">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- ========== Add / edit form ========== -->
    <div class="col-lg-4">
        <div class="dash-card">
            <div class="dash-card-title"><?php echo ($edit !== null) ? 'Edit category' : 'Add a category'; ?></div>

            <form method="post" action="<?php echo $page_url; ?>">
                <input type="hidden" name="action" value="<?php echo ($edit !== null) ? 'update' : 'add'; ?>">
                <?php if ($edit !== null): ?>
                    <input type="hidden" name="category_id" value="<?php echo (int) $edit['category_id']; ?>">
                <?php endif; ?>

                <div class="mb-3">
                    <label class="form-label" for="category_name">Name</label>
                    <input type="text" class="form-control" id="category_name" name="category_name"
                           maxlength="60" required
                           value="<?php echo htmlspecialchars($form_name); ?>">
                </div>

                <div class="mb-3">
                    <label class="form-label" for="description">Description (optional)</label>
                    <input type="text" class="form-control" id="description" name="description"
                           maxlength="255"
                           value="<?php echo htmlspecialchars($form_desc); ?>">
                </div>

                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-agro px-4">
                        <?php echo ($edit !== null) ? 'Save changes' : 'Add category'; ?>
                    </button>
                    <?php if ($edit !== null): ?>
                        <a class="btn btn-outline-agro px-4" href="<?php echo $page_url; ?>">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>