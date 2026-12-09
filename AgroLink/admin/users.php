<?php
// =====================================================
// Admin: user accounts (SRS FR-03, FR-19)
//  - role tabs and a search box (name, email, business, phone)
//  - activate / deactivate farmer, buyer and logistics accounts
//  - admin accounts are protected and cannot be changed here
// An inactive user cannot log in (checked in auth/login.php).
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_role(['admin']);

$admin_id = current_user_id();

// ---------- Tabs (fixed list, so the values are safe to use in SQL) ----------
$tabs = [
    'all'       => 'All',
    'farmer'    => 'Farmers',
    'buyer'     => 'Buyers',
    'logistics' => 'Logistics',
    'admin'     => 'Admins',
];

// Read the tab and the search text (from GET, or from POST after an action)
function read_user_tab($value, array $tabs)
{
    return (is_string($value) && isset($tabs[$value])) ? $value : 'all';
}
function read_user_search($value)
{
    return is_string($value) ? mb_substr(trim($value), 0, 60) : '';
}

// ---------- Activate / deactivate (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action   = $_POST['action'] ?? '';
    $user_id  = (int) ($_POST['user_id'] ?? 0);
    $back_tab = read_user_tab($_POST['tab'] ?? 'all', $tabs);
    $back_q   = read_user_search($_POST['q'] ?? '');

    if ($action !== 'toggle' || $user_id <= 0) {
        $_SESSION['flash_error'] = 'Invalid request.';
    } elseif ($user_id === $admin_id) {
        $_SESSION['flash_error'] = 'You cannot change your own account here.';
    } else {
        $stmt = $conn->prepare('SELECT full_name, role, status FROM users WHERE user_id = ?');
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$user) {
            $_SESSION['flash_error'] = 'User not found.';
        } elseif ($user['role'] === 'admin') {
            $_SESSION['flash_error'] = 'Admin accounts cannot be deactivated.';
        } else {
            $new_status = ($user['status'] === 'active') ? 'inactive' : 'active';

            // The old status in WHERE stops a double click from switching twice
            $stmt = $conn->prepare("UPDATE users SET status = ? WHERE user_id = ? AND status = ? AND role <> 'admin'");
            $stmt->bind_param('sis', $new_status, $user_id, $user['status']);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();

            if ($changed === 1) {
                $_SESSION['flash_success'] = $user['full_name'] . ' is now ' . $new_status . '.';
            } else {
                $_SESSION['flash_error'] = 'This account was already updated. The page has been refreshed.';
            }
        }
    }

    // Redirect so that refreshing the page does not repeat the action
    $query = ['tab' => $back_tab];
    if ($back_q !== '') {
        $query['q'] = $back_q;
    }
    header('Location: ' . BASE_URL . 'admin/users.php?' . http_build_query($query));
    exit;
}

// ---------- Messages from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$tab = read_user_tab($_GET['tab'] ?? 'all', $tabs);
$q   = read_user_search($_GET['q'] ?? '');

// ---------- Count the users for each tab ----------
$counts = array_fill_keys(array_keys($tabs), 0);
$res = $conn->query('SELECT role, COUNT(*) AS c FROM users GROUP BY role');
while ($row = $res->fetch_assoc()) {
    $counts[$row['role']] = (int) $row['c'];
    $counts['all'] += (int) $row['c'];
}

// ---------- Build the WHERE part ----------
$where  = [];
$types  = '';
$params = [];

if ($tab !== 'all') {
    $where[]  = 'u.role = ?';
    $types   .= 's';
    $params[] = $tab;
}
if ($q !== '') {
    $like    = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR u.business_name LIKE ? OR u.phone LIKE ?)';
    $types  .= 'ssss';
    array_push($params, $like, $like, $like, $like);
}
$where_sql = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

