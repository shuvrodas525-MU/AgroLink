<?php
// =====================================================
// Profile photo helpers (additional feature)
// Column: users.profile_image (e.g. "uploads/avatars/3f9a0c1d2e4b5a6c.jpg")
//
//   $src = avatar_url($conn, $user_id);   // full URL, or null when there is no photo
//   avatar_remember($user_id, $path);     // call after the photo was changed
//
// The path is kept in the session, so the navbar and the sidebar
// do not read the database on every page.
// =====================================================

// Only paths that our upload code creates are accepted
function avatar_valid_path($path)
{
    return is_string($path) && preg_match('#^uploads/avatars/[a-f0-9]{16}\.(jpg|png)$#', $path) === 1;
}

// Store the current photo path of a user in the session
function avatar_remember($user_id, $path)
{
    $_SESSION['avatar_for']  = (int) $user_id;
    $_SESSION['avatar_path'] = avatar_valid_path($path) ? $path : '';
}

// URL of the user's photo, or null when the user has no photo
function avatar_url($conn, $user_id)
{
    $user_id = (int) $user_id;
    if ($user_id <= 0) {
        return null;
    }

    // Read the database only when the session does not know this user's photo yet
    if (($_SESSION['avatar_for'] ?? 0) !== $user_id) {
        if (!($conn instanceof mysqli)) {
            return null;
        }
        try {
            $stmt = $conn->prepare('SELECT profile_image FROM users WHERE user_id = ?');
            $stmt->bind_param('i', $user_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            avatar_remember($user_id, $row['profile_image'] ?? '');
        } catch (Throwable $e) {
            return null;
        }
    }

    $path = $_SESSION['avatar_path'] ?? '';
    return avatar_valid_path($path) ? BASE_URL . $path : null;
}