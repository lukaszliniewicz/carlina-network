import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';

const videoBytes = readFileSync(new URL('../fixtures/recording.webm', import.meta.url));

type SetupOptions = { beforeNavigation?: () => Promise<void>; query?: string; waitUntil?: 'load' | 'domcontentloaded' };
async function setup(page: Page, optsOrBefore?: SetupOptions | (() => Promise<void>)) {
  const opts: SetupOptions = typeof optsOrBefore === 'function' ? { beforeNavigation: optsOrBefore } : (optsOrBefore ?? {});
  const requests: string[] = [];
  // Base deterministic fixture route. Specific failing/gated routes installed in
  // beforeNavigation take precedence (Playwright matches last-registered first).
  // Only /fixtures plus the fake YT API are used; no external network.
  await page.route('**/fixtures/**', async route => {
    const url = new URL(route.request().url()); requests.push(url.pathname);
    if (url.pathname.endsWith('.vtt')) {
      const label = url.pathname.includes('fr') ? 'French caption' : url.pathname.includes('de') ? 'German caption' : 'English caption';
      await route.fulfill({ contentType: 'text/vtt', headers: { 'Cache-Control': 'no-store' }, body: `WEBVTT\n\n00:00.000 --> 00:15.500\n${label}\n` });
    } else {
      const range = route.request().headers().range?.match(/^bytes=(\d+)-(\d*)$/);
      const start = range ? Number(range[1]) : 0;
      const end = range?.[2] ? Math.min(Number(range[2]), videoBytes.length - 1) : videoBytes.length - 1;
      await route.fulfill({ status: range ? 206 : 200, contentType: 'video/webm', headers: { 'Cache-Control': 'no-store', 'Accept-Ranges': 'bytes', ...(range ? { 'Content-Range': `bytes ${start}-${end}/${videoBytes.length}` } : {}) }, body: videoBytes.subarray(start, end + 1) });
    }
  });
  await opts.beforeNavigation?.();
  await page.goto(`/lms-media-delivery.html${opts.query ?? ''}`, { waitUntil: opts.waitUntil ?? 'load' });
  return requests;
}

async function fulfillVideo(route: Parameters<Parameters<Page['route']>[1]>[0]) {
  const range = route.request().headers().range?.match(/^bytes=(\d+)-(\d*)$/);
  const start = range ? Number(range[1]) : 0;
  const end = range?.[2] ? Math.min(Number(range[2]), videoBytes.length - 1) : videoBytes.length - 1;
  await route.fulfill({ status: range ? 206 : 200, contentType: 'video/webm', headers: { 'Cache-Control': 'no-store', 'Accept-Ranges': 'bytes', ...(range ? { 'Content-Range': `bytes ${start}-${end}/${videoBytes.length}` } : {}) }, body: videoBytes.subarray(start, end + 1) });
}

const modes = (page: Page) => page.locator('video').evaluate(video => Array.from(video.textTracks).filter(t => t.mode === 'showing').map(t => ({ language: t.language, cues: t.cues?.length, text: t.activeCues?.[0]?.text })));
const videoSrc = (page: Page) => page.locator('video').getAttribute('src');
const trackSrcs = (page: Page) => page.locator('video').evaluate(v => Array.from(v.querySelectorAll('track')).map(t => t.getAttribute('src') ?? ''));

// The player drops its stall timer only once a seek has finished and a frame is there.
// Returning sooner leaves a real timer that a later fake clock cannot reach, and lets
// the late `seeked` clear a stall the next step has staged. Both failed on a busy machine.
async function settled(page: Page) {
  await expect.poll(() => page.locator('video').evaluate(v => !v.seeking && v.readyState >= 2)).toBe(true);
}

async function native(page: Page) {
  await page.getByLabel('Playback source').selectOption('1');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  await page.locator('video').evaluate(v => { if (v.currentTime === 0) v.currentTime = 1; });
  await settled(page);
}

/** Chooses the YouTube source and presses its play button: the player loads on the press alone. */
async function startYouTube(page: Page) {
  await page.getByLabel('Playback source').selectOption('0');
  await expect(page.locator('iframe')).toHaveCount(0);
  await page.getByRole('button', { name: /^Play video/ }).click();
  await expect(page.locator('iframe')).toHaveCount(1);
}

