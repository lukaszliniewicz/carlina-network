import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const root = new URL('../src/', import.meta.url);
const read = (relative) => fs.readFileSync(new URL(relative, root), 'utf8');
const courseView = read('features/lms/pages/CourseView/index.tsx');
const courseTabs = read('features/lms/pages/CourseView/useCourseTabs.ts');
const courseHasResources = read('features/lms/pages/CourseView/courseHasResources.ts');
const panel = read('features/lms/pages/CourseView/CourseResourcesPanel.tsx');
const materialCard = read('features/lms/components/MaterialCard.tsx');
const materialReader = read('features/lms/utils/materialReader.ts');

test('Resources tab is derived from authorized course projection data', () => {
    assert.match(courseTabs, /hasFullAccess && courseHasResources\(course\)/);
    assert.match(courseTabs, /id: 'resources',\s+label: __\('Resources', 'iarf-network'\)/);
    assert.match(courseView, /activeTab === 'resources'/);
    assert.match(courseView, /hasFullAccess && activeTab === 'resources'/);
    assert.match(
        courseView,
        /contentHref={contentLanguagePath\(coursePath\(course, 'content'\)\)\}/,
    );
    assert.match(courseHasResources, /course\.course_materials/);
    assert.match(panel, /session\.attachments/);
    assert.match(panel, /occurrence\.attachments/);
});

test('Resources presentation keeps course, session, and occurrence groups accessible', () => {
    assert.match(panel, /Course files/);
    assert.match(panel, /Session and lesson files/);
    assert.doesNotMatch(panel, /<details/);
    assert.match(panel, /session\.lessons\.map/);
    assert.match(panel, /LessonResourceGroup/);
});

test('MaterialCard uses compact neutral rows and hydrates protected downloads with the browser nonce', () => {
    assert.match(materialCard, /const rawMaterialUrl = att\.download_url \|\| att\.url \|\| ''/);
    assert.match(materialCard, /withCurrentRestNonce\(rawMaterialUrl\)/);
    assert.match(materialCard, /from '\.\.\/utils\/materialReader'/);
    assert.match(materialReader, /window\.IARF_Settings\?\.nonce/);
    assert.match(materialReader, /url\.searchParams\.delete\('_wpnonce'\)/);
    assert.match(materialReader, /url\.searchParams\.set\('_wpnonce', nonce\)/);
    assert.match(materialCard, /href=\{materialUrl\}/);
    assert.match(materialCard, /target=\{target\}/);
    assert.match(materialCard, /flex-1 items-center gap-3/);
    assert.match(
        materialCard,
        /focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-inset/,
    );
    assert.doesNotMatch(materialCard, /yellow-(?:50|200|300|400|600|900)/);
});

test('authorized stale Resources routes have an accessible Content escape hatch', () => {
    assert.match(
        panel,
        /const hasResources = courseMaterials\.length > 0 \|\| sessionGroups\.length > 0/,
    );
    assert.match(panel, /!hasResources/);
    assert.match(panel, /No course files are available/);
    assert.match(panel, /<Link\s+to=\{contentHref\}/);
    assert.match(panel, /Back to course content/);
});

test('Occurrence views show own materials and inherited session materials separately', () => {
    // A unit's page (CourseUnitPage) lists a time slot's own materials, then its session's
    // (`unit` is the session when a time slot is open).
    const unitPage = read('features/lms/pages/CourseView/CourseUnitPage.tsx');
    assert.match(unitPage, /const materials = session\.attachments \?\? \[\]/);
    assert.match(
        unitPage,
        /const sharedMaterials = slot \? \(unit\.attachments \?\? \[\]\) : \[\]/,
    );
    assert.match(unitPage, /materials\.map/);
    assert.match(unitPage, /sharedMaterials\.map/);
    assert.doesNotMatch(
        unitPage,
        /session\.parent \? session\.parent\.attachments : session\.attachments/,
    );
});

test('Resource heading separation uses layout gaps, not overridden heading margins', () => {
    assert.match(
        panel,
        /aria-labelledby="course-resources-global"\s+className="mb-8 flex flex-col gap-4"/,
    );
    assert.match(
        panel,
        /aria-labelledby="course-resources-sessions"\s+className="flex flex-col gap-6"/,
    );
});
