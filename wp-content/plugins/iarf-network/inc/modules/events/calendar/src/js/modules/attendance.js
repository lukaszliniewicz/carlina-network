import * as api from "./api";
import { __, _n, _x, sprintf } from "./i18n";
import state from "./state";
import { formatDateTimeInTimezone } from "./timezone";
import { showToast } from "./ui";
import { escapeHtml, isEnabledFlag } from "./utils";

const ANSWERS = ["yes", "maybe", "no"];

const answerLabel = (answer) =>
  ({
    yes: _x("Coming", "reply to a meeting or event", "iarf-network"),
    maybe: _x("Maybe", "reply to a meeting or event", "iarf-network"),
    no: _x("Can't come", "reply to a meeting or event", "iarf-network"),
  })[answer];

const countLabel = (answer, count) => {
  if (answer === "yes") {
    return sprintf(
      /* translators: %d: how many people said they are coming to a meeting or event. */
      _n("%d coming", "%d coming", count, "iarf-network"),
      count,
    );
  }
  if (answer === "maybe") {
    return sprintf(
      /* translators: %d: how many people said they may come to a meeting or event. */
      _n("%d maybe", "%d maybe", count, "iarf-network"),
      count,
    );
  }
  return sprintf(
    /* translators: %d: how many people said they can't come to a meeting or event. */
    _n("%d can't come", "%d can't come", count, "iarf-network"),
    count,
  );
};

const summary = ({ counts, waiting }) => {
  const parts = ANSWERS.filter((answer) => counts[answer] > 0).map((answer) =>
    countLabel(answer, counts[answer]),
  );
  if (waiting) {
    parts.push(
      sprintf(
        /* translators: %d: how many invited people have not said yet whether they are coming. */
        _n(
          "%d has not answered",
          "%d have not answered",
          waiting,
          "iarf-network",
        ),
        waiting,
      ),
    );
  }
  return parts.join(" · ");
};

const heading = ({ open, can_answer: canAnswer }) => {
  if (!open) {
    return __("Who said they were coming", "iarf-network");
  }
  return canAnswer
    ? __("Are you coming?", "iarf-network")
    : __("Who's coming", "iarf-network");
};

// An element with text; names come from people, so nothing here is written as HTML.
const element = (tag, className, text = "") => {
  const node = document.createElement(tag);
  if (className) {
    node.className = className;
  }
  node.textContent = text;
  return node;
};

// A start as the calendar writes it, for the event of this box. The server gives it with an offset, the event without.
const timeText = ({ dataset }, start) => {
  const shown = formatDateTimeInTimezone(
    start.includes("T")
      ? new Date(start).toISOString().slice(0, 19).replace("T", " ")
      : start,
    state.displayTimezone,
    dataset.timezone,
    { allDay: dataset.allDay === "1" },
  );
  return shown.isAllDay
    ? shown.date
    : sprintf(
        /* translators: 1: date or time, 2: time zone. */
        __("%1$s (%2$s)", "iarf-network"),
        sprintf(
          /* translators: 1: date, 2: time. */
          __("%1$s at %2$s", "iarf-network"),
          shown.date,
          shown.time,
        ),
        shown.timezone,
      );
};

function peopleList(people) {
  const details = element("details", "iarf-cal-attendance-people");
  details.append(element("summary", "", __("Show names", "iarf-network")));
  ANSWERS.forEach((answer) => {
    const names = people.filter((person) => person.answer === answer);
    if (!names.length) {
      return;
    }
    const list = element("ul");
    list.append(...names.map((person) => element("li", "", person.name)));
    details.append(element("p", "", answerLabel(answer)), list);
  });
  return details;
}

function draw(box, attendance) {
  const line = summary(attendance);
  box.replaceChildren();
  box.hidden = !attendance.can_answer && !line;
  if (box.hidden) {
    return;
  }
  box.append(element("h3", "", heading(attendance)));
  if (attendance.can_answer) {
    // An answer counts for one start, so the reader must have seen it, also on a page that was opened before a move.
    const time = timeText(box, attendance.start_at);
    if (time !== timeText(box, box.dataset.start)) {
      box.append(
        element(
          "p",
          "",
          sprintf(
            /* translators: %s: the date and time at which the meeting or event now starts. */
            __("The time has changed. New time: %s", "iarf-network"),
            time,
          ),
        ),
      );
    } else if (!attendance.answer && attendance.earlier_answer) {
      box.append(
        element(
          "p",
          "",
          sprintf(
            /* translators: %s: the answer given before the time changed, "Coming", "Maybe" or "Can't come". */
            __(
              "The time has changed. For the earlier time you said “%s”. Please answer again.",
              "iarf-network",
            ),
            answerLabel(attendance.earlier_answer),
          ),
        ),
      );
    }
    const group = element("div", "iarf-cal-attendance-answers");
    group.setAttribute("role", "group");
    group.setAttribute("aria-label", heading(attendance));
    ANSWERS.forEach((answer) => {
      const button = element(
        "button",
        "iarf-cal-action-btn",
        answerLabel(answer),
      );
      button.type = "button";
      button.dataset.answer = answer;
      button.setAttribute("aria-pressed", String(attendance.answer === answer));
      button.addEventListener("click", () => send(box, attendance, answer));
      group.append(button);
    });
    box.append(group);
  }
  const numbers = element("p", "iarf-cal-attendance-numbers", line);
  numbers.setAttribute("aria-live", "polite");
  box.append(numbers);
  if (attendance.people?.length) {
    box.append(peopleList(attendance.people));
  }
}

// The chosen answer again takes it back.
async function send(box, attendance, answer) {
  const eventId = box.dataset.attendanceEvent;
  const buttons = box.querySelectorAll("button");
  buttons.forEach((button) => (button.disabled = true));
  try {
    draw(
      box,
      attendance.answer === answer
        ? await api.removeAttendance(eventId)
        : await api.saveAttendance(eventId, answer, attendance.start_at),
    );
    box.querySelector(`[data-answer="${answer}"]`)?.focus();
  } catch (error) {
    showToast(error.message, "error");
    buttons.forEach((button) => (button.disabled = false));
    await load(box);
  }
}

// A refusal means that there are no replies for this reader: the box stays hidden.
async function load(box) {
  try {
    draw(box, await api.getAttendance(box.dataset.attendanceEvent));
  } catch {
    box.hidden = !box.childElementCount;
  }
}

// Where an event may have replies: its own, or those of the group meeting that published it.
export function attendanceBox(event) {
  const asks =
    isEnabledFlag(event.ask_attendance) || event.source_type === "iarf_meeting";
  return window.iarf_cal_data?.is_logged_in && asks
    ? `<div class="iarf-cal-detail-section iarf-cal-attendance" data-attendance-event="${Number(
        event.id,
      )}" data-start="${escapeHtml(
        event.start_date,
      )}" data-timezone="${escapeHtml(
        event.event_timezone || "",
      )}" data-all-day="${isEnabledFlag(event.all_day) ? 1 : 0}" hidden></div>`
    : "";
}

export function fillAttendance(root) {
  return Promise.all(
    [...root.querySelectorAll(".iarf-cal-attendance")].map(load),
  );
}
