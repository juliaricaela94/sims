(() => {
  const section = document.getElementById(
    "booking-schedule-section"
  );

  if (!section) return;

  const startDate = document.getElementById("start-date");
  const endDate = document.getElementById("end-date");
  const startTime = document.getElementById("start-time");
  const endTime = document.getElementById("end-time");

  const message = document.getElementById(
    "booking-schedule-message"
  );

  const list = document.getElementById(
    "booking-reserved-times"
  );

  const data = document.getElementById(
    "booking-reserved-data"
  );

  const form = section.closest("form");

  let schedules;

  try {
    schedules = JSON.parse(data.textContent);
  } catch (error) {
    message.textContent =
      "The schedule preview could not load. " +
      "Your schedule will still be checked when you submit.";
    return;
  }

  /*
   * Use UTC only for calendar arithmetic.
   * Booking times remain Philippine local-time strings.
   */
  function dayNumber(value) {
    const parts = value.split("-").map(Number);

    if (
      parts.length !== 3 ||
      parts.some(part => !Number.isFinite(part))
    ) {
      return NaN;
    }

    const date = new Date(0);
    date.setUTCHours(0, 0, 0, 0);
    date.setUTCFullYear(parts[0], parts[1] - 1, parts[2]);

    return date.getTime() / 86400000;
  }

  function dayText(number) {
    return new Intl.DateTimeFormat("en-PH", {
      month: "long",
      day: "numeric",
      year: "numeric",
      timeZone: "UTC"
    }).format(new Date(number * 86400000));
  }

  function timeText(value) {
    const [hour, minute] = value.slice(0, 5).split(":");
    const number = Number(hour);

    return `${number % 12 || 12}:${minute} ${
      number >= 12 ? "PM" : "AM"
    }`;
  }

  function scheduleText(row) {
    return (
      dayText(dayNumber(row.start_datetime.slice(0, 10))) +
      " at " +
      timeText(row.start_datetime.slice(11)) +
      " to " +
      dayText(dayNumber(row.end_datetime.slice(0, 10))) +
      " at " +
      timeText(row.end_datetime.slice(11))
    );
  }

  function occupiedEnd(value) {
    const day = dayNumber(value.slice(0, 10));

    return value.slice(11, 19) === "00:00:00"
      ? day
      : day + 1;
  }

  function show(text, state) {
    message.textContent = text;
    message.dataset.state = state;
  }

  function validateSchedule() {
    startDate.setCustomValidity("");
    endDate.setCustomValidity("");
    startTime.setCustomValidity("");
    endTime.setCustomValidity("");

    list.replaceChildren();

    for (const [input, labelId] of [
      [startDate, "start-date-label"],
      [endDate, "end-date-label"]
    ]) {
      document.getElementById(labelId).textContent =
        input.value
          ? dayText(dayNumber(input.value))
          : "";
    }

    if (!startDate.value || !endDate.value) {
      show(
        "Choose both dates to check reserved schedules.",
        "info"
      );
      return;
    }

    if (startDate.value < startDate.min) {
      const text =
        "Book at least seven calendar days before the event.";

      startDate.setCustomValidity(text);
      show(text, "error");
      return;
    }

    if (endDate.value < startDate.value) {
      const text = "The end date cannot be before the start date.";

      endDate.setCustomValidity(text);
      show(text, "error");
      return;
    }

    const hasTimes = Boolean(startTime.value && endTime.value);

    const selectedStart =
      `${startDate.value} ${startTime.value || "00:00"}:00`;

    const selectedEnd =
      `${endDate.value} ${endTime.value || "00:00"}:00`;

    if (hasTimes && selectedEnd <= selectedStart) {
      const text =
        "The end date and time must be after the start.";

      endTime.setCustomValidity(text);
      show(text, "error");
      return;
    }

    const firstDay = dayNumber(startDate.value);

    let afterLastDay = dayNumber(endDate.value) + 1;

    if (hasTimes && endTime.value === "00:00") {
      afterLastDay--;
    }

    const relevant = schedules.filter(row => {
      const begins = dayNumber(
        row.start_datetime.slice(0, 10)
      );

      return (
        begins < afterLastDay &&
        occupiedEnd(row.end_datetime) > firstDay
      );
    });

    /*
     * Show occupied time ranges only.
     * No names, venues or private customer details.
     */
    for (const row of relevant) {
      const item = document.createElement("li");
      item.textContent = "Reserved: " + scheduleText(row);
      list.appendChild(item);
    }

    const changes = new Map();

    function addChange(day, amount) {
      changes.set(day, (changes.get(day) || 0) + amount);
    }

    for (const row of relevant) {
      const from = Math.max(
        firstDay,
        dayNumber(row.start_datetime.slice(0, 10))
      );

      const until = Math.min(
        afterLastDay,
        occupiedEnd(row.end_datetime)
      );

      addChange(from, 1);
      addChange(until, -1);
    }

    let count = 0;
    let fullDay = null;

    for (const [day, change] of [...changes.entries()].sort(
      (a, b) => a[0] - b[0]
    )) {
      count += change;

      if (count >= 2) {
        fullDay = day;
        break;
      }
    }

    if (fullDay !== null) {
      const text =
        `${dayText(fullDay)} already has two reserved events. ` +
        "Choose another date.";

      /*
       * With incomplete times this is a preview only.
       * An end time of midnight can change the occupied days.
       */
      if (hasTimes) {
        endTime.setCustomValidity(text);
      }

      show(
        hasTimes
          ? text
          : text + " Complete the times to check the exact period.",
        "error"
      );
      return;
    }

    if (!hasTimes) {
      show(
        relevant.length
          ? "An event is already reserved on your selected dates. " +
            "Check the times below, then choose a non-overlapping time."
          : "No reserved events were found on these dates. " +
            "Choose both times to finish checking.",
        relevant.length ? "warning" : "info"
      );
      return;
    }

    const overlap = relevant.some(row =>
      row.start_datetime < selectedEnd &&
      row.end_datetime > selectedStart
    );

    if (overlap) {
      const text =
        "This schedule overlaps an existing reserved event. " +
        "Choose another time or date.";

      endTime.setCustomValidity(text);
      show(text, "error");
      return;
    }

    show(
      relevant.length
        ? "Another event is reserved on your selected dates, " +
          "but your chosen time does not overlap. " +
          "The two-events-per-day limit is satisfied."
        : "This schedule is currently available.",
      relevant.length ? "warning" : "success"
    );
  }

  for (const input of [
    startDate,
    endDate,
    startTime,
    endTime
  ]) {
    input.addEventListener("input", validateSchedule);
    input.addEventListener("change", validateSchedule);
  }

  form.addEventListener("submit", event => {
    validateSchedule();

    if (!form.checkValidity()) {
      event.preventDefault();
      form.reportValidity();
    }
  });

  validateSchedule();
})();