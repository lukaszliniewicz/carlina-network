import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { translationWorkspaceSource } from './helpers/translation-workspace-source.mjs';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(frontendRoot, file), 'utf8');

/** The workspace's shell: its page, header, navigation and module list. */
const managementWorkspace = () =>
    [
        'index.tsx',
        'workspaceNavigation.ts',
        'components/WorkspaceHeader.tsx',
        'components/WorkspaceNavigation.tsx',
    ]
        .map((file) => read(`src/features/lms/pages/CourseManagementWorkspace/${file}`))
        .join('\n');

test('specific management and assessment routes precede the generic course route', () => {
    const app = read('src/App.tsx');
    const manage = app.indexOf('/courses/:id/manage/*');
    const attempt = app.indexOf('/courses/:id/work/:placementId');
    const generic = app.search(/path=\{`\$\{ROOT\}\/courses\/:id`\}\s+element=\{<CourseView/);
    assert.ok(manage > -1 && attempt > -1 && generic > -1);
    assert.ok(manage < generic && attempt < generic);
    assert.match(app, /CourseManagementWorkspace/);
    assert.match(app, /CourseAssessmentAttempt/);
});

test('creation and legacy edit bookmarks converge on the unified workspace', () => {
    const app = read('src/App.tsx');
    const creation = read(
        'src/features/lms/pages/CourseManagementWorkspace/CourseCreationWorkspace.tsx',
    );
    const wizard = courseWizardSource();
    const preloads = read('src/shared/navigation/routePreloads.tsx');
    assert.match(app, /courses\/create[^]*?CourseCreationWorkspace/);
    assert.match(app, /courses\/:id\/edit[^]*?LegacyCourseEditorRedirect/);
    assert.doesNotMatch(app, /courses\/:id\/edit[^\n]*CourseWizard/);
    assert.match(app, /workspace'\) === 'translations' \? 'translations' : 'content'/);
    assert.match(creation, /<WorkspaceViewport/);
    assert.match(
        read('src/features/lms/pages/CourseManagementWorkspace/components/WorkspaceViewport.tsx'),
        /fixed inset-0 z-\[10055\]/,
    );
    assert.match(creation, /<CourseWizard\s+initialStep=\{1\}\s+onCreated=\{continueInWorkspace\}/);
    assert.match(creation, /\/manage\/plan/);
    assert.match(wizard, /onCreated\?\.\(res\)/);
    assert.match(preloads, /courses\/create'\) return preload\(CourseCreationWorkspace\)/);
    assert.match(preloads, /\/edit\/\.test\(path\)\) return preload\(CourseManagementWorkspace\)/);
});

test('the staff workspace is private, full viewport, capability driven, and feature gated', () => {
    const workspace = managementWorkspace();
    assert.match(workspace, /<WorkspaceViewport/);
    assert.match(workspace, /useDocumentScrollLock\(\)/);
    assert.match(workspace, /anyWorkspaceCapability/);
    assert.match(workspace, /Core authoring is now canonical here for every item/);
    assert.doesNotMatch(workspace, /Open course editor/);
    assert.match(workspace, /course\.feature_flags\?\.assessments/);
    assert.match(workspace, /course\.feature_flags\?\.completion_engine/);
    assert.match(workspace, /course\.feature_flags\?\.certificates/);
    assert.match(workspace, /navigationDependenciesLoading/);
    assert.match(workspace, /!activeModule && navigationDependenciesLoading/);
    assert.match(workspace, /course\.feature_flags\?\.audience/);
    assert.match(workspace, /Only the course team sees this workspace/);
    assert.match(workspace, /<CourseWizard\s+key=\{activeModule\}\s+initialStep=/);
});

test('management chrome keeps header and certificate controls on a shared visual rhythm', () => {
    const workspace = managementWorkspace();
    const certificates = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/CertificatesModule.tsx',
    );
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    assert.match(workspace, /flex min-w-0 flex-col justify-center/);
    assert.match(workspace, /m-0 truncate text-xs leading-tight/);
    assert.match(workspace, /Unpublished changes/);
    assert.match(workspace, /saved edits are not live yet/);
    assert.match(certificates, /Validity days[\s\S]*px-3 py-2 text-xs leading-4/);
    assert.match(
        catalogue,
        /role="group"\s+aria-labelledby="course-filter-status-label"\s+className="mt-3"/,
    );
    assert.match(catalogue, /id="course-filter-status-label"\s+className="mb-3/);
    assert.doesNotMatch(catalogue, /<fieldset/);
});

test('translation replaces the crowded management shell and preserves editor overlays', () => {
    const workspace = managementWorkspace();
    const translation = translationWorkspaceSource();
    assert.match(workspace, /if \(activeModule === 'translations'\)/);
    assert.match(workspace, /<TranslationWorkspace/);
    assert.match(workspace, /forceFullViewport/);
    assert.match(workspace, /item\.key !== 'translations'/);
    assert.doesNotMatch(workspace, /const editorSteps:[^\n]*translations/);
    assert.match(workspace, /<aside\s+className=\{`hover-scrollbar/);
    assert.match(translation, /const fullViewport = forceFullViewport \|\| focusMode/);
    assert.match(translation, /if \(!selectedEntity\)/);
    assert.match(translation, /Translation workspace could not be opened/);
    assert.match(translation, /return fullViewport && typeof document !== 'undefined'/);
});

test('disabled learning modules disappear from staff and learner surfaces', () => {
    const workspace = managementWorkspace();
    const assessments = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/AssessmentsModule.tsx',
    );
    const courseWork = read('src/features/lms/learning/CourseWorkPanel.tsx');
    const courseTabs = read('src/features/lms/pages/CourseView/useCourseTabs.ts');
    const learningTabs = read('src/features/lms/pages/CourseView/tabs/CourseLearningTabs.tsx');
    assert.match(workspace, /profile\?\.quizzes_enabled \|\| profile\?\.assignments_enabled/);
    assert.match(assessments, /if \(!quizzesEnabled && !assignmentsEnabled\)\s+return/);
    assert.match(courseWork, /if \(!data\.has_course_work\) return null/);
    assert.match(courseTabs, /work\.data\?\.has_course_work/);
    assert.match(learningTabs, /courseWork\?\.has_course_work && \(/);
});

test('Course Work appears in aggregate and session context without duplicating attempts', () => {
    const panel = read('src/features/lms/learning/CourseWorkPanel.tsx');
    // A session's own activities are read once, for its page and the outline's count (P11).
    const sessionActivities = read('src/features/lms/learning/sessionActivities.ts');
    const attempt = read('src/features/lms/pages/CourseAssessmentAttempt/index.tsx');
    assert.match(sessionActivities, /getOccurrenceActivities/);
    assert.match(sessionActivities, /getSyllabusActivities/);
    assert.match(panel, /useSessionActivities/);
    assert.match(
        panel,
        /Quizzes and assignments are kept here and beside the session where they\s+belong/,
    );
    assert.match(panel, /\/work\/\$\{item\.placement_id\}/);
    assert.match(attempt, /startAssessmentAttempt/);
    assert.match(attempt, /saveChainRef/);
    assert.match(attempt, /current\.attempt_revision/);
    assert.match(attempt, /uploadAssessmentArtifact/);
    assert.match(
        read('src/features/lms/pages/CourseAssessmentAttempt/Question.tsx'),
        /Files are private to you and authorized\s+course graders/,
    );
    assert.match(attempt, /Try another attempt/);
    assert.match(panel, /closed:\s*\{\s*label: __\('Closed', 'iarf-network'\)/);
});

test('media telemetry is bounded, visibility aware, and flushed on dismissal', () => {
    const telemetry = read('src/features/lms/learning/useLearningMediaTelemetry.ts');
    const player = read('src/features/lms/components/LocalizedMediaPlayer.tsx');
    assert.match(telemetry, /splice\(0, 20\)/);
    assert.match(telemetry, /slice\(0, 100\)/);
    assert.match(telemetry, /document\.visibilityState === 'visible'/);
    assert.match(telemetry, /keepalive: true/);
    assert.match(telemetry, /window\.addEventListener\('pagehide'/);
    assert.match(telemetry, /evidence is never used as sole proof/);
    assert.match(player, /useLearningMediaTelemetry/);
});

test('learning records explain telemetry and preserve historical credentials', () => {
    const record = read('src/features/lms/learning/LearningRecordPanel.tsx');
    const courseTabs = read('src/features/lms/pages/CourseView/useCourseTabs.ts');
    const learningTabs = read('src/features/lms/pages/CourseView/tabs/CourseLearningTabs.tsx');
    const courseLearning = read('src/features/lms/pages/CourseView/useCourseLearning.ts');
    assert.match(record, /not presented as proof\s+of attention/);
    assert.match(record, /video_unique_seconds/);
    assert.match(record, /video_active_seconds/);
    assert.match(record, /record\.summary\.certificate_status !== 'none'/);
    assert.match(courseTabs, /learningRecord\.summary\.certificate_status !== 'none'/);
    assert.match(courseTabs, /learningRecord\.attendance\?\.length/);
    assert.match(learningTabs, /learningRecord && \(/);
    assert.match(courseLearning, /data: course\?\.read_only_preview \? undefined : data/);
    assert.match(courseLearning, /record: useLearnerRead\(/);
});

test('assessment authoring is versioned, keyboard-operable, and publication bound', () => {
    const builder = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/AssessmentsModule.tsx',
    );
    assert.match(builder, /expected_draft_revision/);
    assert.match(builder, /expected_revision: courseRevision/);
    assert.match(builder, /<PlacementPanel/);
    assert.match(builder, /Move item up/);
    assert.match(builder, /Move item down/);
    assert.match(
        read('src/features/lms/pages/CourseManagementWorkspace/modules/PlacementPanel.tsx'),
        /It becomes visible to participants only after publication/,
    );
    assert.match(builder, /getAssessment,/);
    assert.match(builder, /queryKey: \['lms-assessment', course\.id, selectedId\]/);
    assert.match(builder, /\(selected\?\.items \?\? \[\]\)\.some/);
    assert.match(
        read('src/api/lms/assessments.ts'),
        /export type AssessmentSummary = Omit<Assessment, 'items' \| 'validation'>/,
    );
    assert.match(builder, /function RubricEditor/);
    assert.match(builder, /Graded \(points\)/);
    assert.match(builder, /Simple pass\/fail/);
    assert.match(builder, /mode === 'pass_fail' \? \[\] :/);
    assert.match(builder, /Equal pass\/fail weight/);
});

test('grading separates private drafts, finalization, and participant release', () => {
    const grading = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/GradingAttemptEditor.tsx',
    );
    const attempt = read('src/features/lms/pages/CourseAssessmentAttempt/index.tsx');
    const api = read('src/api/lms/assessments.ts');
    assert.match(grading, /Save draft/);
    assert.match(grading, /Finalise grade/);
    assert.match(grading, /Return to participant/);
    assert.match(grading, /rubricScores/);
    assert.match(api, /\/finalize/);
    assert.match(attempt, /written feedback follows when the work is\s+returned/);
    assert.match(attempt, /<RubricPanel criteria=\{criteria\} scores=\{scores\} \/>/);
});

test('certificate templates support optional validated logo and signature snapshots', () => {
    const certificates = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/CertificatesModule.tsx',
    );
    const api = read('src/api/lms/certificates.ts');
    const service = read(
        '../wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-service.php',
    );
    const renderer = read(
        '../wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-renderer.php',
    );
    assert.match(certificates, /uploadArtwork/);
    assert.match(certificates, /uploadMedia\(file\)/);
    assert.match(certificates, /file\.type\.startsWith\('image\/'\)/);
    assert.match(certificates, /Signatory name/);
    assert.match(certificates, /Certificate logo/);
    assert.match(certificates, /Signature image/);
    assert.match(certificates, /signature_block/);
    assert.match(api, /export interface CertificateArtwork/);
    assert.match(service, /normalize_image_asset/);
    assert.match(service, /get_post_mime_type/);
    assert.match(renderer, /\{\{issuer_logo\}\}/);
    assert.match(renderer, /\{\{signature_block\}\}/);
});

test('simple pass/fail uses an explicit staff decision and never presents a numeric learner grade', () => {
    const grading = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/GradingAttemptEditor.tsx',
    );
    const attempt = read('src/features/lms/pages/CourseAssessmentAttempt/index.tsx');
    const courseWork = read('src/features/lms/learning/CourseWorkPanel.tsx');
    const api = read('src/api/lms/assessments.ts');
    assert.match(grading, /Does this submission pass\?/);
    assert.match(grading, /passDecision === null/);
    assert.match(grading, /manual_points: 0/);
    assert.match(grading, /Finalise result/);
    assert.match(attempt, /attempt\.evaluation_mode === 'pass_fail'/);
    assert.match(attempt, /You met this activity requirement/);
    assert.match(courseWork, /item\.attempt\?\.evaluation_mode === 'pass_fail'/);
    assert.match(api, /pass_decision: passDecision/);
});

test('saving a quiz never sends the assessment or course id in the body', () => {
    const module = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/AssessmentsModule.tsx',
    );
    const save = module.slice(
        module.indexOf('const saveMutation'),
        module.indexOf('onSuccess', module.indexOf('const saveMutation')),
    );
    assert.match(
        save,
        /const \{ id: assessmentId, course_id: _courseId, \.\.\.editable \} = selected;/,
    );
    assert.match(save, /updateAssessment\(course\.id, assessmentId, \{\s+\.\.\.editable,/);
    assert.doesNotMatch(save, /\.\.\.selected,/);
});

test('Course Work counts returned work as done and says when feedback is still to come', () => {
    const panel = read('src/features/lms/learning/CourseWorkPanel.tsx');
    assert.match(panel, /data\.groups\.completed\.length \+ data\.groups\.returned\.length/);
    assert.match(
        panel,
        /item\.state === 'completed' &&\s+Boolean\(item\.feedback_pending \?\? item\.attempt\?\.feedback_pending\)/,
    );
    assert.match(panel, /__\('Feedback to come', 'iarf-network'\)/);
});

test('My Progress counts requirements, not sessions, when the course rules decide', () => {
    const panel = read('src/features/lms/learning/LearningRecordPanel.tsx');
    assert.match(panel, /summary\.progress_basis === 'rules'/);
    assert.match(panel, /'%1\$d of %2\$d requirement met'/);
});