async function seekNative(page: Page, seconds: number) {
  await page.locator('video').evaluate((v, value) => { v.currentTime = value; }, seconds);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(seconds, 0);
  await settled(page);
}

test('default German audio and captions use only the canonical native player', async ({ page }) => {
  const requests = await setup(page);
  await expect(page.getByLabel('Spoken language')).toHaveValue('1');
  await expect(page.getByLabel('Playback source')).toHaveValue('1');
  await native(page);
  await expect.poll(() => modes(page)).toEqual([{ language: 'de', cues: 1, text: 'German caption' }]);
  await expect(page.locator('iframe')).toHaveCount(0);
  const src = await videoSrc(page);
  expect(src).toBe('/fixtures/audio-de.webm');
  expect(requests.filter(x => x.endsWith('.webm')).every(x => x.includes('audio-de'))).toBe(true);
});

for (const records of ['published', 'working']) {
  test(`English ${records} records choose the original Drive video over a default Hungarian dub`, async ({ page }) => {
    const requests = await setup(page, { query: `?lang=en&defaultDub=hu&cap=none&records=${records}` });
    await expect(page.getByLabel('Spoken language')).toHaveValue('1');
    await expect(page.getByLabel('Playback source')).toHaveValue('1');
    await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-en.webm');
    await expect(page.locator('iframe')).toHaveCount(0);
    expect(requests.filter(path => path.endsWith('.webm')).every(path => path.includes('audio-en'))).toBe(true);
    await startYouTube(page);
  });
}

test('a YouTube recording waits for its press without a loading sign or a failure', async ({ page }) => {
  await page.clock.install();
  await setup(page);
  await page.getByLabel('Playback source').selectOption('0');
  const play = page.getByRole('button', { name: /^Play video/ });
  await expect(play).toBeVisible();
  await expect(page.getByRole('status')).toHaveCount(0);
  // A recording that is loading is given up after 30 seconds; one that waits is not.
  await page.clock.runFor(31_000);
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.getByRole('status')).toHaveCount(0);
  await expect(page.locator('iframe')).toHaveCount(0);
  await play.click();
  await expect(page.locator('iframe')).toHaveCount(1);
  await page.clock.runFor(1_000);
  await expect(page.getByRole('status')).toHaveCount(0);
  await expect(page.getByRole('alert')).toHaveCount(0);
});

test('a YouTube recording that does not load after its press is reported', async ({ page }) => {
  await page.clock.install();
  await setup(page);
  await page.evaluate(() => { (window as any).mediaFake.readyDelay = 60_000; });
  await page.getByLabel('Playback source').selectOption('0');
  await page.getByRole('button', { name: /^Play video/ }).click();
  await expect(page.getByRole('status')).toContainText('Loading recording…');
  await page.clock.runFor(31_000);
  await expect(page.getByRole('alert')).toContainText('recording couldn');
});

test('English captions stay exact when changing audio, in either order', async ({ page }) => {
  await setup(page); await native(page);
  await page.getByLabel('Subtitles').selectOption('en');
  await page.getByLabel('Spoken language').selectOption('0');
  await expect(page.getByLabel('Playback source')).toHaveValue('1');
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'English caption' }]);
  await page.getByLabel('Spoken language').selectOption('1');
  await page.getByLabel('Subtitles').selectOption('de');
  await page.getByLabel('Subtitles').selectOption('en');
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-de.webm');
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'English caption' }]);
});

test('caption changes and off preserve the native video and paused position', async ({ page }) => {
  await setup(page); await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; v.dataset.instance = 'keep'; });
  await seekNative(page, 6);
  for (const language of ['en', 'off', 'de']) {
    await page.getByLabel('Subtitles').selectOption(language);
    await expect(page.locator('video')).toHaveAttribute('data-instance', 'keep');
    await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
    await expect.poll(() => page.locator('video').evaluate(v => Array.from(v.textTracks).filter(t => t.mode === 'showing').map(t => t.language))).toEqual(language === 'off' ? [] : [language]);
  }
});

