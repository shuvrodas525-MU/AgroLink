<?php
// =====================================================
// Shared profile page for all roles (SRS FR-04)
// A user can view and update their own details and change
// their password. The email address is shown but not changed.
//
// Usage (one small file per role, e.g. farmer/profile.php):
//   $profile_role = 'farmer';
//   require __DIR__ . '/../includes/profile_page.php';
// =====================================================

// This file must be included by a role page, never opened directly
if (!isset($profile_role) || !in_array($profile_role, ['farmer', 'buyer', 'logistics', 'admin'], true)) {
    http_response_code(404);
    exit('Not found');
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/avatar.php';
require_role([$profile_role]);

$user_id     = current_user_id();
$profile_url = BASE_URL . $profile_role . '/profile.php';
$use_dash    = ($profile_role !== 'buyer');   // buyers use the public layout

// Profile photo: JPG or PNG, at most 2 MB, saved in uploads/avatars/
$avatar_max_size = 2 * 1024 * 1024;
$avatar_dir      = dirname(__DIR__) . '/uploads/avatars/';

// Current photo path of this user (or null)
function profile_current_photo(mysqli $conn, $user_id)
{
    $stmt = $conn->prepare('SELECT profile_image FROM users WHERE user_id = ?');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return avatar_valid_path($row['profile_image'] ?? null) ? $row['profile_image'] : null;
}

// Read a text field from POST (safe if it is missing or an array)
function profile_post_text($key)
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

// ---------- Save (POST only) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'details') {
        // ----- 1. Personal details -----
        $full_name     = profile_post_text('full_name');
        $phone         = profile_post_text('phone');
        $business_name = profile_post_text('business_name');
        $address       = profile_post_text('address');

        $error = '';
        if (mb_strlen($full_name) < 2 || mb_strlen($full_name) > 100) {
            $error = 'Full name must be between 2 and 100 characters.';
        } elseif (!preg_match('/^[0-9+\-\s]{7,20}$/', $phone)) {
            $error = 'Please enter a valid phone number (digits, + and - only).';
        } elseif (mb_strlen($business_name) > 120) {
            $error = 'Business name must be 120 characters or less.';
        } elseif (mb_strlen($address) > 255) {
            $error = 'Address must be 255 characters or less.';
        }

        if ($error === '') {
            $business_value = ($business_name !== '') ? $business_name : null;
            $address_value  = ($address !== '') ? $address : null;

            $stmt = $conn->prepare(
                'UPDATE users SET full_name = ?, phone = ?, business_name = ?, address = ? WHERE user_id = ?'
            );
            $stmt->bind_param('ssssi', $full_name, $phone, $business_value, $address_value, $user_id);
            $stmt->execute();
            $stmt->close();

            // The name in the sidebar / navbar comes from the session
            $_SESSION['full_name']     = $full_name;
            $_SESSION['flash_success'] = 'Your profile was saved.';
        } else {
            $_SESSION['flash_error'] = $error;
            $_SESSION['old_profile'] = [
                'full_name'     => $full_name,
                'phone'         => $phone,
                'business_name' => $business_name,
                'address'       => $address,
            ];
        }

    } elseif ($action === 'password') {
        // ----- 2. Change password -----
        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
        $current = is_string($current) ? $current : '';
        $new     = is_string($new) ? $new : '';
        $confirm = is_string($confirm) ? $confirm : '';

        $stmt = $conn->prepare('SELECT password_hash FROM users WHERE user_id = ?');
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || !password_verify($current, $row['password_hash'])) {
            $_SESSION['flash_error'] = 'Your current password is not correct.';
        } elseif (strlen($new) < 6) {
            $_SESSION['flash_error'] = 'The new password must be at least 6 characters.';
        } elseif ($new !== $confirm) {
            $_SESSION['flash_error'] = 'The new password and the confirmation do not match.';
        } elseif (password_verify($new, $row['password_hash'])) {
            $_SESSION['flash_error'] = 'The new password must be different from the current one.';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
            $stmt->bind_param('si', $hash, $user_id);
            $stmt->execute();
            $stmt->close();

            session_regenerate_id(true);   // a new session id after a password change
            $_SESSION['flash_success'] = 'Your password was changed.';
        }

    } elseif ($action === 'photo') {
        // ----- 3. Upload a new profile photo -----
        $file  = $_FILES['photo'] ?? null;
        $error = '';
        $ext   = '';

        if (!is_array($file) || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $error = 'Please choose a photo first.';
        } elseif ($file['error'] !== UPLOAD_ERR_OK) {
            $error = 'The photo could not be uploaded. Please try again.';
        } elseif ($file['size'] > $avatar_max_size) {
            $error = 'The photo must be 2 MB or smaller.';
        } else {
            // Look at the real file content, not just its name
            $info  = @getimagesize($file['tmp_name']);
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png'];
            if ($info === false || !isset($types[$info[2]])) {
                $error = 'The photo must be a JPG or PNG image.';
            } else {
                $ext = $types[$info[2]];
            }
        }

        if ($error === '') {
            if (!is_dir($avatar_dir)) {
                mkdir($avatar_dir, 0755, true);
            }

            // A random file name: nobody can guess or overwrite another user's photo
            $new_path = 'uploads/avatars/' . bin2hex(random_bytes(8)) . '.' . $ext;
            $old_path = profile_current_photo($conn, $user_id);

            if (!move_uploaded_file($file['tmp_name'], dirname(__DIR__) . '/' . $new_path)) {
                $error = 'The photo could not be saved on the server.';
            } else {
                $stmt = $conn->prepare('UPDATE users SET profile_image = ? WHERE user_id = ?');
                $stmt->bind_param('si', $new_path, $user_id);
                $stmt->execute();
                $stmt->close();

                // Remove the old photo file
                if ($old_path !== null && is_file(dirname(__DIR__) . '/' . $old_path)) {
                    unlink(dirname(__DIR__) . '/' . $old_path);
                }

                avatar_remember($user_id, $new_path);
                $_SESSION['flash_success'] = 'Your profile photo was updated.';
            }
        }

        if ($error !== '') {
            $_SESSION['flash_error'] = $error;
        }

    } elseif ($action === 'photo_remove') {
        // ----- 4. Remove the profile photo -----
        $old_path = profile_current_photo($conn, $user_id);

        $stmt = $conn->prepare('UPDATE users SET profile_image = NULL WHERE user_id = ?');
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $stmt->close();

        if ($old_path !== null && is_file(dirname(__DIR__) . '/' . $old_path)) {
            unlink(dirname(__DIR__) . '/' . $old_path);
        }

        avatar_remember($user_id, '');
        $_SESSION['flash_success'] = 'Your profile photo was removed.';

    } else {
        $_SESSION['flash_error'] = 'Invalid request.';
    }

    // Redirect so that refreshing the page does not send the form again
    header('Location: ' . $profile_url);
    exit;
}

