<?php
require __DIR__ . '/config.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function google_stop($message) {
    echo '<h2>Google Sign-in</h2>';
    echo '<p>' . e($message) . '</p>';
    echo '<p><a class="back-dashboard" href="/scenium/login.php">'
       . 'Back to Login</a></p>';
    exit;
}

function google_post($name) {
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

function google_customer_login($customer) {
    if ($customer['role'] !== 'Customer') {
        google_stop('Google sign-in is available for customers only.');
    }

    if ($customer['account_status'] !== 'Active') {
        google_stop(
            'This account is not active. Please contact Scenium.'
        );
    }

    session_regenerate_id(true);

    unset(
        $_SESSION['google_signup'],
        $_SESSION['google_login'],
        $_SESSION['facebook_signup']
    );

    $_SESSION['user_id'] = $customer['user_id'];
    $_SESSION['name'] = $customer['fname'];
    $_SESSION['role'] = 'Customer';

    header('Location: /scenium/customer/dashboard.php', true, 303);
    exit;
}

if (isset($_SESSION['user_id'])) {
    google_stop('Please log out before using Google sign-in.');
}

$message = '';
$action = google_post('action');

// Receive and verify the response from Google's button.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    $action === 'google_login'
) {
    $request = $_SESSION['google_login'] ?? null;
    $csrf = google_post('csrf');
    $credential = google_post('credential');

    if (
        !is_array($request) ||
        ($request['expires'] ?? 0) <= time() ||
        $csrf === '' ||
        !hash_equals($request['csrf'], $csrf) ||
        $credential === '' ||
        strlen($credential) > 20000
    ) {
        google_stop(
            'Your sign-in session expired. Return to Login and try again.'
        );
    }

    unset($_SESSION['google_login']);

    $autoload = __DIR__ . '/vendor/autoload.php';

    if (!is_file($autoload)) {
        google_stop('Google’s PHP library has not been installed.');
    }

    require_once $autoload;

    $settings = require
        'C:/xampp/scenium-private/google-config.php';

    try {
        $client = new Google\Client([
            'client_id' => $settings['client_id'],
        ]);

        // Checks Google's signature, audience, issuer and expiry.
        $payload = $client->verifyIdToken($credential);

    } catch (Throwable $error) {
        google_stop(
            'Unable to verify Google sign-in. Check your internet '
            . 'connection and PHP HTTPS configuration, then try again.'
        );
    }

    if (
        !is_array($payload) ||
        !isset($payload['nonce']) ||
        !is_string($payload['nonce']) ||
        !hash_equals($request['nonce'], $payload['nonce'])
    ) {
        google_stop('Google sign-in could not be verified.');
    }

    $googleSub = $payload['sub'] ?? '';
    $email = $payload['email'] ?? '';

    if (
        !is_string($googleSub) ||
        $googleSub === '' ||
        strlen($googleSub) > 255 ||
        !is_string($email) ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        ($payload['email_verified'] ?? false) !== true ||
        strtolower(substr(strrchr($email, '@'), 1)) !== 'gmail.com'
    ) {
        google_stop(
            'Please use a verified Gmail account ending in @gmail.com.'
        );
    }

    try {
        $find = $db->prepare(
            "SELECT user_id, fname, role, account_status
             FROM `user`
             WHERE google_sub = ?
             LIMIT 1"
        );

        $find->bind_param('s', $googleSub);
        $find->execute();
        $customer = $find->get_result()->fetch_assoc();

        if ($customer) {
            google_customer_login($customer);
        }

        // Do not automatically link an existing password account.
        $check = $db->prepare(
            "SELECT user_id FROM `user` WHERE email = ? LIMIT 1"
        );

        $check->bind_param('s', $email);
        $check->execute();

        if ($check->get_result()->fetch_assoc()) {
            google_stop(
                'This email already has a Scenium account. '
                . 'Please use your existing email and password. '
                . 'Connecting Google to existing accounts is not '
                . 'enabled yet.'
            );
        }

    } catch (mysqli_sql_exception $error) {
        google_stop(
            'Unable to check your account. Confirm that the '
            . 'google_sub column exists in the user table.'
        );
    }

    session_regenerate_id(true);
    unset($_SESSION['facebook_signup']);

    $_SESSION['google_signup'] = [
        'sub' => $googleSub,
        'email' => $email,
        'fname' => (string) ($payload['given_name'] ?? ''),
        'lname' => (string) ($payload['family_name'] ?? ''),
        'csrf' => bin2hex(random_bytes(32)),
        'expires' => time() + 900,
    ];

    // Prevent refresh from resubmitting Google's credential.
    header('Location: /scenium/google-auth.php', true, 303);
    exit;
}

// Display or process the new customer's details.
$signup = $_SESSION['google_signup'] ?? null;

if (
    !is_array($signup) ||
    ($signup['expires'] ?? 0) <= time()
) {
    unset($_SESSION['google_signup']);

    google_stop(
        'Start by clicking Continue with Google on Login or Registration.'
    );
}

