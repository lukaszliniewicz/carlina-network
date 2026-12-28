import { expect, Page, test } from '@playwright/test';
import { readFileSync } from 'node:fs';

const recordingBytes = readFileSync(new URL('../fixtures/recording.webm', import.meta.url));
const ORIGIN = 'http://127.0.0.1:4187';
const HASH_A = 'a'.repeat(64);
const HASH_B = 'b'.repeat(64);

type ApiState = {
  revision: number;
  localizations: any[];
  requests: Array<{ method: string; path: string; body: any }>;
  fixtureRequests: string[];
  blockedExternal: string[];
  subtitle: any;
  failSubtitleSave: boolean;
};

const json = (route: any, value: unknown, status = 200) => route.fulfill({ status, json: value });

async function isolateBrowser(page: Page, withLmsApi = false): Promise<ApiState> {
  const state: ApiState = {
    revision: 7,
    localizations: [{
      id: 701,
      entity_type: 'course',
      entity_id: 42,
      language: 'pl',
      title: 'Wolność sumienia',
      description: '<p>Polski opis.</p>',
      status: 'draft',
      source_hash: HASH_A,
      revision: 1,
      is_stale: false,
    }],
    requests: [],
    fixtureRequests: [],
    blockedExternal: [],
    failSubtitleSave: false,
    subtitle: {
      course_id: 42, entity_type: 'course', entity_id: 42, language: 'pl', source_language: 'en', timeline_group: 'original', content_revision: 7,
      source_hash: HASH_A, draft_source_hash: HASH_A, draft_revision: 0, is_stale: false, target_track_id: 55,
      can_save: true, can_apply: true, source_revision_context: { track_id: 5, source_id: 6, expected_library_version_id: 77, expected_source_hash: HASH_A },
      source_cues: [{ start: 0, end: 2.5, text: 'Freedom of conscience.' }, { start: 3, end: 5.001, text: 'A second caption.\nAnother line.' }],
      draft_cues: [{ start: 0, end: 2.5, text: '' }, { start: 3, end: 5.001, text: '' }],
    },
  };

  await page.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    // React Player 3 creates the iframe before attaching the fake provider SDK.
    const youtubeHost = ['https://www.youtube.com', 'https://www.youtube-nocookie.com'].includes(url.origin);
    if (youtubeHost && url.pathname.startsWith('/embed/')) {
      await route.fulfill({ status: 200, contentType: 'text/html', body: 'YouTube fixture' });
      return;
    }
    if (url.origin !== ORIGIN) {
      state.blockedExternal.push(request.url());
      await route.abort('blockedbyclient');
      return;
    }

    if (url.pathname.startsWith('/fixtures/')) {
      state.fixtureRequests.push(url.pathname);
      if (url.pathname.endsWith('.vtt')) {
        await route.fulfill({ status: 200, contentType: 'text/vtt; charset=utf-8', body: 'WEBVTT\n\n00:00.000 --> 00:01.000\nFixture caption\n' });
      } else if (url.pathname.endsWith('.pdf')) {
        await route.fulfill({ status: 200, contentType: 'application/pdf', body: '' });
      } else {
        // Media must decode: an empty body fails the source, and the player then drops it from the choices.
        await route.fulfill({ status: 200, contentType: 'video/webm', body: recordingBytes });
      }
      return;
    }

    if (url.pathname === '/wp-json/free-library/v1/languages') {
      await json(route, [
        { language_code: 'en', english_name: 'English', youtube_code: 'en' },
        { language_code: 'pl', english_name: 'Polish', youtube_code: 'pl' },
      ]);
      return;
    }

    if (withLmsApi && url.pathname.startsWith('/wp-json/iarf-lms/v1/')) {
      const path = url.pathname.replace('/wp-json/iarf-lms/v1/', '');
      const method = request.method();
      const body = request.postData() ? (request.headers()['content-type']?.includes('application/json') ? request.postDataJSON() : request.postData()) : null;
      state.requests.push({ method, path, body });

      if (path.includes('/subtitle-workspace/')) {
        const language = path.split('/').at(-1);
        if (method === 'PUT') {
          if (state.failSubtitleSave || body.expected_draft_revision !== state.subtitle.draft_revision) return json(route, { message: 'Another editor saved this draft. Reload the saved version.' }, 409);
          state.subtitle.draft_cues = body.cues;
          state.subtitle.draft_revision += 1;
        }
        return json(route, { ...state.subtitle, language });
      }
      if (path === 'courses/42/media-uploads/file' && method === 'POST') {
        state.revision += 1;
        return json(route, { success: true, content_revision: state.revision, media_track: { id: 55 } });
      }
      if (path === 'courses/42/source-subtitle-revision' && method === 'POST') {
        state.revision += 1;
        return json(route, { success: true, content_revision: state.revision, source_hash: HASH_B, library_version_id: 78 });
      }
      if (path === 'courses/42/translation-invitations') {
        if (method === 'GET') return json(route, { invitations: [] });
        return json(route, { invite: { id: 91, course_id: 42, language: body.language, capabilities: ['target_translation'], status: 'pending', expires_at: '2027-01-01T00:00:00Z' }, token: 'x'.repeat(43) });
      }
      if (path === 'languages' && method === 'GET') {
        await json(route, [
          { language_code: 'en', english_name: 'English', native_name: 'English', youtube_code: 'en' },
          { language_code: 'pl', english_name: 'Polish', native_name: 'Polski', youtube_code: 'pl' },
          { language_code: 'de', english_name: 'German', native_name: 'Deutsch', youtube_code: 'de' },
        ]);
        return;
      }
      if (path === 'courses/42/languages' && method === 'GET') {
        await json(route, {
          content_revision: state.revision,
          languages: [
            { language: 'pl', delivery_level: 'subtitled', status: 'draft', completion_percent: 25, translator_user_id: 8, reviewer_user_id: 9 },
            { language: 'de', delivery_level: 'text', status: 'draft', completion_percent: 0, translator_user_id: 0, reviewer_user_id: 9 },
          ],
        });
        return;
      }
      if (path === 'courses/42/translation-assignees' && method === 'GET') {
        await json(route, { users: [{ id: 8, display_name: 'Translator One' }, { id: 9, display_name: 'Manager One' }] });
        return;
      }
      if (path.startsWith('courses/42/localizations') && method === 'GET') {
        const language = url.searchParams.get('language') || 'pl';
        await json(route, {
          content_revision: state.revision,
          localizations: state.localizations.filter(entry => entry.language === language),
          source_entities: [
            { entity_type: 'course', entity_id: 42, source_hash: HASH_A },
            { entity_type: 'syllabus', entity_id: 101, source_hash: HASH_B },
          ],
        });
        return;
      }
      if (path === 'courses/42/media-tracks' && method === 'GET') {
        await json(route, { content_revision: state.revision, media_tracks: [] });
        return;
      }
      const localizationMatch = path.match(/^courses\/42\/localizations\/(course|syllabus|attachment)\/(\d+)\/([^/]+)$/);
      if (localizationMatch && method === 'PUT') {
        state.revision += 1;
        const [, entityType, entityId, language] = localizationMatch;
        const existing = state.localizations.find(entry => entry.entity_type === entityType && Number(entry.entity_id) === Number(entityId) && entry.language === language);
        const saved = {
          ...(existing || {}),
          id: existing?.id || 800 + state.localizations.length,
          entity_type: entityType,
          entity_id: Number(entityId),
          language,
          title: body.title,
          description: body.description,
          source_hash: body.source_hash,
          status: existing?.status || 'draft',
          revision: Number(existing?.revision || 0) + 1,
          content_revision: state.revision,
          is_stale: false,
        };
        if (existing) Object.assign(existing, saved);
        else state.localizations.push(saved);
        await json(route, saved);
        return;
      }
      const transitionMatch = path.match(/^courses\/42\/localizations\/(course|syllabus|attachment)\/(\d+)\/([^/]+)\/transition$/);
      if (transitionMatch && method === 'POST') {
        state.revision += 1;
        const [, entityType, entityId, language] = transitionMatch;
        const existing = state.localizations.find(entry => entry.entity_type === entityType && Number(entry.entity_id) === Number(entityId) && entry.language === language);
        Object.assign(existing, { status: body.status, review_notes: body.review_notes, content_revision: state.revision, revision: Number(existing.revision) + 1 });
        await json(route, existing);
        return;
      }
      await json(route, { message: `Unhandled fixture route: ${method} ${path}` }, 500);
      return;
    }

    await route.continue();
  });

  return state;
}

