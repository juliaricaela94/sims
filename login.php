<?php
require 'config.php';
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $email = trim($_POST['email'] ?? '');

$s = $db->prepare("SELECT * FROM user WHERE email=?");
$s->bind_param('s', $email);
  $s->execute();
  $u = $s->get_result()->fetch_assoc();

  if (!$u || !password_verify($_POST['password'], $u['password'])) {
    $msg = 'Invalid email or password.';
  } elseif ($u['account_status'] === 'Pending') {
    $msg = 'Your account is still waiting for Owner approval.';
  } elseif ($u['account_status'] !== 'Active') {
    $msg = 'Your account cannot log in. Please contact Scenium.';
  } else {
    session_regenerate_id(true);
    $_SESSION['user_id'] = $u['user_id'];
    $_SESSION['name'] = $u['fname'];
    $_SESSION['role'] = $u['role'];
   $go = [
    'Customer' => 'customer',
    'Owner' => 'owner',
    'Corporate Secretary' => 'secretary',
    'Event Staff' => 'event-staff',
    'Maintenance Staff' => 'maintenance-staff'
];
    header('Location: /scenium/' . $go[$u['role']] . '/dashboard.php');
    exit;
  }
}
?>
<section class="scenium-login-page">

  <header class="scenium-login-heading">
    <span class="owner-label">WELCOME TO SCENIUM</span>
    <h2>Log In</h2>
    <p>Sign in to access your account.</p>
  </header>

  <?php if ($msg !== ''): ?>
    <div class="booking-message" role="alert">
      <?= e($msg) ?>
    </div>
  <?php endif; ?>

  <div class="scenium-auth-options">
    <div class="scenium-auth-row">

      <div class="scenium-auth-google">
        <?php require __DIR__ . '/google-button.php'; ?>
      </div>

      <a
        class="scenium-auth-facebook"
        href="/scenium/facebook-auth.php?start=1"
      >
        <span class="scenium-facebook-icon" aria-hidden="true">f</span>
        <span>Continue with Facebook</span>
      </a>

    </div>

    <div class="scenium-auth-divider">
      <span>or continue with email</span>
    </div>
  </div>

  <form method="post" class="scenium-login-form">

  
    <div class="booking-field">
      <label for="login-email">Email Address</label>
      <input
        id="login-email"
        name="email"
        type="email"
        placeholder="Enter your email"
        autocomplete="username"
        required
      >
    </div>

    <div class="booking-field">
      <label for="login-password">Password</label>

      <div class="password-field">
        <input
          id="login-password"
          name="password"
          type="password"
          placeholder="Enter your password"
          autocomplete="current-password"
          required
        >

        <button
          type="button"
          id="toggle-password"
          aria-controls="login-password"
          aria-label="Show password"
        >Show</button>
      </div>
    </div>

    <button type="submit" class="scenium-login-submit">
      Log in
    </button>

  </form>

  <div class="scenium-login-links">
    <a href="reset_password.php">Forgot Password?</a>
  </div>
    <a href="register.php">Create customer account</a>
  </div>

</section>

<script src="/scenium/script.js?v=11" defer></script>
