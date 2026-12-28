import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import test from 'node:test';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => readFileSync(path.join(frontendRoot, relative), 'utf8');

test('Partner Learning consumes a dedicated normalized LMS projection', () => {
    const api = read('src/api/lms.ts');
    const section = read('src/features/lms/pages/CourseCatalog/PartnerLearningSection.tsx');

    assert.match(api, /export interface PartnerLearningCatalogue/);
    assert.match(api, /iarf-lms\/v1\/partner-learning/);
    assert.match(api, /type LmsSettingsReadOnlyKey/);
    assert.match(api, /'partner_learning_status'/);
    assert.doesNotMatch(section, /free-library\/v1/);
    assert.doesNotMatch(section, /external_url\}/);
    assert.match(section, /href=\{item\.permalink\}/);
    assert.match(section, /Review the\s+details in the %s Library/);
    assert.match(section, /src=\{item\.cover_url \|\| item\.thumbnail_url\}/);
    assert.match(section, /thumbnailFallback/);
});

test('site administrators get a real Settings scope and Languages stays focused', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const settingsPanel = read(
        'src/features/lms/pages/CourseCatalog/PartnerLearningSettingsPanel.tsx',
    );

    assert.match(catalogue, /\| 'manage_settings'/);
    assert.match(catalogue, /panel === 'settings'/);
    assert.match(catalogue, /id: 'manage_settings',[\s\S]*label: __\('Settings', 'iarf-network'\)/);
    assert.match(catalogue, /scope === 'manage_languages'[\s\S]*<CatalogueLanguageRegistry \/>/);
    assert.match(catalogue, /scope === 'manage_settings'[\s\S]*<CatalogueSettingsPanel/);
    const owner = read('src/features/lms/pages/CourseCatalog/CatalogueSettingsPanel.tsx');
    assert.match(owner, /<PartnerLearningSettingsPanel[\s\S]*<LocalizationFeaturePanel/);
    assert.match(settingsPanel, /Root Library collection ID/);
    assert.match(settingsPanel, /Subcollections/);
    assert.match(settingsPanel, /Turning this off never changes or unpublishes Library content/);
    assert.match(settingsPanel, /Library collections and items will not be changed/);
});

test('Partner Learning is an optional disclosure in the native current-learning grid', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const section = read('src/features/lms/pages/CourseCatalog/PartnerLearningSection.tsx');
    const grid = read('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const gateway = read('src/features/lms/pages/CourseCatalog/PartnerLearningGateway.tsx');
    assert.match(catalogue, /scope === 'all' && partnerExpanded/);
    assert.match(catalogue, /lazy\(\(\) => import\('\.\/PartnerLearningSection'\)\)/);
    assert.match(catalogue, /discoveryCard=\{\s*showPartnerGateway/);
    assert.match(catalogue, /discoveryPanel=\{partnerPanel\}/);
    assert.match(catalogue, /Running Series/);
    assert.match(catalogue, /At your own pace/);
    assert.match(catalogue, /Past courses and webinars/);
    assert.match(grid, /cards\.push\(\s*<div key="partner-gateway"/);
    assert.match(grid, /cards\.push\(\s*<div key="partner-panel"/);
    assert.doesNotMatch(grid, /useCourseGridColumns|partnerPanelInsertionIndex/);
    assert.match(catalogue, /mb-8 sm:mb-10/);
    assert.match(catalogue, /size="catalogue"\s+weight="light"/);
    assert.match(gateway, /aria-expanded=\{expanded\}/);
    assert.match(gateway, /aria-controls="partner-learning-panel"/);
    assert.match(gateway, /id="partner-learning-heading"/);
    assert.match(section, /href=\{item\.permalink\}/);
    assert.doesNotMatch(section, /external_url\}/);
    assert.match(catalogue, /getLmsSettings\(scope === 'manage_settings', headerLanguage\)/);
});

test('partner setup validates before enabling and binds the exact inspected collection', () => {
    const panel = read('src/features/lms/pages/CourseCatalog/PartnerLearningSettingsPanel.tsx');
    const api = read('src/api/lms.ts');
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    assert.match(panel, /lmsSettings\?\.partner_learning_collection_url/);
    assert.match(api, /\| 'partner_learning_collection_url'/);
    assert.match(panel, /Number\.isSafeInteger\(normalizedId\)/);
    assert.match(panel, /normalizedId !== configuredId \? \{ partner_learning_enabled: false \}/);
    assert.match(
        panel,
        /partner_learning_enabled: true, partner_learning_collection_id: configuredId/,
    );
    assert.match(panel, /enabled && !lmsSettings\?\.partner_learning_ready/);
    assert.match(panel, /Validated while switched off/);
    assert.match(panel, /explicit Public access/);
    assert.match(
        catalogue,
        /visiblePartnerLearning = lmsSettings\?\.partner_learning_enabled\s*\? partnerLearning\s*:\s*undefined/,
    );
});

test('P9: self-paced courses get their own shelf and past courses a short list', () => {
    const catalogue = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const grid = read('src/features/lms/pages/CourseCatalog/CourseGrid.tsx');
    const layout = read('src/features/lms/pages/CourseCatalog/catalogueLayout.ts');
    assert.match(layout, /if \(course\.type === 'self-paced'\) return 'self_paced';/);
    assert.match(catalogue, /courseCatalogueGroup\(c\) === 'self_paced'/);
    // The past shelf is compact rows, opening with its newest; a search shows all of them.
    assert.match(catalogue, /layout="list"/);
    assert.match(catalogue, /showAllPast \|\| hasActiveFilters/);
    assert.match(grid, /if \(layout === 'list'\) return <ul className="catalogue-list">/);
    // Filters sits beside the tabs and keeps its name when only the icon shows.
    assert.match(catalogue, /hideLabelOnMobile\s+aria-label=/);
    assert.doesNotMatch(catalogue, /Filters & search/);
});
