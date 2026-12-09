<?php
// =====================================================
// Shared notifications page for all roles (additional feature)
// Shows the latest 50 notifications of the logged-in user.
// New (unread) ones are highlighted; opening this page marks them as read.
//
// Usage (one small file per role, e.g. farmer/notifications.php):
//   $notif_role = 'farmer';
//   require __DIR__ . '/../includes/notifications_page.php';
// =====================================================

// This file must be included by a role page, never opened directly
if (!isset($notif_role) || !in_array($notif_role, ['farmer', 'buyer', 'logistics', 'admin'], true)) {
    http_response_code(404);
    exit('Not found');
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/order_functions.php';
require_role([$notif_role]);

$user_id  = current_user_id();
$use_dash = ($notif_role !== 'buyer');   // buyers use the public layout

// ---------- Load the latest 50 notifications ----------
$stmt = $conn->prepare(
    'SELECT notification_id, message, link, is_read, created_at
     FROM notifications
     WHERE user_id = ?
     ORDER BY notification_id DESC
     LIMIT 50'
);
$stmt->bind_param('i', $user_id);
$stmt->execute();
$notes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$unread = 0;
foreach ($notes as $n) {
    if ((int) $n['is_read'] === 0) {
        $unread++;
    }
}

// ---------- Mark everything as read (the list above still shows what was new) ----------
if ($unread > 0) {
    $stmt = $conn->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->close();
}

$page_title = 'Notifications';
if ($use_dash) {
    $active_menu = '';
    require_once __DIR__ . '/dash_header.php';
} else {
    $active_nav = '';
    require_once __DIR__ . '/header.php';
    echo '<div class="container py-5">';
}
?>

<div class="dash-heading">
    <p class="eyebrow mb-1">My account</p>
    <h1>Notifications</h1>
    <p>
        <?php echo ($unread > 0)
            ? $unread . ' new notification' . ($unread === 1 ? '' : 's') . '.'
            : 'You are all caught up.'; ?>
    </p>
</div>

<?php if (empty($notes)): ?>
    <div class="empty-box">
        <i class="bi bi-bell fs-2 d-block mb-2"></i>
        No notifications yet. Updates about your orders and products will appear here.
    </div>
<?php else: ?>
    <div class="dash-card p-2 notif-list">
        <?php foreach ($notes as $n): ?>
            <?php
                $is_new = ((int) $n['is_read'] === 0);
                $link   = notify_clean_link($n['link'] ?? '');
                $tag    = ($link !== null) ? 'a' : 'div';
            ?>
            <<?php echo $tag; ?> class="notif-row <?php echo $is_new ? 'is-new' : ''; ?>"
                <?php if ($link !== null): ?>href="<?php echo BASE_URL . htmlspecialchars($link); ?>"<?php endif; ?>>
                <i class="bi <?php echo $is_new ? 'bi-bell-fill' : 'bi-bell'; ?>"></i>
                <span class="notif-text">
                    <?php echo htmlspecialchars($n['message']); ?>
                    <span class="d-block notif-time"><?php echo htmlspecialchars(order_format_date($n['created_at'])); ?></span>
                </span>
                <?php if ($is_new): ?>
                    <span class="status-badge status-accepted ms-auto">New</span>
                <?php elseif ($link !== null): ?>
                    <i class="bi bi-chevron-right ms-auto"></i>
                <?php endif; ?>
            </<?php echo $tag; ?>>
        <?php endforeach; ?>
    </div>
    <p class="form-hint mt-2 mb-0">Showing the latest <?php echo count($notes); ?> notification<?php echo (count($notes) === 1) ? '' : 's'; ?> (maximum 50).</p>
<?php endif; ?>
<?php
if ($use_dash) {
    require_once __DIR__ . '/dash_footer.php';
} else {
    echo '</div>';
    require_once __DIR__ . '/footer.php';
}