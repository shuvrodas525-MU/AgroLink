<?php
// =====================================================
// Notification helpers (additional feature)
// Table: notifications (notification_id, user_id, message, link, is_read, created_at)
//
//   notify($conn, $user_id, 'Your order #00006 was accepted.', 'buyer/order_details.php?id=6');
//   notify_admins($conn, 'New product waiting for verification.', 'admin/quality.php');
//
// A link is a path inside AgroLink (without BASE_URL). Anything else is not stored.
// A notification is never important enough to stop an order: errors are ignored.
// =====================================================

// Accept only simple inside links like "buyer/order_details.php?id=6" or "admin/quality.php"
function notify_clean_link($link)
{
    $link = trim((string) $link);
    return preg_match('#^[a-z_]+/[a-z_]+\.php(\?[a-z_]+=[a-z0-9_]+)?$#', $link) ? $link : null;
}

// Send one notification to one user
function notify(mysqli $conn, $user_id, $message, $link = '')
{
    $user_id = (int) $user_id;
    if ($user_id <= 0) {
        return;
    }
    $message = mb_substr(trim((string) $message), 0, 255);
    $link    = notify_clean_link($link);

    try {
        $stmt = $conn->prepare('INSERT INTO notifications (user_id, message, link) VALUES (?, ?, ?)');
        $stmt->bind_param('iss', $user_id, $message, $link);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Ignore: the main action (order, status change) must still succeed
    }
}

// Send the same notification to every active admin
function notify_admins(mysqli $conn, $message, $link = '')
{
    $message = mb_substr(trim((string) $message), 0, 255);
    $link    = notify_clean_link($link);

    try {
        $stmt = $conn->prepare(
            "INSERT INTO notifications (user_id, message, link)
             SELECT user_id, ?, ? FROM users WHERE role = 'admin' AND status = 'active'"
        );
        $stmt->bind_param('ss', $message, $link);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        // Ignore, see notify()
    }
}
// Number of unread notifications of a user (used by the bell icon)
function notify_unread_count(mysqli $conn, $user_id)
{
    try {
        $stmt = $conn->prepare('SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND is_read = 0');
        $user_id = (int) $user_id;
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $count = (int) $stmt->get_result()->fetch_assoc()['c'];
        $stmt->close();
        return $count;
    } catch (Throwable $e) {
        return 0;
    }
}