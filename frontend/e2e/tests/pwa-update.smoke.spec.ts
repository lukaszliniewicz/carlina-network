import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync, mkdtempSync, mkdirSync, rmSync, utimesSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const pluginRoot = path.join(repositoryRoot, 'wp-content/plugins/iarf-network');
const plugin = readFileSync(path.join(pluginRoot, 'iarf-network.php'), 'utf8');
const urlHelperStart = plugin.indexOf('function iarf_network_pwa_script_url(');
const urlHelper = plugin.slice(urlHelperStart, plugin.indexOf('\n}\n', urlHelperStart) + 3);
const footerStart = plugin.indexOf("    $sw_url = home_url( '/service-worker.js' );", plugin.indexOf('// Reverse Bridge Script'));
const footer = plugin.slice(footerStart, plugin.indexOf("    if ( ! function_exists('bp_is_group')", footerStart));
const clientUrl = '/plugin/assets/pwa/service-worker-client.js';

// Render the production footer with only its WordPress dependencies stubbed; the page
// loads the plugin's real service worker client. Worker fetches go to a real HTTP
// server: page.route cannot intercept them.
const phpBootstrap = `
function plugin_dir_path($file) { return getenv('IARF_PWA_PLUGIN_ROOT') . '/'; }
function plugins_url($path, $file) { return getenv('IARF_PWA_TEST_ORIGIN') . '/plugin/' . $path; }
function home_url($path) { return getenv('IARF_PWA_TEST_ORIGIN') . $path; }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . $value; }
function iarf_network_is_full_app_request() { return true; }
function iarf_network_current_post_has_embed_shortcode() { return false; }
function wp_print_script_tag($attributes) {
  $tag = '<script';
  foreach ($attributes as $name => $value) $tag .= true === $value ? " $name" : " $name=\\"" . htmlspecialchars((string) $value, ENT_QUOTES) . '"';
  echo $tag . "></script>\\n";
}
${urlHelper}
`;

async function startUpdateFixture(legacyRegistration: boolean) {
  const directory = mkdtempSync(path.join(tmpdir(), 'iarf-pwa-update-'));
  const workerFile = path.join(directory, 'frontend/dist/sw.js');
  mkdirSync(path.dirname(workerFile), { recursive: true });
  let release = 0;
  const deploy = () => {
    release += 1;
    writeFileSync(workerFile, `
      // Release ${release}
      self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
      self.addEventListener('message', event => {
        if (event.data?.type === 'IARF_GET_BUILD_ID') {
          const payload = { type: 'IARF_BUILD_ID', requestId: event.data.requestId ?? null, buildId: 'fixture-release-${release}' };
          if (event.ports?.[0]) event.ports[0].postMessage(payload);
          else event.source?.postMessage(payload);
        }
        if (event.data?.type === 'SKIP_WAITING') self.skipWaiting();
      });
    `);
    // Model the deployed worker's changed mtime without relying on clock resolution.
    utimesSync(workerFile, 1_700_000_000 + release, 1_700_000_000 + release);
  };
  deploy();

  let origin = '';
  const server = createServer((request, response) => {
    response.setHeader('Cache-Control', 'no-store');
    const pathname = new URL(request.url || '/', origin).pathname;
    if (pathname === '/service-worker.js') {
      response.setHeader('Content-Type', 'application/javascript');
      response.end(readFileSync(workerFile));
      return;
    }
    if (pathname === clientUrl) {
      response.setHeader('Content-Type', 'application/javascript');
      response.end(readFileSync(path.join(pluginRoot, 'assets/pwa/service-worker-client.js')));
      return;
    }

    let markup = execFileSync('php', ['-r', phpBootstrap + footer], {
      encoding: 'utf8',
      env: { ...process.env, IARF_PWA_PLUGIN_ROOT: pluginRoot, IARF_PWA_TEST_ORIGIN: origin },
    });
    if (legacyRegistration && release === 1) {
      markup = markup.replace(/data-service-worker-url="[^"]*"/,
        `data-service-worker-url="${origin}/service-worker.js?v=legacy"`);
    }
    response.setHeader('Content-Type', 'text/html');
    response.end(`<!doctype html><html lang="en"><title>PWA update fixture</title>
      <body><h1>Release ${release}</h1>${markup}</body></html>`);
  });
  await new Promise<void>(resolve => server.listen(0, '127.0.0.1', resolve));
  const address = server.address();
  if (!address || typeof address === 'string') throw new Error('Missing PWA fixture port');
  origin = `http://127.0.0.1:${address.port}`;

  return {
    origin,
    deploy,
    async close() {
      await new Promise<void>((resolve, reject) => server.close(error => error ? reject(error) : resolve()));
      rmSync(directory, { recursive: true, force: true });
    },
  };
}

