import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { translationWorkspaceSource } from './helpers/translation-workspace-source.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');
const workspace = translationWorkspaceSource;

test('review notes travel with the draft save and autosave', () => {
    const parts = 'src/features/lms/pages/CourseWizard/components';
    const hook = read(`${parts}/useTranslationTextDraft.ts`);
    const save = read(`${parts}/translationWorkspace/translationSave.ts`);
    const queue = read(`${parts}/translationWorkspace/translationSaveQueue.ts`);
    const api = read('src/api/lms.ts');
    assert.match(save, /review_notes: text\.reviewNotes/);
    assert.match(queue, /notesAreDirty\(targetDraft\)/);
    const model = read(
        'src/features/lms/pages/CourseWizard/components/translationWorkspace/translationDraft.ts',
    );
    assert.match(model, /draft\.reviewNotes\.trim\(\) !== draft\.synced\.reviewNotes\.trim\(\)/);
    assert.match(queue, /courseLanguagesQueryScope\(operation\.courseId\)/);
    assert.match(hook, /updateReviewNotes/);
    assert.match(api, /review_notes\?: string/);
    const source = workspace();
    assert.match(source, /onChange=\{\(event\) => updateReviewNotes\(event\.target\.value\)\}/);
    assert.doesNotMatch(source, /Notes are saved with the next workflow action/);
});

