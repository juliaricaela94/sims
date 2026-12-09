<?php
require __DIR__ . '/config.php';

$msg = '';
$success = false;
header('Cache-Control: no-store');

$facebookSignup = $_SESSION['facebook_signup'] ?? null;

if (
    !is_array($facebookSignup) ||
    ($facebookSignup['expires'] ?? 0) <= time()
) {
    unset($_SESSION['facebook_signup']);
    $facebookSignup = null;
}

$facebookId = $facebookSignup['id'] ?? null;

if ($facebookSignup) {
    $msg = 'Facebook connected! Complete your details below once. '
         . 'Create a separate Scenium password so you can also '
         . 'log in using your email.';
}

function registration_value($name) {
    if (array_key_exists($name, $_POST)) {
        $value = $_POST[$name];
        return is_string($value) ? trim($value) : '';
    }

    if (
        $_SERVER['REQUEST_METHOD'] === 'GET' &&
        in_array($name, ['fname', 'lname'], true)
    ) {
        $signup = $_SESSION['facebook_signup'] ?? [];

        if (($signup['expires'] ?? 0) > time()) {
            $value = $signup[$name] ?? '';
            return is_string($value) ? trim($value) : '';
        }
    }

    return '';
}

if (empty($_SESSION['register_csrf'])) {
    $_SESSION['register_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $first = registration_value('fname');
    $last = registration_value('lname');
    $email = registration_value('email');
    $digits = registration_value('mobile');
    $csrf = registration_value('csrf');

    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';

    $emailDomain = strtolower(
        substr(strrchr($email, '@') ?: '', 1)
    );

    if (
    ($_POST['facebook_registration'] ?? '') === '1' &&
    !$facebookSignup
) {
    $msg = 'Your Facebook registration session expired. '
         . 'Click Continue with Facebook again.';
} elseif (!hash_equals($_SESSION['register_csrf'], $csrf)) {
        $msg = 'Please refresh the page and try again.';
    } elseif ($first === '' || $last === '') {
        $msg = 'Enter your first and last name.';
    } elseif (strlen($first) > 100 || strlen($last) > 100) {
        $msg = 'First and last names must each be within 100 characters.';
    } elseif (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        $emailDomain !== 'gmail.com'
    ) {
        $msg = 'Use a Gmail address ending in @gmail.com.';
    } elseif (!preg_match('/^9[0-9]{9}$/', $digits)) {
        $msg = 'Enter exactly 10 mobile digits starting with 9 after +63.';
    } elseif (
        !is_string($password) ||
        !is_string($confirm) ||
        strlen($password) < 8 ||
        strlen($password) > 72
    ) {
        $msg = 'Use a password of at least 8 characters, up to 72 bytes.';
    } elseif ($password !== $confirm) {
        $msg = 'Passwords do not match.';
    } else {
        $transactionStarted = false;

        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

            $check = $db->prepare(
                "SELECT user_id FROM `user` WHERE email=? LIMIT 1"
            );
            $check->bind_param('s', $email);
            $check->execute();

            if ($check->get_result()->fetch_assoc()) {
                $msg = 'That email address is already registered.';
            } else {
                $mobile = '+63' . $digits;
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $db->begin_transaction();
                $transactionStarted = true;

                $save = $db->prepare(
    "INSERT INTO `user`
     (
         fname, lname, email, mobile,
         password, role, account_status, facebook_id
     )
     VALUES (?, ?, ?, ?, ?, 'Customer', 'Active', ?)"
);

$save->bind_param(
    'ssssss',
    $first,
    $last,
    $email,
    $mobile,
    $hash,
    $facebookId
);

$save->execute();

$newCustomerId = $db->insert_id;

                notify_role(
                    $db,
                    'Owner',
                    "New customer registered: $first $last"
                );

                $db->commit();
                $transactionStarted = false;
                if ($facebookSignup) {
    unset(
        $_SESSION['facebook_signup'],
        $_SESSION['register_csrf']
    );

    session_regenerate_id(true);

    $_SESSION['user_id'] = $newCustomerId;
    $_SESSION['name'] = $first;
    $_SESSION['role'] = 'Customer';

    header('Location: /scenium/customer/dashboard.php');
    exit;
}

                $_SESSION['register_csrf'] =
                    bin2hex(random_bytes(32));

                $success = true;
                $msg = $success = true;
                $msg = 'Account created successfully! You can now log in.';
            }
        } catch (Throwable $error) {
            if ($transactionStarted) {
                $db->rollback();
            }

            error_log('Scenium registration: ' . $error->getMessage());
            $msg = 'Unable to complete registration. Please try again.';
        }
    }
}
?>

<section class="booking-page">
  <header class="booking-title">
    <span class="owner-label">WELCOME TO SCENIUM</span>
    <h1>Create Customer Account</h1>
    <p>Register to request bookings and follow your event updates.</p>
  </header>

  <?php if ($msg !== ''): ?>
    <div class="booking-message" role="status">
      <?= e($msg) ?>
    </div>
  <?php endif; ?>

  <?php if (!$success): ?>
     <?php if (!$facebookSignup): ?>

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
        <span>or register with email</span>
      </div>
    </div>

  <?php endif; ?>

    <form method="post" class="customer-register-form">
      <input
  type="hidden"
  name="facebook_registration"
  value="<?= $facebookSignup ? '1' : '0' ?>"
>
      <input
        type="hidden"
        name="csrf"
        value="<?= e($_SESSION['register_csrf']) ?>"
      >

      <div class="booking-field">
        <label for="register-first">First Name</label>
        <input
          id="register-first"
          name="fname"
          maxlength="100"
          autocomplete="given-name"
          value="<?= e(registration_value('fname')) ?>"
          required
        >
      </div>

      <div class="booking-field">
        <label for="register-last">Last Name</label>
        <input
          id="register-last"
          name="lname"
          maxlength="100"
          autocomplete="family-name"
          value="<?= e(registration_value('lname')) ?>"
          required
        >
      </div>

      <div class="booking-field">
        <label for="register-email">Gmail Address</label>
        <input
          id="register-email"
          type="email"
          name="email"
          autocomplete="email"
          placeholder="yourname@gmail.com"
          value="<?= e(registration_value('email')) ?>"
          required
        >
      </div>

      <div class="booking-field">
        <label for="register-mobile">Mobile Number</label>

        <div class="phone-field">
          <span class="phone-prefix">+63</span>
          <input
            id="register-mobile"
            type="tel"
            name="mobile"
            inputmode="numeric"
            pattern="9[0-9]{9}"
            minlength="10"
            maxlength="10"
            placeholder="9123456789"
            value="<?= e(registration_value('mobile')) ?>"
            aria-describedby="mobile-help"
            title="Enter exactly 10 digits starting with 9."
            required
          >
        </div>

        <small id="mobile-help">
          Enter 10 digits starting with 9.
          Do not include the first 0 or +63.
        </small>
      </div>

      <div class="booking-field">
        <label for="register-password">Password</label>
        <input
          id="register-password"
          type="password"
          name="password"
          minlength="8"
          maxlength="72"
          autocomplete="new-password"
          required
        >
      </div>

      <div class="booking-field">
        <label for="register-confirm">Confirm Password</label>
        <input
          id="register-confirm"
          type="password"
          name="confirm"
          minlength="8"
          maxlength="72"
          autocomplete="new-password"
          required
        >
      </div>

      <button type="submit">Create Account</button>
    </form>
  <?php endif; ?>

  <p>
    <a href="login.php" class="back-dashboard">Back to Login</a>
  </p>
</section>

<script src="/scenium/script.js?v=10" defer></script>