test('opening and switching translation documents never saves normalized HTML or changes review states', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  state.localizations[0].status = 'approved';
  state.localizations[0].description = '<p class="imported">Polski <b>opis</b>.</p>';
  state.localizations.push({ ...state.localizations[0], id: 702, language: 'de', title: 'Gewissensfreiheit', status: 'in_review', description: '<p class="imported">Deutscher <b>Text</b>.</p>' });
  const writes = () => state.requests.filter(entry => entry.method !== 'GET');
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await expect(page.getByLabel('Translated title')).toHaveValue('Wolność sumienia');
  // Wait beyond the autosave debounce to catch programmatic editor updates.
  await page.waitForTimeout(1400);
  expect(writes()).toEqual([]);
  await page.getByLabel('Target language', { exact: true }).selectOption('de');
  await expect(page.getByLabel('Translated title')).toHaveValue('Gewissensfreiheit');
  await page.waitForTimeout(1400);
  expect(writes()).toEqual([]);
  await page.getByLabel('Target language', { exact: true }).selectOption('pl');
  await expect(page.getByLabel('Translated title')).toHaveValue('Wolność sumienia');
  await page.waitForTimeout(1400);
  expect(writes()).toEqual([]);
  expect(state.localizations.map(entry => entry.status)).toEqual(['approved', 'in_review']);
  expect(state.revision).toBe(7);
  const editor = page.locator('[contenteditable="true"]').filter({ hasText: 'Polski' });
  await editor.click();
  await editor.press('End');
  await editor.pressSequentially(' Correction');
  await expect.poll(() => writes().length).toBe(1);
  expect(writes()[0].path).toBe('courses/42/localizations/course/42/pl');
  expect(writes()[0].body.description).toContain('Correction');
  expect(writes()[0].body.expected_revision).toBe(7);
});

