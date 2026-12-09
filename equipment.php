<?php
require __DIR__ . '/config.php';

header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('Asia/Manila');

/*
 * This helper uses mysqli execute(array), supported by
 * your PHP 8.3 installation.
 */
function eq_query($sql, $parameters = [])
{
    global $db;

    $statement = $db->prepare($sql);
    $statement->execute($parameters);

    return $statement;
}

function eq_post($name)
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

function eq_code($unitId)
{
    return 'SCN-' . str_pad((string) $unitId, 6, '0', STR_PAD_LEFT);
}

$dashboards = [
    'Maintenance Staff' => '/scenium/maintenance-staff/dashboard.php',
    'Owner' => '/scenium/owner/dashboard.php'
];

if (!isset($_SESSION['user_id'])) {
    header('Location: /scenium/login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];

$account = eq_query(
    "SELECT role, account_status
     FROM `user`
     WHERE user_id = ?",
    [$userId]
)->get_result()->fetch_assoc();

if (
    !$account ||
    $account['account_status'] !== 'Active' ||
    !isset($dashboards[$account['role']])
) {
    http_response_code(403);
    exit('You do not have access to equipment records.');
}

$role = $account['role'];
$canEdit = $role === 'Maintenance Staff';

if (empty($_SESSION['equipment_csrf'])) {
    $_SESSION['equipment_csrf'] = bin2hex(random_bytes(32));
}

$message = $_SESSION['equipment_message'] ?? '';
unset($_SESSION['equipment_message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $inTransaction = false;

    try {
        if (!$canEdit) {
            throw new InvalidArgumentException(
                'Only Maintenance Staff can update equipment.'
            );
        }

        if (
            !hash_equals(
                $_SESSION['equipment_csrf'],
                eq_post('csrf')
            )
        ) {
            throw new InvalidArgumentException(
                'Your form expired. Refresh the page and try again.'
            );
        }

        $action = eq_post('action');

        $db->begin_transaction();
        $inTransaction = true;

        /*
         * Lock equipment groups in the same order as the
         * customer booking page.
         */
        $groups = eq_query(
            "SELECT *
             FROM equipment
             ORDER BY equipment_id
             FOR UPDATE"
        )->get_result()->fetch_all(MYSQLI_ASSOC);

        $redirect = 'equipment.php';

        if ($action === 'initialize') {
            $created = 0;

            foreach ($groups as $group) {
                $equipmentId = (int) $group['equipment_id'];
                $total = (int) $group['total_quantity'];

                if ($total < 0 || $total > 10000) {
                    throw new InvalidArgumentException(
                        'Check the total quantity for ' .
                        $group['equipment_name'] . '.'
                    );
                }

                $existing = eq_query(
                    "SELECT COUNT(*) AS count_units,
                            COALESCE(MAX(unit_number), 0) AS last_number
                     FROM equipment_unit
                     WHERE equipment_id = ?",
                    [$equipmentId]
                )->get_result()->fetch_assoc();

                $count = (int) $existing['count_units'];
                $number = (int) $existing['last_number'];

                if ($count > $total) {
                    throw new InvalidArgumentException(
                        'There are more tracked units than the recorded total for ' .
                        $group['equipment_name'] .
                        '. Check its inventory records first.'
                    );
                }

                for ($i = $count; $i < $total; $i++) {
                    $number++;

                    eq_query(
                        "INSERT INTO equipment_unit
                         (equipment_id, unit_number, status)
                         VALUES (?, ?, 'Under Maintenance')",
                        [$equipmentId, $number]
                    );

                    $unitId = (int) $db->insert_id;

                    eq_query(
                        "INSERT INTO equipment_unit_log
                         (
                             unit_id, previous_status, new_status,
                             booking_id, notes, changed_by
                         )
                         VALUES (
                             ?, NULL, 'Under Maintenance',
                             NULL, ?, ?
                         )",
                        [
                            $unitId,
                            'Awaiting initial inspection and physical labeling.',
                            $userId
                        ]
                    );

                    $created++;
                }
            }

            $message = $created . ' equipment units created. ' .
                'Inspect and label each item before marking it Available.';

            if ($created > 0) {
                notify_role($db, 'Owner', $message);
            }
        } elseif ($action === 'update') {
            $unitId = filter_var(
                eq_post('unit_id'),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            $version = filter_var(
                eq_post('version'),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            $newStatus = eq_post('status');
            $notes = eq_post('notes');

            if (
                !$unitId ||
                !$version ||
                !in_array(
                    $newStatus,
                    ['Available', 'In Use', 'Under Maintenance'],
                    true
                )
            ) {
                throw new InvalidArgumentException(
                    'Select a valid equipment unit and status.'
                );
            }

            if ($notes === '' || strlen($notes) > 2000) {
                throw new InvalidArgumentException(
                    'Enter inspection or update notes of up to 2,000 bytes.'
                );
            }

            $unit = eq_query(
                "SELECT *
                 FROM equipment_unit
                 WHERE unit_id = ?
                 FOR UPDATE",
                [$unitId]
            )->get_result()->fetch_assoc();

            if (!$unit) {
                throw new InvalidArgumentException(
                    'Equipment unit not found.'
                );
            }

            if ((int) $unit['version'] !== $version) {
                throw new InvalidArgumentException(
                    'This item changed after you opened it. Refresh before updating.'
                );
            }

            $bookingId = null;

            if ($newStatus === 'In Use') {
                if ($unit['status'] !== 'Available') {
                    throw new InvalidArgumentException(
                        'Only an Available item can be deployed. ' .
                        'Inspect and mark it Available first.'
                    );
                }

                $bookingId = filter_var(
                    eq_post('booking_id'),
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );

                if (!$bookingId) {
                    throw new InvalidArgumentException(
                        'Select the approved booking receiving this equipment.'
                    );
                }

                $booking = eq_query(
                    "SELECT booking_id, booking_status
                     FROM booking
                     WHERE booking_id = ?
                     FOR UPDATE",
                    [$bookingId]
                )->get_result()->fetch_assoc();

                if (
                    !$booking ||
                    $booking['booking_status'] !== 'Approved'
                ) {
                    throw new InvalidArgumentException(
                        'Equipment can be deployed only to an approved booking.'
                    );
                }

                $requested = eq_query(
                    "SELECT COALESCE(SUM(quantity), 0) AS quantity
                     FROM booking_item
                     WHERE booking_id = ?
                       AND equipment_id = ?",
                    [$bookingId, $unit['equipment_id']]
                )->get_result()->fetch_assoc();

                $deployed = eq_query(
                    "SELECT COUNT(*) AS quantity
                     FROM equipment_unit
                     WHERE booking_id = ?
                       AND equipment_id = ?
                       AND status = 'In Use'",
                    [$bookingId, $unit['equipment_id']]
                )->get_result()->fetch_assoc();

                if (
                    (int) $deployed['quantity'] >=
                    (int) $requested['quantity']
                ) {
                    throw new InvalidArgumentException(
                        'This booking has no remaining deployment quantity ' .
                        'for this equipment group.'
                    );
                }
            }

            /*
             * Preserve the old booking in the history when
             * an item is returned or sent for maintenance.
             */
            $historyBooking = $bookingId ?: $unit['booking_id'];

            eq_query(
                "UPDATE equipment_unit
                 SET status = ?,
                     booking_id = ?,
                     version = version + 1
                 WHERE unit_id = ?",
                [$newStatus, $bookingId, $unitId]
            );

            eq_query(
                "INSERT INTO equipment_unit_log
                 (
                     unit_id, previous_status, new_status,
                     booking_id, notes, changed_by
                 )
                 VALUES (?, ?, ?, ?, ?, ?)",
                [
                    $unitId,
                    $unit['status'],
                    $newStatus,
                    $historyBooking,
                    $notes,
                    $userId
                ]
            );

            $message = eq_code($unitId) .
                ' updated to ' . $newStatus . '.';

            notify_role($db, 'Owner', $message);
            

            $redirect = 'equipment.php?unit=' . $unitId;
        } else {
            throw new InvalidArgumentException('Invalid equipment action.');
        }

        $db->commit();
        $inTransaction = false;

        $_SESSION['equipment_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['equipment_message'] = $message;

        header('Location: ' . $redirect, true, 303);
        exit;
    } catch (Throwable $error) {
        if ($inTransaction) {
            $db->rollback();
        }

        if ($error instanceof InvalidArgumentException) {
            $message = $error->getMessage();
        } else {
            error_log('Equipment module: ' . $error->getMessage());
            $message = 'Unable to save the equipment update. Please try again.';
        }
    }
}

$summary = eq_query(
    "SELECT
         e.equipment_id,
         e.equipment_name,
         e.category,
         e.total_quantity,
         COUNT(u.unit_id) AS tracked,
         COALESCE(SUM(CASE WHEN u.status = 'Available' THEN 1 ELSE 0 END), 0) AS available,
         COALESCE(SUM(CASE WHEN u.status = 'In Use' THEN 1 ELSE 0 END), 0) AS in_use,
         COALESCE(SUM(CASE WHEN u.status = 'Under Maintenance' THEN 1 ELSE 0 END), 0) AS maintenance
     FROM equipment e
     LEFT JOIN equipment_unit u
         ON u.equipment_id = e.equipment_id
     GROUP BY
         e.equipment_id, e.equipment_name,
         e.category, e.total_quantity
     ORDER BY e.equipment_name"
)->get_result()->fetch_all(MYSQLI_ASSOC);

$units = eq_query(
    "SELECT u.*, e.equipment_name
     FROM equipment_unit u
     JOIN equipment e ON e.equipment_id = u.equipment_id
     ORDER BY e.equipment_name, u.unit_number"
)->get_result()->fetch_all(MYSQLI_ASSOC);

$selected = null;
$selectedId = filter_input(INPUT_GET, 'unit', FILTER_VALIDATE_INT);

foreach ($units as $item) {
    if ((int) $item['unit_id'] === (int) $selectedId) {
        $selected = $item;
        break;
    }
}

if (isset($_GET['unit']) && !$selected) {
    http_response_code(404);
    $message = 'Equipment unit not found.';
}

$labelsMode = isset($_GET['labels']);
$labelUnits = $labelsMode ? $units : ($selected ? [$selected] : []);

$history = [];
$bookings = [];

if ($selected) {
    $history = eq_query(
        "SELECT l.*, u.fname, u.lname
         FROM equipment_unit_log l
         LEFT JOIN `user` u ON u.user_id = l.changed_by
         WHERE l.unit_id = ?
         ORDER BY l.log_id DESC",
        [$selected['unit_id']]
    )->get_result()->fetch_all(MYSQLI_ASSOC);

    $bookings = eq_query(
        "SELECT b.booking_id, b.event_name, b.start_datetime
         FROM booking b
         WHERE b.booking_status = 'Approved'
           AND EXISTS (
               SELECT 1
               FROM booking_item bi
               WHERE bi.booking_id = b.booking_id
                 AND bi.equipment_id = ?
                 AND bi.quantity > 0
           )
         ORDER BY b.start_datetime",
        [$selected['equipment_id']]
    )->get_result()->fetch_all(MYSQLI_ASSOC);
}
?>

<link rel="stylesheet" href="/scenium/equipment.css?v=1">

<section class="eq-page">

  <header class="eq-screen">
    <span class="owner-label">SCENIUM EQUIPMENT</span>
    <h1><?= $canEdit ? 'Manage Equipment' : 'Equipment Overview' ?></h1>

    <div class="eq-actions">
      <?php if ($role === 'Owner'): ?>
  <a class="back-dashboard" href="/scenium/equipment-add.php">
    + Add Equipment
  </a>
<?php endif; ?>
      <a class="back-dashboard" href="<?= e($dashboards[$role]) ?>">
        Back to Dashboard
      </a>

      <a class="back-dashboard" href="equipment.php">
        All Equipment
      </a>

      <a class="back-dashboard" href="equipment.php?labels=1">
        QR Labels
      </a>
    </div>

    <?php if ($message !== ''): ?>
      <div class="booking-message" role="status">
        <?= e($message) ?>
      </div>
    <?php endif; ?>
  </header>

  <?php if (!$selected && !$labelsMode): ?>

    <div class="eq-panel eq-screen">
      <h2>Equipment Counts</h2>

      <p>
        Counts reflect current physical status.
        Future reservations are checked separately.
      </p>

      <div class="eq-table">
        <table>
          <thead>
            <tr>
              <th>Equipment</th>
              <th>Recorded Total</th>
              <th>Tracked Units</th>
              <th>Available</th>
              <th>In Use</th>
              <th>Under Maintenance</th>
            </tr>
          </thead>

          <tbody>
            <?php foreach ($summary as $row): ?>
              <tr>
                <td><?= e($row['equipment_name']) ?></td>
                <td><?= (int) $row['total_quantity'] ?></td>
                <td><?= (int) $row['tracked'] ?></td>
                <td><?= (int) $row['available'] ?></td>
                <td><?= (int) $row['in_use'] ?></td>
                <td><?= (int) $row['maintenance'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php if ($canEdit): ?>
      <section class="eq-panel eq-screen">
        <h2>Create Unit Records from Existing Stock</h2>

        <p>
          Creates missing individual records up to each equipment
          group's recorded total. Existing units are preserved.
          New units await inspection under Under Maintenance.
        </p>

        <form method="post">
          <input type="hidden" name="action" value="initialize">
          <input
            type="hidden"
            name="csrf"
            value="<?= e($_SESSION['equipment_csrf']) ?>"
          >
          <button type="submit">Create Missing Unit Records</button>
        </form>
      </section>
    <?php endif; ?>

    <section class="eq-panel eq-screen">
      <h2>Individual Equipment</h2>

      <?php if (!$units): ?>
        <p>No individual equipment records have been created yet.</p>
      <?php else: ?>
        <div class="eq-table">
          <table>
            <thead>
              <tr>
                <th>Unit ID</th>
                <th>Equipment</th>
                <th>Status</th>
                <th>Booking</th>
                <th>Action</th>
              </tr>
            </thead>

            <tbody>
              <?php foreach ($units as $item): ?>
                <tr>
                  <td><?= e(eq_code($item['unit_id'])) ?></td>
                  <td><?= e($item['equipment_name']) ?></td>
                  <td><?= e($item['status']) ?></td>
                  <td>
                    <?= $item['booking_id']
                        ? '#' . (int) $item['booking_id']
                        : '—' ?>
                  </td>
                  <td>
                    <a
                      class="back-dashboard"
                      href="equipment.php?unit=<?= (int) $item['unit_id'] ?>"
                    >
                      <?= $canEdit ? 'Manage' : 'View' ?>
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>

  <?php endif; ?>

  <?php if ($selected): ?>
    <section class="eq-panel eq-screen">
      <h2><?= e($selected['equipment_name']) ?></h2>
      <p><strong>Unit:</strong> <?= e(eq_code($selected['unit_id'])) ?></p>
      <p><strong>Status:</strong> <?= e($selected['status']) ?></p>
      <p>
        <strong>Current booking:</strong>
        <?= $selected['booking_id']
            ? '#' . (int) $selected['booking_id']
            : 'None' ?>
      </p>

      <?php if ($canEdit): ?>
        <form method="post">
          <input type="hidden" name="action" value="update">
          <input
            type="hidden"
            name="csrf"
            value="<?= e($_SESSION['equipment_csrf']) ?>"
          >
          <input
            type="hidden"
            name="unit_id"
            value="<?= (int) $selected['unit_id'] ?>"
          >
          <input
            type="hidden"
            name="version"
            value="<?= (int) $selected['version'] ?>"
          >

          <div class="booking-field">
            <label for="equipment-status">New Status</label>
            <select id="equipment-status" name="status" required>
              <?php foreach (
                  ['Available', 'In Use', 'Under Maintenance'] as $status
              ): ?>
                <option
                  value="<?= e($status) ?>"
                  <?= $selected['status'] === $status ? 'selected' : '' ?>
                >
                  <?= e($status) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="booking-field">
            <label for="equipment-booking">
              Approved Booking — required for deployment
            </label>
            <select id="equipment-booking" name="booking_id">
              <option value="">Select booking when marking In Use</option>
              <?php foreach ($bookings as $booking): ?>
                <option value="<?= (int) $booking['booking_id'] ?>">
                  #<?= (int) $booking['booking_id'] ?>
                  — <?= e($booking['event_name']) ?>
                  — <?= e($booking['start_datetime']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="booking-field">
            <label for="equipment-notes">Inspection / Update Notes</label>
            <textarea
              id="equipment-notes"
              name="notes"
              rows="4"
              maxlength="2000"
              placeholder="Example: Returned and tested. Cables and sound output are working."
              required
            ></textarea>
          </div>

          <p>
            Mark Available only after inspection.
            Moving an In Use item to Available or Under Maintenance
            records its return and clears its current booking.
          </p>

          <button type="submit">Save Equipment Update</button>
        </form>
      <?php endif; ?>
    </section>

    <section class="eq-panel eq-screen">
      <h2>Equipment History</h2>

      <?php foreach ($history as $entry): ?>
        <article class="eq-history">
          <strong>
            <?= e($entry['previous_status'] ?? 'New record') ?>
            → <?= e($entry['new_status']) ?>
          </strong>

          <p><?= nl2br(e($entry['notes'])) ?></p>

          <small>
            <?= e($entry['created_at']) ?>
            · <?= e($entry['fname'] . ' ' . $entry['lname']) ?>
            <?php if ($entry['booking_id']): ?>
              · Booking #<?= (int) $entry['booking_id'] ?>
            <?php endif; ?>
          </small>
        </article>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>

  <?php if ($labelsMode || $selected): ?>
    <div class="eq-screen">
      <h2>Equipment QR Labels</h2>
      <p>
        Each label identifies one physical item.
        Attach the matching label to that item.
      </p>
      <button type="button" id="eq-print">Print QR Labels</button>
      <p id="eq-qr-message" role="status"></p>
    </div>

    <div class="eq-label-grid">
      <?php foreach ($labelUnits as $item): ?>
        <article class="eq-label">
          <strong>SCENIUM</strong>
          <div
            class="eq-qr"
            data-unit="<?= (int) $item['unit_id'] ?>"
          ></div>
          <strong><?= e(eq_code($item['unit_id'])) ?></strong>
          <span><?= e($item['equipment_name']) ?></span>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

</section>

<script src="/scenium/vendor-js/qrcode.min.js" defer></script>
<script src="/scenium/equipment.js?v=1" defer></script>