test('video error survives a subtitle change until a real video retry', async ({ page }) => {
  await setup(page, () => page.route('**/fixtures/audio-de.webm', route => route.fulfill({ status: 404, body: 'Missing video', headers: { 'Cache-Control': 'no-store' } })));
  await page.getByLabel('Playback source').selectOption('1');
  await expect(page.getByRole('alert')).toContainText('recording couldn');
  await page.getByLabel('Subtitles').selectOption('en');
  await expect(page.getByRole('alert')).toContainText('recording couldn');
  await page.unroute('**/fixtures/audio-de.webm');
  await page.route('**/fixtures/audio-de.webm', route => fulfillVideo(route));
  await page.getByRole('button', { name: 'Try again' }).click();
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-de.webm');
});

test('subtitle error is visible and caption-only retry preserves video and time', async ({ page }) => {
  let fail = true;
  await setup(page, () => page.route('**/fixtures/en.vtt', route => route.fulfill({ status: fail ? 404 : 200, contentType: 'text/vtt', headers: { 'Cache-Control': 'no-store' }, body: fail ? 'Missing' : 'WEBVTT\n\n00:00.000 --> 00:15.500\nEnglish caption\n' })));
  await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; v.dataset.instance = 'keep'; });
  await seekNative(page, 6);
  await page.getByLabel('Subtitles').selectOption('en');
  await expect(page.getByRole('alert')).toContainText('subtitles');
  fail = false;
  await page.getByRole('button', { name: 'Retry subtitles' }).click();
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'English caption' }]);
  await expect(page.locator('video')).toHaveAttribute('data-instance', 'keep');
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-de.webm');
});

test('same timeline preserves position, but another recording resets it', async ({ page }) => {
  await setup(page); await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; });
  await seekNative(page, 6);
  await page.getByLabel('Spoken language').selectOption('0');
  await page.getByLabel('Playback source').selectOption('1');
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  await page.getByRole('button', { name: 'Next recording' }).click();
  await page.getByLabel('Playback source').selectOption('1');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeLessThan(1);
});

test('canonical video version change replaces a player without a stale seek', async ({ page }) => {
  await setup(page); await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; v.dataset.instance = 'old'; });
  await seekNative(page, 6);
  await page.getByRole('button', { name: 'Replace video version' }).click();
  await expect(page.locator('video')).not.toHaveAttribute('data-instance', 'old');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeLessThan(1);
});

test('explicit YouTube to English caption hands off to native preserving paused time', async ({ page }) => {
  await setup(page);
  await startYouTube(page);
  await expect(page.getByRole('status')).toHaveCount(0);
  await page.evaluate(() => { (window as any).mediaFake.position = 6; (window as any).mediaFake.playing = false; });
  await page.getByLabel('Subtitles').selectOption('en');
  await expect(page.locator('iframe')).toHaveCount(0);
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-de.webm');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  await expect.poll(() => page.locator('video').evaluate(v => v.paused)).toBe(true);
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'English caption' }]);
});

test('rapid native to delayed YouTube back to native keeps the pending resume', async ({ page }) => {
  await setup(page);
  await page.evaluate(() => { (window as any).mediaFake.readyDelay = 800; });
  try {
    await native(page);
    await page.locator('video').evaluate(v => { v.currentTime = 6; v.dataset.instance = 'keep'; });
    await seekNative(page, 6);
    await page.getByLabel('Playback source').selectOption('0');
    await page.getByLabel('Playback source').selectOption('1');
    await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
    // A provider switch must create a new video, but retain its pending seek.
    await expect(page.locator('video')).not.toHaveAttribute('data-instance', 'keep');
    await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
    await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-de.webm');
  } finally {
    await page.evaluate(() => { (window as any).mediaFake.readyDelay = 0; });
  }
});

