import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    checkDeploymentMetadata,
    checkNetworkArtifact,
    collectCompiledLanguageFiles,
    packagedPathPattern,
    readPackage,
    verifyPackagedNotices,
} from './check-artifact.mjs';
import { buildThirdPartyNotices } from './third-party-notices.mjs';

/** Zip the given files (or the named paths of them), and use the package read from the archive. */
function withPackage(files, zipArgs, use) {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-artifact-layout-'));
    const content = path.join(directory, 'content');
    try {
        for (const [name, text] of Object.entries(files)) {
            fs.mkdirSync(path.dirname(path.join(content, name)), { recursive: true });
            fs.writeFileSync(path.join(content, name), text);
        }
        const archive = path.join(directory, 'iarf-network.zip');
        execFileSync('zip', ['-q', '-r', archive, ...zipArgs], { cwd: content });
        return use(readPackage(archive));
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
}

/** The same files under iarf-network/, as a current package holds them. */
function inFolder(files) {
    return Object.fromEntries(
        Object.entries(files).map(([name, content]) => [`iarf-network/${name}`, content]),
    );
}

const header = (version) => `<?php\n/**\n * Version: ${version}\n */\n`;
const plugin = {
    'iarf-network.php': '<?php\n',
    'inc/a.php': '<?php\n',
    'frontend/dist/sw.js': 'self.skipWaiting();\n',
};
const deployable = {
    'iarf-network.php': header('9.8.9'),
    'frontend/dist/.vite/manifest.json': '{}\n',
    'frontend/dist/sw.js': 'self.skipWaiting();\n',
    'frontend/dist/offline.html': '<!doctype html>\n',
    'frontend/dist/robots.txt': 'User-agent: *\n',
    'uninstall.php': '<?php\n',
};

test('an older package with the plugin at its root gives plugin-relative names', () => {
    withPackage(plugin, ['.'], (pkg) => {
        assert.equal(pkg.folder, '');
        assert.ok(pkg.entries.includes('iarf-network.php'));
        assert.ok(pkg.entries.includes('inc/a.php'));
        assert.ok(pkg.entries.includes('frontend/dist/sw.js'));
    });
});

test('a current package in one iarf-network/ folder gives the same plugin-relative names', () => {
    const flat = withPackage(plugin, ['.'], (pkg) => pkg.entries);
    withPackage(inFolder(plugin), ['iarf-network'], (folded) => {
        assert.equal(folded.folder, 'iarf-network/');
        assert.deepEqual([...folded.entries].sort(), [...flat].sort());
        assert.ok(!folded.entries.includes('iarf-network'));
    });
});

test('a folder package with a file beside its folder is refused', () => {
    assert.throws(
        () =>
            withPackage(
                { 'iarf-network/iarf-network.php': '<?php\n', 'readme.txt': 'x\n' },
                ['.'],
                () => {},
            ),
        /Archive file outside iarf-network\//,
    );
});

test('a package with the plugin at its root and inside its folder is refused', () => {
    assert.throws(
        () =>
            withPackage(
                { 'iarf-network.php': '<?php\n', 'iarf-network/iarf-network.php': '<?php\n' },
                ['.'],
                () => {},
            ),
        /Archive file outside iarf-network\//,
    );
});

test('a package without iarf-network.php at its root or in its folder is refused', () => {
    assert.throws(
        () => withPackage({ 'iarf-network/inc/a.php': '<?php\n' }, ['iarf-network'], () => {}),
        /no iarf-network\.php at its root or in iarf-network\//,
    );
});

test('the deployment metadata gives the plugin version of either layout', () => {
    assert.equal(withPackage(deployable, ['.'], checkDeploymentMetadata), '9.8.9');
    assert.equal(
        withPackage(inFolder(deployable), ['iarf-network'], checkDeploymentMetadata),
        '9.8.9',
    );
});

test('the deployment metadata refuses a package without a critical file or a valid version', () => {
    const withoutSw = Object.fromEntries(
        Object.entries(deployable).filter(([name]) => name !== 'frontend/dist/sw.js'),
    );
    assert.throws(
        () => withPackage(withoutSw, ['.'], checkDeploymentMetadata),
        /critical entry: frontend\/dist\/sw\.js/,
    );
    assert.throws(
        () =>
            withPackage(
                { ...deployable, 'iarf-network.php': header('9.8') },
                ['.'],
                checkDeploymentMetadata,
            ),
        /plugin version is invalid: 9\.8/,
    );
    assert.throws(
        () =>
            withPackage(
                { ...deployable, 'iarf-network.php': '<?php\n' },
                ['.'],
                checkDeploymentMetadata,
            ),
        /does not contain a valid plugin version header/,
    );
});

test('the deployment metadata refuses a package without the uninstall file in either layout', () => {
    const withoutUninstall = Object.fromEntries(
        Object.entries(deployable).filter(([name]) => name !== 'uninstall.php'),
    );
    assert.throws(
        () => withPackage(withoutUninstall, ['.'], checkDeploymentMetadata),
        /critical entry: uninstall\.php/,
    );
    assert.throws(
        () => withPackage(inFolder(withoutUninstall), ['iarf-network'], checkDeploymentMetadata),
        /critical entry: uninstall\.php/,
    );
});

test('the packaged path pattern takes the uninstall file and nothing that only looks like it', () => {
    assert.match('uninstall.php', packagedPathPattern);
    assert.doesNotMatch('uninstall.php.bak', packagedPathPattern);
    assert.doesNotMatch('uninstall.php/x', packagedPathPattern);
});

test('the build names the uninstall file', () => {
    const here = path.dirname(fileURLToPath(import.meta.url));
    const build = fs.readFileSync(path.join(here, '..', 'build-zip.js'), 'utf8');
    const listed = (text, opening, closing) => {
        const start = text.indexOf(opening);
        return (
            start >= 0 &&
            text.slice(start, text.indexOf(closing, start)).includes("'uninstall.php'")
        );
    };
    assert.ok(
        listed(build, 'const packageSources = [', '];'),
        'build-zip.js does not put uninstall.php in packageSources',
    );
});

test('the checker refuses an archive that is not named iarf-network.zip', () => {
    assert.throws(
        () => checkNetworkArtifact(path.join(os.tmpdir(), 'iarf-network-old.zip')),
        /must be named iarf-network\.zip/,
    );
});

test('a translation without its compiled catalogue stops the packer and the artifact check', () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-artifact-languages-'));
    try {
        const languages = path.join(root, 'languages');
        fs.mkdirSync(languages);
        fs.writeFileSync(path.join(languages, 'iarf-network.pot'), '');
        fs.writeFileSync(path.join(languages, 'iarf-network-pl_PL.po'), '');
        assert.throws(
            () => collectCompiledLanguageFiles(root),
            /languages\/iarf-network-pl_PL\.po has no compiled catalogue languages\/iarf-network-pl_PL\.mo/,
        );
        fs.writeFileSync(path.join(languages, 'iarf-network-pl_PL.mo'), '');
        assert.deepEqual(collectCompiledLanguageFiles(root), ['languages/iarf-network-pl_PL.mo']);
    } finally {
        fs.rmSync(root, { recursive: true, force: true });
    }
});

