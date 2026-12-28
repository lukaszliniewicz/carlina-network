import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

// The floating messages launcher steps aside while a dialog is open, so that its button cannot show
// through the composer. The rule is the real stylesheet's; the page holds only the two elements it
// matches. A search panel that stays in the page hidden does not hide the launcher.
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
let browser, css;

before(async () => {
    css = await readFile(path.join(root, 'src/styles/network-shell-chrome.css'), 'utf8');
    browser = await chromium.launch({ headless: true });
});

after(async () => {
    if (browser) await browser.close();
});

async function fixture() {
    const page = await browser.newPage();
    await page.setContent(
        `<!doctype html><html><head><style>${css}</style></head><body>` +
            '<div class="iarf-network"><div id="launcher" class="iarf-universal-action-launcher"><button>Messages</button></div></div>' +
            '</body></html>',
    );
    return page;
}

const launcher = (page) =>
    page.evaluate(() => {
        const style = getComputedStyle(document.getElementById('launcher'));
        return { visibility: style.visibility, pointerEvents: style.pointerEvents };
    });

test('the launcher steps aside while a dialog is open, and returns when it closes', async () => {
    const page = await fixture();
    assert.deepEqual(await launcher(page), { visibility: 'visible', pointerEvents: 'auto' });

    await page.evaluate(() => {
        const dialog = document.createElement('div');
        dialog.id = 'dialog';
        dialog.innerHTML =
            '<div class="iarf-network"><div data-iarf-dialog="" role="dialog" aria-modal="true">Compose</div></div>';
        document.body.append(dialog);
    });
    assert.deepEqual(await launcher(page), { visibility: 'hidden', pointerEvents: 'none' });

    await page.evaluate(() => document.getElementById('dialog').remove());
    assert.deepEqual(await launcher(page), { visibility: 'visible', pointerEvents: 'auto' });
    await page.close();
});

test('a search panel kept hidden in the page does not hide the launcher', async () => {
    const page = await fixture();
    await page.evaluate(() => {
        const search = document.createElement('div');
        search.className = 'iarf-network iarf-network-search';
        search.hidden = true;
        search.innerHTML = '<section role="dialog" aria-modal="true">Search</section>';
        document.body.append(search);
    });
    assert.deepEqual(await launcher(page), { visibility: 'visible', pointerEvents: 'auto' });
    await page.close();
});
