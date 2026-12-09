<?php
require __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
date_default_timezone_set('Asia/Manila');
header('Cache-Control: no-store');

$settings = require __DIR__ . '/payment-settings.php';

function pay_query($sql, $values = [])
{
    global $db;
    $statement = $db->prepare($sql);
    $statement->execute($values);
    return $statement;
}

function pay_value($name)
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

/* Work in centavos to avoid floating-point balance calculations. */
function pay_cents($value)
{
    if (
        !is_string($value) ||
        !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $value)
    ) {
        throw new InvalidArgumentException(
            'Enter a valid amount with up to two decimal places.'
        );
    }

    $parts = explode('.', $value, 2);

    return ((int)$parts[0] * 100)
        + (int)str_pad($parts[1] ?? '', 2, '0');
}

function pay_decimal($cents)
{
    return intdiv($cents, 100) . '.'
        . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
}

function pay_money($cents)
{
    return 'PHP ' . number_format($cents / 100, 2);
}

function pay_summary($bookingId)
{
    return pay_query(
        "SELECT
             COALESCE(SUM(
                 CASE WHEN payment_status = 'Verified'
                 THEN amount ELSE 0 END
             ), 0) AS verified_total,
             COALESCE(SUM(
                 CASE WHEN payment_status = 'Pending Verification'
                 THEN 1 ELSE 0 END
             ), 0) AS pending_count,
             COALESCE(SUM(
                 CASE WHEN payment_status = 'Verified'
                      AND payment_kind = 'Downpayment'
                 THEN 1 ELSE 0 END
             ), 0) AS downpayment_count
         FROM booking_payment
         WHERE booking_id = ?",
        [$bookingId]
    )->get_result()->fetch_assoc();
}

$userId = (int)($_SESSION['user_id'] ?? 0);

$account = pay_query(
    "SELECT role, account_status
     FROM `user`
     WHERE user_id = ?",
    [$userId]
)->get_result()->fetch_assoc();

$dashboards = [
    'Customer' => '/scenium/customer/dashboard.php',
    'Corporate Secretary' => '/scenium/secretary/dashboard.php'
];

if (
    !$account ||
    $account['account_status'] !== 'Active' ||
    !isset($dashboards[$account['role']])
) {
    http_response_code(403);
    exit('You do not have access to payments.');
}

$role = $account['role'];

if (empty($_SESSION['payment_csrf'])) {
    $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
}

$message = $_SESSION['payment_message'] ?? '';
unset($_SESSION['payment_message']);

