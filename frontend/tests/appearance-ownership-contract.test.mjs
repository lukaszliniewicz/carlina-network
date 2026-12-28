import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';
import { JSDOM } from 'jsdom';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const repoRoot = path.resolve(frontendRoot, '..');
const readSrc = (file) => fs.readFileSync(path.join(frontendRoot, file), 'utf8');
const readRepo = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');

const SCOPE_V1 = 'v1';
const SCOPE_LEGACY = 'legacy-light';

/* Real DOM with a controllable OS scheme. Capability is injected per case. */
function makeDom({ osDark }) {
    const dom = new JSDOM('<!DOCTYPE html><html><head></head><body></body></html>', {
        pretendToBeVisual: true,
    });
    const { window } = dom;
    const listeners = new Set();
    window.matchMedia = (query) => ({
        matches: osDark && query.includes('prefers-color-scheme: dark'),
        media: query,
        addEventListener: (_type, listener) => listeners.add(listener),
        removeEventListener: (_type, listener) => listeners.delete(listener),
    });
    return { dom, window };
}

function makeCapability(window, { preference = 'system', mode = 'dark' } = {}) {
    const listeners = new Set();
    const state = { preference, mode, persistence: 'available', revision: 0 };
    window.IARFAppearanceV1 = {
        version: '1.0.0',
        owner: 'iarf-network',
        scope: 'products',
        getState: () => ({ ...state }),
        setPreference: () => true,
        subscribe: (listener) => {
            listeners.add(listener);
            listener({ ...state });
            return () => listeners.delete(listener);
        },
    };
}

async function loadBoundary() {
    const vite = await createServer({
        root: frontendRoot,
        appType: 'custom',
        logLevel: 'error',
        optimizeDeps: { noDiscovery: true },
        server: { middlewareMode: true },
    });
    try {
        const module = await vite.ssrLoadModule('/src/shared/appearance/boundary.ts');
        return { vite, bindAppearanceBoundary: module.bindAppearanceBoundary };
    } catch (error) {
        await vite.close();
        throw error;
    }
}

test('owner roots stay v1 in OS dark and downgrade only when unmarked', async (t) => {
    const { vite, bindAppearanceBoundary } = await loadBoundary();
    t.after(() => vite.close());

    const { window } = makeDom({ osDark: true });
    const marked = window.document.createElement('div');
    marked.setAttribute('data-iarf-appearance', SCOPE_V1);
    window.document.body.appendChild(marked);
    const unbindMarked = bindAppearanceBoundary(marked, marked, undefined);
    assert.equal(marked.getAttribute('data-iarf-appearance'), SCOPE_V1);
    assert.equal(marked.getAttribute('data-iarf-mode'), 'dark');
    unbindMarked();

    const unmarked = window.document.createElement('div');
    window.document.body.appendChild(unmarked);
    const unbindUnmarked = bindAppearanceBoundary(unmarked, unmarked, undefined);
    assert.equal(
        unmarked.getAttribute('data-iarf-appearance'),
        SCOPE_LEGACY,
        'an owner without the static v1 marker downgrades (the 621 route bug)',
    );
    unbindUnmarked();
});

test('route canvas bound to a v1 owner stays v1 in OS dark', async (t) => {
    const { vite, bindAppearanceBoundary } = await loadBoundary();
    t.after(() => vite.close());

    const { window } = makeDom({ osDark: true });
    const owner = window.document.createElement('div');
    owner.setAttribute('data-iarf-appearance', SCOPE_V1);
    owner.setAttribute('data-iarf-product', 'network');
    window.document.body.appendChild(owner);
    const unbindOwner = bindAppearanceBoundary(owner, owner, undefined);

    const canvas = window.document.createElement('div');
    canvas.setAttribute('data-iarf-appearance', SCOPE_V1);
    owner.appendChild(canvas);
    const unbindCanvas = bindAppearanceBoundary(canvas, owner, undefined);
    assert.equal(canvas.getAttribute('data-iarf-appearance'), SCOPE_V1);
    assert.equal(canvas.getAttribute('data-iarf-mode'), 'dark');
    unbindCanvas();
    unbindOwner();
});

test('canvas bound to a legacy owner reproduces the reported downgrade', async (t) => {
    const { vite, bindAppearanceBoundary } = await loadBoundary();
    t.after(() => vite.close());

    const { window } = makeDom({ osDark: true });
    const owner = window.document.createElement('div');
    window.document.body.appendChild(owner);
    const unbindOwner = bindAppearanceBoundary(owner, owner, undefined);
    assert.equal(owner.getAttribute('data-iarf-appearance'), SCOPE_LEGACY);

    const canvas = window.document.createElement('div');
    canvas.setAttribute('data-iarf-appearance', SCOPE_V1);
    owner.appendChild(canvas);
    const unbindCanvas = bindAppearanceBoundary(canvas, owner, undefined);
    assert.equal(
        canvas.getAttribute('data-iarf-appearance'),
        SCOPE_LEGACY,
        'a v1-marked canvas under a legacy owner still downgrades',
    );
    unbindCanvas();
    unbindOwner();
});

test('explicit Light choice wins over OS dark on bound roots', async (t) => {
    const { vite, bindAppearanceBoundary } = await loadBoundary();
    t.after(() => vite.close());

    const { window } = makeDom({ osDark: true });
    makeCapability(window, { preference: 'light', mode: 'light' });
    const owner = window.document.createElement('div');
    owner.setAttribute('data-iarf-appearance', SCOPE_V1);
    window.document.body.appendChild(owner);
    const unbind = bindAppearanceBoundary(owner, owner, undefined);
    assert.equal(owner.getAttribute('data-iarf-appearance'), SCOPE_V1);
    assert.equal(owner.getAttribute('data-iarf-mode'), 'light');
    unbind();
});

test('server mount roots declare v1 with a guarded dark first paint', () => {
    const plugin = readRepo('wp-content/plugins/iarf-network/iarf-network.php');
    assert.match(
        plugin,
        /'data-iarf-appearance'\s*=>\s*'v1'/,
        'PHP mount roots must carry the static v1 marker for first paint',
    );
    assert.match(
        plugin,
        /First-paint dark surfaces for owned v1 roots/,
        'critical CSS must carry the dark first-paint block',
    );
    assert.match(
        plugin,
        /prefers-color-scheme:dark.*html:not\(\[data-iarf-mode\]\)/s,
        'critical OS fallback must yield to a bound mode',
    );
    for (const covered of [
        '.iarf-app-loading__sidebar',
        '.iarf-app-loading__block',
        '.iarf-app-loading__message-row',
        '.iarf-ssr-preview__header',
        '.iarf-course-view-shell',
        'color-scheme:dark',
    ]) {
        assert.ok(plugin.includes(covered), `critical first paint must cover ${covered}`);
    }
});

test('app owner roots declare the static v1 marker in source', () => {
    const main = readSrc('src/main.tsx');
    const shell = readSrc('src/network-shell.tsx');
    assert.match(
        main,
        /setAttribute\('data-iarf-appearance', 'v1'\)/,
        'main.tsx owner roots must carry the static v1 marker',
    );
    assert.match(
        shell,
        /setAttribute\('data-iarf-appearance', 'v1'\)/,
        'network-shell.tsx owner root must carry the static v1 marker',
    );
    const layout = readSrc('src/shared/components/Layout.tsx');
    assert.match(layout, /data-iarf-appearance="v1"/, 'canvas keeps its v1 marker');
    assert.match(
        layout,
        /useAppearanceDescendant\(contentRef\)/,
        'canvas binds to the v1 owner, not the document',
    );
});
