<?php
// =====================================================
// Register page (SRS FR-01)
// Creates a farmer, buyer or logistics account.
// Admin accounts cannot be created here.
// =====================================================

require_once __DIR__ . '/../config/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!defined('BASE_URL')) {
    define('BASE_URL', '/AgroLink/');
}

$allowed_roles = ['farmer', 'buyer', 'logistics'];
$errors  = [];
$success = false;

// Values shown again in the form if something goes wrong
$old = [
    'role'          => 'buyer',
    'full_name'     => '',
    'email'         => '',
    'phone'         => '',
    'business_name' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- 1. Read the submitted values ----------
    $old['role']          = $_POST['role'] ?? '';
    $old['full_name']     = trim($_POST['full_name'] ?? '');
    $old['email']         = strtolower(trim($_POST['email'] ?? ''));
    $old['phone']         = trim($_POST['phone'] ?? '');
    $old['business_name'] = trim($_POST['business_name'] ?? '');
    $password             = $_POST['password'] ?? '';

    // ---------- 2. Validate on the server ----------
    if (!in_array($old['role'], $allowed_roles, true)) {
        $errors[] = 'Please choose a valid role.';
        $old['role'] = 'buyer';
    }
    if (strlen($old['full_name']) < 2 || strlen($old['full_name']) > 100) {
        $errors[] = 'Full name must be between 2 and 100 characters.';
    }
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || strlen($old['email']) > 150) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (!preg_match('/^[0-9+\-\s]{7,20}$/', $old['phone'])) {
        $errors[] = 'Please enter a valid phone number (digits, + and - only).';
    }
    if (strlen($password) < 6) {
        $errors[] = 'Password must be at least 6 characters.';
    }
    if (strlen($old['business_name']) > 120) {
        $errors[] = 'Business name must be 120 characters or less.';
    }

    // ---------- 3. Is the email already used? ----------
    if (empty($errors)) {
        $stmt = $conn->prepare('SELECT user_id FROM users WHERE email = ?');
        $stmt->bind_param('s', $old['email']);
        $stmt->execute();
        $stmt->store_result();
        if ($stmt->num_rows > 0) {
            $errors[] = 'This email is already registered. Please log in instead.';
        }
        $stmt->close();
    }

    // ---------- 4. Save the new user ----------
    if (empty($errors)) {
        $password_hash = password_hash($password, PASSWORD_DEFAULT);
        $business_name = ($old['business_name'] !== '') ? $old['business_name'] : null;

        try {
            $stmt = $conn->prepare(
                'INSERT INTO users (full_name, email, phone, password_hash, role, business_name)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'ssssss',
                $old['full_name'],
                $old['email'],
                $old['phone'],
                $password_hash,
                $old['role'],
                $business_name
            );
            $stmt->execute();
            $stmt->close();

            $success = true;
            $old = ['role' => 'buyer', 'full_name' => '', 'email' => '', 'phone' => '', 'business_name' => ''];
        } catch (mysqli_sql_exception $e) {
            $errors[] = 'Could not create the account. Please try again.';
        }
    }
}

$page_title = 'Create account';
require_once __DIR__ . '/../includes/header.php';
?>

<section class="row g-0">

    <!-- Left side: welcome text (hidden on small screens) -->
    <div class="col-lg-6 auth-side d-none d-lg-flex">
        <p class="hero-eyebrow">FRESH &bull; VERIFIED &bull; DIRECT</p>
        <h2>Join the people <span>growing the market.</span></h2>
        <p>One account gives you the right dashboard, the right permissions and a clear record of every order.</p>
        <ul>
            <li><i class="bi bi-circle-fill"></i> Farmers list produce and manage orders</li>
            <li><i class="bi bi-circle-fill"></i> Buyers search, compare and order</li>
            <li><i class="bi bi-circle-fill"></i> Logistics partners update deliveries</li>
        </ul>
    </div>

    <!-- Right side: the form -->
    <div class="col-lg-6 auth-form-wrap">
        <div class="auth-card">
            <h2 class="h3 mb-1">Create your account</h2>
            <p class="small text-muted-ag mb-4">
                Already registered? <a href="<?php echo BASE_URL; ?>auth/login.php">Log in</a>
            </p>

            <?php if ($success): ?>
                <div class="alert alert-success">
                    Your account was created successfully.
                    <a href="<?php echo BASE_URL; ?>auth/login.php" class="alert-link">Log in now</a>.
                </div>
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

            <form method="post" action="">

                <label class="form-label">I am a</label>
                <div class="role-group mb-3">
                    <?php foreach ($allowed_roles as $role): ?>
                        <input type="radio" class="btn-check" name="role"
                               id="role_<?php echo $role; ?>" value="<?php echo $role; ?>"
                               <?php echo ($old['role'] === $role) ? 'checked' : ''; ?>>
                        <label class="btn-role" for="role_<?php echo $role; ?>">
                            <?php echo ucfirst($role); ?>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="full_name">Full name</label>
                    <input type="text" class="form-control" id="full_name" name="full_name"
                           maxlength="100" required
                           value="<?php echo htmlspecialchars($old['full_name']); ?>">
                </div>

                <div class="mb-3">
                    <label class="form-label" for="email">Email</label>
                    <input type="email" class="form-control" id="email" name="email"
                           maxlength="150" required
                           value="<?php echo htmlspecialchars($old['email']); ?>">
                </div>

                <div class="mb-3">
                    <label class="form-label" for="phone">Phone</label>
                    <input type="text" class="form-control" id="phone" name="phone"
                           maxlength="20" required placeholder="017XXXXXXXX"
                           value="<?php echo htmlspecialchars($old['phone']); ?>">
                </div>

                <div class="mb-3">
                    <label class="form-label" for="password">Password</label>
                    <input type="password" class="form-control" id="password" name="password"
                           minlength="6" required>
                    <div class="form-hint mt-1">Password must be at least 6 characters.</div>
                </div>

                <div class="mb-4">
                    <label class="form-label" for="business_name">Business name (optional)</label>
                    <input type="text" class="form-control" id="business_name" name="business_name"
                           maxlength="120" placeholder="e.g. Hotel Surma, Sylhet"
                           value="<?php echo htmlspecialchars($old['business_name']); ?>">
                </div>

                <button type="submit" class="btn btn-agro w-100 py-2">Register</button>
                <p class="form-hint text-center mt-3 mb-0">Your password is stored securely using hashing.</p>
            </form>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>