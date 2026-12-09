<?php
require __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$role = $_SESSION['role'] ?? '';
$userId = (int) ($_SESSION['user_id'] ?? 0);

if ($userId < 1) {
    header('Location: /scenium/login.php');
    exit;
}

$allowedRoles = [
    'Corporate Secretary',
    'Event Staff'
];

if (!in_array($role, $allowedRoles, true)) {
    http_response_code(403);
    echo '<h2>Access denied</h2>';
    echo '<p>You cannot access Event Staff attendance.</p>';
    exit;
}

$isSecretary = $role === 'Corporate Secretary';

$dashboardLink = $isSecretary
    ? '/scenium/secretary/dashboard.php'
    : '/scenium/event-staff/dashboard.php';

$timezone = new DateTimeZone('Asia/Manila');

function attendance_query($db, $sql, $values = []) {
    $statement = $db->prepare($sql);
    $statement->execute($values);
    return $statement;
}

function attendance_post($name) {
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

function attendance_date($value) {
    if (!$value) {
        return 'Not recorded';
    }

    try {
        $date = new DateTimeImmutable(
            $value,
            new DateTimeZone('Asia/Manila')
        );

        return $date->format('F j, Y — g:i A');
    } catch (Throwable $error) {
        return 'Invalid date';
    }
}

function attendance_event_finished($start, $end, $timezone) {
    if (!$start || !$end) {
        return false;
    }

    try {
        $startDate = new DateTimeImmutable($start, $timezone);
        $endDate = new DateTimeImmutable($end, $timezone);
        $now = new DateTimeImmutable('now', $timezone);

        return $endDate > $startDate && $endDate <= $now;
    } catch (Throwable $error) {
        return false;
    }
}

if (empty($_SESSION['attendance_csrf'])) {
    $_SESSION['attendance_csrf'] = bin2hex(random_bytes(32));
}

$message = $_SESSION['attendance_flash'] ?? '';
unset($_SESSION['attendance_flash']);

$isError = false;

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && attendance_post('action') !== 'report_attendance'
) {
    $transactionStarted = false;

    try {
        if (!$isSecretary) {
            throw new InvalidArgumentException(
                'Only the Corporate Secretary can record attendance.'
            );
        }

        $csrf = attendance_post('csrf');

        if (!hash_equals($_SESSION['attendance_csrf'], $csrf)) {
            throw new InvalidArgumentException(
                'Please refresh the page and try again.'
            );
        }

        $assignmentId = filter_var(
            attendance_post('assignment_id'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $status = attendance_post('attendance_status');
        $remarks = attendance_post('remarks');

        if ($assignmentId === false) {
            throw new InvalidArgumentException(
                'Select a valid assignment.'
            );
        }

        if (!in_array($status, ['Present', 'Absent'], true)) {
            throw new InvalidArgumentException(
                'Select Present or Absent.'
            );
        }

        if ($remarks === '' || strlen($remarks) > 1000) {
            throw new InvalidArgumentException(
                'Enter a short verification note, up to 1,000 bytes.'
            );
        }

        $db->begin_transaction();
        $transactionStarted = true;

        $assignment = attendance_query(
            $db,
            "SELECT
                a.assignment_id,
                a.staff_user_id,
                a.assignment_status,
                b.event_name,
                b.start_datetime,
                b.end_datetime,
                b.booking_status
             FROM event_staff_assignment a
             INNER JOIN booking b
                ON b.booking_id = a.booking_id
             WHERE a.assignment_id = ?
             FOR UPDATE",
            [$assignmentId]
        )->get_result()->fetch_assoc();

        if (!$assignment) {
            throw new InvalidArgumentException(
                'This assignment could not be found.'
            );
        }

        if ($assignment['assignment_status'] !== 'Assigned') {
            throw new InvalidArgumentException(
                'Attendance cannot be recorded for a removed assignment.'
            );
        }

        if (!in_array(
            $assignment['booking_status'],
            ['Approved', 'Completed'],
            true
        )) {
            throw new InvalidArgumentException(
                'Attendance is only available for approved or completed events.'
            );
        }

        if (!attendance_event_finished(
            $assignment['start_datetime'],
            $assignment['end_datetime'],
            $timezone
        )) {
            throw new InvalidArgumentException(
                'Record attendance after the scheduled event has ended.'
            );
        }

        // Save the verification time explicitly in Philippine time.
        $verifiedAt = (new DateTimeImmutable('now', $timezone))
            ->format('Y-m-d H:i:s');

        attendance_query(
            $db,
            "INSERT INTO event_staff_attendance_log
                (
                    assignment_id,
                    attendance_status,
                    remarks,
                    verified_by,
                    verified_at
                )
             VALUES (?, ?, ?, ?, ?)",
            [
                $assignmentId,
                $status,
                $remarks,
                $userId,
                $verifiedAt
            ]
        );

        notify(
            $db,
            (int) $assignment['staff_user_id'],
            'Attendance recorded for '
                . $assignment['event_name']
                . ': '
                . $status
                . '.'
        );

        $db->commit();
        $transactionStarted = false;

        $_SESSION['attendance_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['attendance_flash'] = 'Attendance saved successfully.';

        header('Location: /scenium/event-attendance.php', true, 303);
        exit;
    } catch (Throwable $error) {
        if ($transactionStarted) {
            $db->rollback();
        }

        $isError = true;

        if ($error instanceof InvalidArgumentException) {
            $message = $error->getMessage();
        } else {
            error_log(
                'Scenium attendance: ' . $error->getMessage()
            );

            $message = 'Unable to save attendance. Please try again.';
        }
    }
}

// Event Staff can only retrieve their own assignments.
$where = $isSecretary
    ? ''
    : 'WHERE a.staff_user_id = ?';

$values = $isSecretary ? [] : [$userId];

$assignments = attendance_query(
    $db,
    "SELECT
        a.assignment_id,
        a.assignment_status,
        b.event_name,
        b.start_datetime,
        b.end_datetime,
        b.venue,
        b.booking_status,
        u.fname,
        u.lname,
        latest.attendance_status,
        latest.remarks,
        latest.verified_at,
        verifier.fname AS verifier_first,
        verifier.lname AS verifier_last
     FROM event_staff_assignment a
     INNER JOIN booking b
        ON b.booking_id = a.booking_id
     INNER JOIN `user` u
        ON u.user_id = a.staff_user_id
     LEFT JOIN event_staff_attendance_log latest
        ON latest.attendance_id = (
            SELECT MAX(history.attendance_id)
            FROM event_staff_attendance_log history
            WHERE history.assignment_id = a.assignment_id
        )
     LEFT JOIN `user` verifier
        ON verifier.user_id = latest.verified_by
     $where
     ORDER BY b.start_datetime DESC, u.fname, u.lname",
    $values
)->get_result()->fetch_all(MYSQLI_ASSOC);
?>

<section class="attendance-page">
    <header class="attendance-heading">
        <span class="owner-label">SCENIUM EVENT OPERATIONS</span>

        <h1>
            <?= $isSecretary
                ? 'Event Staff Attendance'
                : 'My Event Attendance' ?>
        </h1>

        <p>
            <?= $isSecretary
                ? 'Confirm attendance after checking with the event supervisor.'
                : 'View attendance verified by the Corporate Secretary.' ?>
        </p>

        <a
            class="attendance-back"
            href="<?= e($dashboardLink) ?>"
        >← Back to dashboard</a>
    </header>

    <?php if ($message !== ''): ?>
        <div
            class="attendance-message <?= $isError ? 'is-error' : '' ?>"
            role="status"
        >
            <?= e($message) ?>
        </div>
    <?php endif; ?>

   <p class="attendance-reminder">
    Times use Philippine time. Event Staff can report arrival starting
    two hours before the event, until its scheduled end.
    If you cannot attend, inform the Secretary before the event ends.
    Staff reports await verification; the Secretary records final
    attendance after the event.
</p>

    <?php if (!$assignments): ?>
        <div class="attendance-card">
            <p>No event assignments were found.</p>
        </div>
    <?php endif; ?>

    <?php foreach ($assignments as $assignment): ?>
        <?php
        $staffReport = attendance_query(
    $db,
    "SELECT report_status, reason, reported_at
     FROM event_staff_attendance_report
     WHERE assignment_id = ?",
    [(int) $assignment['assignment_id']]
)->get_result()->fetch_assoc();

$canSubmitReport = false;
$arrivalOpen = false;
$arrivalOpensText = '';

if (
    !$isSecretary
    && !$staffReport
    && $assignment['attendance_status'] === null
    && $assignment['assignment_status'] === 'Assigned'
    && $assignment['booking_status'] === 'Approved'
    && $assignment['start_datetime']
    && $assignment['end_datetime']
) {
    try {
        $reportStart = new DateTimeImmutable(
            $assignment['start_datetime'],
            $timezone
        );

        $reportEnd = new DateTimeImmutable(
            $assignment['end_datetime'],
            $timezone
        );

        $reportNow = new DateTimeImmutable('now', $timezone);

        if ($reportEnd > $reportStart && $reportNow < $reportEnd) {
            $canSubmitReport = true;

            $arrivalStarts = $reportStart->modify('-2 hours');

            $arrivalOpen = $reportNow >= $arrivalStarts;

            $arrivalOpensText = $arrivalStarts->format(
                'F j, Y — g:i A'
            );
        }
    } catch (Throwable $error) {
        $canSubmitReport = false;
    }
}
        $attendanceStatus =
            $assignment['attendance_status'] ?? 'Not yet verified';

        $badgeClass = 'is-pending';

        if ($attendanceStatus === 'Present') {
            $badgeClass = 'is-present';
        } elseif ($attendanceStatus === 'Absent') {
            $badgeClass = 'is-absent';
        }

        $canRecord =
            $assignment['assignment_status'] === 'Assigned'
            && in_array(
                $assignment['booking_status'],
                ['Approved', 'Completed'],
                true
            )
            && attendance_event_finished(
                $assignment['start_datetime'],
                $assignment['end_datetime'],
                $timezone
            );

        $history = attendance_query(
            $db,
            "SELECT
                h.attendance_status,
                h.remarks,
                h.verified_at,
                u.fname,
                u.lname
             FROM event_staff_attendance_log h
             INNER JOIN `user` u
                ON u.user_id = h.verified_by
             WHERE h.assignment_id = ?
             ORDER BY h.attendance_id DESC",
            [(int) $assignment['assignment_id']]
        )->get_result()->fetch_all(MYSQLI_ASSOC);
        ?>

        <article class="attendance-card">
            <div class="attendance-card-heading">
                <h2><?= e($assignment['event_name']) ?></h2>

                <span class="attendance-badge <?= e($badgeClass) ?>">
                    <?= e($attendanceStatus) ?>
                </span>
            </div>

            <?php if ($isSecretary): ?>
                <p>
                    <strong>Event Staff:</strong>
                    <?= e(
                        $assignment['fname']
                        . ' '
                        . $assignment['lname']
                    ) ?>
                </p>
            <?php endif; ?>

            <p>
                <strong>Start:</strong>
                <?= e(attendance_date($assignment['start_datetime'])) ?>
            </p>

            <p>
                <strong>End:</strong>
                <?= e(attendance_date($assignment['end_datetime'])) ?>
            </p>

            <p>
                <strong>Venue:</strong>
                <?= e($assignment['venue']) ?>
            </p>

            <p>
                <strong>Booking:</strong>
                <?= e($assignment['booking_status']) ?>

                <span aria-hidden="true"> · </span>

                <strong>Assignment:</strong>
                <?= e($assignment['assignment_status']) ?>
            </p>

<?php if ($staffReport): ?>
    <div class="attendance-verification">
        <h3>Staff Attendance Report</h3>

        <p>
            <strong>Reported:</strong>

            <?= e(
                $staffReport['report_status'] === 'Arrived'
                    ? 'I Have Arrived'
                    : 'I Cannot Attend'
            ) ?>
        </p>

        <p>
            <strong>Submitted on:</strong>
            <?= e(attendance_date($staffReport['reported_at'])) ?>
        </p>

        <?php if ($staffReport['reason'] !== ''): ?>
            <p>
                <strong>Explanation:</strong>
                <?= nl2br(e($staffReport['reason'])) ?>
            </p>
        <?php endif; ?>

        <p>
            <strong>Verification:</strong>

            <?= $assignment['attendance_status'] === null
                ? 'Awaiting Secretary verification'
                : 'Verified — see the final attendance below.' ?>
        </p>

        <?php if (!$isSecretary): ?>
            <small>
                Contact the Secretary if your report needs a correction.
            </small>
        <?php endif; ?>
    </div>

<?php elseif ($isSecretary): ?>
    <p class="attendance-note">
        This staff member has not submitted an attendance report.
        You can still verify attendance after checking with
        the event supervisor.
    </p>
<?php endif; ?>

<?php if ($canSubmitReport): ?>
    <div class="attendance-verification">
        <h3>Report Your Attendance</h3>

        <p>
            Send your report to the Secretary.
            Your final attendance will be recorded after verification.
        </p>

        <?php if ($arrivalOpen): ?>
            <form method="post" class="attendance-form">
                <input
                    type="hidden"
                    name="action"
                    value="report_attendance"
                >

                <input
                    type="hidden"
                    name="csrf"
                    value="<?= e($_SESSION['attendance_csrf']) ?>"
                >

                <input
                    type="hidden"
                    name="assignment_id"
                    value="<?= (int) $assignment['assignment_id'] ?>"
                >

                <input
                    type="hidden"
                    name="report_status"
                    value="Arrived"
                >

                <button type="submit">I Have Arrived</button>

                <small>
                    Click only when you have arrived at the event venue.
                    The system records when you submit this report.
                </small>
            </form>
        <?php else: ?>
            <p class="attendance-note">
                “I Have Arrived” becomes available on
                <?= e($arrivalOpensText) ?>, Philippine time.
                Refresh this page when reporting opens.
            </p>
        <?php endif; ?>

        <details class="attendance-history">
            <summary>I cannot attend this event</summary>

            <form method="post" class="attendance-form">
                <input
                    type="hidden"
                    name="action"
                    value="report_attendance"
                >

                <input
                    type="hidden"
                    name="csrf"
                    value="<?= e($_SESSION['attendance_csrf']) ?>"
                >

                <input
                    type="hidden"
                    name="assignment_id"
                    value="<?= (int) $assignment['assignment_id'] ?>"
                >

                <input
                    type="hidden"
                    name="report_status"
                    value="Cannot Attend"
                >

                <div>
                    <label
                        for="absence-reason-<?= (int) $assignment['assignment_id'] ?>"
                    >Reason you cannot attend</label>

                    <textarea
                        id="absence-reason-<?= (int) $assignment['assignment_id'] ?>"
                        name="reason"
                        rows="3"
                        maxlength="1000"
                        placeholder="Explain why you cannot attend."
                        required
                    ></textarea>
                </div>

                <button type="submit">Send Cannot Attend Report</button>

                <small>
                    This informs the Secretary. It does not remove
                    your assignment or automatically mark you Absent.
                </small>
            </form>
        </details>
    </div>
<?php endif; ?>


            <?php if ($assignment['attendance_status'] !== null): ?>
                <div class="attendance-verification">
                    <p>
                        <strong>Verified by:</strong>
                        <?= e(
                            $assignment['verifier_first']
                            . ' '
                            . $assignment['verifier_last']
                        ) ?>
                    </p>

                    <p>
                        <strong>Verified on:</strong>
                        <?= e(attendance_date(
                            $assignment['verified_at']
                        )) ?>
                    </p>

                    <p>
                        <strong>Remarks:</strong>
                        <?= nl2br(e($assignment['remarks'])) ?>
                    </p>
                </div>
            <?php endif; ?>

            <?php if ($isSecretary && $canRecord): ?>
                <form method="post" class="attendance-form">
                    <input
                        type="hidden"
                        name="csrf"
                        value="<?= e($_SESSION['attendance_csrf']) ?>"
                    >

                    <input
                        type="hidden"
                        name="assignment_id"
                        value="<?= (int) $assignment['assignment_id'] ?>"
                    >

                    <div>
                        <label
                            for="attendance-status-<?= (int) $assignment['assignment_id'] ?>"
                        >Attendance</label>

                        <select
                            id="attendance-status-<?= (int) $assignment['assignment_id'] ?>"
                            name="attendance_status"
                            required
                        >
                            <option value="">Select attendance</option>
                            <option value="Present">Present</option>
                            <option value="Absent">Absent</option>
                        </select>
                    </div>

                    <div>
                        <label
                            for="attendance-remarks-<?= (int) $assignment['assignment_id'] ?>"
                        >Verification note</label>

                        <textarea
                            id="attendance-remarks-<?= (int) $assignment['assignment_id'] ?>"
                            name="remarks"
                            rows="3"
                            maxlength="1000"
                            placeholder="State who confirmed attendance, or explain the correction."
                            required
                        ></textarea>
                    </div>

                    <button type="submit">
                        <?= $assignment['attendance_status'] === null
                            ? 'Save Attendance'
                            : 'Save Attendance Correction' ?>
                    </button>

                    <small>
                        Previous confirmations remain in the history.
                    </small>
                </form>

            <?php elseif ($isSecretary): ?>
                <p class="attendance-note">
                    Recording requires an active assignment and an
                    approved or completed booking whose scheduled
                    end time has passed.
                </p>
            <?php endif; ?>

            <?php if ($history): ?>
                <details class="attendance-history">
                    <summary>View verification history</summary>

                    <?php foreach ($history as $entry): ?>
                        <div class="attendance-history-entry">
                            <p>
                                <strong>
                                    <?= e($entry['attendance_status']) ?>
                                </strong>

                                — <?= e(attendance_date(
                                    $entry['verified_at']
                                )) ?>
                            </p>

                            <p>
                                Recorded by
                                <?= e(
                                    $entry['fname']
                                    . ' '
                                    . $entry['lname']
                                ) ?>
                            </p>

                            <p>
                                <?= nl2br(e($entry['remarks'])) ?>
                            </p>
                        </div>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</section>

<script src="/scenium/script.js" defer></script>