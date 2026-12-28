import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repoRoot = path.resolve(frontendRoot, '..');
const readFrontend = (relative) => fs.readFileSync(path.join(frontendRoot, relative), 'utf8');
const readRepo = (relative) => fs.readFileSync(path.join(repoRoot, relative), 'utf8');

test('search ships as a small global bridge with a lazy dialog and native fallback', () => {
    const vite = readFrontend('vite.config.js');
    const bootstrap = readFrontend('src/search/search-bootstrap.ts');
    const plugin = readRepo('wp-content/plugins/iarf-network/iarf-network.php');

    assert.match(vite, /'search\.html'/);
    assert.match(bootstrap, /import\('\.\/search-dialog'\)/);
    assert.match(bootstrap, /\[data-iarf-search-trigger\]/);
    assert.match(bootstrap, /window\.location\.assign\(fallbackUrl/);
    assert.match(bootstrap, /dialogModulePromise = null/);
    assert.match(bootstrap, /SEARCH_SHORTCUT_KEYS = new Set\(\['k'\]\)/);
    assert.match(bootstrap, /SEARCH_SHORTCUT_KEYS\.has\(event\.key\.toLowerCase\(\)\)/);
    assert.match(bootstrap, /event\.preventDefault\(\)/);
    assert.match(plugin, /function iarf_network_get_search_settings\(\)/);
    assert.match(plugin, /'IARF_Search_Settings'/);
    assert.doesNotMatch(
        plugin.match(/if \( \$search_script_enqueued \)[\s\S]+?\n    }/)?.[0] || '',
        /iarf_network_get_frontend_settings/,
    );
});

test('dialog is access-aware, race-safe, keyboard-contained, and DOM-safe', () => {
    const dialog = readFrontend('src/search/search-dialog.ts');

    assert.match(dialog, /role="dialog"/);
    assert.match(dialog, /aria-modal="true"/);
    assert.match(dialog, /this\.trapFocus\(event\)/);
    assert.match(dialog, /this\.setBackgroundInert\(true\)/);
    assert.match(dialog, /this\.lastFocused\?\.isConnected/);
    assert.match(dialog, /this\.searchAbort !== controller/);
    assert.match(dialog, /fetchWithSessionKey\(url/);
    assert.match(dialog, /cache: 'no-store'/);
    assert.match(dialog, /new URL\(value, window\.location\.origin\)/);
    assert.match(dialog, /appendHighlightedText/);
    assert.match(dialog, /target\.append\(document\.createTextNode/);
    assert.match(dialog, /toPlainText\(this\.options\.groupName/);
    assert.match(dialog, /actor_class/);
});

test('group search and Library covers fit the existing responsive layout', () => {
    const group = readFrontend('src/features/groups/pages/GroupView.tsx');
    const css = readFrontend('src/search/search-dialog.css');

    assert.match(group, /data-iarf-search-scope="group"/);
    assert.match(group, /data-iarf-search-group-id=\{group\.id\}/);
    assert.match(group, /Search this group/);
    assert.match(group, /w-full sm:w-auto/);
    assert.match(css, /\.iarf-network-search__media\.is-portrait/);
    assert.match(css, /object-fit: contain/);
    assert.match(css, /height: 100dvh/);
    assert.match(css, /max-height: 620px/);
    assert.match(css, /prefers-reduced-motion: reduce/);
});

test('source defaults and responsive controls keep private and remote sources opt-in', () => {
    const dialog = readFrontend('src/search/search-dialog.ts');
    const css = readFrontend('src/search/search-dialog.css');
    assert.match(dialog, /filter\(\(provider\) => provider\.default_enabled\)/);
    assert.match(dialog, /data-search-select-all/);
    assert.match(dialog, /data-search-clear-all/);
    assert.match(dialog, /const shouldOpen = open &&/);
    assert.match(dialog, /aria-controls="iarf-network-search-mobile-sources"/);
    assert.match(dialog, /setAttribute\('role', 'checkbox'\)/);
    assert.match(dialog, /provider\.has_more/);
    assert.match(dialog, /private async loadMore/);
    assert.match(dialog, /term !== this\.input\.value\.trim\(\)/);
    assert.match(css, /\.iarf-network-search__source-toolbar/);
    assert.match(css, /max-height: min\(280px, 38dvh\)/);
    assert.match(css, /overflow-y: auto/);
});

test('server routes and policy inventory cover both search scopes', () => {
    const rest = readRepo('wp-content/plugins/iarf-network/inc/api/class-search-rest.php');
    const drive = readRepo(
        'wp-content/plugins/iarf-network/inc/services/class-search-provider-drive.php',
    );
    const driveService = readRepo('wp-content/plugins/iarf-network/inc/gdrive-service.php');
    const inventory = JSON.parse(
        readRepo('wp-content/plugins/iarf-network/config/route-policy-inventory.json'),
    );
    const globalRoute = inventory.routes.find((entry) => entry.path === '/iarf/v1/search');
    const groupRoute = inventory.routes.find(
        (entry) => entry.path === '/iarf/v1/groups/(?P<id>\\d+)/search',
    );

    assert.match(rest, /permission_callback'\s*=>\s*\[ \$this, 'can_search_group' \]/);
    assert.match(rest, /if \( ! \$context->can_search_group\( \$group_id \) \)/);
    assert.match(rest, /Cache-Control', 'no-store, private'/);
    assert.match(drive, /\[ 'trustees', 'trustee' \]/);
    assert.match(drive, /IARF_TRUSTEE_DRIVE_GROUP_ID/);
    assert.match(drive, /DEFAULT_TRUSTEE_GROUP_SLUG = 'trustees-work-group'/);
    assert.match(drive, /search_within_roots\(/);
    assert.doesNotMatch(drive, /->search_everything\(/);
    assert.match(driveService, /candidate_root_matches\(/);
    assert.match(driveService, /createBatch\(\)/);
    assert.match(driveService, /array_chunk\( \$file_ids, 100 \)/);
    assert.doesNotMatch(driveService, /get_folder_parent_index/);
    assert.equal(globalRoute?.auth_class, 'public');
    assert.equal(globalRoute?.cache_policy, 'no-store');
    assert.equal(groupRoute?.auth_class, 'relationship');
    assert.equal(groupRoute?.resource?.resolver, 'group:id');
    assert.equal(groupRoute?.cache_policy, 'no-store');
});
