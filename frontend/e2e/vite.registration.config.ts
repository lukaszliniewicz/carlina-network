import path from 'node:path';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { defineConfig } from 'vite';

const directory = path.dirname(fileURLToPath(import.meta.url));
const themeRoot =
    process.env.IARF_THEME_REPO || path.resolve(directory, '../../../IARF2025/iarf-theme');
export default defineConfig({
    root: path.join(directory, 'harness'),
    plugins: [
        react(),
        tailwindcss(),
        {
            name: 'course-critical-styles-fixture',
            configureServer(server) {
                server.middlewares.use((request, response, next) => {
                    const url = new URL(request.url || '/', 'http://127.0.0.1');
                    if (url.pathname === '/theme-login.html') {
                        response.setHeader('Content-Type', 'text/html; charset=utf-8');
                        response.end(
                            execFileSync('php', [
                                path.join(directory, 'harness/theme-login.php'),
                                themeRoot,
                                url.searchParams.get('mode') || 'system',
                            ]),
                        );
                        return;
                    }
                    const themeAssets: Record<string, string> = {
                        '/theme-base.css': 'assets/build/index.css',
                        '/theme-tokens.css': 'inc/appearance-v1/tokens.css',
                        '/theme-controls.css': 'inc/appearance-controls.css',
                    };
                    if (themeAssets[url.pathname]) {
                        response.setHeader('Content-Type', 'text/css');
                        response.end(readFileSync(path.join(themeRoot, themeAssets[url.pathname])));
                        return;
                    }
                    if (url.pathname === '/login-preview-no-submit') {
                        response.statusCode = 405;
                        response.end('Authentication is disabled in this preview.');
                        return;
                    }
                    if (request.url !== '/course-critical.css') return next();
                    const source = readFileSync(
                        path.resolve(
                            directory,
                            '../../wp-content/plugins/iarf-network/iarf-network.php',
                        ),
                        'utf8',
                    );
                    const css = source.match(/\$critical_css = <<<'CSS'\n([\s\S]*?)\nCSS;/)?.[1];
                    if (!css) throw new Error('Production critical CSS was not found');
                    response.setHeader('Content-Type', 'text/css');
                    response.end(css);
                });
            },
        },
    ],
    resolve: { alias: { '@': path.resolve(directory, '../src') } },
    server: { host: '127.0.0.1', port: 4193, strictPort: true },
    build: {
        outDir: path.join(directory, 'dist/registration'),
        emptyOutDir: true,
        rolldownOptions: {
            input: ['registration', 'lms-access', 'course-first-paint', 'newsletter-settings'].map(
                (name) => path.join(directory, `harness/${name}.html`),
            ),
        },
    },
});