for (const legacyRegistration of [false, true]) {
  test(`one reload completes each PWA update (${legacyRegistration ? 'existing versioned' : 'fresh'} installation)`, async ({ page }) => {
    const fixture = await startUpdateFixture(legacyRegistration);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    try {
      await page.goto(fixture.origin);
      await page.waitForFunction(() => navigator.serviceWorker.controller?.state === 'activated');
      const initialWorkerUrl = await page.evaluate(() => navigator.serviceWorker.controller!.scriptURL);
      const reload = page.getByRole('button', { name: 'Reload', exact: true });
      await expect(reload).toHaveCount(0);

      for (const release of [2, 3]) {
        fixture.deploy();
        await page.evaluate(async () => {
          const registration = await navigator.serviceWorker.ready;
          await registration.update();
        });
        await expect(reload).toBeVisible();
        await expect(reload).toHaveCount(1);

        // Wait for the new page's registration, not merely its HTML response.
        const registered = page.waitForEvent('console', message => message.text().startsWith('SW Registered'));
        await reload.click();
        await registered;
        await expect(page.getByRole('heading', { name: `Release ${release}`, exact: true })).toBeVisible();
        await page.evaluate(async () => {
          const registration = await navigator.serviceWorker.ready;
          await registration.update();
        });
        await expect.poll(() => page.evaluate(async () => Boolean(
          (await navigator.serviceWorker.ready).installing,
        ))).toBe(false);
        const workers = await page.evaluate(async () => {
          const registration = await navigator.serviceWorker.ready;
          return {
            active: registration.active?.scriptURL,
            waiting: registration.waiting?.scriptURL || null,
          };
        });
        expect(workers).toEqual({ active: initialWorkerUrl, waiting: null });
        await expect(reload).toHaveCount(0);
      }
      expect(errors).toEqual([]);
    } finally {
      await page.close();
      await fixture.close();
    }
  });
}

// Ask the named worker (active or waiting) for its build identity through the
// same protocol the production worker answers.
async function workerBuildId(page: import('@playwright/test').Page, which: 'active' | 'waiting') {
  return page.evaluate(async (slot) => {
    const registration = await navigator.serviceWorker.ready;
    const worker = slot === 'waiting' ? registration.waiting : registration.active;
    if (!worker) return null;
    return new Promise<string>((resolve) => {
      const channel = new MessageChannel();
      const timer = setTimeout(() => resolve('timeout'), 2000);
      channel.port1.onmessage = (event) => {
        if (event.data?.type === 'IARF_BUILD_ID') {
          clearTimeout(timer);
          resolve(String(event.data.buildId));
        }
      };
      worker.postMessage({ type: 'IARF_GET_BUILD_ID', requestId: 'e2e-probe' }, [channel.port2]);
    });
  }, which);
}