test('gated native A to B back to A stays loading until new A metadata', async ({ page }) => {
  await setup(page); await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; v.dataset.instance = 'keep'; });
  await seekNative(page, 6);
  let release!: () => void;
  const gate = new Promise<void>(resolve => { release = resolve; });
  await page.route('**/fixtures/audio-en.webm', async route => { await gate; await fulfillVideo(route); });
  await page.route('**/fixtures/audio-de.webm', async route => { await gate; await fulfillVideo(route); });
  try {
    await page.getByLabel('Spoken language').selectOption('0');
    await page.getByLabel('Spoken language').selectOption('1');
    // Firefox may reuse the decoded media cache even with HTTP no-store.
    // Only an actually unready replacement should continue to show Loading.
    if (await page.locator('video').evaluate(v => v.readyState) === 0) {
      await expect(page.getByRole('status')).toBeVisible();
    } else {
      await expect(page.getByRole('status')).toHaveCount(0);
    }
    await expect(page.locator('video')).not.toHaveAttribute('data-instance', 'keep');
    release();
    await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
    await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-de.webm');
    await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  } finally {
    release();
  }
});

test('French recut resets position and offers only compatible captions', async ({ page }) => {
  await setup(page); await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; });
  await seekNative(page, 6);
  await page.getByLabel('Spoken language').selectOption('2');
  await page.getByLabel('Playback source').selectOption('1');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeLessThan(1);
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-fr.webm');
  const values = await page.getByLabel('Subtitles').evaluate(select => Array.from((select as HTMLSelectElement).options).map(o => o.value));
  expect(values).toEqual(['off', 'fr']);
});

test('playing state survives a same-timeline audio handoff', async ({ page }) => {
  await setup(page); await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; });
  await seekNative(page, 6);
  await page.locator('video').evaluate(async v => { v.muted = true; await v.play().catch(() => undefined); });
  await expect.poll(() => page.locator('video').evaluate(v => v.paused)).toBe(false);
  await page.getByLabel('Spoken language').selectOption('0');
  await page.getByLabel('Playback source').selectOption('1');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  await expect.poll(() => page.locator('video').evaluate(v => v.paused)).toBe(false);
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-en.webm');
});

test('native VTT replacement and removal restore without reloading video', async ({ page }) => {
  let text = 'English caption';
  let fail = false;
  await setup(page, () => page.route('**/fixtures/en.vtt', route => route.fulfill({ status: fail ? 404 : 200, contentType: 'text/vtt', headers: { 'Cache-Control': 'no-store' }, body: fail ? 'Missing' : `WEBVTT\n\n00:00.000 --> 00:15.500\n${text}\n` })));
  await native(page);
  await page.locator('video').evaluate(v => { v.currentTime = 6; v.dataset.instance = 'keep'; });
  await seekNative(page, 6);
  await page.getByLabel('Subtitles').selectOption('en');
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'English caption' }]);
  text = 'Updated English caption';
  await page.getByRole('button', { name: 'Replace caption version' }).click();
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'Updated English caption' }]);
  await expect(page.locator('video')).toHaveAttribute('data-instance', 'keep');
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-de.webm');
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  fail = true;
  await page.getByRole('button', { name: 'Replace caption version' }).click();
  await expect(page.getByRole('alert')).toContainText('subtitles');
  await expect(page.locator('video')).toHaveAttribute('data-instance', 'keep');
  fail = false;
  text = 'Restored English caption';
  await page.getByRole('button', { name: 'Retry subtitles' }).click();
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'Restored English caption' }]);
  await expect(page.locator('video')).toHaveAttribute('data-instance', 'keep');
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  await expect(page.getByRole('alert')).toHaveCount(0);
  await page.getByRole('button', { name: 'Remove captions' }).click();
  await expect(page.locator('video track')).toHaveCount(0);
  await expect.poll(() => modes(page)).toEqual([]);
  await expect(page.locator('video')).toHaveAttribute('data-instance', 'keep');
  text = 'Caption after removal and restore';
  await page.getByRole('button', { name: 'Restore captions' }).click();
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text }]);
  await expect(page.locator('video')).toHaveAttribute('data-instance', 'keep');
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
});

test('direct caption default wins among direct sources even when YouTube is first', async ({ page }) => {
  await setup(page, { query: '?cap=multi' });
  await native(page);
  await page.getByLabel('Subtitles').selectOption('en');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(0);
  const srcs = await trackSrcs(page);
  expect(srcs.some(s => s.includes('en-b.vtt'))).toBe(true);
  expect(srcs.some(s => s.includes('en-a.vtt'))).toBe(false);
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'English caption' }]);
});