test('LMS translation workspace performs revisioned save/review and responsive pane switching', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });

  await expect(page.getByText('Translation workspace', { exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: '01 - First session' })).toBeVisible();
  await expect(page.getByRole('button', { name: '02 - Second session' })).toBeVisible();
  const translatedTitle = page.getByLabel('Translated title');
  await expect(translatedTitle).toHaveValue('Wolność sumienia');

  await translatedTitle.fill('Wolność sumienia — wersja poprawiona');
  const saveNowButton = page.getByRole('button', { name: 'Save draft', exact: true });
  await expect(saveNowButton).toBeEnabled();
  await saveNowButton.click();
  await expect(page.getByText('Draft saved automatically', { exact: true }).first()).toBeVisible();
  await expect(page.getByText(/revision 8/)).toBeVisible();

  const saveRequest = state.requests.find(entry => entry.method === 'PUT' && entry.path.includes('/localizations/course/42/pl'));
  expect(saveRequest?.body).toMatchObject({
    expected_revision: 7,
    source_hash: HASH_A,
    provenance: 'manual',
    title: 'Wolność sumienia — wersja poprawiona',
  });

  await page.getByRole('button', { name: 'Request review' }).click();
  await expect(page.getByText('In review', { exact: true })).toBeVisible();
  await expect(page.getByText(/revision 9/)).toBeVisible();
  const transitionRequest = state.requests.find(entry => entry.method === 'POST' && entry.path.endsWith('/transition'));
  expect(transitionRequest?.body).toMatchObject({ expected_revision: 8, source_hash: HASH_A, status: 'in_review' });

  while (await page.getByRole('button', { name: 'Dismiss Success', exact: true }).count()) await page.getByRole('button', { name: 'Dismiss Success', exact: true }).first().click();
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.getByRole('button', { name: 'Languages', exact: true })).toBeVisible();
  await page.getByRole('button', { name: 'Languages', exact: true }).click();
  await expect(page.getByRole('dialog', { name: 'Course languages' })).toBeVisible();
  await page.getByRole('button', { name: 'Close language settings' }).click();
  await page.getByRole('button', { name: 'Source', exact: true }).click();
  await expect(page.getByLabel('Source title')).toBeVisible();
  await expect(page.getByLabel('Source title')).toHaveValue('Freedom of conscience');
  await expect(translatedTitle).toBeHidden();
  await page.getByRole('button', { name: 'Target', exact: true }).click();
  await expect(translatedTitle).toBeVisible();
  expect(state.blockedExternal).toEqual([]);
});

