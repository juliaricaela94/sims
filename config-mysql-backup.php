<?php
session_start();

// Wraps every page in the shared layout (header bar + style.css)
ob_start(function ($html) {
  $role = $_SESSION['role'] ?? '';

  $dashboardLinks = [
    'Customer' => '/scenium/customer/dashboard.php',
    'Owner' => '/scenium/owner/dashboard.php',
    'Corporate Secretary' => '/scenium/secretary/dashboard.php',
    'Event Staff' => '/scenium/event-staff/dashboard.php',
    'Maintenance Staff' => '/scenium/maintenance-staff/dashboard.php'
];

  $brandLink = '/scenium/index.php';
  $brandLabel = 'Scenium home';

  if (
    isset($_SESSION['user_id']) &&
    isset($dashboardLinks[$role])
  ) {
    $brandLink = $dashboardLinks[$role];
    $brandLabel = 'Go to your dashboard';
  }
  $who  = isset($_SESSION['name']) ? htmlspecialchars($_SESSION['name']) . ' &middot; ' . htmlspecialchars($role) : '';
    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>Scenium | Sound &amp; Lights Rental</title>'
    . '<link rel="stylesheet" href="/scenium/style.css?v=owner-clean-1"></head><body>'
    . '<header class="topbar"><a class="brand" href="'
.      htmlspecialchars($brandLink, ENT_QUOTES, 'UTF-8')
. '" aria-label="'
. htmlspecialchars($brandLabel, ENT_QUOTES, 'UTF-8')
. '">SCENIUM <span>&#9835;</span></a>'
    . '<div class="tag">Sound &amp; Lights for every party</div>'
    . ($who ? '<div class="who">' . $who . '</div>' : '')
    . '</header><main class="card">' . $html . '</main>'
    . '<footer>&copy; Scenium Sound &amp; Lights Rental</footer></body></html>';
});
// If you changed MySQL to port 3307, use: new mysqli('localhost', 'root', '', 'scenium_db', 3307)
$db = new mysqli('localhost', 'root', '', 'scenium_db');
if ($db->connect_error) die('Database error');
// Check the current account on every page that loads config.php.
if (isset($_SESSION['user_id'])) {
    $sessionUserId = (int) $_SESSION['user_id'];

    $accountCheck = $db->prepare(
        "SELECT fname, role, account_status
         FROM `user`
         WHERE user_id = ?
         LIMIT 1"
    );

    $accountCheck->bind_param('i', $sessionUserId);
    $accountCheck->execute();

    $currentAccount = $accountCheck->get_result()->fetch_assoc();

    if (
        !$currentAccount ||
        $currentAccount['account_status'] !== 'Active'
    ) {
        $_SESSION = [];
        session_regenerate_id(true);

        header('Location: /scenium/login.php');
        exit;
    }

    // Keep the session name and role consistent with the database.
    $_SESSION['name'] = $currentAccount['fname'];
    $_SESSION['role'] = $currentAccount['role'];
}

function require_role($role) {
  if (!isset($_SESSION['role']) || $_SESSION['role'] !== $role) {
    header('Location: /scenium/login.php');
    exit;
  }
}

function notify($db, $user_id, $msg) {
  $s = $db->prepare("INSERT INTO notification (user_id, message) VALUES (?,?)");
  $s->bind_param('is', $user_id, $msg);
  $s->execute();
}

function notify_role($db, $role, $msg) {
  $s = $db->prepare("SELECT user_id FROM user WHERE role=? AND account_status='Active'");
  $s->bind_param('s', $role);
  $s->execute();
  $r = $s->get_result();
  while ($u = $r->fetch_assoc()) {
    notify($db, $u['user_id'], $msg);
  }
}

function e($t) {
  return htmlspecialchars((string)$t);
}
