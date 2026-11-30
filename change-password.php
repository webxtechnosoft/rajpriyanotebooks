<?php
require_once __DIR__ . '/includes/functions.php';

if (is_admin_logged_in() && !is_customer_logged_in()) {
    header("Location: admin/index.php");
    exit();
}

if (!is_customer_logged_in()) {
    header("Location: login.php");
    exit();
}

$db = getDB();
$customer_id = (int)$_SESSION['customer_id'];
$customer = get_current_customer();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (!is_string($current_password) || !is_string($new_password) || !is_string($confirm_password)) {
        $errors[] = "Please enter valid password values.";
    } elseif ($current_password === '' || $new_password === '' || $confirm_password === '') {
        $errors[] = "Please fill in your current password, new password, and confirm password.";
    } else {
        $stmt_password = $db->prepare("SELECT password FROM users WHERE id = ?");
        $stmt_password->execute([$customer_id]);
        $stored_password = $stmt_password->fetchColumn();

        $password_matches = $stored_password !== false && (
            password_verify($current_password, (string)$stored_password)
            || hash_equals((string)$stored_password, $current_password)
        );

        if (!$password_matches) {
            $errors[] = "Your current password is incorrect.";
        } elseif (strlen($new_password) < 8) {
            $errors[] = "New password must be at least 8 characters long.";
        } elseif ($new_password !== $confirm_password) {
            $errors[] = "New password and confirm password do not match.";
        } elseif (hash_equals($current_password, $new_password)) {
            $errors[] = "New password must be different from your current password.";
        } else {
            $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
            $stmt_update_password = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt_update_password->execute([$hashed_password, $customer_id]);
            set_flash('success', 'Your password has been changed successfully.');
            header("Location: change-password.php");
            exit();
        }
    }
}

$pending_quotations = get_customer_pending_quotation_count($customer_id);
require_once __DIR__ . '/includes/header.php';
?>

<div class="container section-padding py-4">
  <?php echo render_page_navigation('Change Password', ['My Account' => 'account.php', 'Change Password' => '']); ?>

  <div class="row g-4">
    <aside class="col-lg-3">
      <div class="bg-white p-4 rounded-3 border shadow-sm">
        <div class="text-center pb-3 mb-3 border-bottom">
          <div class="author-avatar mx-auto mb-2 fs-3" style="width: 56px; height: 56px; background: #17243A; color: #C89B3C; font-weight: 700; border-radius: 50%; display: flex; align-items: center; justify-content: center;">
            <?php echo htmlspecialchars(strtoupper(substr($customer['name'] ?? 'C', 0, 1))); ?>
          </div>
          <h5 class="fw-bold text-navy mb-0"><?php echo htmlspecialchars($customer['name'] ?? 'Customer'); ?></h5>
          <div class="small text-muted mt-1">Account Settings</div>
        </div>
        <nav class="list-group list-group-flush" aria-label="Account navigation">
          <a href="account.php" class="list-group-item list-group-item-action"><i class="bi bi-person me-2"></i> Account Dashboard</a>
          <a href="change-password.php" class="list-group-item list-group-item-action active" aria-current="page"><i class="bi bi-key me-2"></i> Change Password</a>
          <a href="orders.php" class="list-group-item list-group-item-action"><i class="bi bi-bag me-2"></i> My Orders</a>
          <a href="quotations.php" class="list-group-item list-group-item-action">
            <i class="bi bi-file-earmark-text me-2"></i> My Quotations
            <?php if ($pending_quotations > 0): ?>
              <span class="badge bg-danger rounded-pill float-end"><?php echo $pending_quotations; ?></span>
            <?php endif; ?>
          </a>
          <a href="logout.php" class="list-group-item list-group-item-action text-danger"><i class="bi bi-box-arrow-right me-2"></i> Logout</a>
        </nav>
      </div>
    </aside>

    <section class="col-lg-9" aria-labelledby="changePasswordTitle">
      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger py-2 px-3 mb-4 rounded-3 small" role="alert">
          <ul class="mb-0 ps-3">
            <?php foreach ($errors as $error): ?>
              <li><?php echo htmlspecialchars($error); ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <div class="bg-white p-4 p-md-5 rounded-3 border shadow-sm">
        <div class="pb-3 mb-4 border-bottom">
          <h1 id="changePasswordTitle" class="h4 fw-bold text-navy mb-1"><i class="bi bi-shield-lock-fill text-gold me-2"></i> Change Password</h1>
          <p class="text-secondary mb-0">Choose a new password with at least 8 characters.</p>
        </div>

        <form action="change-password.php" method="POST" autocomplete="off">
          <div class="row g-3">
            <div class="col-12">
              <label class="form-label small fw-semibold" for="currentPassword">Current Password</label>
              <input type="password" name="current_password" id="currentPassword" class="form-control" required autocomplete="current-password" placeholder="Enter your current password">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="newPassword">New Password</label>
              <input type="password" name="new_password" id="newPassword" class="form-control" required minlength="8" autocomplete="new-password" placeholder="Minimum 8 characters">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold" for="confirmPassword">Confirm New Password</label>
              <input type="password" name="confirm_password" id="confirmPassword" class="form-control" required minlength="8" autocomplete="new-password" placeholder="Repeat your new password">
            </div>
            <div class="col-12 pt-2">
              <button type="submit" class="btn btn-gold px-4 py-2 fw-semibold">
                <i class="bi bi-check2-circle me-1"></i> Update Password
              </button>
            </div>
          </div>
        </form>
      </div>
    </section>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