test('LMS local player keeps independent choices within a timeline and rejects phantom media', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Exit full-screen workspace' }).click();

  const player = page.getByTestId('lms-local-player');
  const audio = player.getByLabel('Spoken language');
  const captions = player.getByLabel('Subtitles');
  const video = player.locator('video');
  await expect(audio).toHaveValue('1');
  await expect(captions).toHaveValue('pl');
  await expect(audio.locator('option')).toHaveText(['English — original', 'Polish — dubbed', 'German — dubbed']);
  await expect(player.getByText('voiceover-final-2026-08-31.mp4')).toHaveCount(0);
  await expect(player.getByText('internal-track-3')).toHaveCount(0);
  await expect(video).toHaveAttribute('src', '/fixtures/dub-pl.mp4');
  await expect(video.locator('track')).toHaveCount(2);

  await video.evaluate(node => node.setAttribute('data-player-instance', 'original'));
  await captions.selectOption('en');
  await expect(video).toHaveAttribute('data-player-instance', 'original');
  await audio.selectOption('0');
  await expect(captions).toHaveValue('en');
  await expect(video).toHaveAttribute('src', '/fixtures/main-en.mp4');

  await audio.selectOption('2');
  await expect(video).toHaveAttribute('src', '/fixtures/dub-de.mp4');
  await expect(captions).toHaveValue('off');
  await expect(captions.locator('option')).toHaveCount(2);
  await expect(page.getByTestId('lms-empty-player').locator('video, iframe')).toHaveCount(0);
  expect(state.blockedExternal).toEqual([]);
});

test('LMS player defaults to canonical subtitles and retains explicit YouTube switching', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Exit full-screen workspace' }).click();

  const player = page.getByTestId('lms-youtube-player');
  const subtitles = player.getByLabel('Subtitles');
  const source = player.getByLabel('Playback source');
  await expect(source).toHaveValue('1');
  await expect(player.locator('iframe')).toHaveCount(0);
  await expect.poll(() => state.fixtureRequests).toContain('/fixtures/youtube-backup.mp4');
  // The automatic combination uses native VTT; YouTube remains an explicit choice.
  await source.selectOption('0');
  await expect(source).toHaveValue('0');
  await expect(source.locator('option')).toHaveText(['YouTube', 'Example player (Google Drive)']);
  await expect(subtitles).toHaveValue('pl');
  await expect(player.getByRole('button', { name: 'Use Example player for exact Polish subtitles' })).toBeVisible();
  // The YouTube player loads on the press alone.
  await player.getByRole('button', { name: /^Play video/ }).click();
  await expect.poll(() => page.evaluate(() => window.__lmsYoutubePlayerConfigs.at(-1))).toMatchObject({
    videoId: 'ENGLISH0001',
    playerVars: { cc_load_policy: 1, cc_lang_pref: 'pl', hl: 'pl' },
  });
  await expect(player.locator('video')).toHaveCount(0);
  await expect(player.locator('iframe')).toHaveAttribute('referrerpolicy', 'strict-origin-when-cross-origin');

  await subtitles.selectOption('off');
  await expect.poll(() => page.evaluate(() => window.__lmsYoutubePlayerConfigs.length)).toBe(2);
  await expect.poll(() => page.evaluate(() => window.__lmsYoutubePlayerConfigs.at(-1))).toMatchObject({
    videoId: 'ENGLISH0001',
    playerVars: { start: 42 },
  });
  // The adapter avoids a redundant seek when the provider already starts at 42.
  await expect.poll(() => player.locator('youtube-video').evaluate(element => (element as HTMLElement & { currentTime: number }).currentTime)).toBe(42);
  await expect.poll(() => page.evaluate(() => window.__lmsYoutubePlayerEvents)).toContain('play');
  await expect(player.getByRole('status')).toBeHidden();

  await subtitles.selectOption('de');
  await expect(source).toHaveValue('1');
  const nativeVideo = player.locator('video');
  await expect(nativeVideo).toHaveAttribute('src', '/fixtures/youtube-backup.mp4');
  await expect(nativeVideo).toHaveAttribute('preload', 'metadata');
  await expect(nativeVideo.locator('track')).toHaveCount(3);
  await expect(nativeVideo.locator('track[srclang="de"]')).toHaveAttribute('default', '');
  await expect.poll(() => state.fixtureRequests).toContain('/fixtures/youtube-backup.mp4');
  await expect(player.locator('iframe')).toHaveCount(0);
  expect(state.blockedExternal).toEqual([]);
});

