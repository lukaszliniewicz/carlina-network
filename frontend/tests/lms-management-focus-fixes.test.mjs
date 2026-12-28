import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { translationWorkspaceSource } from './helpers/translation-workspace-source.mjs';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const read = (relativePath) => readFileSync(new URL(`../${relativePath}`, import.meta.url), 'utf8');

test('provider handoffs get a bounded verification timeout without hiding account warnings', () => {
    const client = read('src/api/client.ts');
    const api = read('src/api/lms.ts');
    assert.match(client, /PROVIDER_MEDIA_TIMEOUT_MS = 120 \* 1000/);
    // Only a background request stays quiet, and only about the connection: an expired
    // session or a pending approval is still announced.
    assert.match(client, /const background = isSilentRequest\(error\.config\) \|\|/);
    assert.match(client, /!\(background && \['offline', 'timeout'\]\.includes\(failure\.kind\)\)/);
    assert.equal((api.match(/timeout: PROVIDER_MEDIA_TIMEOUT_MS/g) || []).length, 6);
});

test('silent polling keeps failures visible with an explicit refresh action', () => {
    const hook = read('src/features/lms/pages/CourseWizard/components/useCoursePublication.ts');
    const panel = read('src/features/lms/pages/CourseWizard/components/CoursePublicationPanel.tsx');
    assert.match(
        hook,
        /query\.state\.error \? PUBLICATION_FAST_POLL_ERROR_MS : PUBLICATION_FAST_POLL_MS/,
    );
    assert.match(
        hook,
        /query\.state\.error\s*\? CAPTION_SYNC_SLOW_POLL_ERROR_MS\s*: CAPTION_SYNC_SLOW_POLL_MS/,
    );
    assert.match(hook, /publicationRefreshError/);
    assert.match(panel, /refreshError && \(\s*<div\s+role="status"/);
    assert.match(panel, /Refresh status/);
});

test('subtitle replacements refresh caption elements and retain orphaned recording timelines', () => {
    const player = read('src/features/lms/components/LocalizedMediaPlayer.tsx');
    assert.match(player, /captionResourceKey/);
    assert.match(player, /key=\{`\$\{captionKeyFor\(track\)\}:\$\{captionRetries/);
    const panel = read('src/features/lms/pages/CourseWizard/components/SessionSubtitles.tsx');
    assert.match(panel, /\[\.\.\.recordings, \.\.\.subtitles\]/);
    const workspace = read('src/features/lms/pages/CourseWizard/components/SubtitleWorkspace.tsx');
    assert.match(workspace, /availableTimelines.length \? availableTimelines : \['original'\]/);
    assert.match(workspace, /canonicalTrack\?\.timeline_group \|\| timelines\[0\]/);
});

test('media uploads bypass the default API timeout so large files do not toast', () => {
    const api = read('src/api/lms.ts');
    assert.match(api, /UPLOAD_REQUEST_TIMEOUT_MS/);
    assert.match(api, /media-uploads\/file[\s\S]*?timeout: UPLOAD_REQUEST_TIMEOUT_MS/);
    assert.match(api, /source-subtitle-revision[\s\S]*?timeout: UPLOAD_REQUEST_TIMEOUT_MS/);
    assert.match(api, /default API timeout would otherwise abort large files/);
});

test('background polling skips the global timeout toast and stays bounded', () => {
    const client = read('src/api/client.ts');
    assert.match(client, /IARF_SILENT_REQUEST_HEADER/);
    assert.match(client, /silentRequestConfig/);
    assert.match(client, /isSilentRequest\(error\.config\)/);
    assert.match(client, /PUBLICATION_POLL_TIMEOUT_MS/);

    const api = read('src/api/lms.ts');
    assert.match(api, /export const getCoursePublicationRequest/);
    assert.match(
        api,
        /revisionId: string \| number,\s*options\?: \{ silent\?: boolean; timeout\?: number \}/,
    );
    assert.match(api, /silentRequestConfig\(options\.timeout \?\? PUBLICATION_POLL_TIMEOUT_MS\)/);

    const publicationHook = read(
        'src/features/lms/pages/CourseWizard/components/useCoursePublication.ts',
    );
    assert.match(
        publicationHook,
        /getCoursePublicationRequest\(course\.id, publicationRevisionId, \{ silent: true \}\)/,
    );
    assert.match(publicationHook, /retry: false/);
    assert.match(publicationHook, /refetchOnWindowFocus: false/);
    assert.match(publicationHook, /refetchOnReconnect: false/);
});

test('session subtitles reuse the shared media cache without forced refetch storms', () => {
    const subtitles = read('src/features/lms/pages/CourseWizard/components/SessionSubtitles.tsx');
    assert.match(subtitles, /getCourseMediaTracks\(courseId, \{ silent: true \}\)/);
    assert.doesNotMatch(subtitles, /refetchOnMount: 'always'/);
    assert.match(subtitles, /refetchOnWindowFocus: false/);
    assert.match(subtitles, /timelines\.includes\(selectedTimeline\)/);
    assert.match(subtitles, /vanished timeline/);
    assert.match(subtitles, /onClick=\{\(\) => void query\.refetch\(\)\}/);
});

test('API errors stay actionable and keep caller fallbacks', () => {
    const errors = read('src/shared/utils/errors.ts');
    assert.match(errors, /getApiFailure/);
    assert.match(errors, /failure\.kind === 'timeout'/);
    assert.match(errors, /timed out before the server answered/);
    assert.match(errors, /Check the current upload or publication status before retrying a write/);
    assert.match(errors, /failure\.kind === 'offline'/);
});

test('player failure belongs to the current physical resource generation', () => {
    const player = read('src/features/lms/components/LocalizedMediaPlayer.tsx');
    assert.match(player, /playbackInstance\.sourceKey !== sourceKey/);
    assert.match(player, /generation: playbackInstance\.generation \+ 1/);
    assert.match(player, /failedPlayerKey === playerKey/);
    assert.match(player, /activePlayerKeyRef\.current !== playerKey/);
    assert.match(player, /timeline\(track\) === timeline\(selectedAudio \|\| \{\}\)/);
});

test('translation workspace mounts players only for the visible pane', () => {
    const workspace = translationWorkspaceSource();
    assert.match(workspace, /showSourcePanePlayer/);
    assert.match(workspace, /showTargetPanePlayer/);
    assert.match(workspace, /desktopPane !== 'target'/);
    assert.match(workspace, /desktopPane !== 'source'/);
    assert.match(workspace, /hasRecording &&\s*showSourcePlayer/);
    assert.match(workspace, /hasRecording &&\s*showTargetPlayer/);
});

test('removing media clears the replace composer instead of stranding it', () => {
    const matrix = read('src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx');
    assert.match(matrix, /String\(replacingTrack\.id\) === String\(track\.id\)/);
    assert.match(matrix, /resetComposer\(\);/);
    assert.match(matrix, /setComposerOpen\(false\)/);
    assert.match(matrix, /retained same-timeline subtitles stay listed/);
});

test('removal uses exact track identity and new recordings reuse actual subtitle timelines', () => {
    const wizard = courseWizardSource();
    assert.match(wizard, /Number\(candidate\.id\) === trackId/);
    assert.doesNotMatch(
        wizard,
        /\|\| candidates.find\(candidate => String\(candidate.timeline_group/,
    );
    const matrix = read('src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx');
    assert.match(
        matrix,
        /const canonicalTimeline = canonicalTrack\?\.timeline_group \|\| 'original'/,
    );
    assert.match(matrix, /\['main', 'dub', 'subtitle'\]/);
});

test('German UI uses the interface locale for language names', () => {
    const i18n = read('src/shared/i18n/index.ts');
    assert.match(i18n, /export const interfaceLocale/);

    const player = read('src/features/lms/components/LocalizedMediaPlayer.tsx');
    assert.match(player, /import \{ languageName \} from '@\/shared\/i18n\/locale'/);
    assert.match(player, /return languageName\(code\);/);

    const subtitles = read('src/features/lms/pages/CourseWizard/components/SessionSubtitles.tsx');
    assert.match(subtitles, /interfaceLocale/);

    const courseLanguages = read('src/features/lms/pages/CourseView/courseLanguages.ts');
    assert.match(
        courseLanguages,
        /const contentLanguageLabel = \(language: string\) => languageName\(language\);/,
    );

    const wizard = courseWizardSource();
    assert.match(wizard, /\{ code: 'de', name: 'German' \}/);
    assert.match(wizard, /native_name \|\|\s*language\.english_name/);
});