// ---------- Load the users (newest first) with a small activity count ----------
$stmt = $conn->prepare(
    "SELECT u.user_id, u.full_name, u.email, u.phone, u.role, u.business_name,
            u.status, u.created_at,
            (SELECT COUNT(*) FROM products p   WHERE p.farmer_id = u.user_id)         AS product_count,
            (SELECT COUNT(*) FROM orders o     WHERE o.buyer_id = u.user_id)          AS order_count,
            (SELECT COUNT(*) FROM deliveries d WHERE d.logistics_user_id = u.user_id) AS delivery_count
     FROM users u
     $where_sql
     ORDER BY u.user_id DESC
     LIMIT 200"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title  = 'Users';
$active_menu = 'users';
require_once __DIR__ . '/../includes/dash_header.php';
?>

<h1 class="h3 mb-1">Users</h1>
<p class="text-muted-ag small mb-4">All accounts. An inactive account cannot log in.</p>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="ord-tabs">
    <?php foreach ($tabs as $key => $label): ?>
        <?php
            $tab_query = ['tab' => $key];
            if ($q !== '') {
                $tab_query['q'] = $q;
            }
        ?>
        <a class="ord-tab <?php echo ($tab === $key) ? 'active' : ''; ?>"
           href="<?php echo BASE_URL; ?>admin/users.php?<?php echo htmlspecialchars(http_build_query($tab_query)); ?>">
            <?php echo htmlspecialchars($label); ?><span class="count"><?php echo $counts[$key]; ?></span>
        </a>
    <?php endforeach; ?>
</div>

<!-- Search -->
<form method="get" action="" class="admin-search mb-3">
    <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
    <input type="text" name="q" class="form-control form-control-sm" maxlength="60"
           placeholder="Name, email, business or phone"
           value="<?php echo htmlspecialchars($q); ?>">
    <button type="submit" class="btn-act">Search</button>
    <?php if ($q !== ''): ?>
        <a class="btn btn-outline-agro btn-sm-agro" href="<?php echo BASE_URL; ?>admin/users.php?tab=<?php echo $tab; ?>">Clear</a>
    <?php endif; ?>
</form>

<?php if (empty($users)): ?>
    <div class="empty-box">
        <i class="bi bi-people fs-2 d-block mb-2"></i>
        <?php echo ($q !== '') ? 'No users match your search.' : 'No users here yet.'; ?>
    </div>
<?php else: ?>
    <div class="dash-card p-0 overflow-auto">
        <table class="table table-agro order-table admin-order-table mb-0">
            <thead>
                <tr>
                    <th>User</th>
                    <th>Role</th>
                    <th>Phone</th>
                    <th>Business</th>
                    <th>Activity</th>
                    <th>Joined</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <?php
                    $uid       = (int) $u['user_id'];
                    $is_active = ($u['status'] === 'active');
                    $can_edit  = ($u['role'] !== 'admin' && $uid !== $admin_id);

                    if ($u['role'] === 'farmer') {
                        $n = (int) $u['product_count'];
                        $activity = $n . ' product' . ($n === 1 ? '' : 's');
                    } elseif ($u['role'] === 'buyer') {
                        $n = (int) $u['order_count'];
                        $activity = $n . ' order' . ($n === 1 ? '' : 's');
                    } elseif ($u['role'] === 'logistics') {
                        $n = (int) $u['delivery_count'];
                        $activity = $n . ' deliver' . ($n === 1 ? 'y' : 'ies');
                    } else {
                        $activity = '';
                    }
                ?>
                <tr>
                    <td>
                        <div class="fw-semibold">
                            <?php echo htmlspecialchars($u['full_name']); ?>
                            <?php if ($uid === $admin_id): ?><span class="sub">(you)</span><?php endif; ?>
                        </div>
                        <div class="sub"><?php echo htmlspecialchars($u['email']); ?> &middot; ID <?php echo $uid; ?></div>
                    </td>
                    <td><?php echo htmlspecialchars(ucfirst($u['role'])); ?></td>
                    <td><?php echo !empty($u['phone']) ? htmlspecialchars($u['phone']) : '<span class="text-muted-ag">&ndash;</span>'; ?></td>
                    <td><?php echo !empty($u['business_name']) ? htmlspecialchars($u['business_name']) : '<span class="text-muted-ag">&ndash;</span>'; ?></td>
                    <td><span class="sub"><?php echo htmlspecialchars($activity); ?></span></td>
                    <td><span class="sub"><?php echo htmlspecialchars(date('d M Y', strtotime($u['created_at']))); ?></span></td>
                    <td>
                        <span class="status-badge status-<?php echo $is_active ? 'active' : 'inactive'; ?>">
                            <?php echo $is_active ? 'Active' : 'Inactive'; ?>
                        </span>
                    </td>
                    <td class="text-end">
                        <?php if ($can_edit): ?>
                            <form method="post" action="" class="m-0"
                                  onsubmit="return confirm('<?php echo $is_active
                                      ? 'Deactivate this account? The user will not be able to log in.'
                                      : 'Activate this account again?'; ?>');">
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                                <input type="hidden" name="tab" value="<?php echo htmlspecialchars($tab); ?>">
                                <input type="hidden" name="q" value="<?php echo htmlspecialchars($q); ?>">
                                <button type="submit" class="btn-act <?php echo $is_active ? 'btn-act-danger' : ''; ?>">
                                    <?php echo $is_active ? 'Deactivate' : 'Activate'; ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="form-hint mt-2 mb-0">Showing <?php echo count($users); ?> account<?php echo (count($users) === 1) ? '' : 's'; ?> (maximum 200). Admin accounts are protected.</p>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/dash_footer.php'; ?>