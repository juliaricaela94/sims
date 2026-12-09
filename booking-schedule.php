<?php

/*
 * Read active booking schedules.
 * No customer names, event names, or venue information
 * are included in the result.
 */
function booking_schedule_rows($db, $lock = false)
{
    $sql = "SELECT start_datetime, end_datetime
            FROM booking
            WHERE booking_status IN ('Pending', 'Approved')
              AND start_datetime IS NOT NULL
              AND end_datetime > start_datetime
            ORDER BY start_datetime";

    if ($lock) {
        $sql .= " FOR UPDATE";
    }

    return $db->query($sql)->fetch_all(MYSQLI_ASSOC);
}

/*
 * Strictly parse a calendar date and separate time.
 */
function booking_schedule_date($date, $time)
{
    if (
        !is_string($date) ||
        !is_string($time) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ||
        !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)
    ) {
        return false;
    }

    $value = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i',
        $date . ' ' . $time,
        new DateTimeZone('Asia/Manila')
    );

    if (
        !$value ||
        $value->format('Y-m-d H:i') !== $date . ' ' . $time
    ) {
        return false;
    }

    return $value;
}

/*
 * Return the first midnight after the occupied period.
 * An event ending exactly at midnight does not occupy
 * the following day.
 */
function booking_schedule_day_end($date)
{
    $midnight = $date->setTime(0, 0);

    return $date->format('H:i:s') === '00:00:00'
        ? $midnight
        : $midnight->modify('+1 day');
}

/*
 * Check:
 * 1. No overlapping event times.
 * 2. Fewer than two existing events on every occupied day.
 */
function booking_schedule_problem($rows, $start, $end)
{
    $timezone = new DateTimeZone('Asia/Manila');

    $firstDay = $start->setTime(0, 0);
    $afterLastDay = booking_schedule_day_end($end);

    $changes = [];
    $overlap = false;

    foreach ($rows as $row) {
        $existingStart = new DateTimeImmutable(
            $row['start_datetime'],
            $timezone
        );

        $existingEnd = new DateTimeImmutable(
            $row['end_datetime'],
            $timezone
        );

        if ($existingStart < $end && $existingEnd > $start) {
            $overlap = true;
        }

        $occupiedStart = $existingStart->setTime(0, 0);
        $occupiedEnd = booking_schedule_day_end($existingEnd);

        if (
            $occupiedStart >= $afterLastDay ||
            $occupiedEnd <= $firstDay
        ) {
            continue;
        }

        $from = $occupiedStart > $firstDay
            ? $occupiedStart
            : $firstDay;

        $until = $occupiedEnd < $afterLastDay
            ? $occupiedEnd
            : $afterLastDay;

        $fromKey = $from->format('Y-m-d');
        $untilKey = $until->format('Y-m-d');

        $changes[$fromKey] = ($changes[$fromKey] ?? 0) + 1;
        $changes[$untilKey] = ($changes[$untilKey] ?? 0) - 1;
    }

    ksort($changes);

    $count = 0;

    foreach ($changes as $day => $change) {
        $count += $change;

        if ($count >= 2) {
            $displayDay = (
                new DateTimeImmutable($day, $timezone)
            )->format('F j, Y');

            return 'Booking unavailable: '
                . $displayDay
                . ' already has two reserved events. '
                . 'Please choose another date.';
        }
    }

    if ($overlap) {
        return 'Booking unavailable: your selected start and end '
            . 'times overlap an existing reserved event. '
            . 'Please choose a different time or date.';
    }

    return '';
}