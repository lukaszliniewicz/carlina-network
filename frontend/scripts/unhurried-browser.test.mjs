import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { test } from 'node:test';

// The page answers a click after 40 ms, and the script reads it at once.
const script = `import { chromium } from 'playwright';
const browser = await chromium.launch();
const page = await browser.newPage();
await page.setContent('<button onclick="setTimeout(() => (this.textContent = &quot;after&quot;), 40)">before</button>');
await page.locator('button').click();
console.log(await page.locator('button').textContent());
await browser.close();`;
const read = (...options) =>
    execFileSync(process.execPath, [...options, '--input-type=module', '-e', script], {
        cwd: path.resolve(import.meta.dirname, '..'),
        encoding: 'utf8',
    }).trim();

test('the second run of a browser command gives the page time to answer a click', () => {
    assert.equal(
        read('--import', path.join(import.meta.dirname, 'unhurried-browser.mjs')),
        'after',
    );
});
