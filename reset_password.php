<?php
// Direct password reset for LOCAL TESTING ONLY.
if (!in_array(
    $_SERVER['REMOTE_ADDR'] ?? '',
    ['127.0.0.1', '::1'],
    true
)) {
    http_response_code(403);
    exit('This testing page is available only on localhost.');
}

header('Cache-Control: no-store');

require __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$msg = '';
$success = false;
$email = '';

if (empty($_SESSION['local_reset_csrf'])) {
    $_SESSION['local_reset_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null)
        ? trim($_POST['email'])
        : '';

    $password = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $csrf = $_POST['csrf'] ?? '';

    if (
        !is_string($csrf) ||
        !hash_equals($_SESSION['local_reset_csrf'], $csrf)
    ) {
        $msg = 'Please refresh the page and try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $msg = 'Enter a valid email address.';
    } elseif (
        !is_string($password) ||
        !is_string($confirm) ||
        strlen($password) < 8 ||
        strlen($password) > 72
    ) {
        $msg = 'Use 8–72 characters for an ASCII password.';
    } elseif ($password !== $confirm) {
        $msg = 'Passwords do not match.';
    } else {
        $inTransaction = false;

        try {
            $find = $db->prepare(
                "SELECT user_id FROM `user` WHERE email=? LIMIT 1"
            );
            $find->bind_param('s', $email);
            $find->execute();

            $account = $find->get_result()->fetch_assoc();

            if (!$account) {
                $msg = 'No account matches that email address.';
            } else {
                $userId = (int)$account['user_id'];
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $db->begin_transaction();
                $inTransaction = true;

                $update = $db->prepare(
                    "UPDATE `user` SET password=? WHERE user_id=?"
                );
                $update->bind_param('si', $hash, $userId);
                $update->execute();

                if ($update->affected_rows !== 1) {
                    throw new RuntimeException('Account update failed.');
                }

                // Invalidate previously requested reset links.
                $clear = $db->prepare(
                    "DELETE FROM password_reset WHERE user_id=?"
                );
                $clear->bind_param('i', $userId);
                $clear->execute();

                $db->commit();
                $inTransaction = false;

                $_SESSION['local_reset_csrf'] =
                    bin2hex(random_bytes(32));

                $success = true;
                $msg = 'Password changed successfully. '
                     . 'Log in using your new password.';
            }
        } catch (Throwable $error) {
            if ($inTransaction) {
                $db->rollback();
            }

            error_log('Local password reset: ' . $error->getMessage());
            $msg = 'Unable to reset the password. '
                 . 'Check your database connection and PHP error log.';
        }
    }
}
?>

<h2>Reset Password</h2>
<p>Enter your account email and choose a new password.</p>
<p><small>Local testing only — identity verification is disabled.</small></p>

<?php if ($msg !== ''): ?>
  <p role="status"><b><?= e($msg) ?></b></p>
<?php endif; ?>

<?php if (!$success): ?>
  <form method="post" action="reset_password.php">
    <input
      type="hidden"
      name="csrf"
      value="<?= e($_SESSION['local_reset_csrf']) ?>"
    >

    <p>
      <label for="reset-email">Account email</label><br>
      <input
        id="reset-email"
        type="email"
        name="email"
        value="<?= e($email) ?>"
        autocomplete="email"
        required
      >
    </p>

    <p>
      <label for="reset-new-password">New password</label><br>
      <input
        id="reset-new-password"
        type="password"
        name="new_password"
        minlength="8"
        maxlength="72"
        autocomplete="new-password"
        required
      >
    </p>

    <p>
      <label for="reset-confirm-password">
        Confirm new password
      </label><br>
      <input
        id="reset-confirm-password"
        type="password"
        name="confirm_password"
        minlength="8"
        maxlength="72"
        autocomplete="new-password"
        required
      >
    </p>

    <button type="submit">Save New Password</button>
  </form>
<?php endif; ?>

<p>
  <a href="login.php" class="back-dashboard">Back to Login</a>
</p>