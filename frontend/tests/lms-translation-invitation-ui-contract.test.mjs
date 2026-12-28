import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { translationWorkspaceSource } from './helpers/translation-workspace-source.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');

test('translator invitation API exposes scoped manager lifecycle and authenticated claim calls', () => {
    const api = read('src/api/lms.ts');
    assert.match(api, /getCourseTranslationInvitations/);
    assert.match(api, /createCourseTranslationInvitation/);
    assert.match(api, /revokeCourseTranslationInvitation/);
    assert.match(api, /claimCourseTranslationInvitation/);
    assert.match(api, /translation-invitations\/claim/);
    assert.match(api, /capabilities:\s*TranslationInviteCapability\[\]/);
    assert.match(api, /'Idempotency-Key': idempotencyKey/);
    assert.match(api, /replaceCourseSourceSubtitleRevision/);
    assert.match(api, /source-subtitle-revision/);
});

test('first-open claim preserves a signed-out fragment, then consumes it before gated loading and redirects to translations', () => {
    const context = read('src/features/lms/pages/CourseView/CourseContext.tsx');
    assert.match(context, /translator-invite/);
    assert.match(context, /claimCourseTranslationInvitation/);
    assert.match(context, /window\.history\.replaceState/);
    assert.match(context, /Sign in, then reopen or continue this translator invitation link/);
    assert.match(context, /if \(parseInt\(String\(settings\.user_id\), 10\) <= 0\)/);
    assert.match(
        context,
        /clearTranslationInviteFragment\(\);[\s\S]*claimCourseTranslationInvitation/,
    );
    const signedOutGuard = context.slice(
        context.indexOf('if (parseInt(String(settings.user_id), 10) <= 0)'),
        context.indexOf('clearTranslationInviteFragment();'),
    );
    assert.match(signedOutGuard, /Sign in, then reopen or continue/);
    assert.doesNotMatch(signedOutGuard, /clearTranslationInviteFragment/);
    assert.match(context, /enabled:\s*!!id\s*&&\s*!translationInviteClaimPending/);
    assert.match(context, /invalidateQueries\(\{ queryKey: \['lms-course', id\] \}\)/);
    assert.match(context, /Translator access granted/);
    assert.match(
        context,
        /navigate\(\s*`\$\{courseManagementPath\(\s*response\.course_id,\s*'translations'\s*\)\}\?language=\$\{encodeURIComponent\(response\.language\)\}`\s*,\s*\{\s*replace:\s*true\s*\},?\s*\)/,
    );
    assert.doesNotMatch(context, /localStorage\.setItem\([^\n]*translator-invite/);
    assert.doesNotMatch(context, /sessionStorage\.setItem\([^\n]*translator-invite/);
    assert.doesNotMatch(context, /window\.location\.hash\s*=\s*token/);
});

test('language manager keeps the token in memory until an explicit copy click and exposes lifecycle controls', () => {
    const workspace = translationWorkspaceSource();
    const invitations = read(
        'src/features/lms/pages/CourseWizard/components/useTranslationInvitations.ts',
    );
    const panel = read(
        'src/features/lms/pages/CourseWizard/components/TranslationInvitationPanel.tsx',
    );
    assert.match(panel, /Translator invitation/);
    assert.match(panel, /Copy invitation link/);
    assert.match(workspace, /useTranslationInvitations\(course\.id, coursePath\(course\)\)/);
    assert.doesNotMatch(workspace + invitations, /new URL\(window\.location\.href\)/);
    assert.doesNotMatch(invitations, /(?:localStorage|sessionStorage)\.setItem/);
    assert.match(invitations, /new Uint8Array\(32\)/);
    assert.match(panel, /Grant target translation draft access/);
    assert.match(panel, /Grant source subtitle replacement access/);
    assert.match(workspace, /sourceSubtitleInviteAvailable/);
    assert.match(workspace, /sourceSubtitleRevisions/);
    assert.doesNotMatch(panel, /value=\{copyableInvitation\.token\}/);
});

test('grant recipients receive a source-subtitle-only replacement control, not generic media administration', () => {
    const matrix = read('src/features/lms/pages/CourseWizard/components/MediaTrackMatrix.tsx');
    const workspace = translationWorkspaceSource();
    assert.match(matrix, /canManageMedia/);
    assert.match(matrix, /canReplaceSourceSubtitles/);
    assert.match(matrix, /replaceCourseSourceSubtitleRevision/);
    assert.match(matrix, /sourceSubtitleTargetLanguages\.includes/);
    assert.match(matrix, /Replace only the listed canonical source VTT\/SRT files/);
    assert.match(matrix, /if \(!canManageMedia\)/);
    assert.match(matrix, /createSourceSubtitleIdempotencyKey/);
    // The media dialog itself is not mounted for a subtitle-only grantee:
    // it reads the media-tracks route, which is closed to them.
    assert.match(workspace, /mediaManagerOpen && canManage &&/);
    assert.match(workspace, /canManageMedia=\{canManage\}/);
    assert.doesNotMatch(workspace, /canManageMedia=\{canManage \|\| canEditSourceSubtitles\}/);
});
