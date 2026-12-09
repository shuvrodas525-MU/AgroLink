<?php
// =====================================================
// Login page (SRS FR-02)
// =====================================================

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

// Already logged in? Go to the user's own page.
if (is_logged_in()) {
    header('Location: ' . role_home_url(current_role()));
    exit;
}

$errors = [];
$email  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $errors[] = 'Please enter your email and password.';
    } else {
        // Find the user by email (prepared statement)
        $stmt = $conn->prepare(
            'SELECT user_id, full_name, password_hash, role, status
             FROM users WHERE email = ?'
        );
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // The same message for "no such email" and "wrong password"
        // so that nobody can find out which emails are registered.
        if (!$user || !password_verify($password, $user['password_hash'])) {
            $errors[] = 'Invalid email or password.';
        } elseif ($user['status'] !== 'active') {
            $errors[] = 'This account is inactive. Please contact the administrator.';
        } else {
            // Success: start a fresh session and remember the user
            session_regenerate_id(true);
            $_SESSION['user_id']   = (int) $user['user_id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role']      = $user['role'];

            header('Location: ' . role_home_url($user['role']));
            exit;
        }
    }
}

$page_title = 'Login';
require_once __DIR__ . '/../includes/header.php';
?>

<section class="row g-0">

    <div class="col-lg-6 auth-side d-none d-lg-flex">
        <p class="hero-eyebrow">FRESH &bull; VERIFIED &bull; DIRECT</p>
        <h2>Welcome <span>back.</span></h2>
        <p>Log in to manage your products, orders and deliveries from one place.</p>
    </div>

    <div class="col-lg-6 auth-form-wrap">
        <div class="auth-card">
            <h2 class="h3 mb-1">Log in to AgroLink</h2>
            <p class="small text-muted-ag mb-4">
                New here? <a href="<?php echo BASE_URL; ?>auth/register.php">Create an account</a>
            </p>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <ul class="mb-0 ps-3">
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo htmlspecialchars($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post" action="">
                <div class="mb-3">
                    <label class="form-label" for="email">Email</label>
                    <input type="email" class="form-control" id="email" name="email"
                           maxlength="150" required autofocus
                           value="<?php echo htmlspecialchars($email); ?>">
                </div>

                <div class="mb-4">
                    <label class="form-label" for="password">Password</label>
                    <input type="password" class="form-control" id="password" name="password" required>
                </div>

                <button type="submit" class="btn btn-agro w-100 py-2">Log in</button>
            </form>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>