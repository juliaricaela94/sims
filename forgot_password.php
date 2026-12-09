<?php
// This local-testing feature is accessible only on this computer.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit('Password reset testing is available only on localhost.');
}

require __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$msg = '';

if (empty($_SESSION['reset_csrf'])) {
    $_SESSION['reset_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf'] ?? '';
    $email = trim((string)($_POST['email'] ?? ''));

    if (
        !is_string($csrf) ||
        !hash_equals($_SESSION['reset_csrf'], $csrf)
    ) {
        $msg = 'Please refresh the page and try again.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $msg = 'Please enter a valid email address.';
    } elseif (
        time() - ($_SESSION['last_reset_request'] ?? 0) < 60
    ) {
        $msg = 'Please wait one minute before requesting another link.';
    } else {
        $_SESSION['last_reset_request'] = time();

        try {
            $stmt = $db->prepare(
                "SELECT user_id FROM user WHERE email=? LIMIT 1"
            );
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();

            if ($user) {
                $userId = (int)$user['user_id'];

                // Limit repeated requests for the same account.
                $count = $db->prepare(
                    "SELECT COUNT(*) AS total
                     FROM password_reset
                     WHERE user_id=?
                       AND created_at > NOW() - INTERVAL '15 minutes'"
                );
                $count->bind_param('i', $userId);
                $count->execute();

                if ((int)$count->get_result()->fetch_assoc()['total'] < 3) {
                    $token = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $token);

                    // Outside htdocs: not publicly accessible as a webpage.
                    $folder = 'C:/xampp/scenium-reset-links';

                    if (
                        !is_dir($folder) &&
                        !mkdir($folder, 0700, true) &&
                        !is_dir($folder)
                    ) {
                        throw new RuntimeException('Cannot create reset folder.');
                    }

                    // Change this only if your local URL uses another port.
                    $url = 'http://localhost/scenium/reset_password.php'
                         . '?token=' . urlencode($token);

                    $file = $folder . '/reset-'
                          . bin2hex(random_bytes(8)) . '.txt';

                    $contents = "Scenium local password reset\n"
                              . "Account: " . $email . "\n"
                              . "Expires in 15 minutes.\n\n"
                              . $url . "\n";

                    $db->begin_transaction();

                    try {
                        $insert = $db->prepare(
                            "INSERT INTO password_reset
                             (user_id, token_hash, created_at, expires_at)
                             VALUES (
                                 ?, ?,
                                 NOW(),
                                 NOW() + INTERVAL '15 minutes'
                             )"
                        );
                        $insert->bind_param('is', $userId, $tokenHash);
                        $insert->execute();

                        if (
                            file_put_contents($file, $contents, LOCK_EX) === false
                        ) {
                            throw new RuntimeException('Cannot save reset link.');
                        }

                        $db->commit();
                    } catch (Throwable $error) {
                        $db->rollback();

                        if (is_file($file)) {
                            unlink($file);
                        }

                        throw $error;
                    }
                }
            }

            // Same response whether or not the account exists.
            $msg = 'If the email matches an account and the request limit '
                 . 'has not been reached, a reset link has been saved '
                 . 'for local testing.';
        } catch (Throwable $error) {
            error_log('Scenium reset request: ' . $error->getMessage());
            $msg = 'The reset request could not be completed. '
                 . 'Check the PHP error log and try again.';
        }
    }
}
?>

<h2>Forgot Password</h2>
<p>Enter the email address used for your account.</p>

<?php if ($msg !== ''): ?>
  <p role="status"><?= e($msg) ?></p>
<?php endif; ?>

<form method="post">
  <input
    type="hidden"
    name="csrf"
    value="<?= e($_SESSION['reset_csrf']) ?>"
  >

  <p>
    <label for="reset-email">Email address</label><br>
    <input
      id="reset-email"
      type="email"
      name="email"
      autocomplete="email"
      placeholder="Your account email"
      required
    >
  </p>

  <button type="submit">Request Reset Link</button>
</form>

<p>
  <a href="login.php" class="back-dashboard">Back to Login</a>
</p>