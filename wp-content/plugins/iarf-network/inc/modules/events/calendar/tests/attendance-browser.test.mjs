// The site calendar's own window and page: a member says whether they are coming, and names are text, never markup.
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { dom } from "./helpers/browser-modules.mjs";

const { document } = dom.window;
window.iarf_cal_data = {
  attendance_url: "https://calendar.test/wp-json/iarf/v1/attendance/event/",
  rest_nonce: "nonce",
  is_logged_in: "1",
};
const { attendanceBox, fillAttendance } =
  await import("../src/js/modules/attendance.js");

const START = "2027-01-15T12:30:00+00:00";
const base = {
  kind: "event",
  id: 9,
  start_at: START,
  open: true,
  can_answer: true,
  answer: null,
  earlier_answer: null,
  counts: { yes: 2, maybe: 1, no: 0 },
  waiting: null,
  people: null,
};
let requests = [];

// Shows the box of an event; `reply( method, body )` gives the server's status and answer.
async function show(reply, event = {}) {
  requests = [];
  globalThis.fetch = async (url, options) => {
    const body = options.body ? JSON.parse(options.body) : undefined;
    requests.push({
      url,
      method: options.method,
      body,
      nonce: options.headers["X-WP-Nonce"],
    });
    const [status, answer] = reply(options.method, body);
    return new Response(JSON.stringify(answer), { status });
  };
  document.body.innerHTML = attendanceBox({
    id: 9,
    ask_attendance: true,
    start_date: "2027-01-15 12:30:00",
    event_timezone: "Europe/Warsaw",
    ...event,
  });
  await fillAttendance(document.body);
  return document.querySelector(".iarf-cal-attendance");
}
const press = async (box, answer) => {
  box.querySelector(`[data-answer="${answer}"]`).click();
  await new Promise((resolve) => setTimeout(resolve, 20));
};

test("only an event that asks, or that a group meeting published, has a place for replies, and only for members", () => {
  assert.equal(attendanceBox({ id: 9, ask_attendance: false }), "");
  assert.equal(
    attendanceBox({
      id: 9,
      ask_attendance: "0",
      source_type: "iarf_lms",
    }),
    "",
  );
  assert.match(
    attendanceBox({ id: 9, source_type: "iarf_meeting" }),
    /data-attendance-event="9"/,
  );
  window.iarf_cal_data.is_logged_in = "";
  assert.equal(attendanceBox({ id: 9, ask_attendance: true }), "");
  window.iarf_cal_data.is_logged_in = "1";
});

// The event's page is drawn on the server, whose test (tests/calendar_event_detail_text_test.php) holds it to this file.
test("the window's place for replies is the one of the event's page", () => {
  const page = readFileSync(
    new URL("./fixtures/attendance-box.html", import.meta.url),
    "utf8",
  ).trim();
  assert.equal(
    attendanceBox({
      id: 9,
      ask_attendance: true,
      start_date: "2027-01-15 12:30:00",
      event_timezone: "Europe/Warsaw",
    }),
    page,
  );
});

test("an answer goes out with the start that was shown, and the same one again takes it back", async () => {
  const box = await show((method, body) => [
    200,
    { ...base, answer: method === "PUT" ? body.answer : null },
  ]);
  assert.equal(box.hidden, false);
  assert.match(box.textContent, /Are you coming\?/);
  assert.match(box.textContent, /2 coming · 1 maybe/);
  await press(box, "yes");
  assert.deepEqual(requests.at(-1), {
    url: "https://calendar.test/wp-json/iarf/v1/attendance/event/9?_locale=user",
    method: "PUT",
    body: { answer: "yes", start_at: START },
    nonce: "nonce",
  });
  const chosen = box.querySelector('[data-answer="yes"]');
  assert.equal(chosen.getAttribute("aria-pressed"), "true");
  assert.equal(
    chosen.ownerDocument.activeElement,
    chosen,
    "the keyboard stays where it was",
  );
  await press(box, "yes");
  assert.equal(requests.at(-1).method, "DELETE");
  assert.equal(box.querySelector('[aria-pressed="true"]'), null);
});

test("an organiser can open the names, which are written as text", async () => {
  const box = await show(() => [
    200,
    {
      ...base,
      people: [{ user_id: 7, name: "<b>Ada</b>", avatar: "", answer: "yes" }],
    },
  ]);
  assert.equal(box.querySelector("details li").textContent, "<b>Ada</b>");
  assert.equal(box.querySelector("details b"), null);
});

test("without replies for the reader the place stays empty and hidden", async () => {
  const box = await show(() => [
    404,
    { code: "attendance_not_found", message: "Not found." },
  ]);
  assert.equal(box.hidden, true);
  assert.equal(box.textContent, "");
});

test("an answer for a time that has changed is not kept, and the new time is asked for", async () => {
  let start = START;
  const box = await show((method) => {
    if (method === "PUT") {
      start = "2027-01-16T12:30:00+00:00";
      return [
        409,
        { code: "attendance_moved", message: "The time has changed." },
      ];
    }
    return [200, { ...base, start_at: start }];
  });
  await press(box, "no");
  assert.equal(box.querySelector('[aria-pressed="true"]'), null);
  assert.deepEqual(
    requests.map((request) => request.method),
    ["GET", "PUT", "GET"],
  );
  assert.match(
    box.textContent,
    /The time has changed\. New time: .*16/,
    "the new time is said, because the page still shows the old one",
  );
});

test("a page opened before a move says the new time before anybody answers for it", async () => {
  const moved = "2027-01-22T12:30:00+00:00";
  const box = await show(() => [200, { ...base, start_at: moved }]);
  assert.match(box.textContent, /New time: .*22/);
  await press(box, "no");
  assert.deepEqual(requests.at(-1).body, {
    answer: "no",
    start_at: moved,
  });
});

test("an all-day event is compared by its own day", async () => {
  const allDay = {
    all_day: "1",
    start_date: "2027-01-14 23:00:00",
  };
  const same = await show(
    () => [200, { ...base, start_at: "2027-01-14T23:00:00+00:00" }],
    allDay,
  );
  assert.doesNotMatch(same.textContent, /New time/);
  const moved = await show(
    () => [200, { ...base, start_at: "2027-01-15T23:00:00+00:00" }],
    allDay,
  );
  assert.match(moved.textContent, /New time: .*16/);
  assert.doesNotMatch(moved.textContent, /New time: .* at /);
});
