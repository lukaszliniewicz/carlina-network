import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import test from 'node:test';
import { translationWorkspaceSource } from './helpers/translation-workspace-source.mjs';
import { courseWizardSource } from './helpers/course-wizard-source.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const read = (relativePath) => readFileSync(path.join(root, relativePath), 'utf8');

function assertAlignedControl(source, marker, message) {
    source = source
        .replace(/\{\s*(['"]) \1\s*\}/g, ' ')
        .replace(/\s+/g, ' ')
        .replace(/> /g, '>')
        .replace(/ <\/span>/g, '</span>');
    marker = marker
        .replace(/\s+/g, ' ')
        .replace(/> /g, '>')
        .replace(/ <\/span>/g, '</span>');
    const markerIndex = source.indexOf(marker);
    assert.notEqual(markerIndex, -1, `${message}: marker not found`);
    const context = source.slice(Math.max(0, markerIndex - 700), markerIndex + marker.length);
    assert.match(
        context,
        /className=(?:"[^"]*(?:flex|inline-flex)[^"]*items-center[^"]*gap-[^"]*"|\{`[^`]*(?:flex|inline-flex)[^`]*items-center[^`]*gap-[^`]*`\})[\s\S]*<Icon\b/,
        message,
    );
}

test('course header icon-label actions keep explicit spacing and vertical centring', () => {
    const toolbar = read('src/features/lms/pages/CourseView/header/CoursePageToolbar.tsx');
    const source = read('src/features/lms/pages/CourseView/header/CourseManagerMenu.tsx');
    const css = read('src/features/lms/pages/CourseView/courseView.css');
    assert.match(
        toolbar,
        /aria-label=\{__\('Take a tour', 'iarf-network'\)\}\s+title=\{__\('Take a tour', 'iarf-network'\)\}\s+className="course-utility-button course-utility-button--worded"[^>]*>\s*<Icon name="compass"/,
    );
    for (const label of ['Edit', 'Manage learning', 'Languages & translation']) {
        const marker = new RegExp(
            `<span>\\s*\\{__\\(\\s*'${label.replace('&', '&')}',\\s*'iarf-network',?\\s*\\)\\}\\s*</span>`,
        );
        const match = marker.exec(source);
        assert.ok(match, `${label}: marker not found`);
        assert.match(
            source.slice(Math.max(0, match.index - 400), match.index),
            /className="course-manager-action"[\s\S]*<Icon\b/,
        );
    }
    assert.match(
        css,
        /\.iarf-network\s+\.course-utility-button,\s*\.iarf-network\s+\.course-manager-action,[^{]*\{\s*display:\s*flex;\s*align-items:\s*center;\s*gap:\s*0\.5rem;/,
    );
});

test('poll icon-label controls use flex centring rather than baseline margins', () => {
    const source = read('src/features/polls/components/PollCard.tsx');

    assert.match(
        source,
        /className="inline-flex items-center justify-center gap-1\.5[^"\n]*"[\s\S]{0,220}?<Icon name="pen-to-square" \/>\s*\{__\('Change Vote', 'iarf-network'\)\}/,
    );
    assert.match(
        source,
        /className="inline-flex items-center gap-1 text-orange-500">\s*<Icon name="user-secret" \/>\s*\{__\('Anonymous', 'iarf-network'\)\}/,
    );
    assert.match(
        source,
        /className="inline-flex items-center gap-1">\s*<Icon name="check-double" \/>\s*\{__\('Multiple Choice', 'iarf-network'\)\}/,
    );
    assert.match(
        source,
        /className="inline-flex items-center gap-1 text-blue-400">\s*<Icon name="pen-to-square" \/>\s*\{__\('Editable', 'iarf-network'\)\}/,
    );
});

test('common LMS action clusters keep icon and text aligned without margin hacks', () => {
    const catalog = read('src/features/lms/pages/CourseCatalog/index.tsx');
    const catalogCss = read('src/features/lms/pages/CourseCatalog/catalogueHeader.css');
    const workspace = read(
        'src/features/lms/pages/CourseManagementWorkspace/components/WorkspaceHeader.tsx',
    );
    const wizard = courseWizardSource();
    const translation = translationWorkspaceSource();
    const assessments = read(
        'src/features/lms/pages/CourseManagementWorkspace/modules/AssessmentsModule.tsx',
    );

    assert.match(
        catalog,
        /className="catalogue-actions-panel"[\s\S]*<Icon name="cloud-arrow-down" \/>\s*\{' '\}\s*\{__\('Import', 'iarf-network'\)\}/,
    );
    assert.match(
        catalog,
        /className="catalogue-actions-panel"[\s\S]*<Icon name="plus" \/>\s*\{__\('Create Item', 'iarf-network'\)\}/,
    );
    assert.match(
        catalogCss,
        /\.catalogue-actions-panel\s+:is\(button,\s*a\)\s*\{\s*display:\s*flex;\s*align-items:\s*center;\s*gap:\s*0\.75rem;/,
        'Catalogue actions lost icon/text alignment',
    );
    assertAlignedControl(
        workspace,
        "<Icon name=\"cloud-upload-alt\" /> <span>{__('Publish', 'iarf-network')}</span>",
        'Publication action lost icon/text alignment',
    );
    assertAlignedControl(
        workspace,
        '<Icon name="eye" /> <span className="sr-only sm:not-sr-only">',
        'Participant view action lost icon/text alignment',
    );
    assertAlignedControl(wizard, 'Save settings', 'Save settings action lost icon/text alignment');
    assertAlignedControl(
        translation,
        "<Icon name=\"arrow-left\" /> {__('Return to management', 'iarf-network')}",
        'Translation back action lost icon/text alignment',
    );
    assertAlignedControl(
        translation,
        "<Icon name=\"cog\" /> {__('Settings', 'iarf-network')}",
        'Translation settings action lost icon/text alignment',
    );
    assertAlignedControl(
        assessments,
        "<Icon name=\"plus\" /> {__('Add criterion', 'iarf-network')}",
        'Assessment action lost icon/text alignment',
    );

    assert.doesNotMatch(catalog, /<Icon name="(?:cloud-arrow-down|plus)" className="mr-/);
    assert.doesNotMatch(translation, /<Icon name="(?:arrow-left|globe|cog|film)" className="mr-/);
});
