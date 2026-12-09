<?php
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Password reset testing is available only on localhost.');
}

header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

require __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$msg = '';
$success = false;
$valid = false;
$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');

if (empty($_SESSION['reset_csrf'])) {
    $_SESSION['reset_csrf'] = bin2hex(random_bytes(32));
}

if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $tokenHash = hash('sha256', $token);

    try {
        $check = $db->prepare(
            "SELECT reset_id
             FROM password_reset
             WHERE token_hash=? AND expires_at > NOW()"
        );
        $check->bind_param('s', $tokenHash);
        $check->execute();
        $valid = (bool)$check->get_result()->fetch_assoc();
    } catch (Throwable $error) {
        error_log('Scenium reset check: ' . $error->getMessage());
        $msg = 'Unable to check the reset link. Please try again later.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $valid) {
    $csrf = $_POST['csrf'] ?? '';
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';

    if (
        !is_string($csrf) ||
        !hash_equals($_SESSION['reset_csrf'], $csrf)
    ) {
        $msg = 'Please refresh the page and try again.';
    } elseif (
        !is_string($password) ||
        !is_string($confirm) ||
        strlen($password) < 8 ||
        strlen($password) > 72
    ) {
        $msg = 'Use a password between 8 and 72 bytes.';
    } elseif ($password !== $confirm) {
        $msg = 'Passwords do not match.';
    } else {
        $transactionStarted = false;

        try {
            $hash = password_hash($password, PASSWORD_DEFAULT);

            $db->begin_transaction();
            $transactionStarted = true;

            // Recheck and lock the token before using it.
            $check = $db->prepare(
                "SELECT user_id
                 FROM password_reset
                 WHERE token_hash=? AND expires_at > NOW()
                 FOR UPDATE"
            );
            $check->bind_param('s', $tokenHash);
            $check->execute();
            $reset = $check->get_result()->fetch_assoc();

            if (!$reset) {
                $db->rollback();
                $transactionStarted = false;
                $valid = false;
                $msg = 'This reset link has expired or has already been used.';
            } else {
                $userId = (int)$reset['user_id'];

                $update = $db->prepare(
                    "UPDATE user SET password=? WHERE user_id=?"
                );
                $update->bind_param('si', $hash, $userId);
                $update->execute();

                if ($update->affected_rows !== 1) {
                    throw new RuntimeException('Account could not be updated.');
                }

                // Invalidate every reset link for this account.
                $delete = $db->prepare(
                    "DELETE FROM password_reset WHERE user_id=?"
                );
                $delete->bind_param('i', $userId);
                $delete->execute();

                $db->commit();
                $transactionStarted = false;

                $success = true;
                $valid = false;
                $msg = 'Your password has been changed. '
                     . 'You can now log in using your new password.';
            }
        } catch (Throwable $error) {
            if ($transactionStarted) {
                $db->rollback();
            }

            error_log('Scenium password reset: ' . $error->getMessage());
            $msg = 'The password could not be changed. Please try again.';
        }
    }
}

if (!$valid && !$success && $msg === '') {
    $msg = 'This reset link is invalid, expired, or already used. '
         . 'Please request a new one.';
}
?>

<h2>Reset Password</h2>

<?php if ($msg !== ''): ?>
  <p role="status"><?= e($msg) ?></p>
<?php endif; ?>

<?php if ($valid): ?>
  <form method="post" action="reset_password.php">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <input
      type="hidden"
      name="csrf"
      value="<?= e($_SESSION['reset_csrf']) ?>"
    >

    <p>
      <label for="new-password">New password</label><br>
      <input
        id="new-password"
        type="password"
        name="password"
        minlength="8"
        maxlength="72"
        autocomplete="new-password"
        required
      >
    </p>

    <p>
      <label for="confirm-password">Confirm new password</label><br>
      <input
        id="confirm-password"
        type="password"
        name="confirm"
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

<?php if (!$valid && !$success): ?>
  <p><a href="reset_password.php">Request another reset link</a></p>
<?php endif; ?>