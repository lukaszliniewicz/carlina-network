import { expect, test } from '@playwright/test';

for (const mobile of [false, true]) {
  test(`session subtitles use working tracks and preserve unsaved text (${mobile ? 'phone' : 'desktop'})`, async ({ page }) => {
    if (mobile) await page.setViewportSize({ width: 390, height: 844 });
    let revision = 25;
    let uploads = 0;
    let removals = 0;
    let rejectUpload = false;
    const tracks = [
      { id: 300, entity_type: 'syllabus', entity_id: 121, role: 'main', language_code: 'en', timeline_group: 'course-42-session-121', is_default: true, readiness_status: 'ready', sources: [{ id: 90, provider: 'youtube', provider_ref: '5IJ-jvUaUvs', is_default: true, readiness_status: 'ready' }] },
      ...['en', 'de'].map((language, index) => ({ id: 301 + index, entity_type: 'syllabus', entity_id: 121, role: 'subtitle', language_code: language, timeline_group: 'course-42-session-121', readiness_status: 'ready', label: `Session 1 ${language}.vtt`, sources: [{ id: 91 + index, library_version_id: 901 + index, provider: 'local', name: `Session 1 ${language}.vtt`, url: `/fixtures/${language}.vtt`, is_default: true, readiness_status: 'ready' }] })),
    ];
    const course = () => ({
      id: 42, title: 'Free Religion — creator workspace', slug: '42', type: 'live', status: 'published', publication_state: 'published', sync_state: 'dirty', description: '<p>Saved course description.</p>', source_language: 'en', content_revision: revision, published_revision: 16,
      contributors: [{ library_author_id: 51, name: 'Pascal', role: 'instructor', is_primary: true }], organisers: [], course_materials: [],
      syllabus: [{ id: 121, title: 'A Rebellion of the Mind', description: '<p>Session introduction.</p>', file_version_id: 897, youtube_id: '5IJ-jvUaUvs', subtitle_version_id: null, subtitle_gdrive_id: '', subtitle_language: 'en', contributors: [], attachments: [], occurrences: [] }],
      media_tracks: tracks,
      feature_flags: { async_publication: true, localization_editor: true }, capabilities: { can_manage_course: true, can_publish: true },
    });
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
      if (url.pathname === '/wp-json/iarf-lms/v1/courses/42') return route.fulfill({ json: course() });
      if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/media-tracks') return route.fulfill({ json: { media_tracks: tracks, content_revision: revision } });
      if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/media-uploads/file') {
        const body = route.request().postData() || '';
        expect(body).toContain('name="track_id"\r\n\r\n301');
        expect(body).toContain('name="timeline_group"\r\n\r\ncourse-42-session-121');
        expect(body).toContain('name="language"\r\n\r\nen');
        expect(body).toContain(`name="expected_revision"\r\n\r\n${revision}`);
        expect(body).not.toContain('name="replace_sources"');
        if (rejectUpload) return route.fulfill({ status: 409, json: { message: 'Another editor changed the subtitles. Reload and try again.' } });
        uploads++;
        revision++;
        Object.assign(tracks[1].sources[0], { name: 'replacement.vtt', library_version_id: 950 });
        return route.fulfill({ json: { success: true, library_version_id: 950, content_revision: revision, media_track: tracks[1], library_version: { id: 950 } } });
      }
      if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/media-tracks/302') {
        expect(route.request().method()).toBe('DELETE');
        expect(route.request().postDataJSON()).toEqual({ expected_revision: revision });
        removals++; revision++; tracks.splice(2, 1);
        return route.fulfill({ json: { success: true, content_revision: revision } });
      }
      if (url.pathname === '/wp-json/iarf-lms/v1/settings') return route.fulfill({ json: { async_publication_enabled: true, localization_editor_enabled: true } });
      if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
      return route.continue();
    });
    await page.goto('/lms.html?workspace=manage');
    await expect(page.getByText('Unpublished changes · saved edits are not live yet')).toBeVisible();
    if (mobile) await page.getByRole('button', { name: 'Open management navigation' }).click();
    await page.getByRole('link', { name: 'Plan & sessions', exact: true }).click();
    await page.getByText('A Rebellion of the Mind', { exact: true }).click();
    const session = page.locator('input[name="items.0.title"]');
    await expect(session).toBeVisible();
    await expect(page.getByText('Session instructors / leaders', { exact: true })).toHaveCount(0);
    await page.getByRole('button', { name: 'Recording', exact: true }).click();
    const subtitles = page.getByRole('region', { name: 'Subtitles', exact: true });
    await expect(subtitles.getByText('Session 1 en.vtt')).toBeVisible();
    await expect(subtitles.getByText('Session 1 de.vtt')).toBeVisible();
    await expect(subtitles.getByRole('link', { name: 'View English subtitles' })).toHaveAttribute('href', '/fixtures/en.vtt');
    await session.fill('Unsaved session title');
    await subtitles.getByLabel('Replace English subtitles').setInputFiles({ name: 'replacement.vtt', mimeType: 'text/vtt', buffer: Buffer.from('WEBVTT\n\n00:00.000 --> 00:01.000\nNew words\n') });
    await expect(subtitles.getByRole('status')).toContainText('replaced in the draft');
    await expect(session).toHaveValue('Unsaved session title');
    await expect(subtitles.getByText('replacement.vtt')).toBeVisible();
    expect(uploads).toBe(1);
    await subtitles.getByRole('button', { name: 'Remove German subtitles' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Keep', exact: false }).count().then(async count => {
      if (count) await page.getByRole('alertdialog').getByRole('button', { name: 'Keep', exact: false }).click();
      else await page.getByRole('alertdialog').getByRole('button', { name: 'Cancel', exact: true }).click();
    });
    expect(removals).toBe(0);
    await subtitles.getByRole('button', { name: 'Remove German subtitles' }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'Remove subtitles', exact: true }).click();
    await expect(subtitles.getByText('Session 1 de.vtt')).toHaveCount(0);
    await expect(subtitles.getByText('replacement.vtt')).toBeVisible();
    expect(removals).toBe(1);
    rejectUpload = true;
    await subtitles.getByLabel('Replace English subtitles').setInputFiles({ name: 'conflict.vtt', mimeType: 'text/vtt', buffer: Buffer.from('WEBVTT\n\n00:00.000 --> 00:01.000\nConflict\n') });
    await expect(subtitles.getByRole('alert')).toContainText('Another editor');
    await expect(subtitles.getByText('replacement.vtt')).toBeVisible();
    await expect(session).toHaveValue('Unsaved session title');
    await subtitles.scrollIntoViewIfNeeded();
    await page.screenshot({ path: `e2e/test-results/creator-subtitles-${mobile ? 'phone' : 'desktop'}.png` });
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(mobile ? 390 : 1440);
  });
}