test('YouTube-only captions recreate the player with caption preferences', async ({ page }) => {
  await setup(page, { query: '?cap=ytonly' });
  await startYouTube(page);
  const countBefore = await page.evaluate(() => (window as any).mediaFake.configs.length);
  await page.getByLabel('Subtitles').selectOption('en');
  await expect.poll(() => page.evaluate(() => (window as any).mediaFake.configs.length)).toBeGreaterThan(countBefore);
  const withCaptions = await page.evaluate(() => (window as any).mediaFake.configs.at(-1));
  expect(withCaptions.cc_load_policy).toBe(1);
  expect(withCaptions.cc_lang_pref).toBe('en');
  await expect(page.locator('iframe')).toHaveCount(1);
  await expect(page.locator('video')).toHaveCount(0);
  await page.getByLabel('Subtitles').selectOption('off');
  await expect.poll(() => page.evaluate(() => (window as any).mediaFake.configs.length)).toBeGreaterThan(countBefore + 1);
  const withoutCaptions = await page.evaluate(() => (window as any).mediaFake.configs.at(-1));
  expect(withoutCaptions.cc_load_policy).toBe(0);
});

// Safari with preload="metadata" stops at readyState 1 until someone presses play. The
// recording's bytes stay gated, so nothing but these events can move the player on.
async function setupAtMetadata(page: Page, gate: Promise<void>) {
  await page.clock.install();
  await setup(page, {
    beforeNavigation: () => page.route('**/fixtures/audio-de.webm', async route => { await gate; await fulfillVideo(route); }),
    waitUntil: 'domcontentloaded',
  });
  await expect(page.getByRole('status')).toContainText('Loading recording…');
  await page.locator('video').evaluate(v => {
    Object.defineProperty(v, 'readyState', { configurable: true, value: 1 });
    v.dispatchEvent(new Event('loadedmetadata'));
  });
}

test('a browser that waits at metadata shows the controls and no error', async ({ page }) => {
  let release!: () => void;
  const gate = new Promise<void>(resolve => { release = resolve; });
  try {
    await setupAtMetadata(page, gate);
    await expect(page.getByRole('status')).toHaveCount(0);
    await page.clock.fastForward(31_000);
    await expect(page.getByRole('alert')).toHaveCount(0);
    // The cover used to take the click meant for the play button.
    expect(await page.locator('video').evaluate(v => {
      const box = v.getBoundingClientRect();
      return document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2) === v;
    })).toBe(true);
  } finally {
    release();
  }
});

test('playing from metadata still has a deadline when no frame ever arrives', async ({ page }) => {
  let release!: () => void;
  const gate = new Promise<void>(resolve => { release = resolve; });
  try {
    await setupAtMetadata(page, gate);
    await page.locator('video').evaluate(v => {
      Object.defineProperty(v, 'paused', { configurable: true, value: false });
      v.dispatchEvent(new Event('play'));
      v.dispatchEvent(new Event('waiting'));
    });
    await expect(page.getByRole('status')).toHaveText('Buffering recording…');
    await page.clock.fastForward(31_000);
    await expect(page.getByRole('alert')).toContainText('Playback has stalled.');
  } finally {
    release();
  }
});

test('no metadata at all still ends the initial loading deadline', async ({ page }) => {
  await page.clock.install();
  let release!: () => void;
  const gate = new Promise<void>(resolve => { release = resolve; });
  try {
    await setup(page, {
      beforeNavigation: () => page.route('**/fixtures/audio-de.webm', async route => { await gate; await fulfillVideo(route); }),
      waitUntil: 'domcontentloaded',
    });
    await expect(page.getByRole('status')).toContainText('Loading recording…');
    await page.clock.fastForward(31_000);
    await expect(page.getByRole('alert')).toContainText('recording couldn');
    await expect(page.locator('iframe')).toHaveCount(0);
  } finally {
    release();
  }
});

