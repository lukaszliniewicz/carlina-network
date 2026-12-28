// The template list says something only when there is something to say, and offers Try again only after a failed
// load. Both use the hidden attribute, and the calendar's rules for buttons and small text set a display of their
// own. So the built stylesheet is read here, over the real form.
import assert from "node:assert/strict";
import fs from "node:fs";
import test from "node:test";
import { JSDOM } from "jsdom";
import { eventFormPage } from "./helpers/event-form-page.mjs";

const css = fs.readFileSync(
  new URL("../build/index.css", import.meta.url),
  "utf8",
);
const { window } = new JSDOM(
  `<!doctype html><style>${css}</style><div class="iarf-cal-modal">${eventFormPage()}</div>`,
);
const display = (id) =>
  window.getComputedStyle(window.document.getElementById(id)).display;

test("the hidden parts of the template list are not drawn", () => {
  assert.equal(display("iarf-cal-template-status"), "none");
  assert.equal(display("iarf-cal-template-retry"), "none");
});

test("they are drawn once the attribute is gone", () => {
  for (const id of ["iarf-cal-template-status", "iarf-cal-template-retry"]) {
    window.document.getElementById(id).hidden = false;
    assert.notEqual(display(id), "none");
  }
});