for (const customCredit of [false, true]) {
  test(`saving details stays in place and preserves session credit choices (${customCredit ? 'custom credit' : 'two contributors'})`, async ({ page }) => {
    let title = 'Creator workspace';
    let revision = 7;
    const roster = [{ library_author_id: 51, name: 'Pascal', role: 'instructor', is_primary: true }];
    if (!customCredit) roster.push({ library_author_id: 52, name: 'Alex', role: 'instructor', is_primary: false });
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.origin !== 'http://127.0.0.1:4187') return route.abort();
      if (url.pathname === '/wp-json/iarf-lms/v1/courses/42') {
        if (route.request().method() === 'PUT') {
          expect(route.request().postDataJSON().expected_revision).toBe(revision);
          title = route.request().postDataJSON().title; revision++;
          return route.fulfill({ json: { success: true, content_revision: revision } });
        }
        return route.fulfill({ json: {
          id: 42, title, slug: '42', type: 'live', status: 'draft', description: '<p>Saved description</p>', source_language: 'en', content_revision: revision,
          contributors: roster, organisers: [], course_materials: [], instructor_id: 1,
          syllabus: [{ id: 121, title: 'First session', description: '', attachments: [], occurrences: [], contributors: customCredit ? [{ library_author_id: 51, name: 'Pascal', role: 'host', display_name: 'Session chair' }] : [] }],
          feature_flags: { async_publication: true }, capabilities: { can_manage_course: true, can_publish: true },
        } });
      }
      if (url.pathname === '/wp-json/iarf-lms/v1/courses/42/media-tracks') return route.fulfill({ json: { media_tracks: [], content_revision: revision } });
      if (url.pathname === '/wp-json/iarf-lms/v1/settings') return route.fulfill({ json: { async_publication_enabled: true } });
      if (url.pathname.startsWith('/wp-json/')) return route.fulfill({ json: [] });
      return route.continue();
    });
    await page.goto('/lms.html?workspace=manage');
    await page.locator('input[name="title"]').fill('Renamed course');
    await page.getByRole('button', { name: 'Save details', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Renamed course', exact: true })).toBeVisible();
    await expect(page.locator('input[name="title"]')).toHaveValue('Renamed course');
    await expect(page.getByRole('button', { name: 'Save details', exact: true })).toBeVisible();
    expect(revision).toBe(8);
    await page.screenshot({ path: `e2e/test-results/creator-details-${customCredit}.png` });
    await page.getByRole('link', { name: 'Plan & sessions', exact: true }).click();
    await page.getByRole('button', { name: 'First session', exact: true }).focus();
    await page.keyboard.press('Enter');
    await page.getByRole('button', { name: 'Cover and instructors', exact: true }).click();
    await expect(page.getByText('Session instructors / leaders', { exact: true })).toBeVisible();
    if (customCredit) await expect(page.locator('input[name="items.0.contributors.0.display_name"]')).toHaveValue('Session chair');
    await page.getByRole('link', { name: 'Settings', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Save settings', exact: true })).toBeVisible();
    await page.screenshot({ path: `e2e/test-results/creator-settings-${customCredit}.png` });
  });
}