// ---------- Messages and old values from the previous request ----------
$success_message = $_SESSION['flash_success'] ?? '';
$error_message   = $_SESSION['flash_error'] ?? '';
$old             = $_SESSION['old_profile'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['old_profile']);

// ---------- Load my account ----------
$stmt = $conn->prepare(
    'SELECT full_name, email, phone, role, business_name, address, status, created_at, profile_image
     FROM users WHERE user_id = ?'
);
$stmt->bind_param('i', $user_id);
$stmt->execute();
$me = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Photo and initials for the account card
avatar_remember($user_id, $me['profile_image'] ?? '');
$photo_url = avatar_url($conn, $user_id);
$me_initials = '';
foreach (array_slice(explode(' ', trim($me['full_name'])), 0, 2) as $part) {
    $me_initials .= mb_strtoupper(mb_substr($part, 0, 1));
}

$form = [
    'full_name'     => $old['full_name']     ?? $me['full_name'],
    'phone'         => $old['phone']         ?? (string) ($me['phone'] ?? ''),
    'business_name' => $old['business_name'] ?? (string) ($me['business_name'] ?? ''),
    'address'       => $old['address']       ?? (string) ($me['address'] ?? ''),
];

// Short hint for the address field, depending on the role
$address_hints = [
    'farmer'    => 'Delivery agents use this address to pick up your orders.',
    'buyer'     => 'This address is filled in for you at checkout.',
    'logistics' => 'Your base or office address.',
    'admin'     => 'Optional.',
];