test('the notices in the archive must be the ones the working tree gives for the same build', () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-artifact-notices-'));
    try {
        const frontend = path.join(root, 'frontend');
        const plugin = path.join(root, 'wp-content/plugins/iarf-network');
        fs.mkdirSync(path.join(frontend, '.build-inventory'), { recursive: true });
        fs.mkdirSync(path.join(plugin, 'vendor/composer'), { recursive: true });
        const none = { outputs: [], assets: [] };
        fs.writeFileSync(
            path.join(frontend, '.build-inventory/bundle-modules.json'),
            JSON.stringify({ schema: 1, builds: { app: none, 'service-worker': none } }),
        );
        fs.mkdirSync(path.join(plugin, 'inc/modules/events/calendar/build'), { recursive: true });
        fs.writeFileSync(
            path.join(plugin, 'inc/modules/events/calendar/build/third-party.json'),
            JSON.stringify({ schema: 1, files: [], packages: [], licenceTexts: {} }),
        );
        fs.writeFileSync(
            path.join(plugin, 'vendor/composer/installed.json'),
            JSON.stringify({ packages: [] }),
        );
        fs.writeFileSync(
            path.join(plugin, 'vendor/composer/LICENSE'),
            'Copyright (c) Example Authors\n\nPermission is hereby granted, free of charge, to any person obtaining a copy\n',
        );
        const notices = buildThirdPartyNotices({ frontendRoot: frontend, pluginRoot: plugin });
        const archive = (text) => ({
            'iarf-network.php': '<?php\n',
            'THIRD-PARTY-NOTICES.txt': text,
        });

        withPackage(archive(notices), ['.'], (pkg) =>
            assert.doesNotThrow(() => verifyPackagedNotices(root, pkg)),
        );
        withPackage(archive(notices.replace('Licence: MIT', 'Licence: ISC')), ['.'], (pkg) =>
            assert.throws(
                () => verifyPackagedNotices(root, pkg),
                /differs from the notices of the working tree/,
            ),
        );
        withPackage({ 'iarf-network.php': '<?php\n' }, ['.'], (pkg) =>
            assert.throws(
                () => verifyPackagedNotices(root, pkg),
                /has no THIRD-PARTY-NOTICES\.txt/,
            ),
        );
    } finally {
        fs.rmSync(root, { recursive: true, force: true });
    }
});