test('failed native recordings explain the failure and allow retry or another source', async ({ page }, testInfo) => {
  await isolateBrowser(page, true);
  let failedRequests = 0;
  await page.route('**/fixtures/youtube-backup.mp4', async route => {
    failedRequests += 1;
    await route.fulfill({ status: 404, contentType: 'application/json', body: '{"code":"file_not_found"}', headers: { 'Cache-Control': 'no-store' } });
  });
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Exit full-screen workspace' }).click();
  const player = page.getByTestId('lms-youtube-player');
  await player.getByLabel('Playback source').selectOption('1');
  await expect(player.getByRole('alert')).toContainText('The recording couldn’t be loaded.');
  await expect(player.getByRole('status')).toHaveCount(0);
  const beforeRetry = failedRequests;
  await player.getByRole('button', { name: 'Try again', exact: true }).click();
  await expect.poll(() => failedRequests).toBeGreaterThan(beforeRetry);
  await expect(player.getByRole('alert')).toBeVisible();
  await player.screenshot({ path: testInfo.outputPath('recording-load-error.png') });
  await player.getByLabel('Playback source').selectOption('0');
  await expect(player.locator('iframe')).toBeVisible();
  await expect(player.getByRole('alert')).toHaveCount(0);
});

test('course language choice uses an explanatory modal instead of a dense header selector', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Exit full-screen workspace' }).click();

  const control = page.getByTestId('course-language-control');
  await control.getByRole('button', { name: 'Course language: English' }).click();
  const dialog = page.getByRole('dialog', { name: 'Course language' });
  await expect(dialog).toBeVisible();
  await expect(dialog.getByText('This sets the default for translated text, spoken audio, and subtitles.')).toBeVisible();
  await expect(dialog.getByText('Inside each session, you can still combine any available spoken language and subtitles independently.')).toBeVisible();
  await dialog.getByText('German', { exact: true }).click();
  await expect(dialog.getByRole('radio', { name: /German/ })).toBeChecked();
  await dialog.getByRole('button', { name: 'Use German' }).click();
  await expect(control.getByRole('button', { name: 'Course language: German' })).toBeVisible();
  await expect(dialog).toBeHidden();

  await page.setViewportSize({ width: 390, height: 844 });
  await control.getByRole('button', { name: 'Course language: German' }).click();
  const mobileDialog = page.getByRole('dialog', { name: 'Course language' });
  const box = await mobileDialog.boundingBox();
  expect(box).not.toBeNull();
  expect(box!.x).toBeGreaterThanOrEqual(16);
  expect(box!.y).toBeGreaterThanOrEqual(16);
  expect(box!.x + box!.width).toBeLessThanOrEqual(374);
  expect(box!.y + box!.height).toBeLessThanOrEqual(828);
  await mobileDialog.getByRole('button', { name: 'Close course language dialog' }).click();
  expect(state.blockedExternal).toEqual([]);
});

test('Library players initialize locale, preserve same-timeline position, and suppress phantom providers', async ({ page }) => {
  const state = await isolateBrowser(page);
  await page.goto('/library.html', { waitUntil: 'domcontentloaded' });

  const youtubePlayer = page.getByTestId('library-youtube-player');
  const youtubeAudio = youtubePlayer.getByLabel('Audio');
  const youtubeCaptions = youtubePlayer.getByLabel('Captions');
  await expect(youtubeAudio).toHaveValue('1');
  await expect(youtubeCaptions).toHaveValue('pl');
  await expect.poll(() => page.evaluate(() => window.__youtubePlayerConfigs.at(-1))).toMatchObject({
    videoId: 'POLISH00001',
    playerVars: { cc_load_policy: 1, cc_lang_pref: 'pl', hl: 'pl' },
  });

  await youtubeAudio.selectOption('0');
  await expect(youtubeCaptions).toHaveValue('pl');
  await expect.poll(() => page.evaluate(() => window.__youtubePlayerConfigs.at(-1))).toMatchObject({
    videoId: 'ENGLISH0001',
    playerVars: { cc_load_policy: 1, cc_lang_pref: 'pl' },
  });
  await expect.poll(() => page.evaluate(() => window.__youtubePlayerEvents)).toContain('seek:42');

  await youtubeCaptions.selectOption('off');
  await expect.poll(() => page.evaluate(() => window.__youtubePlayerConfigs.at(-1)?.playerVars)).not.toHaveProperty('cc_lang_pref');

  const localPlayer = page.getByTestId('library-local-player');
  await expect(localPlayer.getByLabel('Audio')).toHaveValue('1');
  await expect(localPlayer.getByLabel('Captions')).toHaveValue('pl');
  await expect(localPlayer.locator('video')).toHaveAttribute('src', '/fixtures/library-pl.mp4');
  await expect(page.getByTestId('library-empty-player').locator('#watch-section, video, iframe')).toHaveCount(0);

  expect(state.blockedExternal.filter(url => !url.startsWith('https://fonts.googleapis.com/'))).toEqual([]);
});

