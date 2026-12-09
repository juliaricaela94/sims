<?php
declare(strict_types=1);

// Temporary LOCAL email/password test. Does not load or change config.php.
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)) {
    http_response_code(403);
    exit('Open this test using localhost on your laptop.');
}

// Separate cookie prevents this test from changing the MySQL login session.
session_name('SCENIUM_PG_LOGIN_TEST');
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Strict',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'path' => '/scenium/'
]);
session_start();

function pg_test_escape($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$roles = [
    'Customer' => 'Customer Dashboard',
    'Owner' => 'Owner Dashboard',
    'Corporate Secretary' => 'Secretary Dashboard',
    'Event Staff' => 'Event Staff Dashboard',
    'Maintenance Staff' => 'Maintenance Staff Dashboard'
];
$msg = '';
$email = '';
$verified = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $csrf = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';

    if (!hash_equals($_SESSION['csrf'], $csrf)) {
        $msg = 'Please refresh this page and try again.';
    } elseif ($email === '' || strlen($email) > 100 || $password === '' || strlen($password) > 4096) {
        $msg = 'Enter a valid email address and password.';
    } elseif (!extension_loaded('pdo_pgsql')) {
        $msg = 'Enable extension=pdo_pgsql in php.ini and restart Apache.';
    } else {
        $pdo = null;
        try {
            $passwordFile = 'C:/xampp/scenium-private/database-password.txt';
            if (!is_readable($passwordFile)) {
                throw new RuntimeException('Missing password file');
            }
            $databasePassword = rtrim((string) file_get_contents($passwordFile), "\r\n");
            if ($databasePassword === '') {
                throw new RuntimeException('Empty password file');
            }

            $pdo = new PDO(
                'pgsql:host=aws-0-ap-northeast-1.pooler.supabase.com;port=5432;dbname=postgres;sslmode=require;connect_timeout=10',
                'postgres.pscztadgwfkomppbfmbs',
                $databasePassword,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
            unset($databasePassword);

            // Read-only transaction: this test does not change account records.
            $pdo->beginTransaction();
            $pdo->exec('SET TRANSACTION READ ONLY');
            $pdo->exec("SET LOCAL statement_timeout = '10s'");
            $query = $pdo->prepare(
                'SELECT user_id, fname, password, role, account_status
                 FROM scenium."user"
                 WHERE lower(email) = lower(?)
                 LIMIT 1'
            );
            $query->execute([$email]);
            $user = $query->fetch();
            $pdo->commit();

            if (!$user || !password_verify($password, (string) ($user['password'] ?? ''))) {
                $msg = 'Invalid email or password.';
            } elseif ($user['account_status'] === 'Pending') {
                $msg = 'Your account is still waiting for Owner approval.';
            } elseif ($user['account_status'] !== 'Active') {
                $msg = 'Your account cannot log in. Please contact Scenium.';
            } elseif (!isset($roles[$user['role']])) {
                $msg = 'This account does not have a supported system role.';
            } else {
                session_regenerate_id(true);
                $verified = [
                    'name' => $user['fname'],
                    'role' => $user['role'],
                    'dashboard' => $roles[$user['role']]
                ];
                // No app authentication session or dashboard redirect yet.
                $msg = 'SUCCESS: Your email and password were verified using Supabase.';
            }
        } catch (Throwable $error) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Log only a code, never credentials or database connection details.
            error_log('Scenium Supabase login test failed; code=' . $error->getCode());
            $msg = 'The database check could not be completed. Open supabase-test.php to check the connection, then try again.';
        }
    }
    unset($password, $user);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Scenium | Supabase Login Test</title>
    <link rel="stylesheet" href="/scenium/style.css?v=owner-clean-1">
</head>
<body>
<header class="topbar">
    <a class="brand" href="/scenium/index.php">SCENIUM <span>&#9835;</span></a>
    <div class="tag">Sound &amp; Lights for every party</div>
</header>
<main class="card">
<section class="scenium-login-page">
    <header class="scenium-login-heading">
        <span class="owner-label">WELCOME TO SCENIUM</span>
        <h2>Log In</h2>
        <p>Supabase email login test</p>
    </header>

    <?php if ($msg !== ''): ?>
        <div class="booking-message" role="<?= $verified ? 'status' : 'alert' ?>">
            <?= pg_test_escape($msg) ?>
        </div>
    <?php endif; ?>

    <?php if ($verified): ?>
        <div class="booking-message">
            <p><strong>Name:</strong> <?= pg_test_escape($verified['name']) ?></p>
            <p><strong>Role:</strong> <?= pg_test_escape($verified['role']) ?></p>
            <p><strong>Account status:</strong> Active</p>
            <p><strong>Assigned dashboard:</strong> <?= pg_test_escape($verified['dashboard']) ?></p>
            <p>This test does not open a dashboard. The existing website still uses MySQL.</p>
        </div>
    <?php endif; ?>

    <form method="post" class="scenium-login-form">
        <input type="hidden" name="csrf" value="<?= pg_test_escape($_SESSION['csrf']) ?>">
        <div class="booking-field">
            <label for="login-email">Email Address</label>
            <input id="login-email" name="email" type="email" maxlength="100"
                placeholder="Enter your email" autocomplete="username"
                value="<?= pg_test_escape($email) ?>" required>
        </div>
        <div class="booking-field">
            <label for="login-password">Password</label>
            <div class="password-field">
                <input id="login-password" name="password" type="password"
                    placeholder="Enter your password" autocomplete="current-password" required>
                <button type="button" id="toggle-password" aria-controls="login-password"
                    aria-label="Show password" aria-pressed="false">Show</button>
            </div>
        </div>
        <button type="submit" class="scenium-login-submit">Test Login</button>
    </form>
    <p>Email/password testing only. Google, Facebook, registration, and password reset will be migrated separately.</p>
</section>
</main>
<footer>&copy; Scenium Sound &amp; Lights Rental</footer>
<script>
const toggle = document.getElementById('toggle-password');
const passwordInput = document.getElementById('login-password');
toggle.addEventListener('click', () => {
    const reveal = passwordInput.type === 'password';
    passwordInput.type = reveal ? 'text' : 'password';
    toggle.textContent = reveal ? 'Hide' : 'Show';
    toggle.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
    toggle.setAttribute('aria-pressed', String(reveal));
});
</script>
</body>
</html>