$first = $signup['fname'];
$last = $signup['lname'];
$digits = '';

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    $action === 'complete_registration'
) {
    $first = google_post('fname');
    $last = google_post('lname');
    $digits = google_post('mobile');
    $csrf = google_post('csrf');

    // Do not trim passwords.
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';

    if (!hash_equals($signup['csrf'], $csrf)) {
        $message = 'Please refresh the page and try again.';
    } elseif (
        $first === '' ||
        $last === '' ||
        strlen($first) > 100 ||
        strlen($last) > 100
    ) {
        $message = 'Enter your first and last name, up to 100 characters each.';
    } elseif (!preg_match('/^9[0-9]{9}$/', $digits)) {
        $message = 'Enter exactly 10 mobile digits starting with 9.';
    } elseif (
        !is_string($password) ||
        !is_string($confirm) ||
        strlen($password) < 8 ||
        strlen($password) > 72
    ) {
        $message = 'Use a Scenium password of 8 to 72 bytes.';
    } elseif ($password !== $confirm) {
        $message = 'The passwords do not match.';
    } else {
        $transactionStarted = false;

        try {
            $db->begin_transaction();
            $transactionStarted = true;

            $email = $signup['email'];
            $googleSub = $signup['sub'];

            $check = $db->prepare(
                "SELECT user_id FROM `user`
                 WHERE email = ? OR google_sub = ?
                 LIMIT 1 FOR UPDATE"
            );

            $check->bind_param('ss', $email, $googleSub);
            $check->execute();

            if ($check->get_result()->fetch_assoc()) {
                $db->rollback();
                $transactionStarted = false;

                $message = 'This account is already registered. '
                         . 'Return to Login to sign in.';
            } else {
                $mobile = '+63' . $digits;
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $save = $db->prepare(
                    "INSERT INTO `user`
                     (
                         fname, lname, email, mobile, password,
                         role, account_status, google_sub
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
                    $googleSub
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

                google_customer_login([
                    'user_id' => $newCustomerId,
                    'fname' => $first,
                    'role' => 'Customer',
                    'account_status' => 'Active',
                ]);
            }

        } catch (Throwable $error) {
            if ($transactionStarted) {
                $db->rollback();
            }

            $message = 'Registration could not be completed. '
                     . 'The account may already exist. Please try '
                     . 'logging in, or try again.';
        }
    }
}
?>

<section class="booking-page">
  <header class="booking-title">
    <span class="owner-label">WELCOME TO SCENIUM</span>
    <h1>Complete Your Account</h1>
    <p>
      Your Google account is verified.
      Complete these details once to start using Scenium.
    </p>
  </header>

  <?php if ($message !== ''): ?>
    <div class="booking-message" role="status">
      <?= e($message) ?>
    </div>
  <?php endif; ?>

  <form method="post" class="customer-register-form">
    <input
      type="hidden"
      name="action"
      value="complete_registration"
    >

    <input
      type="hidden"
      name="csrf"
      value="<?= e($signup['csrf']) ?>"
    >

    <div class="booking-field">
      <label for="google-first">First Name</label>
      <input
        id="google-first"
        name="fname"
        maxlength="100"
        autocomplete="given-name"
        value="<?= e($first) ?>"
        required
      >
    </div>

    <div class="booking-field">
      <label for="google-last">Last Name</label>
      <input
        id="google-last"
        name="lname"
        maxlength="100"
        autocomplete="family-name"
        value="<?= e($last) ?>"
        required
      >
    </div>

    <div class="booking-field">
      <label for="google-email">Verified Gmail Address</label>
      <input
        id="google-email"
        type="email"
        value="<?= e($signup['email']) ?>"
        readonly
      >
    </div>

    <div class="booking-field">
      <label for="google-mobile">Mobile Number</label>

      <div class="phone-field">
        <span class="phone-prefix">+63</span>
        <input
          id="google-mobile"
          type="tel"
          name="mobile"
          inputmode="numeric"
          pattern="9[0-9]{9}"
          minlength="10"
          maxlength="10"
          placeholder="9123456789"
          value="<?= e($digits) ?>"
          required
        >
      </div>

      <small>
        Enter 10 digits starting with 9, without 0 or +63.
      </small>
    </div>

    <div class="booking-field">
      <label for="google-password">Create Scenium Password</label>
      <input
        id="google-password"
        type="password"
        name="password"
        minlength="8"
        maxlength="72"
        autocomplete="new-password"
        required
      >
      <small>
        Create a separate password for Scenium.
        Do not enter your Google password here.
      </small>
    </div>

    <div class="booking-field">
      <label for="google-confirm">Confirm Scenium Password</label>
      <input
        id="google-confirm"
        type="password"
        name="confirm"
        minlength="8"
        maxlength="72"
        autocomplete="new-password"
        required
      >
    </div>

    <button type="submit">Complete Registration</button>
  </form>

  <p>
    <a href="/scenium/login.php" class="back-dashboard">
      Back to Login
    </a>
  </p>
</section>

<script src="/scenium/script.js?v=10" defer></script>