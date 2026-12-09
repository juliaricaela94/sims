<?php
// Include this only after config.php has started the session.
if (isset($_SESSION['user_id'])) {
    return;
}

$googleSettings = require
    'C:/xampp/scenium-private/google-config.php';

if (
    empty($_SESSION['google_login']) ||
    ($_SESSION['google_login']['expires'] ?? 0) <= time()
) {
    $_SESSION['google_login'] = [
        'csrf' => bin2hex(random_bytes(32)),
        'nonce' => bin2hex(random_bytes(32)),
        'expires' => time() + 900,
    ];
}

$googleLogin = $_SESSION['google_login'];
?>

<div class="scenium-google-login">
  <div
    id="g_id_onload"
    data-client_id="<?= e($googleSettings['client_id']) ?>"
    data-callback="sceniumGoogleResponse"
    data-nonce="<?= e($googleLogin['nonce']) ?>"
    data-auto_prompt="false"
    data-auto_select="false"
    data-ux_mode="popup"
  ></div>

  <div
    class="g_id_signin"
    data-type="standard"
    data-size="large"
    data-theme="outline"
    data-text="continue_with"
    data-shape="rectangular"
    data-width="210"
  ></div>
</div>

<form
  id="scenium-google-form"
  method="post"
  action="/scenium/google-auth.php"
  hidden
>
  <input type="hidden" name="action" value="google_login">

  <input
    type="hidden"
    name="csrf"
    value="<?= e($googleLogin['csrf']) ?>"
  >

  <input
    type="hidden"
    name="credential"
    id="scenium-google-credential"
  >
</form>

<script src="https://accounts.google.com/gsi/client" async defer></script>