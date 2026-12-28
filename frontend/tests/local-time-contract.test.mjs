import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repoRoot = path.resolve(root, '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');
const readRepo = (relative) => fs.readFileSync(path.join(repoRoot, relative), 'utf8');

test('shared rich-text editor exposes /time as an editable semantic node', () => {
    const editor = read('src/shared/components/RichTextEditor.tsx');
    const extensions = read('src/shared/editor/richTextExtensions.ts');
    const node = read('src/shared/time/LocalTimeNode.ts');
    const dialog = read('src/shared/time/LocalTimeEditorDialog.tsx');

    assert.match(editor, /createRichTextExtensions\(/);
    assert.match(extensions, /LocalTimeNode,/);
    assert.match(editor, /\(\?:\^\|\\s\)\\\/time\$/);
    assert.match(editor, /Insert localized time \(\/time\)/);
    assert.match(editor, /updateAttributes\('localTime'/);
    assert.match(node, /name:\s*'localTime'/);
    assert.match(node, /group:\s*'inline'/);
    assert.match(node, /atom:\s*true/);
    assert.match(node, /time\.iarf-local-time/);
    assert.match(node, /data-iarf-source-timezone/);
    assert.match(dialog, /dd-mm-yyyy hh:mm/);
    assert.match(dialog, /Read this time as UTC/);
    assert.match(dialog, /browser’s time zone/);
    // That it does not submit the form around it is tested in shared-dialog-browser.test.mjs.
    assert.match(dialog, /<Dialog\b/);
});

test('viewer runtime localizes times and discloses original conversion context', () => {
    const runtime = read('src/shared/time/LocalTimeRuntime.tsx');
    const main = read('src/main.tsx');
    const css = read('src/index.css');

    assert.match(main, /LocalTimeRuntime/);
    assert.match(runtime, /Intl\.DateTimeFormat/);
    assert.match(runtime, /viewerTimezone/);
    assert.match(runtime, /Converted automatically/);
    assert.match(runtime, /Original:/);
    assert.match(runtime, /weekday:\s*'short'/);
    assert.match(runtime, /tabindex/);
    assert.match(runtime, /aria-label/);
    assert.match(runtime, /MutationObserver/);
    assert.match(runtime, /closest\('\.ProseMirror'\)/);
    assert.match(css, /time\.iarf-local-time/);
    assert.match(css, /text-decoration-style:\s*dotted/);
    assert.match(css, /font-variant-numeric:\s*tabular-nums/);
});

test('private-message composer converts and preserves /time widgets', () => {
    const content = read('src/features/messaging/chatMessageContent.ts');
    const composer = read('src/features/messaging/components/ChatComposer.tsx');
    assert.match(content, /convertLocalTimeCommandsToHtml/);
    assert.match(content, /localTimeFromElement/);
    assert.match(content, /localTimeToCommand/);
    assert.match(composer, /setLocalTimeDialogOpen\(true\)/);
    assert.match(content, /time\.iarf-local-time/);
    assert.match(composer, /<LocalTimeEditorDialog/);
});

test('WordPress sanitizers preserve only the inert semantic time contract', () => {
    const helpers = readRepo('wp-content/plugins/iarf-network/inc/helpers.php');

    assert.match(helpers, /'time'\s*=>\s*\[/);
    assert.match(helpers, /'datetime'\s*=>\s*true/);
    assert.match(helpers, /'data-iarf-source-local'\s*=>\s*true/);
    assert.match(helpers, /'data-iarf-source-timezone'\s*=>\s*true/);
    assert.match(helpers, /wp_kses_allowed_html/);
    assert.doesNotMatch(helpers, /\$tags\['time'\]\s*=\s*array_merge/);
    const timeBlock = helpers.match(/'time'\s*=>\s*\[([\s\S]*?)\n\s*\],/)?.[1] || '';
    assert.ok(timeBlock);
    assert.doesNotMatch(timeBlock, /'style'\s*=>\s*true/);
});
