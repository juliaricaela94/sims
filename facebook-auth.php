<?php
require __DIR__ . '/config.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

function fb_stop($message) {
    echo '<h2>Facebook Sign-in</h2>';
    echo '<p>' . e($message) . '</p>';
    echo '<p><a class="back-dashboard" href="/scenium/login.php">'
       . 'Back to Login</a></p>';
    exit;
}

function fb_get($endpoint, array $parameters) {
    if (!function_exists('curl_init')) {
        throw new RuntimeException(
            'PHP cURL is not enabled. Enable extension=curl in php.ini '
            . 'and restart Apache.'
        );
    }

    $url = 'https://graph.facebook.com/v27.0/'
         . $endpoint . '?' . http_build_query($parameters);

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $response = curl_exec($curl);
    $errorNumber = curl_errno($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);

    curl_close($curl);

    if ($response === false) {
        throw new RuntimeException(
            'Unable to connect securely to Facebook. '
            . 'PHP cURL error number: ' . $errorNumber
        );
    }

    $data = json_decode($response, true);

    if (
        $status < 200 ||
        $status >= 300 ||
        !is_array($data) ||
        isset($data['error'])
    ) {
        $code = is_array($data)
            ? (int) ($data['error']['code'] ?? 0)
            : 0;

        throw new RuntimeException(
            'Facebook could not complete the request. '
            . 'HTTP status: ' . $status
            . '. Facebook error code: ' . $code
            . '. Check your app settings and testing account.'
        );
    }

    return $data;
}

// Avoid accidentally switching an already logged-in account.
if (isset($_SESSION['user_id'])) {
    fb_stop('Please log out before using Facebook sign-in.');
}

$configPath = 'C:/xampp/scenium-private/facebook-config.php';

if (!is_file($configPath)) {
    fb_stop('The private Facebook configuration file was not found.');
}

$facebook = require $configPath;

if (
    !is_array($facebook) ||
    empty($facebook['app_id']) ||
    empty($facebook['app_secret']) ||
    empty($facebook['redirect_uri']) ||
    $facebook['app_secret'] === 'PASTE_YOUR_APP_SECRET_HERE'
) {
    fb_stop('Complete your private Facebook configuration first.');
}

try {
    // Start a new Facebook sign-in.
    if (($_GET['start'] ?? '') === '1') {
        unset($_SESSION['facebook_signup']);

        $state = bin2hex(random_bytes(32));

        $_SESSION['facebook_oauth'] = [
            'state' => $state,
            'expires' => time() + 600,
        ];

        $parameters = [
            'client_id' => $facebook['app_id'],
            'redirect_uri' => $facebook['redirect_uri'],
            'state' => $state,
            'response_type' => 'code',
            'scope' => 'public_profile',
        ];

        header(
            'Location: https://www.facebook.com/v27.0/dialog/oauth?'
            . http_build_query($parameters)
        );
        exit;
    }

    // Validate the response against the sign-in we started.
    $saved = $_SESSION['facebook_oauth'] ?? null;
    $state = $_GET['state'] ?? '';

    unset($_SESSION['facebook_oauth']);

    if (
        !is_array($saved) ||
        !is_string($state) ||
        $state === '' ||
        ($saved['expires'] ?? 0) < time() ||
        !hash_equals($saved['state'], $state)
    ) {
        fb_stop(
            'Your Facebook sign-in expired or could not be verified. '
            . 'Return to Login and try again.'
        );
    }

    if (isset($_GET['error'])) {
        fb_stop('Facebook sign-in was cancelled or permission was declined.');
    }

    $code = $_GET['code'] ?? '';

    if (!is_string($code) || $code === '') {
        fb_stop('Facebook did not return a valid sign-in response.');
    }

    // Exchange the authorization code on the server.
    $tokenResponse = fb_get('oauth/access_token', [
        'client_id' => $facebook['app_id'],
        'client_secret' => $facebook['app_secret'],
        'redirect_uri' => $facebook['redirect_uri'],
        'code' => $code,
    ]);

    $token = $tokenResponse['access_token'] ?? '';

    if (!is_string($token) || $token === '') {
        fb_stop('Facebook did not return a valid access token.');
    }

    // Confirm the token belongs to this application.
    $inspection = fb_get('debug_token', [
        'input_token' => $token,
        'access_token' =>
            $facebook['app_id'] . '|' . $facebook['app_secret'],
    ]);

    $tokenData = $inspection['data'] ?? [];

    if (
        ($tokenData['is_valid'] ?? false) !== true ||
        (string) ($tokenData['app_id'] ?? '') !==
            (string) $facebook['app_id'] ||
        empty($tokenData['user_id']) ||
        (
            !empty($tokenData['expires_at']) &&
            (int) $tokenData['expires_at'] <= time()
        ) ||
        (
            !empty($tokenData['data_access_expires_at']) &&
            (int) $tokenData['data_access_expires_at'] <= time()
        )
    ) {
        fb_stop('Facebook could not verify this account for Scenium.');
    }

    $profile = fb_get('me', [
        'fields' => 'id,first_name,last_name',
        'access_token' => $token,
        'appsecret_proof' =>
            hash_hmac('sha256', $token, $facebook['app_secret']),
    ]);

    $facebookId = (string) ($profile['id'] ?? '');

    if (
        !preg_match('/^[0-9]{1,100}$/', $facebookId) ||
        $facebookId !== (string) $tokenData['user_id']
    ) {
        fb_stop('The Facebook account information could not be verified.');
    }

    $statement = $db->prepare(
        "SELECT user_id, fname, role, account_status
         FROM `user`
         WHERE facebook_id = ?
         LIMIT 1"
    );

    $statement->bind_param('s', $facebookId);
    $statement->execute();
    $customer = $statement->get_result()->fetch_assoc();

    if ($customer) {
        if ($customer['role'] !== 'Customer') {
            fb_stop('Facebook sign-in is available for customers only.');
        }

        if ($customer['account_status'] !== 'Active') {
            fb_stop(
                'This account is not active. Please contact Scenium.'
            );
        }

        session_regenerate_id(true);

        unset($_SESSION['facebook_signup']);

        $_SESSION['user_id'] = $customer['user_id'];
        $_SESSION['name'] = $customer['fname'];
        $_SESSION['role'] = 'Customer';

        header('Location: /scenium/customer/dashboard.php');
        exit;
    }

    // New customer: finish registration using the existing form.
    session_regenerate_id(true);

    $_SESSION['facebook_signup'] = [
        'id' => $facebookId,
        'fname' => (string) ($profile['first_name'] ?? ''),
        'lname' => (string) ($profile['last_name'] ?? ''),
        'expires' => time() + 900,
    ];

    $_SESSION['register_csrf'] = bin2hex(random_bytes(32));

    header('Location: /scenium/register.php');
    exit;

} catch (RuntimeException $error) {
    fb_stop($error->getMessage());
} catch (Throwable $error) {
    fb_stop(
        'Scenium could not finish Facebook sign-in. '
        . 'Check your database connection and facebook_id column.'
    );
}