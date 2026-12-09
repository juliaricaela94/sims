<?php
require __DIR__ . '/config.php';

header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('Asia/Manila');

$role = $_SESSION['role'] ?? '';
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (!$userId) {
    header('Location: /scenium/login.php');
    exit;
}

if (!in_array($role, ['Corporate Secretary', 'Event Staff'], true)) {
    http_response_code(403);
    exit('You do not have access to Event Staff assignments.');
}

$isSecretary = $role === 'Corporate Secretary';

$dashboard = $isSecretary
    ? '/scenium/secretary/dashboard.php'
    : '/scenium/event-staff/dashboard.php';

function ea_query($sql, $parameters = [])
{
    global $db;

    $statement = $db->prepare($sql);
    $statement->execute($parameters);

    return $statement;
}

function ea_input($source, $name)
{
    $value = $source[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

function ea_date($value)
{
    if (!$value) {
        return 'Not set';
    }

    $timestamp = strtotime($value);

    return $timestamp === false
        ? 'Invalid date'
        : date('F j, Y, g:i A', $timestamp);
}

function ea_conflict($staffId, $booking)
{
    return ea_query(
        "SELECT b.booking_id, b.event_name
         FROM event_staff_assignment a
         JOIN booking b ON b.booking_id = a.booking_id
         WHERE a.staff_user_id = ?
           AND a.assignment_status = 'Assigned'
           AND b.booking_status = 'Approved'
           AND b.booking_id <> ?
           AND b.start_datetime < ?
           AND b.end_datetime > ?
         LIMIT 1",
        [
            $staffId,
            $booking['booking_id'],
            $booking['end_datetime'],
            $booking['start_datetime']
        ]
    )->get_result()->fetch_assoc();
}

if (empty($_SESSION['event_assignment_csrf'])) {
    $_SESSION['event_assignment_csrf'] =
        bin2hex(random_bytes(32));
}

$message = $_SESSION['event_assignment_message'] ?? '';
unset($_SESSION['event_assignment_message']);

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isSecretary) {
        http_response_code(403);
        exit('Only the Corporate Secretary can manage assignments.');
    }

    $csrf = ea_input($_POST, 'csrf');
    $action = ea_input($_POST, 'action');

    $bookingId = filter_var(
        ea_input($_POST, 'booking_id'),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    $staffId = filter_var(
        ea_input($_POST, 'staff_user_id'),
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    $instructions = ea_input($_POST, 'instructions');

    if (!hash_equals($_SESSION['event_assignment_csrf'], $csrf)) {
        $error = 'Your form expired. Refresh and try again.';
    } elseif (!$bookingId || !$staffId) {
        $error = 'Select a valid booking and staff member.';
    } elseif (!in_array($action, ['assign', 'remove'], true)) {
        $error = 'Invalid assignment action.';
    } elseif (
        $action === 'assign' &&
        ($instructions === '' || strlen($instructions) > 2000)
    ) {
        $error = 'Enter job instructions of up to 2,000 bytes.';
    } else {
        $inTransaction = false;

        try {
            $db->begin_transaction();
            $inTransaction = true;

            /*
             * Lock bookings in a consistent order.
             * Assignment submissions on this page are serialized
             * so simultaneous submissions recheck current records.
             */
            $lockedBookings = ea_query(
                "SELECT booking_id
                 FROM booking
                 ORDER BY booking_id
                 FOR UPDATE"
            )->get_result()->fetch_all(MYSQLI_ASSOC);

            $booking = ea_query(
                "SELECT *
                 FROM booking
                 WHERE booking_id = ?
                 FOR UPDATE",
                [$bookingId]
            )->get_result()->fetch_assoc();

            if (!$booking) {
                throw new InvalidArgumentException(
                    'Booking not found.'
                );
            }

            $existing = ea_query(
                "SELECT *
                 FROM event_staff_assignment
                 WHERE booking_id = ?
                   AND staff_user_id = ?
                 FOR UPDATE",
                [$bookingId, $staffId]
            )->get_result()->fetch_assoc();

            if ($action === 'assign') {
                $start = strtotime($booking['start_datetime'] ?? '');
                $end = strtotime($booking['end_datetime'] ?? '');

                if (
                    $booking['booking_status'] !== 'Approved' ||
                    !$start ||
                    !$end ||
                    $end <= $start ||
                    $end <= time()
                ) {
                    throw new InvalidArgumentException(
                        'Choose an approved event with a valid '
                        . 'schedule that has not ended.'
                    );
                }

                $staff = ea_query(
                    "SELECT u.user_id, u.role, u.account_status
                     FROM `user` u
                     JOIN employee e ON e.user_id = u.user_id
                     WHERE u.user_id = ?
                     FOR UPDATE",
                    [$staffId]
                )->get_result()->fetch_assoc();

                if (
                    !$staff ||
                    $staff['role'] !== 'Event Staff' ||
                    $staff['account_status'] !== 'Active'
                ) {
                    throw new InvalidArgumentException(
                        'Only active Event Staff can be assigned.'
                    );
                }

                if (
                    $existing &&
                    $existing['assignment_status'] === 'Assigned'
                ) {
                    throw new InvalidArgumentException(
                        'This staff member is already assigned '
                        . 'to this event.'
                    );
                }

                $conflict = ea_conflict($staffId, $booking);

                if ($conflict) {
                    throw new InvalidArgumentException(
                        'Schedule conflict: this staff member is '
                        . 'already assigned to booking #'
                        . $conflict['booking_id'] . '.'
                    );
                }

                if ($existing) {
                    ea_query(
                        "UPDATE event_staff_assignment
                         SET assigned_by = ?,
                             instructions = ?,
                             assignment_status = 'Assigned'
                         WHERE assignment_id = ?",
                        [
                            $userId,
                            $instructions,
                            $existing['assignment_id']
                        ]
                    );
                } else {
                    ea_query(
                        "INSERT INTO event_staff_assignment
                         (
                             booking_id,
                             staff_user_id,
                             assigned_by,
                             instructions
                         )
                         VALUES (?, ?, ?, ?)",
                        [
                            $bookingId,
                            $staffId,
                            $userId,
                            $instructions
                        ]
                    );
                }

                notify(
                    $db,
                    $staffId,
                    'New job assignment: booking #'
                    . $bookingId . ' — '
                    . $booking['event_name']
                    . '. Open My Job Assignments for details.'
                );

                $success = 'Event Staff assigned successfully.';
            } else {
                if (
                    !$existing ||
                    $existing['assignment_status'] !== 'Assigned'
                ) {
                    throw new InvalidArgumentException(
                        'No active assignment was found.'
                    );
                }

                ea_query(
                    "UPDATE event_staff_assignment
                     SET assignment_status = 'Removed'
                     WHERE assignment_id = ?",
                    [$existing['assignment_id']]
                );

                notify(
                    $db,
                    $staffId,
                    'Your assignment to booking #'
                    . $bookingId . ' — '
                    . $booking['event_name']
                    . ' has been removed by the Secretary.'
                );

                $success = 'Assignment removed.';
            }

            $db->commit();
            $inTransaction = false;

            $_SESSION['event_assignment_csrf'] =
                bin2hex(random_bytes(32));

            $_SESSION['event_assignment_message'] = $success;

            header(
                'Location: /scenium/event-assignments.php?booking_id='
                . $bookingId,
                true,
                303
            );
            exit;
        } catch (Throwable $exception) {
            if ($inTransaction) {
                $db->rollback();
            }

            error_log(
                'Event assignments: ' . $exception->getMessage()
            );

            $error = $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'Unable to save the assignment. Please try again.';
        }
    }
}

$bookings = [];
$selectedBooking = null;
$staffList = [];
$assignedStaff = [];
$myJobs = [];

$selectedId = filter_var(
    ea_input($_GET, 'booking_id'),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($isSecretary) {
    $bookings = ea_query(
        "SELECT booking_id, event_name, start_datetime, end_datetime
         FROM booking
         WHERE booking_status = 'Approved'
           AND start_datetime IS NOT NULL
           AND end_datetime > start_datetime
           AND end_datetime > ?
         ORDER BY start_datetime",
        [date('Y-m-d H:i:s')]
    )->get_result()->fetch_all(MYSQLI_ASSOC);

    if ($selectedId) {
        $selectedBooking = ea_query(
            "SELECT *
             FROM booking
             WHERE booking_id = ?",
            [$selectedId]
        )->get_result()->fetch_assoc();
    }

    if ($selectedBooking) {
        $assignedStaff = ea_query(
            "SELECT a.*, u.fname, u.lname, u.account_status, u.role
             FROM event_staff_assignment a
             JOIN `user` u ON u.user_id = a.staff_user_id
             WHERE a.booking_id = ?
               AND a.assignment_status = 'Assigned'
             ORDER BY u.lname, u.fname",
            [$selectedId]
        )->get_result()->fetch_all(MYSQLI_ASSOC);

        $staffList = ea_query(
            "SELECT u.user_id, u.fname, u.lname, u.email
             FROM `user` u
             JOIN employee e ON e.user_id = u.user_id
             WHERE u.role = 'Event Staff'
               AND u.account_status = 'Active'
             ORDER BY u.lname, u.fname"
        )->get_result()->fetch_all(MYSQLI_ASSOC);
    }
} else {
    /*
     * Always use the logged-in user ID.
     * Event Staff cannot request another person's assignments.
     */
    $myJobs = ea_query(
        "SELECT
             a.instructions,
             a.assignment_status,
             b.booking_id,
             b.event_name,
             b.start_datetime,
             b.end_datetime,
             b.venue,
             b.booking_status
         FROM event_staff_assignment a
         JOIN booking b ON b.booking_id = a.booking_id
         WHERE a.staff_user_id = ?
         ORDER BY b.start_datetime DESC",
        [$userId]
    )->get_result()->fetch_all(MYSQLI_ASSOC);
}

$canAssign = $selectedBooking
    && $selectedBooking['booking_status'] === 'Approved'
    && strtotime($selectedBooking['end_datetime'] ?? '') > time()
    && strtotime($selectedBooking['end_datetime'] ?? '')
        > strtotime($selectedBooking['start_datetime'] ?? '');

$assignedIds = array_map(
    'intval',
    array_column($assignedStaff, 'staff_user_id')
);
?>

<section class="event-assignments-page">
  <header class="booking-title">
    <span class="owner-label">SCENIUM EVENT TEAM</span>

    <h1>
      <?= $isSecretary
          ? 'Event Staff Assignments'
          : 'My Job Assignments' ?>
    </h1>

    <p>
      <?= $isSecretary
          ? 'Select an event to check staff schedules and assign jobs.'
          : 'View the jobs and instructions assigned by the Secretary.' ?>
    </p>
  </header>

  <p>
    <a class="back-dashboard" href="<?= e($dashboard) ?>">
      ← Back to Dashboard
    </a>
  </p>

  <?php if ($message !== ''): ?>
    <div class="booking-message" role="status">
      <?= e($message) ?>
    </div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="booking-message" role="alert">
      <?= e($error) ?>
    </div>
  <?php endif; ?>

  <?php if ($isSecretary): ?>

    <section class="assignment-panel">
      <h2>Select an Event</h2>

      <?php if (!$bookings): ?>
        <p>
          No approved events with remaining scheduled time
          are available.
        </p>
      <?php else: ?>
        <form method="get" class="assignment-form">
          <label for="assignment-booking">Approved Event</label>

          <select id="assignment-booking" name="booking_id" required>
            <option value="">Select an event</option>

            <?php foreach ($bookings as $booking): ?>
              <option
                value="<?= (int) $booking['booking_id'] ?>"
                <?= (int) $selectedId === (int) $booking['booking_id']
                    ? 'selected' : '' ?>
              >
                #<?= (int) $booking['booking_id'] ?>
                — <?= e($booking['event_name']) ?>
                — <?= e(ea_date($booking['start_datetime'])) ?>
              </option>
            <?php endforeach; ?>
          </select>

          <button type="submit">Check Staff Availability</button>
        </form>
      <?php endif; ?>
    </section>

    <?php if ($selectedId && !$selectedBooking): ?>
      <p>Booking not found.</p>
    <?php endif; ?>

    <?php if ($selectedBooking): ?>
      <section class="assignment-panel">
        <h2><?= e($selectedBooking['event_name']) ?></h2>

        <p>
          <strong>Booking:</strong>
          #<?= (int) $selectedBooking['booking_id'] ?>
        </p>

        <p>
          <strong>Start:</strong>
          <?= e(ea_date($selectedBooking['start_datetime'])) ?>
        </p>

        <p>
          <strong>End:</strong>
          <?= e(ea_date($selectedBooking['end_datetime'])) ?>
        </p>

        <p>
          <strong>Venue:</strong>
          <?= e($selectedBooking['venue']) ?>
        </p>

        <p>
          <strong>Booking Status:</strong>
          <?= e($selectedBooking['booking_status']) ?>
        </p>
      </section>

      <section class="assignment-panel">
        <h2>Assigned Event Staff</h2>

        <?php if (!$assignedStaff): ?>
          <p>No Event Staff have been assigned to this event.</p>
        <?php else: ?>
          <?php foreach ($assignedStaff as $staff): ?>
            <article class="assignment-entry">
              <h3>
                <?= e($staff['fname'] . ' ' . $staff['lname']) ?>
              </h3>

              <p>
                Account: <?= e($staff['account_status']) ?>
                · Role: <?= e($staff['role']) ?>
              </p>

              <p><?= nl2br(e($staff['instructions'])) ?></p>

              <form method="post">
                <input
                  type="hidden"
                  name="csrf"
                  value="<?= e($_SESSION['event_assignment_csrf']) ?>"
                >
                <input type="hidden" name="action" value="remove">
                <input
                  type="hidden"
                  name="booking_id"
                  value="<?= (int) $selectedId ?>"
                >
                <input
                  type="hidden"
                  name="staff_user_id"
                  value="<?= (int) $staff['staff_user_id'] ?>"
                >

                <button type="submit">Remove Assignment</button>
              </form>
            </article>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

      <?php if ($canAssign): ?>
        <section class="assignment-panel">
          <h2>Availability for This Event</h2>

          <p>
            Available means no overlapping assignment to another
            approved event. Only active Event Staff are listed.
          </p>

          <?php if (!$staffList): ?>
            <p>No active Event Staff accounts were found.</p>
          <?php endif; ?>

          <?php foreach ($staffList as $staff): ?>
            <?php
            $alreadyAssigned = in_array(
                (int) $staff['user_id'],
                $assignedIds,
                true
            );

            $conflict = ea_conflict(
                (int) $staff['user_id'],
                $selectedBooking
            );
            ?>

            <article class="assignment-entry">
              <h3>
                <?= e($staff['fname'] . ' ' . $staff['lname']) ?>
              </h3>

              <?php if ($conflict): ?>
                <p>
                  <strong>Unavailable:</strong>
                  Assigned to overlapping booking
                  #<?= (int) $conflict['booking_id'] ?>
                  — <?= e($conflict['event_name']) ?>.
                </p>

              <?php elseif ($alreadyAssigned): ?>
                <p><strong>Already assigned to this event.</strong></p>

              <?php else: ?>
                <p><strong>Available for this event.</strong></p>

                <form method="post" class="assignment-form">
                  <input
                    type="hidden"
                    name="csrf"
                    value="<?= e($_SESSION['event_assignment_csrf']) ?>"
                  >
                  <input type="hidden" name="action" value="assign">
                  <input
                    type="hidden"
                    name="booking_id"
                    value="<?= (int) $selectedId ?>"
                  >
                  <input
                    type="hidden"
                    name="staff_user_id"
                    value="<?= (int) $staff['user_id'] ?>"
                  >

                  <label for="job-<?= (int) $staff['user_id'] ?>">
                    Job Instructions
                  </label>

                  <textarea
                    id="job-<?= (int) $staff['user_id'] ?>"
                    name="instructions"
                    rows="3"
                    maxlength="2000"
                    placeholder="Example: Set up the lighting and assist during the event."
                    required
                  ></textarea>

                  <button type="submit">Assign to Event</button>
                </form>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </section>
      <?php else: ?>
        <p>
          New assignments are unavailable because this event
          is not Approved or its scheduled time has ended.
        </p>
      <?php endif; ?>

    <?php endif; ?>

  <?php else: ?>

    <?php if (!$myJobs): ?>
      <section class="assignment-panel">
        <p>You do not have any job assignments yet.</p>
      </section>
    <?php endif; ?>

    <?php foreach ($myJobs as $job): ?>
      <article class="assignment-panel">
        <h2><?= e($job['event_name']) ?></h2>

        <p>
          <strong>Booking:</strong>
          #<?= (int) $job['booking_id'] ?>
        </p>

        <p>
          <strong>Start:</strong>
          <?= e(ea_date($job['start_datetime'])) ?>
        </p>

        <p>
          <strong>End:</strong>
          <?= e(ea_date($job['end_datetime'])) ?>
        </p>

        <p>
          <strong>Venue:</strong>
          <?= e($job['venue']) ?>
        </p>

        <p>
          <strong>Assignment:</strong>
          <?= e($job['assignment_status']) ?>
        </p>

        <p>
          <strong>Booking Status:</strong>
          <?= e($job['booking_status']) ?>
        </p>

        <?php if (
            $job['assignment_status'] === 'Assigned' &&
            $job['booking_status'] === 'Approved'
        ): ?>
          <h3>Job Instructions</h3>
          <p><?= nl2br(e($job['instructions'])) ?></p>
        <?php else: ?>
          <p>
            This is not an active approved assignment.
            Contact the Secretary if you need clarification.
          </p>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>

  <?php endif; ?>
</section>