test('Library translation editor exposes side-by-side metadata and localized media handoff', async ({ page }) => {
  const state = await isolateBrowser(page);
  await page.goto('/library.html', { waitUntil: 'domcontentloaded' });

  const editor = page.getByTestId('library-localization-editor');
  const disclosure = editor.getByRole('button', { name: /Catalogue text translations/ });
  await expect(disclosure).toHaveAttribute('aria-expanded', 'false');
  await disclosure.click();
  await expect(disclosure).toHaveAttribute('aria-expanded', 'true');
  await expect(editor.getByText('Congress keynote: Freedom of conscience', { exact: true })).toBeVisible();
  await expect(editor.getByLabel('Translated title')).toHaveValue('Wykład kongresowy: Wolność sumienia');
  await expect(editor.getByText('Subtitles, transcripts & voiceover video', { exact: true })).toBeVisible();

  await editor.getByRole('button', { name: 'Open media & content' }).click();
  await expect(page.getByTestId('library-media-opened')).toBeVisible();

  await page.setViewportSize({ width: 390, height: 844 });
  await expect(editor.getByText('Congress keynote: Freedom of conscience', { exact: true })).toBeVisible();
  await expect(editor.getByLabel('Translated title')).toBeVisible();
  expect(state.blockedExternal.filter(url => !url.startsWith('https://fonts.googleapis.com/'))).toEqual([]);
});


test('subtitle workspace saves shared cue drafts, reloads them, and applies through the course media pipeline', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Subtitles', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Subtitle correction & translation' });
  await dialog.getByLabel('Subtitle cue 1', { exact: true }).fill('Wolność sumienia.');
  await dialog.getByLabel('Subtitle cue 2', { exact: true }).fill('Drugi napis.');
  await dialog.getByRole('button', { name: 'Save subtitle draft' }).click();
  await expect(dialog.getByRole('status')).toContainText('Shared draft 1 saved');
  const write = state.requests.find(entry => entry.path.includes('/subtitle-workspace/') && entry.method === 'PUT');
  expect(write?.body.expected_draft_revision).toBe(0);
  expect(write?.body.expected_source_hash).toBe(HASH_A);
  expect(write?.body.cues[1].end).toBe(5.001);
  await dialog.getByRole('button', { name: 'Close subtitle workspace' }).click();
  await page.getByRole('button', { name: 'Subtitles', exact: true }).click();
  await expect(dialog.getByLabel('Subtitle cue 1', { exact: true })).toHaveValue('Wolność sumienia.');
  await dialog.getByRole('button', { name: 'Apply to course', exact: true }).click();
  await page.getByRole('dialog', { name: 'Apply translated subtitles?' }).getByRole('button', { name: 'Apply to course' }).click();
  await expect(dialog.getByRole('button', { name: 'Applied to course' })).toBeVisible();
  const applied = state.requests.find(entry => entry.path.endsWith('/media-uploads/file'));
  expect(applied?.body).toContain('Wolność sumienia.');
  expect(applied?.body).toContain('00:00:05.001');
  expect(state.requests.some(entry => entry.path.includes('publication') && entry.method === 'POST')).toBe(false);
  while (await page.getByRole('button', { name: 'Dismiss Success', exact: true }).count()) await page.getByRole('button', { name: 'Dismiss Success', exact: true }).first().click();
  await page.screenshot({ path: 'e2e/test-results/subtitle-workspace-desktop.png' });
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(dialog.getByLabel('Subtitle cue 1', { exact: true })).toBeVisible();
  expect(await dialog.evaluate(element => element.scrollWidth <= window.innerWidth)).toBe(true);
  await page.screenshot({ path: 'e2e/test-results/subtitle-workspace-mobile.png' });
});