test('a worker already waiting on a fresh load applies silently at the next load', async ({ page }) => {
  const fixture = await startUpdateFixture(false);
  const errors: string[] = [];
  page.on('pageerror', error => errors.push(error.message));
  const reloadButton = page.getByRole('button', { name: 'Reload', exact: true });
  try {
    await page.goto(fixture.origin);
    await page.waitForFunction(() => navigator.serviceWorker.controller?.state === 'activated');
    expect(await workerBuildId(page, 'active')).toBe('fixture-release-1');

    // The update arrives during this session and becomes waiting; reload
    // before the prompt timer can paint it.
    fixture.deploy();
    await page.evaluate(async () => {
      const registration = await navigator.serviceWorker.ready;
      await registration.update();
    });
    await expect.poll(() => page.evaluate(async () => Boolean(
      (await navigator.serviceWorker.ready).waiting,
    ))).toBe(true);
    expect(await workerBuildId(page, 'waiting')).toBe('fixture-release-2');

    // Fresh load with a waiting worker: nothing is asked, and the waiting
    // worker is still waiting (it must not activate mid-use).
    const registered = page.waitForEvent('console', message => message.text().startsWith('SW Registered'));
    await page.reload();
    await registered;
    await page.waitForTimeout(2000);
    await expect(reloadButton).toHaveCount(0);
    expect(await workerBuildId(page, 'waiting')).toBe('fixture-release-2');
    expect(await workerBuildId(page, 'active')).toBe('fixture-release-1');

    // The next navigation fires pagehide on the fresh document, which tells
    // the waiting worker to skip waiting; that load runs the new build.
    await page.reload();
    await expect.poll(() => workerBuildId(page, 'active')).toBe('fixture-release-2');
    await expect(reloadButton).toHaveCount(0);
    expect(errors).toEqual([]);
  } finally {
    await page.close();
    await fixture.close();
  }
});

test('a dismissed build stays quiet on reload and a newer build prompts again', async ({ page }) => {
  const fixture = await startUpdateFixture(false);
  const errors: string[] = [];
  page.on('pageerror', error => errors.push(error.message));
  const reloadButton = page.getByRole('button', { name: 'Reload', exact: true });
  try {
    await page.goto(fixture.origin);
    await page.waitForFunction(() => navigator.serviceWorker.controller?.state === 'activated');

    fixture.deploy();
    await page.evaluate(async () => {
      const registration = await navigator.serviceWorker.ready;
      await registration.update();
    });
    await expect(reloadButton).toBeVisible();
    await page.getByRole('button', { name: 'Later', exact: true }).click();
    await expect(reloadButton).toHaveCount(0);
    expect(await page.evaluate(() => localStorage.getItem('iarf-pwa-update-dismissed-build-v1')))
      .toBe('fixture-release-2');

    // Reload: still quiet (the dismissed build applies on this navigation).
    const registered = page.waitForEvent('console', message => message.text().startsWith('SW Registered'));
    await page.reload();
    await registered;
    await page.waitForTimeout(2000);
    await expect(reloadButton).toHaveCount(0);

    // A newer build arriving during the session prompts again.
    fixture.deploy();
    await page.evaluate(async () => {
      const registration = await navigator.serviceWorker.ready;
      await registration.update();
    });
    await expect(reloadButton).toBeVisible();
    await expect(reloadButton).toHaveCount(1);
    expect(errors).toEqual([]);
  } finally {
    await page.close();
    await fixture.close();
  }
});

test('the fallback prompt stays silent while the app update UI owns the prompt', async ({ page }) => {
  const fixture = await startUpdateFixture(false);
  const errors: string[] = [];
  page.on('pageerror', error => errors.push(error.message));
  try {
    await page.goto(fixture.origin);
    await page.waitForFunction(() => navigator.serviceWorker.controller?.state === 'activated');
    // Simulate the React hook owning updates, as usePWAUpdate advertises.
    await page.evaluate(() => {
      (window as unknown as Record<string, unknown>).IARF_PWA_UPDATE_UI_READY = true;
    });

    fixture.deploy();
    await page.evaluate(async () => {
      const registration = await navigator.serviceWorker.ready;
      await registration.update();
    });
    await expect.poll(() => page.evaluate(async () => Boolean(
      (await navigator.serviceWorker.ready).waiting,
    ))).toBe(true);
    // Past the fallback prompt's own delay: it must not double the app prompt.
    await page.waitForTimeout(2500);
    await expect(page.getByRole('button', { name: 'Reload', exact: true })).toHaveCount(0);
    await expect(page.locator('[data-iarf-update-reload]')).toHaveCount(0);
    expect(errors).toEqual([]);
  } finally {
    await page.close();
    await fixture.close();
  }
});