$page_title = 'My profile';
if ($use_dash) {
    $active_menu = 'profile';
    require_once __DIR__ . '/dash_header.php';
} else {
    $active_nav = '';
    require_once __DIR__ . '/header.php';
    echo '<div class="container py-5">';
}
?>

<div class="dash-heading">
    <p class="eyebrow mb-1">My account</p>
    <h1>My profile</h1>
    <p>Update your contact details and password.</p>
</div>

<?php if ($success_message !== ''): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
<?php endif; ?>
<?php if ($error_message !== ''): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error_message); ?></div>
<?php endif; ?>

<div class="row g-4">

    <!-- ========== Details ========== -->
    <div class="col-lg-7">
        <div class="dash-card">
            <div class="dash-card-title">Personal details</div>

            <form method="post" action="<?php echo $profile_url; ?>">
                <input type="hidden" name="action" value="details">

                <div class="mb-3">
                    <label class="form-label" for="full_name">Full name</label>
                    <input type="text" class="form-control" id="full_name" name="full_name"
                           maxlength="100" required
                           value="<?php echo htmlspecialchars($form['full_name']); ?>">
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label" for="email">Email</label>
                        <input type="email" class="form-control" id="email"
                               value="<?php echo htmlspecialchars($me['email']); ?>" disabled>
                        <div class="form-hint mt-1">The email is your login and cannot be changed here.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="phone">Phone</label>
                        <input type="text" class="form-control" id="phone" name="phone"
                               maxlength="20" required placeholder="017XXXXXXXX"
                               value="<?php echo htmlspecialchars($form['phone']); ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="business_name">Business name (optional)</label>
                    <input type="text" class="form-control" id="business_name" name="business_name"
                           maxlength="120"
                           value="<?php echo htmlspecialchars($form['business_name']); ?>">
                </div>

                <div class="mb-4">
                    <label class="form-label" for="address">Address</label>
                    <input type="text" class="form-control" id="address" name="address"
                           maxlength="255" placeholder="House 12, Zindabazar, Sylhet"
                           value="<?php echo htmlspecialchars($form['address']); ?>">
                    <div class="form-hint mt-1"><?php echo htmlspecialchars($address_hints[$profile_role]); ?></div>
                </div>

                <button type="submit" class="btn btn-agro px-4">Save details</button>
            </form>
        </div>
    </div>

    <!-- ========== Account and password ========== -->
    <div class="col-lg-5">
        <div class="dash-card dash-card-cream mb-4">

            <!-- Profile photo -->
            <form method="post" action="<?php echo $profile_url; ?>" enctype="multipart/form-data" class="photo-block" id="photoForm">
                <input type="hidden" name="action" value="photo">
                <input type="file" name="photo" id="photoInput" accept="image/jpeg,image/png" class="visually-hidden">

                <label for="photoInput" class="photo-ring" title="Change photo">
                    <?php if ($photo_url !== null): ?>
                        <img src="<?php echo htmlspecialchars($photo_url); ?>" alt="Profile photo" id="photoPreview">
                    <?php else: ?>
                        <img src="" alt="Profile photo" id="photoPreview" class="d-none">
                        <span class="photo-initials" id="photoInitials"><?php echo htmlspecialchars($me_initials); ?></span>
                    <?php endif; ?>
                    <span class="photo-overlay"><i class="bi bi-camera"></i></span>
                </label>

                <div class="photo-info">
                    <div class="photo-name"><?php echo htmlspecialchars($me['full_name']); ?></div>
                    <div class="photo-role"><?php echo htmlspecialchars(ucfirst($me['role'])); ?></div>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <label for="photoInput" class="btn btn-outline-agro btn-sm-agro mb-0">
                            <i class="bi bi-image"></i> <?php echo ($photo_url !== null) ? 'Change' : 'Choose photo'; ?>
                        </label>
                        <button type="submit" class="btn btn-agro btn-sm-agro d-none" id="photoSave">
                            <i class="bi bi-cloud-arrow-up"></i> Save photo
                        </button>
                        <?php if ($photo_url !== null): ?>
                            <button type="submit" class="btn-act btn-act-danger" form="photoRemoveForm"
                                    onclick="return confirm('Remove your profile photo?');">Remove</button>
                        <?php endif; ?>
                    </div>
                    <div class="form-hint mt-1" id="photoHint">JPG or PNG, up to 2 MB. A square photo looks best.</div>
                </div>
            </form>
            <?php if ($photo_url !== null): ?>
                <form method="post" action="<?php echo $profile_url; ?>" id="photoRemoveForm" class="d-none">
                    <input type="hidden" name="action" value="photo_remove">
                </form>
            <?php endif; ?>

            <div class="detail-line"><span class="label">Role</span><span><?php echo htmlspecialchars(ucfirst($me['role'])); ?></span></div>
            <div class="detail-line">
                <span class="label">Status</span>
                <span class="status-badge status-<?php echo ($me['status'] === 'active') ? 'active' : 'inactive'; ?>">
                    <?php echo htmlspecialchars(ucfirst($me['status'])); ?>
                </span>
            </div>
            <div class="detail-line"><span class="label">Member since</span><span><?php echo htmlspecialchars(date('d M Y', strtotime($me['created_at']))); ?></span></div>
        </div>

        <div class="dash-card">
            <div class="dash-card-title">Change password</div>

            <form method="post" action="<?php echo $profile_url; ?>" autocomplete="off">
                <input type="hidden" name="action" value="password">

                <div class="mb-3">
                    <label class="form-label" for="current_password">Current password</label>
                    <input type="password" class="form-control" id="current_password" name="current_password" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="new_password">New password</label>
                    <input type="password" class="form-control" id="new_password" name="new_password" minlength="6" required>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="confirm_password">Confirm new password</label>
                    <input type="password" class="form-control" id="confirm_password" name="confirm_password" minlength="6" required>
                </div>

                <button type="submit" class="btn btn-outline-agro px-4">Change password</button>
            </form>
        </div>
    </div>
