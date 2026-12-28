import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { VitePWA } from 'vite-plugin-pwa';
import path from 'path';
import fs from 'fs';
import { createReactCompilerPlugins } from './scripts/react-compiler-config.mjs';
import { createCalendarEngineIsolationPlugin } from './scripts/calendar-engine-isolation.mjs';
import { MERMAID_REGISTRY_CHUNK, trimMermaidLayouts } from './scripts/mermaid-layouts.mjs';
import { BUNDLE_MODULE_LIST, createBundleModuleListWriter } from './scripts/bundle-module-list.mjs';

const distUrlPrefix = '/wp-content/plugins/iarf-network/frontend/dist/';
let appShellOutputDirectory;
const appShellOutputPlugin = {
    name: 'iarf-app-shell-output',
    apply: 'build',
    configResolved(config) {
        appShellOutputDirectory = path.resolve(config.root, config.build.outDir);
    },
};
// The app draws diagrams with the dagre layout only, so Mermaid's ELK and cose-bilkent loaders
// are left out of its registry. See scripts/mermaid-layouts.mjs.
const trimUnusedMermaidLayouts = {
    name: 'iarf-trim-unused-mermaid-layouts',
    transform(code, id) {
        if (!MERMAID_REGISTRY_CHUNK.test(id)) return null;
        const trimmed = trimMermaidLayouts(code);
        return trimmed === null ? null : { code: trimmed, map: null };
    },
};
// The packaging step names every module the build holds. See scripts/bundle-module-list.mjs.
const bundleModuleList = createBundleModuleListWriter(path.join(__dirname, BUNDLE_MODULE_LIST));
const profilingMode = process.env.IARF_REACT_PROFILING || 'off';
if (!['off', 'on'].includes(profilingMode)) {
    throw new Error("IARF_REACT_PROFILING must be 'off' or 'on'");
}
const profilingEnabled = profilingMode === 'on';

const appShellPrecacheUrlPatterns = [
    /\/pwa-\d+\.png$/,
    /\/pwa-maskable-\d+\.png$/,
    /\/badge\.png$/,
    /(^|\/)manifest\.webmanifest$/,
];

const readAppShellAssetUrls = () => {
    const htmlPath = path.join(appShellOutputDirectory, 'index.html');

    if (!fs.existsSync(htmlPath)) {
        throw new Error(`Unable to find ${htmlPath} while filtering the PWA precache manifest.`);
    }

    const html = fs.readFileSync(htmlPath, 'utf8');
    const urls = new Set();
    const assetPattern = /(?:src|href)=["']\.\/(assets\/[^"']+)["']/g;
    let match;

    while ((match = assetPattern.exec(html)) !== null) {
        urls.add(`${distUrlPrefix}${match[1]}`);
    }

    return urls;
};

const filterAppShellPrecacheEntries = (entries) => {
    const shellAssetUrls = readAppShellAssetUrls();
    const manifest = entries.filter((entry) => {
        const url = entry.url || '';
        return (
            shellAssetUrls.has(url) ||
            appShellPrecacheUrlPatterns.some((pattern) => pattern.test(url))
        );
    });

    return { manifest, warnings: [] };
};

