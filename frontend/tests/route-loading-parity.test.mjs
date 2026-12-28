/**
 * The server skeleton (iarf-network.php) and the client one (routeLoadingContract.ts) choose
 * the same variant and course page for the same address. Both sides are called with the same
 * paths: the PHP functions run as written, with only the WordPress calls they make stubbed.
 *
 *   node --test tests/route-loading-parity.test.mjs
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const plugin = fs.readFileSync(
    path.join(frontendRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
    'utf8',
);

/** The source of one top-level PHP function, from `function name(` to its closing brace. */
function phpFunction(name) {
    const start = plugin.indexOf(`function ${name}(`);
    assert.notEqual(start, -1, `${name}() is missing from iarf-network.php`);
    let depth = 0;
    for (let i = plugin.indexOf('{', start); i < plugin.length; i += 1) {
        if (plugin[i] === '{') depth += 1;
        if (plugin[i] === '}' && --depth === 0) return plugin.slice(start, i + 1);
    }
    throw new Error(`${name}() has no closing brace`);
}

const PATHS = [
    '/network/courses',
    '/network/courses/',
    '/network/courses/create',
    '/network/courses/74',
    '/network/courses/74/',
    '/network/courses/74/edit',
    '/network/courses/74/manage/overview',
    '/network/courses/74/work',
    '/network/courses/74/work/',
    '/network/courses/74/work/12',
    '/network/courses/74/progress',
    '/network/courses/74/join',
    '/network/courses/74/content/week-1-opening',
    '/network/courses/74/content/week-1-opening/text/reader',
    '/network/members/ada',
    '/network/members/ada/',
    '/network/members/ada/activity',
    '/network/members/ada/notifications',
    '/network/members/ada/settings/notifications/',
    '/network/messages',
    '/network/activity',
];

function serverAnswers() {
    const harness = `<?php
function __( $text, $domain = null ) { return $text; }
function home_url( $path = '' ) { return 'https://network.test' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
${phpFunction('iarf_network_route_loading_variant')}
${phpFunction('iarf_network_course_loading_page')}
${phpFunction('iarf_network_is_member_section')}
$out = array();
foreach ( json_decode( stream_get_contents( STDIN ), true ) as $path ) {
    $out[ $path ] = array( iarf_network_route_loading_variant( $path )[0], iarf_network_course_loading_page( $path ), iarf_network_is_member_section( $path ) );
}
echo json_encode( $out );
`;
    const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'route-loading-')), 'harness.php');
    fs.writeFileSync(file, harness);
    const run = spawnSync('php', ['-d', 'display_errors=stderr', file], {
        input: JSON.stringify(PATHS),
        encoding: 'utf8',
    });
    fs.rmSync(path.dirname(file), { recursive: true, force: true });
    assert.equal(run.status, 0, run.stderr);
    return JSON.parse(run.stdout);
}

test('server and client skeletons agree on the variant and the course page', async () => {
    const priorWindow = globalThis.window;
    globalThis.window = {
        IARF_Settings: { app_root: '/network' },
        wp: { i18n: { __: (text) => text } },
    };
    const vite = await createServer({
        root: frontendRoot,
        appType: 'custom',
        logLevel: 'error',
        optimizeDeps: { noDiscovery: true },
        server: { middlewareMode: true },
    });
    try {
        const { getRouteLoadingSpec, courseSkeletonPage, isMemberSection } =
            await vite.ssrLoadModule('/src/shared/components/routeLoadingContract.ts');
        const server = serverAnswers();
        for (const pathname of PATHS) {
            const variant = getRouteLoadingSpec(pathname).variant;
            assert.equal(server[pathname][2], isMemberSection(pathname), `section for ${pathname}`);
            assert.equal(server[pathname][0], variant, `variant for ${pathname}`);
            if (variant === 'course')
                assert.equal(
                    server[pathname][1],
                    courseSkeletonPage(pathname),
                    `course page for ${pathname}`,
                );
        }
        assert.equal(server['/network/members/ada/activity'][2], false);
        assert.equal(server['/network/members/ada/notifications'][2], true);
        // The learner's own Work tab is a course page; an assessment attempt is not.
        assert.equal(server['/network/courses/74/work'][0], 'course');
        assert.equal(server['/network/courses/74/work/12'][0], 'catalog');
        assert.equal(
            server['/network/courses/74/content/week-1-opening/text/reader'][1],
            'reading',
        );
    } finally {
        await vite.close();
        globalThis.window = priorWindow;
    }
});