$error = '';
$bookingId = filter_var(
    $_GET['booking'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
) ?: 0;

$gcashReady =
    $settings['enabled'] === true &&
    trim($settings['account_name']) !== '' &&
    trim($settings['account_number']) !== '' &&
    is_file($settings['qr_file']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $inTransaction = false;

    try {
        if (!hash_equals(
            $_SESSION['payment_csrf'],
            pay_value('csrf')
        )) {
            throw new InvalidArgumentException(
                'Refresh the page and try again.'
            );
        }

        $bookingId = filter_var(
            pay_value('booking_id'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if (!$bookingId) {
            throw new InvalidArgumentException('Invalid booking.');
        }

        $action = pay_value('action');

        $db->begin_transaction();
        $inTransaction = true;

        /*
         * Serialize payment actions for this booking.
         * This prevents simultaneous submissions/verification
         * from applying the same balance twice.
         */
        $booking = pay_query(
            "SELECT * FROM booking
             WHERE booking_id = ?
             FOR UPDATE",
            [$bookingId]
        )->get_result()->fetch_assoc();

        if (
            !$booking ||
            ($role === 'Customer'
             && (int)$booking['customer_id'] !== $userId)
        ) {
            throw new InvalidArgumentException('Booking not found.');
        }

        $quote = pay_query(
            "SELECT * FROM booking_payment_quote
             WHERE booking_id = ?",
            [$bookingId]
        )->get_result()->fetch_assoc();

        $now = new DateTimeImmutable();
        $nowText = $now->format('Y-m-d H:i:s');

        $canReceivePayment = in_array(
            $booking['booking_status'],
            ['Approved', 'Completed'],
            true
        );

        if ($action === 'quote') {
            if ($role !== 'Corporate Secretary') {
    throw new InvalidArgumentException(
        'Only the Corporate Secretary can confirm the quotation.'
    );
}

            if (!$canReceivePayment) {
                throw new InvalidArgumentException(
                    'Approve the booking before confirming its payment total.'
                );
            }

            if ($quote) {
                throw new InvalidArgumentException(
                    'This booking already has a confirmed quotation.'
                );
            }

            $total = pay_cents(pay_value('total_amount'));
            $description = pay_value('description');

            if ($total < 100 || $total > 9999999999) {
                throw new InvalidArgumentException(
                    'Enter a total from PHP 1.00 to PHP 99,999,999.99.'
                );
            }

            if ($description === '' || strlen($description) > 2000) {
                throw new InvalidArgumentException(
                    'Enter the agreed equipment, rental days, '
                    . 'and price breakdown within 2,000 characters.'
                );
            }

            pay_query(
                "INSERT INTO booking_payment_quote
                 (
                     booking_id, total_amount, description,
                     confirmed_by, confirmed_at
                 )
                 VALUES (?, ?, ?, ?, ?)",
                [
                    $bookingId,
                    pay_decimal($total),
                    $description,
                    $userId,
                    $nowText
                ]
            );

            notify(
                $db,
                (int)$booking['customer_id'],
                "Booking #$bookingId quotation confirmed: "
                . pay_money($total)
                . ". Open Payments to review the quotation."
            );

            $message = 'Quotation confirmed.';
        } elseif ($action === 'submit') {
            if ($role !== 'Customer') {
                throw new InvalidArgumentException(
                    'Only the booking customer can submit payment.'
                );
            }

            if (!$gcashReady) {
                throw new InvalidArgumentException(
                    'GCash receiving details are not ready.'
                );
            }

            if (!$quote || !$canReceivePayment) {
                throw new InvalidArgumentException(
                    'An approved booking and confirmed quotation are required.'
                );
            }

            if (pay_value('method') !== 'GCash') {
                throw new InvalidArgumentException(
                    'Only GCash is supported at this time.'
                );
            }

            $summary = pay_summary($bookingId);
            $total = pay_cents((string)$quote['total_amount']);
            $paid = pay_cents((string)$summary['verified_total']);
            $balance = $total - $paid;

            if ((int)$summary['pending_count'] > 0) {
                throw new InvalidArgumentException(
                    'Wait for your pending payment to be reviewed.'
                );
            }

            if ($balance <= 0) {
                throw new InvalidArgumentException(
                    'This booking is already fully paid.'
                );
            }

            $amount = pay_cents(pay_value('amount'));
            $eventEnded =
                $now >= new DateTimeImmutable($booking['end_datetime']);

            if ($eventEnded) {
                $kind = 'Balance';

                if ($amount !== $balance) {
                    throw new InvalidArgumentException(
                        'The balance payment must be exactly '
                        . pay_money($balance) . '.'
                    );
                }
            } else {
                $kind = 'Downpayment';

                if ((int)$summary['downpayment_count'] > 0) {
                    throw new InvalidArgumentException(
                        'Your downpayment is already verified. '
                        . 'The remaining balance is payable after the event.'
                    );
                }

                $minimum = intdiv($total * 20 + 99, 100);
                $maximum = intdiv($total * 50, 100);

                if ($amount < $minimum || $amount > $maximum) {
                    throw new InvalidArgumentException(
                        'The downpayment must be between '
                        . pay_money($minimum) . ' and '
                        . pay_money($maximum) . '.'
                    );
                }
            }

            $reference = strtoupper(pay_value('reference_number'));

            if (
                !preg_match('/^[A-Z0-9-]{6,100}$/D', $reference)
            ) {
                throw new InvalidArgumentException(
                    'Enter the transaction reference using letters, '
                    . 'numbers, or hyphens, without spaces.'
                );
            }

            $dateText = pay_value('paid_at');

            $paidAt = DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $dateText
            );

            if (
                !$paidAt ||
                $paidAt->format('Y-m-d\TH:i') !== $dateText ||
                $paidAt > $now ||
                $paidAt < new DateTimeImmutable($quote['confirmed_at'])
            ) {
                throw new InvalidArgumentException(
                    'Enter a payment time after quotation confirmation '
                    . 'and not in the future. Times use Philippine time.'
                );
            }

            $upload = $_FILES['receipt'] ?? null;

            if (
                !is_array($upload) ||
                ($upload['error'] ?? null) !== UPLOAD_ERR_OK ||
                !is_string($upload['tmp_name'] ?? null) ||
                !is_uploaded_file($upload['tmp_name'])
            ) {
                throw new InvalidArgumentException(
                    'Upload a JPG or PNG receipt image.'
                );
            }

            $receiptSize = filesize($upload['tmp_name']);

            if (!$receiptSize || $receiptSize > 2 * 1024 * 1024) {
                throw new InvalidArgumentException(
                    'The receipt must be no larger than 2 MB.'
                );
            }

            $mime = (new finfo(FILEINFO_MIME_TYPE))
                ->file($upload['tmp_name']);

            $dimensions = @getimagesize($upload['tmp_name']);

            if (
                !in_array($mime, ['image/jpeg', 'image/png'], true) ||
                !$dimensions ||
                $dimensions[0] * $dimensions[1] > 20000000
            ) {
                throw new InvalidArgumentException(
                    'Use a valid JPG or PNG receipt image '
                    . 'with no more than 20 million pixels.'
                );
            }

            $receipt = file_get_contents($upload['tmp_name']);

            if ($receipt === false) {
                throw new RuntimeException('Receipt could not be read.');
            }

            pay_query(
                "INSERT INTO booking_payment
                 (
                     booking_id, submitted_by, payment_kind,
                     payment_method, amount, reference_number,
                     active_reference, paid_at, receipt_mime,
                     receipt_data, submitted_at
                 )
                 VALUES (?, ?, ?, 'GCash', ?, ?, ?, ?, ?, ?, ?)",
                [
                    $bookingId,
                    $userId,
                    $kind,
                    pay_decimal($amount),
                    $reference,
                    $reference,
                    $paidAt->format('Y-m-d H:i:s'),
                    $mime,
                    $receipt,
                    $nowText
                ]
            );

            notify_role(
                $db,
                'Corporate Secretary',
                "GCash payment submitted for booking #$bookingId. "
                . "Open Payments to review it."
            );

            $message = 'Payment submitted for verification. '
                . 'Your balance changes only after verification.';
        } elseif ($action === 'review') {
            if ($role !== 'Corporate Secretary') {
                throw new InvalidArgumentException(
                    'Only the Corporate Secretary can verify payments.'
                );
            }

            $paymentId = filter_var(
                pay_value('payment_id'),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            $decision = pay_value('decision');
            $note = pay_value('review_note');

            if (
                !in_array($decision, ['Verified', 'Rejected'], true) ||
                $note === '' ||
                strlen($note) > 1000
            ) {
                throw new InvalidArgumentException(
                    'Choose a decision and enter a review note '
                    . 'of up to 1,000 characters.'
                );
            }

            $payment = pay_query(
                "SELECT payment_id, amount, payment_status
                 FROM booking_payment
                 WHERE payment_id = ? AND booking_id = ?
                 FOR UPDATE",
                [$paymentId ?: 0, $bookingId]
            )->get_result()->fetch_assoc();

            if (
                !$payment ||
                $payment['payment_status'] !== 'Pending Verification'
            ) {
                throw new InvalidArgumentException(
                    'This payment has already been reviewed or was not found.'
                );
            }

            if ($decision === 'Verified') {
                if (pay_value('checked_transaction') !== '1') {
                    throw new InvalidArgumentException(
                        'Confirm that you checked the receiving '
                        . 'account’s actual transaction history.'
                    );
                }

                if (!$quote || !$canReceivePayment) {
                    throw new InvalidArgumentException(
                        'This booking cannot receive verified payments. '
                        . 'If cancelled, resolve any transferred funds '
                        . 'with the customer separately.'
                    );
                }

                $summary = pay_summary($bookingId);
                $remaining =
                    pay_cents((string)$quote['total_amount'])
                    - pay_cents((string)$summary['verified_total']);

                if (pay_cents((string)$payment['amount']) > $remaining) {
                    throw new InvalidArgumentException(
                        'This payment exceeds the remaining balance.'
                    );
                }
            }

            pay_query(
                "UPDATE booking_payment
                 SET payment_status = ?,
                     reviewed_by = ?,
                     reviewed_at = ?,
                     review_note = ?,
                     active_reference =
                         CASE WHEN ? = 'Rejected'
                         THEN NULL ELSE active_reference END
                 WHERE payment_id = ?",
                [
                    $decision, $userId, $nowText,
                    $note, $decision, $paymentId
                ]
            );

            notify(
                $db,
                (int)$booking['customer_id'],
                "Payment #$paymentId for booking #$bookingId "
                . strtolower($decision) . ". " . $note
            );

            $message = 'Payment ' . strtolower($decision) . '.';
        } else {
            throw new InvalidArgumentException('Invalid payment action.');
        }

        $db->commit();
        $inTransaction = false;

        $_SESSION['payment_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['payment_message'] = $message;

        header('Location: /scenium/payments.php?booking=' . $bookingId);
        exit;
    } catch (Throwable $exception) {
        if ($inTransaction) {
            $db->rollback();
        }

        if ($exception instanceof InvalidArgumentException) {
            $error = $exception->getMessage();
        } elseif (
            $exception instanceof mysqli_sql_exception &&
            $exception->getCode() === 1062
        ) {
            $error = 'That reference number is already pending or verified, '
                . 'or the quotation was just confirmed. Refresh the page.';
        } else {
            error_log('Scenium payment: ' . $exception->getMessage());
            $error = 'Unable to save. Check the receipt size and try again.';
        }
    }
}

/* Only list bookings this account is allowed to see. */
$bookings = pay_query(
    "SELECT booking_id, event_name, booking_status
     FROM booking "
    . ($role === 'Customer' ? "WHERE customer_id = ? " : "")
    . "ORDER BY booking_id DESC",
    $role === 'Customer' ? [$userId] : []
)->get_result()->fetch_all(MYSQLI_ASSOC);

$booking = null;

if ($bookingId) {
    $booking = pay_query(
        "SELECT * FROM booking WHERE booking_id = ?",
        [$bookingId]
    )->get_result()->fetch_assoc();

    if (
        !$booking ||
        ($role === 'Customer'
         && (int)$booking['customer_id'] !== $userId)
    ) {
        http_response_code(404);
        exit('Booking not found.');
    }
}
?>

<section class="booking-page">
  <header class="booking-title">
    <span class="owner-label">SCENIUM PAYMENTS</span>
    <h1>Booking Payments</h1>
    <p>Review quotations, submit GCash payments, and track verification.</p>
  </header>

  <p>
    <a class="back-dashboard" href="<?= e($dashboards[$role]) ?>">
      ← Back to Dashboard
    </a>
  </p>

  <?php if ($message !== ''): ?>
    <div class="booking-message" role="status"><?= e($message) ?></div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div class="booking-message" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="get" class="booking-form">
    <div class="booking-field">
      <label for="payment-booking">Booking</label>
      <select id="payment-booking" name="booking" required>
        <option value="">Select a booking</option>
        <?php foreach ($bookings as $row): ?>
          <option
            value="<?= (int)$row['booking_id'] ?>"
            <?= $bookingId === (int)$row['booking_id'] ? 'selected' : '' ?>
          >
            #<?= (int)$row['booking_id'] ?>
            — <?= e($row['event_name']) ?>
            (<?= e($row['booking_status']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <button type="submit">Open Payments</button>
  </form>

  <?php if ($booking): ?>
    <?php
    $quote = pay_query(
        "SELECT * FROM booking_payment_quote WHERE booking_id = ?",
        [$bookingId]
    )->get_result()->fetch_assoc();

    $summary = pay_summary($bookingId);
    $paid = pay_cents((string)$summary['verified_total']);
    $total = $quote ? pay_cents((string)$quote['total_amount']) : 0;
    $balance = max(0, $total - $paid);
    $eventEnded =
        new DateTimeImmutable() >=
        new DateTimeImmutable($booking['end_datetime']);

    $canReceivePayment = in_array(
        $booking['booking_status'],
        ['Approved', 'Completed'],
        true
    );
    ?>

    <h2>
      #<?= $bookingId ?> — <?= e($booking['event_name']) ?>
    </h2>
    <p>Booking status: <?= e($booking['booking_status']) ?></p>

    <?php if (!$quote): ?>
      <p><strong>Awaiting confirmed quotation.</strong></p>

      <<?php if ($role === 'Corporate Secretary' && $canReceivePayment): ?>
        <form method="post" class="booking-form">
          <input type="hidden" name="csrf"
                 value="<?= e($_SESSION['payment_csrf']) ?>">
          <input type="hidden" name="action" value="quote">
          <input type="hidden" name="booking_id" value="<?= $bookingId ?>">

          <fieldset class="booking-section">
            <legend>Confirm Agreed Quotation</legend>
            <p>
              Enter the total agreed with the customer, including all rental
              days. This version locks the quotation after confirmation.
            </p>

            <div class="booking-field">
              <label for="quote-total">Agreed Total — PHP</label>
              <input id="quote-total" name="total_amount"
                     type="number" min="1" max="99999999.99"
                     step="0.01" required>
            </div>

            <div class="booking-field">
              <label for="quote-description">
                Equipment, Rental Days, and Price Breakdown
              </label>
              <textarea id="quote-description" name="description"
                        maxlength="2000" required></textarea>
            </div>

            <button type="submit">Confirm Quotation</button>
          </fieldset>
        </form>
      <?php endif; ?>

    <?php else: ?>
      <fieldset class="booking-section">
        <legend>Quotation and Balance</legend>

        <p><?= nl2br(e($quote['description'])) ?></p>
        <p>Confirmed total: <strong><?= pay_money($total) ?></strong></p>
        <p>Verified payments: <strong><?= pay_money($paid) ?></strong></p>
        <p>Remaining balance: <strong><?= pay_money($balance) ?></strong></p>

        <p>
          Status:
          <strong>
            <?= $balance === 0 ? 'Fully Paid'
                : ($paid > 0 ? 'Partially Paid' : 'Unpaid') ?>
          </strong>
        </p>

        <?php if ($eventEnded && $balance > 0): ?>
          <p><strong>Remaining balance is now due.</strong></p>
        <?php endif; ?>

        <?php if ((int)$summary['pending_count'] > 0): ?>
          <p>A payment is awaiting verification.</p>
        <?php endif; ?>

        <p>
          Before the event ends, submit one downpayment of 20%–50%.
          The remaining balance is payable after the event.
          Pending and rejected payments do not reduce your balance.
        </p>
      </fieldset>

      <?php
      $showPaymentForm =
          $role === 'Customer' &&
          $canReceivePayment &&
          $balance > 0 &&
          (int)$summary['pending_count'] === 0 &&
          ($eventEnded || (int)$summary['downpayment_count'] === 0);
      ?>

      <?php if ($showPaymentForm): ?>
        <?php if (!$gcashReady): ?>
          <p>GCash receiving details are not yet available.</p>
        <?php else: ?>
          <fieldset class="booking-section">
            <legend>Pay through GCash</legend>

            <p>Account name: <strong><?= e($settings['account_name']) ?></strong></p>
            <p>Receiving number: <strong><?= e($settings['account_number']) ?></strong></p>

            <img
              src="<?= e($settings['qr_url']) ?>"
              alt="Company GCash receiving QR"
              style="display:block;width:240px;max-width:100%;height:auto;background:white;padding:12px;border-radius:12px"
            >

            <p>
              <a href="<?= e($settings['qr_url']) ?>" download>
                Save GCash QR
              </a>
            </p>

            <p>
              Check the recipient name in GCash before paying.
              After payment, submit the transaction details below.
            </p>

            <?php if ($eventEnded): ?>
              <p>Pay the remaining balance: <strong><?= pay_money($balance) ?></strong></p>
            <?php else: ?>
              <p>
                Allowed downpayment:
                <strong>
                  <?= pay_money(intdiv($total * 20 + 99, 100)) ?>
                  –
                  <?= pay_money(intdiv($total * 50, 100)) ?>
                </strong>
              </p>
            <?php endif; ?>
          </fieldset>

          <form method="post" enctype="multipart/form-data" class="booking-form">
            <input type="hidden" name="csrf"
                   value="<?= e($_SESSION['payment_csrf']) ?>">
            <input type="hidden" name="action" value="submit">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">

            <fieldset class="booking-section">
              <legend>Submit Payment Details</legend>

              <div class="booking-field">
                <label for="payment-method">Payment Method</label>
                <select id="payment-method" name="method">
                  <option value="GCash">GCash</option>
                  <option disabled>Bank Transfer — Coming soon</option>
                  <option disabled>Cheque — Coming soon</option>
                </select>
              </div>

              <div class="booking-field">
                <label for="payment-amount">Amount Paid — PHP</label>
                <input id="payment-amount" name="amount"
                       type="number" min="0.01" step="0.01" required>
              </div>

              <div class="booking-field">
                <label for="payment-reference">GCash Reference Number</label>
                <input id="payment-reference" name="reference_number"
                       maxlength="100" required>
              </div>

              <div class="booking-field">
                <label for="payment-date">
                  Actual Payment Date and Time — Philippine Time
                </label>
                <input id="payment-date" name="paid_at"
                       type="datetime-local" required>
              </div>

              <div class="booking-field">
                <label for="payment-receipt">Receipt — JPG/PNG, maximum 2 MB</label>
                <input id="payment-receipt" name="receipt"
                       type="file" accept="image/jpeg,image/png" required>
              </div>

              <p>
                Receipt submission does not automatically confirm payment.
                The Secretary will verify the actual received transaction.
              </p>

              <button type="submit">Submit for Verification</button>
            </fieldset>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>

    <h2>Payment History</h2>

    <?php
    $payments = pay_query(
        "SELECT payment_id, payment_kind, amount, reference_number,
                paid_at, payment_status, submitted_at, review_note,
                reviewed_at
         FROM booking_payment
         WHERE booking_id = ?
         ORDER BY payment_id DESC",
        [$bookingId]
    )->get_result()->fetch_all(MYSQLI_ASSOC);

    $receiptId = filter_var(
        $_GET['receipt'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    ) ?: 0;
    ?>

    <?php if (!$payments): ?>
      <p>No payment submissions yet.</p>
    <?php endif; ?>

    <?php foreach ($payments as $payment): ?>
      <fieldset class="booking-section">
        <legend>Payment #<?= (int)$payment['payment_id'] ?></legend>

        <p>
          <?= e($payment['payment_kind']) ?>:
          <strong>
            <?= pay_money(pay_cents((string)$payment['amount'])) ?>
          </strong>
        </p>

        <p>Status: <strong><?= e($payment['payment_status']) ?></strong></p>
        <p>Reference: <?= e($payment['reference_number']) ?></p>
        <p>Paid at: <?= e($payment['paid_at']) ?> — Philippine time</p>

        <?php if ($payment['review_note'] !== null): ?>
          <p>Review note: <?= e($payment['review_note']) ?></p>
          <p>Reviewed at: <?= e($payment['reviewed_at']) ?></p>
        <?php endif; ?>

        <p>
          <a href="/scenium/payments.php?booking=<?= $bookingId ?>&amp;receipt=<?= (int)$payment['payment_id'] ?>">
            View receipt
          </a>
        </p>

        <?php if ($receiptId === (int)$payment['payment_id']): ?>
          <?php
          /*
           * Booking ownership/role was checked above.
           * Receipts are not published as public upload URLs.
           */
          $receiptRow = pay_query(
              "SELECT receipt_mime, receipt_data
               FROM booking_payment
               WHERE payment_id = ? AND booking_id = ?",
              [$receiptId, $bookingId]
          )->get_result()->fetch_assoc();
          ?>
          <?php if ($receiptRow): ?>
            <img
              alt="Submitted payment receipt"
              src="data:<?= e($receiptRow['receipt_mime']) ?>;base64,<?= base64_encode($receiptRow['receipt_data']) ?>"
              style="display:block;max-width:100%;width:420px;height:auto"
            >
          <?php endif; ?>
        <?php endif; ?>

        <?php if (
            $role === 'Corporate Secretary' &&
            $payment['payment_status'] === 'Pending Verification'
        ): ?>
          <form method="post" class="booking-form">
            <input type="hidden" name="csrf"
                   value="<?= e($_SESSION['payment_csrf']) ?>">
            <input type="hidden" name="action" value="review">
            <input type="hidden" name="booking_id" value="<?= $bookingId ?>">
            <input type="hidden" name="payment_id"
                   value="<?= (int)$payment['payment_id'] ?>">

            <div class="booking-field">
              <label for="decision-<?= (int)$payment['payment_id'] ?>">Decision</label>
              <select id="decision-<?= (int)$payment['payment_id'] ?>"
                      name="decision" required>
                <option value="">Choose a decision</option>
                <option value="Verified">Verify payment</option>
                <option value="Rejected">Reject submission</option>
              </select>
            </div>

            <label style="display:flex;gap:10px;align-items:flex-start">
              <input type="checkbox" name="checked_transaction" value="1"
                     style="width:auto;flex:none;margin-top:4px">
              <span>
                I matched the recipient, amount, reference, and payment
                time against the receiving account’s transaction history.
                Required when verifying.
              </span>
            </label>

            <div class="booking-field">
              <label for="review-<?= (int)$payment['payment_id'] ?>">
                Review Note / Rejection Reason
              </label>
              <textarea id="review-<?= (int)$payment['payment_id'] ?>"
                        name="review_note" maxlength="1000" required></textarea>
            </div>

            <button type="submit">Save Review</button>
          </form>
        <?php endif; ?>
      </fieldset>
    <?php endforeach; ?>
  <?php endif; ?>
</section>