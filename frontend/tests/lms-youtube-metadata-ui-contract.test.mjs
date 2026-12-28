import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const root = new URL('../src/', import.meta.url);
const read = (relative) => fs.readFileSync(new URL(relative, root), 'utf8');
const api = read('api/lms.ts');
const wizard = courseWizardSource();
const upload = read('features/lms/pages/CourseWizard/courseMediaUpload.ts');
const occurrences = read('features/lms/pages/CourseWizard/components/OccurrenceList.tsx');
const mediaMatrix = read('features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx');
const metadataFields = read('features/lms/pages/CourseWizard/components/YouTubeMetadataFields.tsx');
const metadataHelpers = read('features/lms/pages/CourseWizard/components/youtubeMetadata.ts');

test('YouTube upload API carries editable title and description metadata', () => {
    assert.match(
        api,
        /startCourseMediaYoutubeUpload[\s\S]*?title: string;\s*description\?: string/,
    );
    assert.match(api, /media-uploads\/youtube/);
});

test('shared metadata fields expose provider limits and explain their scope', () => {
    assert.match(metadataFields, /YouTube details/);
    assert.match(metadataHelpers, /YOUTUBE_TITLE_MAX_LENGTH = 100/);
    assert.match(metadataHelpers, /YOUTUBE_DESCRIPTION_MAX_LENGTH = 5000/);
    assert.match(metadataFields, /Applied to the new unlisted YouTube upload/);
});

test('primary session and occurrence uploads send their editable metadata', () => {
    for (const source of [wizard, occurrences]) {
        assert.match(source, /<YouTubeMetadataFields/);
        assert.match(source, /youtubeTitle:/);
        assert.match(source, /youtubeDescription:/);
    }
    assert.match(upload, /title: normalizeYouTubeTitle\(youtubeTitle \|\| '', file\.name\)/);
    assert.match(upload, /description: normalizeYouTubeDescription\(youtubeDescription \|\| ''\)/);
});

test('session recording uploads can suppress feed posts and participant notifications', () => {
    for (const source of [wizard, occurrences]) {
        assert.match(source, /Post\s+to\s+the\s+course\s+feed\s+and\s+notify\s+participants/);
        assert.match(source, /announceRecording/);
    }
    assert.match(
        upload,
        /announceOnPublish !== undefined\s*\? \{ announce_on_publish: announceOnPublish \}\s*:\s*\{\}/,
    );
    assert.match(
        wizard,
        /target\.announce_on_publish !== undefined\s*\? \{ announce_on_publish: target\.announce_on_publish \}\s*:\s*\{\}/,
    );
    assert.match(occurrences, /announceOnPublish:\s*announceRecording/);
    assert.match(occurrences, /announce_on_publish:\s*announceRecording/);
});

test('localized media uploads use custom metadata only for new provider uploads', () => {
    assert.match(mediaMatrix, /<YouTubeMetadataFields/);
    assert.match(mediaMatrix, /title: normalizeYouTubeTitle\(\s*youtubeTitle,\s*youtubeTitleFor/);
    assert.match(mediaMatrix, /description: normalizeYouTubeDescription\(youtubeDescription\)/);
    const existingLinkBranch = mediaMatrix.slice(
        mediaMatrix.indexOf("if (sourceMode === 'youtube')"),
        mediaMatrix.indexOf('if (!file) throw new Error'),
    );
    assert.doesNotMatch(existingLinkBranch, /description:/);
});