// https://vite.dev/config/
export default defineConfig({
    define: { __IARF_REACT_PROFILING__: JSON.stringify(profilingEnabled) },
    // Keep the class-map transform active in development as well as release builds.
    optimizeDeps: { exclude: ['@fullcalendar/react'] },
    plugins: [
        appShellOutputPlugin,
        trimUnusedMermaidLayouts,
        bundleModuleList.plugin('app'),
        createCalendarEngineIsolationPlugin({ root: __dirname }),
        tailwindcss(),
        react(),
        ...createReactCompilerPlugins({ root: __dirname }),
        VitePWA({
            strategies: 'injectManifest',
            srcDir: 'src',
            filename: 'sw.js',
            registerType: 'autoUpdate',
            injectRegister: false, // We register manually in WP to handle root scope
            manifest: {
                // PHP puts the site's own names, icons and colour in (inc/network-identity.php). These are the
                // neutral values the build writes; the maskable icons keep their mark inside the safe circle.
                name: 'Network',
                short_name: 'Network',
                id: '/network/',
                theme_color: '#1F2937',
                background_color: '#ffffff',
                display: 'standalone',
                scope: '/',
                start_url: '/network/',
                icons: [
                    {
                        src: '/wp-content/plugins/iarf-network/frontend/dist/pwa-192.png',
                        sizes: '192x192',
                        type: 'image/png',
                        purpose: 'any',
                    },
                    {
                        src: '/wp-content/plugins/iarf-network/frontend/dist/pwa-maskable-192.png',
                        sizes: '192x192',
                        type: 'image/png',
                        purpose: 'maskable',
                    },
                    {
                        src: '/wp-content/plugins/iarf-network/frontend/dist/pwa-512.png',
                        sizes: '512x512',
                        type: 'image/png',
                        purpose: 'any',
                    },
                    {
                        src: '/wp-content/plugins/iarf-network/frontend/dist/pwa-maskable-512.png',
                        sizes: '512x512',
                        type: 'image/png',
                        purpose: 'maskable',
                    },
                ],
            },
            injectManifest: {
                // The worker is bundled by a build of its own; its modules are named too.
                buildPlugins: {
                    vite: [
                        bundleModuleList.plugin('service-worker', {
                            renamed: { 'sw.mjs': 'sw.js' },
                        }),
                    ],
                },
                globIgnores: [
                    '**/index.html',
                    '**/manifest.webmanifest',
                    '**/sw.js',
                    '**/service-worker.js',
                    '**/heic-converter-*.js',
                    '**/heic2any-*.js',
                ],
                globPatterns: ['**/*.{js,css,png,svg,ico,woff2}'],
                // The name of each file under assets/ carries its content hash, so no revision is
                // needed: a revision makes the worker fetch the file again. Workbox tests this after
                // modifyURLPrefix, so the pattern is the full address.
                dontCacheBustURLsMatching:
                    /^\/wp-content\/plugins\/iarf-network\/frontend\/dist\/assets\//,
                maximumFileSizeToCacheInBytes: 4 * 1024 * 1024,
                manifestTransforms: [filterAppShellPrecacheEntries],
                modifyURLPrefix: {
                    '': '/wp-content/plugins/iarf-network/frontend/dist/',
                },
            },
        }),
    ],
    resolve: {
        dedupe: ['react', 'react-dom'],
        alias: {
            ...(profilingEnabled
                ? {
                      'react-dom/client': path.resolve(
                          __dirname,
                          'node_modules/react-dom/profiling.js',
                      ),
                  }
                : {}),
            '@': path.resolve(__dirname, './src'),
            '@wordpress/i18n': path.resolve(__dirname, './src/shared/i18n/wordpress.ts'),
        },
    },
    base: '',
    build: {
        manifest: true,
        outDir: 'dist',
        emptyOutDir: true,
        rolldownOptions: {
            input: ['index.html', 'shell.html', 'search.html', 'early.html'],
            output: {
                codeSplitting: {
                    includeDependenciesRecursively: false,
                    groups: [
                        {
                            name: 'react-runtime',
                            test: /\/node_modules\/(react|react-dom|scheduler)\//,
                            priority: 20,
                        },
                        {
                            name: 'router',
                            test: /\/node_modules\/(react-router|@remix-run\/router)/,
                        },
                        // Keep these package families together: splitting their base classes
                        // into app chunks introduces cycles before those classes initialize.
                        {
                            name: 'query-client',
                            test: /\/node_modules\/(@tanstack\/(react-query|query-core)|axios)\//,
                        },
                        {
                            name: 'realtime',
                            test: /\/node_modules\/(socket.io-client|socket.io-parser|engine.io-client|engine.io-parser|@socket.io\/component-emitter)\//,
                        },
                        {
                            name: 'calendar',
                            test: /\/node_modules\/@fullcalendar\//,
                            includeDependenciesRecursively: true,
                        },
                        {
                            name: 'editor',
                            test: /\/node_modules\/@tiptap\//,
                            includeDependenciesRecursively: true,
                        },
                        { name: 'heic-converter', test: /\/node_modules\/heic2any\// },
                    ],
                },
            },
        },
        chunkSizeWarningLimit: 1000,
    },
});
