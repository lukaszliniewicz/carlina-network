// Playwright waits a moment after each step on a page. run-suite.mjs loads this for the second run of a failed browser
// command: a test that reads the page right after a click can be too early on a slow machine.
import { createRequire } from 'node:module';
import path from 'node:path';

const PAUSE_MS = 100;
const { chromium, firefox } = createRequire(path.join(import.meta.dirname, 'any.cjs'))(
    'playwright',
);
for (const browser of [chromium, firefox]) {
    const launch = browser.launch.bind(browser);
    browser.launch = (options) => launch({ slowMo: PAUSE_MS, ...options });
}
