<?php
require 'config.php';
if (!isset($_SESSION['user_id'])) {
  header('Location: login.php');
  exit;
}
$uid = (int)$_SESSION['user_id'];

$s = $db->prepare("SELECT * FROM notification WHERE user_id=? ORDER BY created_at DESC");
$s->bind_param('i', $uid);
$s->execute();
$rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);

$u = $db->prepare("UPDATE notification SET is_read=1 WHERE user_id=?");
$u->bind_param('i', $uid);
$u->execute();
?>
<h2>Notifications</h2>
<?php
$dashboardPaths = [
    'Customer' => '/scenium/customer/dashboard.php',
    'Owner' => '/scenium/owner/dashboard.php',
    'Corporate Secretary' => '/scenium/secretary/dashboard.php',
    'Employee' => '/scenium/employee/dashboard.php'
];

$dashboardUrl = $dashboardPaths[$_SESSION['role'] ?? '']
    ?? '/scenium/login.php';
?>

<p>
  <a class="back-dashboard" href="<?= e($dashboardUrl) ?>">
    Back to Dashboard
  </a>
</p>
<?php if (!$rows): ?>
  <p>No notifications yet.</p>
<?php endif; ?>
<?php foreach ($rows as $r): ?>
  <p><?= $r['is_read'] ? '' : '<b>NEW</b> ' ?><?= e($r['message']) ?>
  <small>(<?= e($r['created_at']) ?>)</small></p>
<?php endforeach; ?>