test('a seek stalled after metadata offers retry and recovers without a page reload', async ({ page }) => {
  await setup(page); await native(page);
  await seekNative(page, 6);
  await page.getByLabel('Subtitles').selectOption('en');
  await expect.poll(() => modes(page)).toEqual([{ language: 'en', cues: 1, text: 'English caption' }]);
  await page.clock.install();
  // Inject a seek that never completes while keeping the browser's real decoded
  // recording/captions. This isolates the post-metadata recovery deadline.
  await page.locator('video').evaluate(v => {
    Object.defineProperty(v, 'seeking', { configurable: true, value: true });
    v.dispatchEvent(new Event('seeking'));
  });
  await expect(page.getByRole('status')).toHaveText('Buffering recording…');
  await page.clock.fastForward(31_000);
  await expect(page.getByRole('alert')).toContainText('Playback has stalled.');
  await page.locator('video').evaluate(v => { v.dataset.instance = 'stalled'; });
  await page.getByRole('button', { name: 'Try again', exact: true }).click();
  await expect(page.locator('video')).not.toHaveAttribute('data-instance', 'stalled');
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(1);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeCloseTo(6, 0);
  await expect.poll(() => page.locator('video').evaluate(v => v.paused)).toBe(true);
  await expect(page.getByLabel('Playback source')).toHaveValue('1');
  await expect(page.getByLabel('Subtitles')).toHaveValue('en');
  await expect(page.locator('iframe')).toHaveCount(0);
});

test('pausing cancels a playback stall deadline without manufacturing a failure', async ({ page }) => {
  await setup(page); await native(page);
  await page.clock.install();
  await page.locator('video').evaluate(v => {
    Object.defineProperty(v, 'paused', { configurable: true, value: false });
    v.dispatchEvent(new Event('waiting'));
    Object.defineProperty(v, 'paused', { configurable: true, value: true });
    v.dispatchEvent(new Event('pause'));
  });
  await page.clock.fastForward(31_000);
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.getByRole('status')).toHaveCount(0);
});

test('retrying a stalled playing recording preserves the resume intent and caption choice', async ({ page }) => {
  await setup(page); await native(page);
  await seekNative(page, 6);
  await page.getByLabel('Subtitles').selectOption('en');
  await page.clock.install();
  await page.locator('video').evaluate(v => {
    Object.defineProperty(v, 'paused', { configurable: true, value: false });
    v.dispatchEvent(new Event('waiting'));
  });
  await page.clock.fastForward(31_000);
  await expect(page.getByRole('alert')).toContainText('Playback has stalled.');
  await page.getByRole('button', { name: 'Try again', exact: true }).click();
  await expect.poll(() => page.locator('video').evaluate(v => v.paused)).toBe(false);
  await expect.poll(() => page.locator('video').evaluate(v => v.currentTime)).toBeGreaterThanOrEqual(6);
  await expect(page.getByLabel('Subtitles')).toHaveValue('en');
  await expect(page.getByLabel('Spoken language')).toHaveValue('1');
  await expect(page.getByLabel('Playback source')).toHaveValue('1');
  await expect(page.getByRole('alert')).toHaveCount(0);
});

test('real resumed progress clears a stalled seek warning', async ({ page }) => {
  await setup(page); await native(page);
  await page.clock.install();
  await page.locator('video').evaluate(v => {
    Object.defineProperty(v, 'seeking', { configurable: true, value: true });
    v.dispatchEvent(new Event('seeking'));
  });
  await page.clock.fastForward(31_000);
  await expect(page.getByRole('alert')).toContainText('Playback has stalled.');
  await page.locator('video').evaluate(v => {
    delete (v as unknown as { seeking?: boolean }).seeking;
    v.dispatchEvent(new Event('seeked'));
  });
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.getByRole('status')).toHaveCount(0);
});

test('replacing a video releases the detached stream and ignores its late events', async ({ page }) => {
  await setup(page); await native(page);
  const previous = await page.locator('video').elementHandle();
  await page.getByLabel('Spoken language').selectOption('0');
  await expect.poll(() => page.locator('video').evaluate(v => v.readyState)).toBeGreaterThan(1);
  expect(await previous!.evaluate(v => ({ connected: v.isConnected, src: v.getAttribute('src'), paused: v.paused })))
    .toEqual({ connected: false, src: null, paused: true });
  await previous!.evaluate(v => { v.dispatchEvent(new Event('error')); v.dispatchEvent(new Event('waiting')); });
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.getByRole('status')).toHaveCount(0);
  await expect(page.locator('video')).toHaveAttribute('src', '/fixtures/audio-en.webm');
});