test('send back asks for a required note and transitions to draft', () => {
    const source = workspace();
    const workflow = read(
        'src/features/lms/pages/CourseWizard/components/useTranslationReviewWorkflow.ts',
    );
    assert.match(source, /promptDialog\(\{[\s\S]*?required: true/);
    assert.match(source, /transitionLocalization\('draft', note\)/);
    const gates = source.match(/status === 'in_review' && canApprove/g) ?? [];
    assert.ok(gates.length >= 2, 'send back is not gated beside approve on the entity flag');
    assert.match(workflow, /notes\?\? input\.reviewNotes|notes \?\? input\.reviewNotes/);
});

test('still correct confirms a stale text beside its badge, without changing its step', () => {
    const source = workspace();
    const workflow = read(
        'src/features/lms/pages/CourseWizard/components/useTranslationReviewWorkflow.ts',
    );
    const toolbar = read(
        'src/features/lms/pages/CourseWizard/components/translationWorkspace/WorkspaceToolbar.tsx',
    );
    const api = read('src/api/lms.ts');
    assert.match(workflow, /command: \{ kind: 'still_correct' \}/);
    assert.match(workflow, /still_correct: true/);
    assert.match(api, /still_correct\?: boolean/);
    const badge = toolbar.indexOf("{__('Source changed', 'iarf-network')}");
    const action = toolbar.indexOf("{__('Still correct', 'iarf-network')}");
    assert.ok(badge > 0 && action > badge, 'the action sits beside the Source changed badge');
    assert.match(toolbar, /isStale && canEdit && \(/);
    assert.match(source, /onStillCorrect=\{\(\) => confirmStillCorrect\(\)\}/);
});

test('a non-manager sees their own progress, never the course figure', () => {
    const outline = read(
        'src/features/lms/pages/CourseWizard/components/TranslationCourseOutline.tsx',
    );
    assert.match(outline, /ownProgress\?: \{ reviewed: number; total: number \} \| null/);
    assert.match(outline, /'%1\$d of %2\$d of your items reviewed'/);
    assert.match(outline, /completionPercent !== null && \(/);
    const settings = read(
        'src/features/lms/pages/CourseWizard/components/TranslationTargetSettings.tsx',
    );
    assert.match(
        settings,
        /\{canManage && \(\s*<span className="text-xs font-semibold text-gray-500">/,
    );
});

test('the outline shows the same server completion figure as the settings panel', () => {
    const outline = read(
        'src/features/lms/pages/CourseWizard/components/TranslationCourseOutline.tsx',
    );
    const settings = read(
        'src/features/lms/pages/CourseWizard/components/TranslationTargetSettings.tsx',
    );
    assert.doesNotMatch(outline, /Math\.round\(\(completedCount \/ total\)/);
    assert.match(outline, /completionPercent: number \| null/);
    assert.match(outline, /\{completionPercent\}%/);
    assert.match(
        workspace(),
        /completionPercent=\{\s*canManage\s*\?\s*Number\(selectedTargetSettings\?\.completion_percent/,
    );
    assert.match(settings, /Course text: %1\$d%%/);
    assert.match(settings, /entry\.completion_percent/);
});

test('source and target fields carry lang, dir and describing labels', () => {
    const editor = read('src/shared/components/RichTextEditor.tsx');
    assert.match(editor, /lang\?: string/);
    assert.match(editor, /dir\?: 'ltr' \| 'rtl'/);
    assert.match(editor, /ariaLabel\?: string/);
    assert.match(editor, /setAttribute\('lang', lang\)/);
    assert.match(editor, /'aria-label': ariaLabel/);
    const source = workspace();
    assert.match(source, /from '@\/shared\/i18n\/locale'/);
    assert.match(source, /languageDirection\(sourceLanguage\)/);
    assert.match(source, /lang=\{source\.language\}/);
    assert.match(source, /dir=\{source\.direction\}/);
    assert.match(source, /language: targetLanguage \|\| sourceLanguage/);
    assert.match(source, /dir=\{target\.direction\}/);
    assert.match(source, /'Translated description, %1\$s, segment %2\$d'/);
    assert.match(source, /'Source description, %1\$s, segment %2\$d'/);
});

test('the drawer facts name the translator, approver and publication', () => {
    const source = workspace();
    const types = read('src/types/index.ts');
    assert.match(types, /translator_name\?: string \| null/);
    assert.match(types, /reviewer_name\?: string \| null/);
    assert.match(types, /reviewed_via\?: 'person' \| 'agent' \| null/);
    assert.match(source, /'Translated by %1\$s'/);
    assert.doesNotMatch(source, /'Translated by %1\$s, %2\$s'/);
    assert.match(source, /formatLocalizationDate/);
    assert.match(source, /replace\(' ', 'T'\)\}Z/);
    assert.match(source, /'Approved by %1\$s, %2\$s'/);
    assert.match(source, /Approved through an agent on %1\$s's instruction/);
    assert.match(source, /'Published %1\$s'/);
    assert.match(source, /currentLocalization\.translator_name/);
    assert.match(source, /currentLocalization\.reviewer_name/);
});

test('actor names are resolved in one batched users query per payload', () => {
    const controller = read(
        '../wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php',
    );
    const service = read(
        '../wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php',
    );
    assert.match(controller, /add_localization_actor_names/);
    assert.match(controller, /Localization_Service::actor_display_names/);
    assert.match(service, /add_workspace_actor_names/);
    assert.match(service, /public static function actor_display_names/);
    assert.match(service, /WHERE ID IN \(\{\$placeholders\}\)/);
});

test('a non-manager never asks for the published reads or manager data', () => {
    const source = workspace();
    assert.match(source, /enabled: canManage,\n        staleTime/);
    assert.match(source, /enabled: canManage && Boolean\(targetLanguage\)/);
    assert.match(source, /enabled: !canManage && Boolean\(targetLanguage\)/);
    assert.match(source, /enabled: asyncPublicationEnabled && canManage/);
    assert.match(source, /\{canManage && \(\s*<PublicationStatusCard/);
    assert.match(source, /getCourseTranslationWorkspace/);
    assert.match(source, /mediaManagerOpen && canManage &&/);
    assert.match(
        source,
        /completionPercent=\{\s*canManage\s*\?\s*Number\(selectedTargetSettings\?\.completion_percent/,
    );
    assert.match(source, /ownProgress=\{ownProgress\}/);
    assert.match(source, /workspaceOwnProgress/);
    assert.match(source, /availableByCode/);
    const host = read('src/features/lms/pages/CourseManagementWorkspace/index.tsx');
    assert.match(host, /truthy\(course\?\.capabilities\?\.can_manage_course\)/);
});

test('the five workspace files carry no bare aria, title or placeholder literals', () => {
    const files = [
        'TranslationWorkspace.tsx',
        'TranslationCourseOutline.tsx',
        'TranslationTargetSettings.tsx',
        'TranslationInvitationPanel.tsx',
        'SubtitleWorkspace.tsx',
    ];
    for (const file of files) {
        const source = read(`src/features/lms/pages/CourseWizard/components/${file}`);
        assert.doesNotMatch(
            source,
            /(?:aria-label|title|placeholder)="[A-Za-z]/,
            `${file} still has a bare attribute literal`,
        );
        assert.doesNotMatch(source, /Write your reply/);
    }
});
