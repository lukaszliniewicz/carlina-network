import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const root = new URL('../src/', import.meta.url);
const read = (relative) => fs.readFileSync(new URL(relative, root), 'utf8');
const api = read('api/lms.ts');
const wizard = courseWizardSource();
const occurrences = read('features/lms/pages/CourseWizard/components/OccurrenceList.tsx');
const dialog = read('features/lms/pages/CourseWizard/components/DriveAdoptionDialog.tsx');
const policy = read('features/lms/pages/CourseWizard/driveAdoptionPolicy.ts');

test('Drive adoption API uses the exact LMS route and typed request/response', () => {
    assert.match(
        api,
        /export interface CourseMediaDriveAdoptionInput extends CourseMediaUploadContext/,
    );
    assert.match(api, /adoptCourseMediaDriveFile[\s\S]*?media-uploads\/google-drive\/adopt/);
    assert.match(
        api,
        /client\s*\.post<CourseMediaUploadResponse>\([^)]*media-uploads\/google-drive\/adopt/,
    );
    assert.match(api, /gdrive_id: string/);
});

test('wizard sends the complete revision-guarded adoption context and consumes the typed revision', () => {
    assert.match(wizard, /adoptCourseMediaDriveFile\(courseId/);
    for (const field of [
        'entity_type',
        'entity_id',
        'role',
        'language',
        'timeline_group',
        'expected_revision',
        'gdrive_id',
    ]) {
        assert.match(wizard, new RegExp(`${field}:`), `missing ${field} in adoption body`);
    }
    assert.match(wizard, /acceptCourseRevision\(response\.content_revision, variables\.courseId\)/);
    assert.match(wizard, /lms-course-media-tracks/);
    assert.match(wizard, /lms-course-publication/);
    assert.match(wizard, /lms-course/);
});

test('wizard blocks both opening and submitting adoption while either editor form is dirty', () => {
    assert.equal(
        (wizard.match(/canStartDriveAdoption\(basicIsDirty, syllabusIsDirty\)/g) || []).length,
        2,
        'the clean-form policy must guard both the opener and the submit boundary',
    );
    assert.match(wizard, /DRIVE_ADOPTION_DIRTY_MESSAGE/);
    assert.match(
        wizard,
        /Save your basic course and syllabus changes before choosing a Google Drive file/,
    );
});

test('adoption actions are gated on saved course, session, occurrence, and material identities', () => {
    assert.match(wizard, /!syllabusItems\?\.\[\s*index\s*\]\s*\?\.id/);
    assert.match(
        wizard,
        /att\.id\s*&&\s*!editorMediaTrack\(\s*mediaTracks,\s*'attachment',\s*att\.id,/,
    );
    assert.match(occurrences, /!occurrence\.id/);
    assert.match(
        occurrences,
        /attachment\.id\s*&&\s*!editorMediaTrack\(\s*mediaTracks,\s*'attachment',\s*attachment\.id,/,
    );
    assert.match(occurrences, /entity_type:\s*'attachment'/);
});

test('dialog requires a bounded opaque ID and explicit ownership-transfer acknowledgement', () => {
    assert.match(policy, /\^\[A-Za-z0-9_-\]\{10,255\}\$/);
    assert.match(dialog, /imports the file into Library course storage and\s+transfers ownership/);
    assert.match(
        dialog,
        /original provider\s+object may be retired only after safe canonical processing/,
    );
    assert.match(dialog, /type="checkbox"/);
    assert.match(dialog, /disabled=\{!validId \|\| !acknowledged \|\| isPending\}/);
    assert.doesNotMatch(dialog, /\b(prompt|confirm)\s*\(/);
});

test('browser adoption UI does not call Drive or Free Library and does not write legacy media authority', () => {
    for (const source of [wizard, occurrences, dialog]) {
        assert.doesNotMatch(source, /drive\.google\.com|free-library\//);
    }
    const mutation = wizard.slice(
        wizard.indexOf('const driveAdoptionMutation'),
        wizard.indexOf('const removeTypedMedia'),
    );
    assert.doesNotMatch(mutation, /file_version_id|gdrive_file_id|setSyllabusValue/);
});

test('duplicate adoption submission is disabled while the mutation is pending', () => {
    assert.match(wizard, /driveAdoptionMutation\.isPending/);
    assert.match(dialog, /isPending\s*\?\s*__\('Importing/);
    assert.match(dialog, /disabled=\{isPending\}/);
});

test('adoption dialog follows the shared accessible dialog pattern', () => {
    assert.match(dialog, /ScopedPortal/);
    assert.match(dialog, /useModalDialog\(/);
    assert.match(dialog, /if \(!isPending\) onClose\(\)/);
    assert.match(dialog, /\{\.\.\.dialog\.backdrop\}/);
    assert.match(dialog, /\{\.\.\.dialog\.frame\}/);
});
