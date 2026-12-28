import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');

test('full app uses a named mount and natural DOM ownership', () => {
    const main = read('src/main.tsx');
    const layout = read('src/shared/components/Layout.tsx');
    const css = read('src/index.css');
    const plugin = read('../wp-content/plugins/iarf-network/iarf-network.php');

    assert.match(main, /getElementById\('iarf-network-app-root'\)/);
    assert.match(plugin, /data-iarf-mount/);
    assert.doesNotMatch(layout, /ScopedPortal|querySelector\('\.site-content'\)/);
    assert.doesNotMatch(css, /site-content > \*:not\(\.iarf-app-content\)/);
    assert.doesNotMatch(css, /iarf-app-page a\.skip-link[\s\S]*display:\s*none/);
});

test('capability, localization, and recovery states are explicit', () => {
    const app = read('src/App.tsx');
    const i18n = read('src/shared/i18n/index.ts');
    const gettext = read('src/shared/i18n/wordpress.ts');
    const state = read('src/shared/components/ProductState.tsx');
    const plugin = read('../wp-content/plugins/iarf-network/iarf-network.php');

    assert.match(app, /CapabilityRoute/);
    assert.match(app, /manage_learning/);
    assert.match(app, /manage_site/);
    assert.match(plugin, /IARF_Frontend_Capability_Projection::for_current_user/);
    assert.match(plugin, /interface_language/);
    assert.match(plugin, /content_language/);
    assert.match(i18n, /Intl\.DateTimeFormat/);
    assert.match(gettext, /\.wp\.i18n/);
    for (const kind of ['offline', 'permission', 'pending', 'suspended', 'degraded', 'not-found']) {
        assert.match(state, new RegExp(`'${kind}'`));
    }
});

test('push devices and privacy requests are self-service and redacted', () => {
    const app = read('src/App.tsx');
    const member = [
        'src/features/directory/components/member-tabs/MemberPrivacySettings.tsx',
        'src/features/directory/components/member-tabs/PushDevicesSection.tsx',
        'src/features/directory/components/member-tabs/PrivacyDataSection.tsx',
    ]
        .map(read)
        .join('\n');
    const pwa = read('src/shared/hooks/usePWA.ts');
    const controller = read(
        '../wp-content/plugins/iarf-network/inc/api/class-system-controller.php',
    );

    assert.match(member, /iarf\/v1\/privacy\/status/);
    assert.match(member, /iarf\/v1\/privacy\/requests/);
    assert.match(member, /iarf\/v1\/push\/devices/);
    assert.match(member, /Get a copy of my data/);
    assert.match(member, /Ask to erase my data/);
    assert.match(app, /path=\{`\$\{ROOT\}\/privacy`\}/);
    assert.match(app, /Manage personal data/);
    assert.doesNotMatch(pwa, /subscription object from browser|sub\.toJSON\(\)\)/);
    assert.match(controller, /push\/devices\/\(\?P<id>/);
});

test('trusted custom-page code remains inside an opaque-origin sandbox', () => {
    const app = read('src/App.tsx');
    const page = read('src/features/groups/pages/GroupCustomPage.tsx');
    const manager = read('src/features/groups/components/GroupManagePages.tsx');
    const sandbox = read('src/features/groups/components/GroupPageSandbox.tsx');
    const service = read('../wp-content/plugins/iarf-network/inc/services/class-group-service.php');

    assert.match(page, /<GroupPageSandbox/);
    assert.match(
        app,
        /path="\/groups\/:slug\/\*"[\s\S]*<Route path=":tab" element=\{<GroupCustomPage \/>\}/,
    );
    assert.match(page, /updateGroupPage/);
    assert.match(page, /Edit page/);
    assert.match(manager, /<GroupPageSandbox/);
    assert.match(manager, /HTML \/ CSS \/ JS/);
    assert.match(sandbox, /'allow-scripts'/);
    assert.match(sandbox, /'allow-popups-to-escape-sandbox'/);
    assert.doesNotMatch(sandbox, /allow-same-origin/);
    assert.match(sandbox, /loading = 'eager'/);
    assert.match(sandbox, /height: Math\.max\(320, Math\.ceil\(nextHeight\)\)/);
    assert.doesNotMatch(sandbox, /Math\.min\(4000/);
    assert.doesNotMatch(page, /querySelectorAll\("script"\)|createElement\("script"\)/);
    assert.match(manager, /Save draft/);
    assert.match(manager, /Version history/);
    assert.match(manager, /Restore this version/);
    assert.match(service, /wp_trash_post/);
    assert.match(service, /group_page_edit_conflict/);
    assert.match(service, /validate_expected_page_revision/);
    assert.match(service, /script-src 'unsafe-inline' https:/);
    assert.match(service, /connect-src https:/);
    assert.match(service, /form-action 'none'/);
    assert.match(service, /target="_blank"/);
});