</div>

<script>
// Show the chosen photo at once and check its size before it is sent
(function () {
    var input    = document.getElementById('photoInput');
    var preview  = document.getElementById('photoPreview');
    var initials = document.getElementById('photoInitials');
    var save     = document.getElementById('photoSave');
    var hint     = document.getElementById('photoHint');
    if (!input) {
        return;
    }

    input.addEventListener('change', function () {
        var file = input.files[0];
        if (!file) {
            return;
        }
        if (file.size > 2 * 1024 * 1024) {
            hint.textContent = 'This photo is larger than 2 MB. Please choose a smaller one.';
            hint.classList.add('text-danger');
            save.classList.add('d-none');
            input.value = '';
            return;
        }
        if (file.type !== 'image/jpeg' && file.type !== 'image/png') {
            hint.textContent = 'Please choose a JPG or PNG image.';
            hint.classList.add('text-danger');
            save.classList.add('d-none');
            input.value = '';
            return;
        }

        preview.src = URL.createObjectURL(file);
        preview.classList.remove('d-none');
        if (initials) {
            initials.classList.add('d-none');
        }
        hint.textContent = file.name + ' - press Save photo to keep it.';
        hint.classList.remove('text-danger');
        save.classList.remove('d-none');
    });
})();
</script>

<?php
if ($use_dash) {
    require_once __DIR__ . '/dash_footer.php';
} else {
    echo '</div>';
    require_once __DIR__ . '/footer.php';
}