test('subtitle save conflict preserves edits and translator cannot apply or grant source access', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  state.subtitle.can_apply = false;
  state.failSubtitleSave = true;
  await page.goto('/lms.html?role=translator', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Subtitles', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Subtitle correction & translation' });
  await dialog.getByLabel('Subtitle cue 1', { exact: true }).fill('Unsaved work must survive');
  await dialog.getByRole('button', { name: 'Save subtitle draft' }).click();
  await expect(dialog.getByRole('alert')).toContainText('Another editor saved this draft');
  await expect(dialog.getByLabel('Subtitle cue 1', { exact: true })).toHaveValue('Unsaved work must survive');
  await expect(dialog.getByRole('button', { name: 'Apply to course' })).toHaveCount(0);
  await expect(dialog.getByLabel('Subtitle editing language').locator('option')).toHaveCount(1);
  await dialog.getByRole('button', { name: 'Close subtitle workspace' }).click();
  await page.getByRole('alertdialog', { name: 'Leave unsaved subtitle edits?' }).getByRole('button', { name: 'Keep editing' }).click();
  await expect(dialog.getByLabel('Subtitle cue 1', { exact: true })).toHaveValue('Unsaved work must survive');
});

test('sharing is discoverable from the translation toolbar and preserves the invitation secret on copy failure', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  await page.addInitScript(() => Object.defineProperty(navigator, 'clipboard', { value: { writeText: async () => { throw new Error('Clipboard unavailable'); } } }));
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Share workspace', exact: true }).click();
  await page.getByLabel('Invitation target language').selectOption('pl');
  await page.getByLabel('Invitation recipient').selectOption({ label: 'Translator One' });
  await page.getByRole('button', { name: 'Create invitation', exact: true }).click();
  await page.getByRole('button', { name: 'Copy invitation link', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Copy invitation link', exact: true })).toBeVisible();
  await expect(page.getByLabel('Invitation link for manual copying')).toHaveValue(/#translator-invite=x{43}$/);
  expect(state.requests.find(entry => entry.path.endsWith('translation-invitations') && entry.method === 'POST')?.body.language).toBe('pl');
});


test('source corrections use the scoped replacement endpoint and preserve cue timing', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  state.subtitle.draft_cues = structuredClone(state.subtitle.source_cues);
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Subtitles', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Subtitle correction & translation' });
  await dialog.getByLabel('Subtitle editing language').selectOption('source');
  await dialog.getByLabel('Subtitle cue 1', { exact: true }).fill('Corrected source wording.');
  await dialog.getByRole('button', { name: 'Apply to course', exact: true }).click();
  await page.getByRole('dialog', { name: 'Apply source correction?' }).getByRole('button', { name: 'Apply to course' }).click();
  await expect(dialog.getByRole('button', { name: 'Applied to course' })).toBeVisible();
  const applied = state.requests.find(entry => entry.path.endsWith('/source-subtitle-revision'));
  expect(applied?.body).toContain('Corrected source wording.');
  expect(applied?.body).toContain('00:00:05.001');
  expect(state.requests.some(entry => entry.path.endsWith('/media-uploads/file'))).toBe(false);
});

test('stale subtitle drafts and imports with changed timing cannot silently replace current cues', async ({ page }) => {
  const state = await isolateBrowser(page, true);
  state.subtitle.is_stale = true;
  state.subtitle.draft_revision = 4;
  state.subtitle.draft_cues[0].text = 'Older translation';
  await page.goto('/lms.html', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Subtitles', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Subtitle correction & translation' });
  await expect(dialog.getByLabel('Subtitle cue 1', { exact: true })).toBeDisabled();
  await expect(dialog.getByRole('button', { name: 'Save subtitle draft' })).toBeDisabled();
  await dialog.getByRole('button', { name: 'Start from current subtitles' }).click();
  await page.getByRole('dialog', { name: 'Start from current subtitles?' }).getByRole('button', { name: 'Start new draft' }).click();
  await expect(dialog.getByLabel('Subtitle cue 1', { exact: true })).toHaveValue('');
  await dialog.getByLabel('Import subtitle text').setInputFiles({ name: 'wrong-timeline.vtt', mimeType: 'text/vtt', buffer: Buffer.from('WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nWrong timing\n') });
  await expect(dialog.getByRole('alert').filter({ hasText: 'wording-only import must preserve cue count and timing' })).toBeVisible();
  await expect(dialog.getByLabel('Subtitle cue 1', { exact: true })).toHaveValue('');
  expect(state.requests.some(entry => entry.path.includes('/subtitle-workspace/') && entry.method === 'PUT')).toBe(false);
});


