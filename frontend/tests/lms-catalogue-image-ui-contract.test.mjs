import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const readFrontend = (file) => fs.readFileSync(path.join(frontendRoot, file), 'utf8');

test('course type carries the read-only uses-cover flag while writes stay identity-only', () => {
    const types = readFrontend('src/types/index.ts');
    const api = readFrontend('src/api/lms.ts');
    const wizardTypes = readFrontend('src/features/lms/pages/CourseWizard/courseWizardTypes.ts');
    for (const source of [types, api, wizardTypes]) {
        assert.match(source, /catalogue_image_url/);
        assert.match(source, /catalogue_image_attachment_id/);
        assert.match(source, /catalogue_image_thumbnail_path/);
        assert.match(source, /catalogue_image_position/);
    }
    assert.match(types, /catalogue_image_uses_cover\?: boolean/);
    assert.doesNotMatch(api, /catalogue_image_uses_cover/);
    assert.match(api, /image_position\?: \{ x: number; y: number \}/);
    assert.match(
        wizardTypes,
        /catalogue_image_position: z\s*\.object\(\{ x: z\.number\(\)\.min\(0\)\.max\(100\), y: z\.number\(\)\.min\(0\)\.max\(100\) \}\)/,
    );
});

test('position dialog targets one explicit surface instead of toggling a shared crop', () => {
    const dialog = readFrontend('src/features/lms/components/CoverPositionDialog.tsx');
    assert.match(dialog, /surface: CoverPositionSurface/);
    assert.match(dialog, /Reposition page cover/);
    assert.match(dialog, /Reposition catalogue thumbnail/);
    assert.match(dialog, /Only the course page cover changes/);
    assert.match(dialog, /Only the catalogue card thumbnail changes/);
    assert.doesNotMatch(dialog, /Preview shape/);
    assert.doesNotMatch(dialog, /One position is used across the course/);
});

test('catalogue identity honors the uses-cover flag and the write keeps fallback empty', () => {
    const grid = readFrontend('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const activity = readFrontend('src/shared/components/ActivityCardFactory.tsx');
    const helper = readFrontend('src/features/lms/utils/catalogueImage.ts');
    assert.match(grid, /resolveCatalogueCardImage\(course\)/);
    assert.match(activity, /resolveCatalogueCardImage\(course/);
    assert.match(grid, /card\.originalUrl/);
    assert.match(activity, /card\.originalUrl/);
    assert.match(helper, /usesCatalogueCover/);
    assert.match(helper, /hasCustomCatalogueImage/);
    assert.match(helper, /resolveCatalogueCardImage/);
    assert.match(helper, /catalogue_image_uses_cover/);
    assert.match(helper, /buildCatalogueImageWrite/);
    assert.match(helper, /draft\.usesCover \? '' : draft\.imageUrl/);
    assert.match(helper, /draft\.usesCover \? 0 : draft\.attachmentId/);
});

test('course cover defers permission-gated controls and the native catalogue dialog supports draft and publication', () => {
    const cover = readFrontend('src/features/lms/components/CourseCover.tsx');
    const settings = readFrontend('src/features/lms/components/CourseCoverSettings.tsx');
    const catalogueDialog = readFrontend(
        'src/features/lms/components/CourseCatalogueImageDialog.tsx',
    );
    assert.match(cover, /capabilities\?\.can_manage_course/);
    assert.match(cover, /loadChunkWithRecovery\(\(\) => import\('\.\/CourseCoverSettings'\)\)/);
    assert.match(settings, /Cover image/);
    assert.match(settings, /Edit catalogue thumbnail/);
    assert.match(settings, /cardTriggerRef/);
    assert.match(settings, /setTimeout\(\(\) => cardTriggerRef\.current\?\.focus\(\), 0\)/);
    assert.doesNotMatch(cover, /if \(!course\.image_url\) return null/);
    assert.match(catalogueDialog, /<dialog/);
    assert.match(catalogueDialog, /showModal/);
    assert.match(catalogueDialog, /onCancel/);
    assert.match(catalogueDialog, /CatalogueDialogInner/);
    assert.match(catalogueDialog, /dialogHandleRef\.current\?\.close\(\)/);
    assert.match(catalogueDialog, /Only the catalogue card changes here/);
    assert.match(catalogueDialog, /Use page cover/);
    assert.match(catalogueDialog, /onSave\('draft'\)/);
    assert.match(catalogueDialog, /onSave\('publish'\)/);
    assert.match(catalogueDialog, /saving \|\| !canPublish/);
    assert.match(catalogueDialog, /buildCatalogueImageWrite\(\s*draft,\s*revision,?\s*\)/);
    assert.match(catalogueDialog, /CourseQuickEditPublishHelp/);
    assert.match(catalogueDialog, /409/);
    assert.doesNotMatch(catalogueDialog, /role="dialog"/);
});

test('wizard keeps page and catalogue sections independent, never copying the page crop', () => {
    const wizard = courseWizardSource();
    assert.match(wizard, /Course page cover/);
    assert.match(wizard, /Catalogue card thumbnail/);
    assert.match(wizard, /Use page cover/);
    assert.match(wizard, /usesCatalogueCover\(course\)\s*\? ''\s*:/);
    assert.match(wizard, /clearCatalogueImage/);
    assert.match(wizard, /positioningCatalogue/);
    assert.match(wizard, /surface="page"/);
    assert.match(wizard, /surface="card"/);
    assert.match(wizard, /registerBasic\('catalogue_image_url'\)/);
    assert.match(wizard, /registerBasic\('catalogue_image_attachment_id'\)/);
    assert.match(wizard, /registerBasic\('catalogue_image_thumbnail_path'\)/);
    assert.doesNotMatch(wizard, /Cover Image/);
    assert.doesNotMatch(wizard, /getBasicValues\('image_position'\)/);
});