test('session recording editor replaces the exact draft track and retains entries after failure', async ({ page }, testInfo) => {
  await isolateBrowser(page, true);
  const track = { id: 88, label: 'Session original', sort_order: 4, is_default: true, source_hash: HASH_A, entity_type: 'syllabus', entity_id: 101, role: 'main', language_code: 'en', timeline_group: 'session-101', readiness_status: 'ready', sources: [{ id: 96, library_version_id: 894, provider: 'google_drive', readiness_status: 'ready', is_default: true }] };
  let revision = 7;
  let fail = true;
  const writes: any[] = [];
  await page.route(/\/courses\/42\/media-tracks(?:\?|$)/, route => json(route, { content_revision: revision, media_tracks: [track] }));
  await page.route(/\/courses\/42\/media-uploads\/youtube\/link(?:\?|$)/, async route => {
    writes.push(route.request().postDataJSON());
    if (fail) return json(route, { message: 'Provider temporarily unavailable.' }, 503);
    revision += 1;
    return json(route, { success: true, library_version_id: 999, content_revision: revision, media_track: { ...track, sources: [{ library_version_id: 999, provider: 'youtube', readiness_status: 'ready', is_default: true }] } });
  });
  await page.goto('/lms.html?workspace=recording');
  await page.getByRole('button', { name: 'Manage recording', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Session recording', exact: true });
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText('Learners keep the published recording');
  await dialog.getByRole('button', { name: 'Replace recording', exact: true }).click();
  await dialog.getByLabel('YouTube URL or video ID').fill('https://youtu.be/5IJ-jvUaUvs');
  await expect(dialog.getByRole('button', { name: 'Replace in draft', exact: true })).toBeDisabled();
  await dialog.getByRole('checkbox', { name: /same edit and timing/ }).check();
  await dialog.getByRole('button', { name: 'Replace in draft', exact: true }).click();
  await expect(page.getByText('Provider temporarily unavailable.', { exact: true })).toBeVisible();
  await expect(dialog.getByLabel('YouTube URL or video ID')).toHaveValue('https://youtu.be/5IJ-jvUaUvs');
  expect(writes[0]).toMatchObject({ track_id: 88, entity_type: 'syllabus', entity_id: 101, role: 'main', language: 'en', timeline_group: 'session-101', replace_sources: true, same_timing: true, expected_revision: 7, provider_ref: '5IJ-jvUaUvs' });
  await page.setViewportSize({ width: 390, height: 844 });
  await dialog.screenshot({ path: testInfo.outputPath('recording-editor-mobile.png') });
  await dialog.getByRole('alert').scrollIntoViewIfNeeded();
  await dialog.screenshot({ path: testInfo.outputPath('recording-editor-mobile-error.png') });
  expect(await dialog.evaluate(node => node.scrollWidth <= node.clientWidth + 1)).toBe(true);
  fail = false;
  await dialog.getByRole('button', { name: 'Replace in draft', exact: true }).click();
  await expect(dialog.getByRole('button', { name: 'Replace in draft', exact: true })).toHaveCount(0);
  await expect(page.getByText('Recording replaced in the draft. Publish the course changes when ready.', { exact: true })).toBeVisible();
  await expect(dialog.getByRole('link', { name: 'Review and publish course changes' })).toHaveAttribute('href', /manage\/overview/);
  let libraryWrite: any;
  await page.route(/\/courses\/42\/media-tracks\/88(?:\?|$)/, async route => {
    libraryWrite = route.request().postDataJSON();
    return json(route, { content_revision: ++revision, media_track: track });
  });
  await dialog.getByRole('button', { name: 'Replace recording', exact: true }).click();
  await dialog.getByRole('checkbox', { name: /same edit and timing/ }).check();
  await dialog.getByRole('button', { name: 'Existing Library version', exact: true }).click();
  await dialog.getByLabel('Library version ID').fill('999');
  await dialog.getByRole('button', { name: 'Replace in draft', exact: true }).click();
  await expect.poll(() => libraryWrite).toMatchObject({ expected_revision: 8, label: 'Session original', sort_order: 4, is_default: true, source_hash: HASH_A, sources: [{ library_version_id: 999, readiness_status: 'ready', is_default: true }] });

  await dialog.getByRole('button', { name: 'Done', exact: true }).click();
  await expect(dialog).toHaveCount(0);
});
