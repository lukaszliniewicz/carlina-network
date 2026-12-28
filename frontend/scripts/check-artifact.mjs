import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { existsSync, lstatSync, readdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { translationScript } from '../../scripts/i18n.mjs';
import { buildThirdPartyNotices, NOTICES_FILE } from './third-party-notices.mjs';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
/** The one folder a current package holds the plugin in. */
const packageFolder = 'iarf-network';
const appearanceAssets = [
    'bootstrap.js',
    'provider.php',
    'locale.php',
    'tokens.css',
    'boundary.ts',
];
const excludedLanguageDirectories = new Set([
    '.git',
    '.serena',
    '__fixtures__',
    '__tests__',
    'compiler-maps',
    'fixture',
    'fixtures',
    'node_modules',
    'source-maps',
    'test',
    'tests',
]);

/** First-party test suites are development inputs; locked vendor namespaces are retained. */
export function isFirstPartyTestArtifact(relativePath) {
    const components = relativePath.replaceAll('\\', '/').split('/').filter(Boolean);
    if (!['inc', 'config'].includes(components[0]?.toLowerCase())) return false;
    return (
        components
            .slice(1)
            .some((component) =>
                ['tests', '__tests__', 'fixtures', '__fixtures__'].includes(
                    component.toLowerCase(),
                ),
            ) || /\.(?:test|spec)\.[cm]?[jt]sx?$/i.test(components.at(-1) ?? '')
    );
}

// The package ships the calendar module's built assets. Its source tree and lock file stay in
// the repository: nothing loads them at run time.
const calendarModuleRoot = 'inc/modules/events/calendar/';

/** Paths a Network archive may hold, relative to the plugin folder. WordPress runs uninstall.php when the plugin is deleted. */
export const packagedPathPattern =
    /^(iarf-network\.php$|uninstall\.php$|LICENSE$|THIRD-PARTY-NOTICES\.txt$|frontend\/$|inc\/|config\/|assets\/|frontend\/dist\/|vendor\/|languages\/)/;

export function isUnshippedCalendarSource(relativePath) {
    const normalised = relativePath.replaceAll('\\', '/');
    if (!normalised.startsWith(calendarModuleRoot)) return false;
    const inModule = normalised.slice(calendarModuleRoot.length);
    return inModule === 'package-lock.json' || inModule === 'src' || inModule.startsWith('src/');
}

function isExcludedLanguageArtifact(relativePath) {
    const components = relativePath.split('/');
    const basename = components.at(-1).toLowerCase();
    if (
        components
            .slice(0, -1)
            .some((component) => excludedLanguageDirectories.has(component.toLowerCase()))
    )
        return true;
    if (!/\.(?:mo|json|js)$/i.test(basename)) return true;
    if (/\.map\.json$/i.test(basename)) return true;
    if (/(^|[._-])(?:compiler|source)[._-]?maps?(?:[._-]|$)/i.test(basename)) return true;
    if (/fixture|synthetic/i.test(basename)) return true;
    return /(^|[._-])test(?:[._-]|$)/i.test(basename);
}

/** Return compiled runtime catalogues under the plugin's languages/, relative to its root. */
export function collectCompiledLanguageFiles(pluginRoot) {
    const languagesRoot = path.join(pluginRoot, 'languages');
    if (!existsSync(languagesRoot)) return [];
    const rootInfo = lstatSync(languagesRoot);
    if (rootInfo.isSymbolicLink() || !rootInfo.isDirectory())
        throw new Error('Network languages path must be a real directory');

    const files = [];
    const sources = [];
    const visit = (directory, relativeDirectory = '') => {
        const entries = readdirSync(directory, { withFileTypes: true }).sort((a, b) =>
            a.name.localeCompare(b.name),
        );
        for (const entry of entries) {
            const relativePath = relativeDirectory
                ? `${relativeDirectory}/${entry.name}`
                : entry.name;
            const absolutePath = path.join(directory, entry.name);
            if (entry.isSymbolicLink())
                throw new Error(`Symlink in Network languages: ${relativePath}`);
            if (entry.isDirectory()) {
                if (!excludedLanguageDirectories.has(entry.name.toLowerCase()))
                    visit(absolutePath, relativePath);
                continue;
            }
            if (!entry.isFile())
                throw new Error(`Non-regular entry in Network languages: ${relativePath}`);
            if (entry.name.endsWith('.po')) sources.push(`languages/${relativePath}`);
            if (!isExcludedLanguageArtifact(relativePath)) files.push(`languages/${relativePath}`);
        }
    };
    visit(languagesRoot);
    // A translation reaches the plugin only through its compiled catalogue; without it the
    // package is English-only, and the artifact check would otherwise accept that.
    for (const source of sources) {
        const catalogue = source.replace(/\.po$/, '.mo');
        if (!files.includes(catalogue))
            throw new Error(
                `${source} has no compiled catalogue ${catalogue}: run npm run i18n:compile in frontend/ first`,
            );
    }
    return files;
}

/** Reject links and special nodes before they can enter the staged product archive. */
export function assertNoSymlinksInPackageInput(inputPath, label = 'Network package input') {
    const visit = (absolutePath, relativePath) => {
        const info = lstatSync(absolutePath);
        if (info.isSymbolicLink()) throw new Error(`Symlink in ${label}: ${relativePath}`);
        if (info.isFile()) return;
        if (!info.isDirectory()) throw new Error(`Non-regular entry in ${label}: ${relativePath}`);
        for (const child of readdirSync(absolutePath).sort((a, b) => a.localeCompare(b)))
            visit(path.join(absolutePath, child), `${relativePath}/${child}`);
    };
    visit(inputPath, path.basename(inputPath));
}

/**
 * Read the archive's entries with the plugin folder taken off their names, so one set of checks
 * covers both layouts. Current packages hold one folder, iarf-network/; older packages hold the
 * plugin at their root. The folder is kept to read the bytes.
 */
export function readPackage(archivePath) {
    execFileSync('unzip', ['-tqq', archivePath]);
    const listing = execFileSync('unzip', ['-Z1', archivePath], {
        encoding: 'utf8',
        maxBuffer: 16 * 1024 * 1024,
    });
    const archived = listing.split(/\r?\n/);
    if (archived.at(-1) === '') archived.pop();
    const folder = archived.some((entry) => entry.startsWith(`${packageFolder}/`))
        ? `${packageFolder}/`
        : '';
    const entries = [];
    const normalized = new Set();
    for (const entry of archived) {
        const isDirectory = entry.endsWith('/');
        const name = isDirectory ? entry.slice(0, -1) : entry;
        if (
            !name ||
            name.startsWith('/') ||
            /^[a-z]:/i.test(name) ||
            name.includes('\\') ||
            /[\0-\x1f\x7f]/.test(name) ||
            name
                .split('/')
                .some((part) => !part || part === '.' || part === '..' || /[ .]$/.test(part))
        )
            throw new Error(`Unsafe archive path: ${entry}`);
        if (normalized.has(name)) throw new Error(`Duplicate archive path: ${entry}`);
        normalized.add(name);
        if (folder && name === packageFolder) continue;
        assert.ok(!folder || name.startsWith(folder), `Archive file outside ${folder}: ${entry}`);
        const local = name.slice(folder.length);
        const relative = isDirectory ? `${local}/` : local;
        assert.ok(!isFirstPartyTestArtifact(local), `First-party test artifact: ${entry}`);
        // frontend/ is listed only as the parent folder of frontend/dist/ in a folder package.
        assert.match(relative, packagedPathPattern, `Unexpected packaged path: ${entry}`);
        assert.ok(
            !/(^|\/)(node_modules|\.git|\.env(?:\.[^/]*)?|\.serena)(\/|$)|\.map$/i.test(relative),
            `Forbidden packaged path: ${entry}`,
        );
        entries.push(relative);
    }
    assert.ok(
        entries.includes('iarf-network.php'),
        `Network archive has no iarf-network.php at its root or in ${packageFolder}/`,
    );
    const verboseListing = execFileSync('unzip', ['-Z', '-v', archivePath], {
        encoding: 'utf8',
        maxBuffer: 16 * 1024 * 1024,
    });
    assert.ok(
        !/Unix file attributes \(120[0-7]{3} octal\):\s+l/.test(verboseListing),
        'Network archive contains a symlink',
    );
    return { archivePath, folder, entries };
}

function readPackageEntry(pkg, name) {
    return execFileSync('unzip', ['-p', pkg.archivePath, `${pkg.folder}${name}`], {
        maxBuffer: 32 * 1024 * 1024,
    });
}

function verifyLanguageFiles(pluginRoot, pkg) {
    const entries = pkg.entries;
    const expectedFiles = collectCompiledLanguageFiles(pluginRoot);
    const languageEntries = entries.filter((entry) => entry.startsWith('languages/'));
    const archivedFiles = languageEntries.filter((entry) => !entry.endsWith('/'));
    assert.deepEqual(
        archivedFiles.sort(),
        [...expectedFiles].sort(),
        'Packaged language file list differs from source',
    );
    const expectedDirectories = new Set();
    for (const file of expectedFiles) {
        let directory = path.posix.dirname(file);
        while (directory !== '.') {
            expectedDirectories.add(`${directory}/`);
            directory = path.posix.dirname(directory);
        }
        assert.deepEqual(
            readPackageEntry(pkg, file),
            readFileSync(path.join(pluginRoot, file)),
            `Packaged language bytes differ: ${file}`,
        );
    }
    for (const entry of languageEntries.filter((candidate) => candidate.endsWith('/')))
        assert.ok(expectedDirectories.has(entry), `Unexpected languages directory: ${entry}`);
    // Each handle's catalogue ships twice: JSON for core, and the script file pages link to.
    // The catalogue index is the exception: it is a review document with no script twin.
    for (const json of archivedFiles.filter(
        (entry) => entry.endsWith('.json') && !entry.endsWith('.catalogue-index.json'),
    )) {
        const script = json.replace(/\.json$/, '.js');
        assert.ok(archivedFiles.includes(script), `Catalogue script missing: ${script}`);
        assert.equal(
            readPackageEntry(pkg, script).toString('utf8'),
            translationScript('iarf-network', readPackageEntry(pkg, json).toString('utf8')),
            `Catalogue script differs from its JSON: ${script}`,
        );
    }
    // The app's catalogue is split: a feature's messages are in a part of their own, a script without
    // a JSON twin that the app loads with the feature. Every language has the same parts.
    const { domain, parts } = JSON.parse(
        readFileSync(path.join(repositoryRoot, 'i18n.config.json'), 'utf8'),
    );
    const partPattern = new RegExp(`^(languages/${domain}-.+-${parts.handle})-([a-z]+)\\.js$`);
    const partsByCatalogue = new Map();
    for (const script of archivedFiles.filter((entry) => entry.endsWith('.js'))) {
        if (archivedFiles.includes(script.replace(/\.js$/, '.json'))) continue;
        const [, catalogue, part] = script.match(partPattern) || [];
        assert.ok(
            catalogue && archivedFiles.includes(`${catalogue}.json`),
            `Language script without its catalogue: ${script}`,
        );
        partsByCatalogue.set(catalogue, [...(partsByCatalogue.get(catalogue) || []), part]);
    }
    const catalogues = archivedFiles
        .filter((entry) => entry.endsWith(`-${parts.handle}.json`))
        .map((entry) => entry.replace(/\.json$/, ''));
    const everyPart = [...new Set([...partsByCatalogue.values()].flat())].sort();
    if (catalogues.length) assert.ok(everyPart.length, 'The app has no catalogue parts');
    for (const catalogue of catalogues)
        assert.deepEqual(
            [...(partsByCatalogue.get(catalogue) || [])].sort(),
            everyPart,
            `Catalogue parts missing: ${catalogue}`,
        );
}

function verifyAppearanceRuntime(pluginRoot, pkg) {
    const entries = pkg.entries;
    const runtimeRelative = 'inc/appearance-v1';
    const runtimeDirectory = path.join(pluginRoot, runtimeRelative);
    const runtimeEntries = entries.filter((entry) => entry.startsWith(`${runtimeRelative}/`));
    assert.ok(existsSync(runtimeDirectory), 'Network appearance runtime is missing');
    const runtimeInfo = lstatSync(runtimeDirectory);
    assert.ok(
        runtimeInfo.isDirectory() && !runtimeInfo.isSymbolicLink(),
        'Appearance runtime must be a real directory',
    );
    const sourceFiles = new Set();
    for (const entry of readdirSync(runtimeDirectory, { withFileTypes: true })) {
        assert.ok(
            entry.isFile() && !entry.isSymbolicLink(),
            `Unexpected appearance runtime entry: ${entry.name}`,
        );
        sourceFiles.add(entry.name);
    }
    for (const required of [...appearanceAssets, 'manifest.json'])
        assert.ok(sourceFiles.has(required), `Appearance runtime is missing ${required}`);

    const manifestBytes = readFileSync(path.join(runtimeDirectory, 'manifest.json'));
    assert.ok(
        entries.includes(`${runtimeRelative}/manifest.json`),
        'Appearance manifest is missing from archive',
    );
    assert.deepEqual(
        readPackageEntry(pkg, `${runtimeRelative}/manifest.json`),
        manifestBytes,
        'Packaged appearance manifest differs from source bytes',
    );
    const manifest = JSON.parse(manifestBytes.toString('utf8'));
    assert.equal(manifest.contract, '1.0.0', 'Unexpected appearance manifest contract');
    assert.equal(typeof manifest.sourceRevision, 'string');
    assert.ok(
        manifest.files && typeof manifest.files === 'object' && !Array.isArray(manifest.files),
    );

    const declaredFiles = Object.keys(manifest.files);
    for (const required of appearanceAssets)
        assert.ok(declaredFiles.includes(required), `Appearance manifest is missing ${required}`);
    assert.deepEqual(
        [...sourceFiles].filter((name) => name !== 'manifest.json').sort(),
        declaredFiles.sort(),
        'Appearance manifest file list differs from runtime directory',
    );
    const expectedArchiveFiles = new Set(
        [...sourceFiles].map((name) => `${runtimeRelative}/${name}`),
    );
    assert.deepEqual(
        runtimeEntries.filter((entry) => !entry.endsWith('/')).sort(),
        [...expectedArchiveFiles].sort(),
        'Packaged appearance runtime file list differs from source',
    );
    for (const [filename, expectedHash] of Object.entries(manifest.files)) {
        assert.ok(
            filename &&
                !filename.includes('/') &&
                !filename.includes('\\') &&
                filename !== '.' &&
                filename !== '..',
            `Unsafe appearance manifest filename: ${filename}`,
        );
        assert.match(expectedHash, /^[a-f0-9]{64}$/, `Invalid appearance hash for ${filename}`);
        const sourceBytes = readFileSync(path.join(runtimeDirectory, filename));
        const packagedBytes = readPackageEntry(pkg, `${runtimeRelative}/${filename}`);
        assert.deepEqual(
            packagedBytes,
            sourceBytes,
            `Packaged appearance bytes differ: ${filename}`,
        );
        assert.equal(
            createHash('sha256').update(packagedBytes).digest('hex'),
            expectedHash,
            `Appearance hash mismatch: ${filename}`,
        );
    }
}

/** Verify portable-runtime, language and path contracts without the product-specific release probe. */
export function verifyPortablePackageContents(archivePath, pluginRoot) {
    const pkg = readPackage(archivePath);
    verifyPackageContents(pluginRoot, pkg);
    return pkg.entries;
}

function verifyPackageContents(pluginRoot, pkg) {
    verifyLanguageFiles(pluginRoot, pkg);
    verifyAppearanceRuntime(pluginRoot, pkg);
}

function verifyTranslationRuntime(pluginRoot, pkg) {
    const entries = pkg.entries;
    const files = [
        'inc/translation-v1/class-translation-contract-v1.php',
        'inc/review-v1/class-translation-review-v1.php',
        'inc/services/activity/class-activity-buddypress-read-adapter.php',
        ...[
            'activity-translation-content',
            'activity-translation-source',
            'activity-translation-schema',
            'activity-translation-service',
            'activity-translation-privacy',
            'activity-translation-projection',
            'translation-run-service',
            'translation-controller',
        ].map((name) => `inc/localization/class-${name}.php`),
        'inc/localization/routes.php',
    ];
    for (const file of files) {
        assert.ok(entries.includes(file), `Translation runtime missing: ${file}`);
        assert.deepEqual(
            readPackageEntry(pkg, file),
            readFileSync(path.join(pluginRoot, file)),
            `Packaged translation runtime differs: ${file}`,
        );
    }
    const protocol = readFileSync(path.join(pluginRoot, files[0]));
    assert.equal(
        createHash('sha256').update(protocol).digest('hex'),
        'cc380f99a9dc1e3c9f0c1685f775ebceb4fc9cf27c9172196ea2ce02974e1f2f',
        'Pinned translation/v1 contract changed; review and repin the portable contract',
    );
    const review = readFileSync(
        path.join(pluginRoot, 'inc/review-v1/class-translation-review-v1.php'),
    );
    assert.equal(
        createHash('sha256').update(review).digest('hex'),
        '5e7bf8315ccf6e6b6e0b5144b17a190585f7c492038b5e4f137647dba55ddf3c',
        'Pinned review/v1 contract changed; review and repin the vendored helper',
    );
}

/**
 * The notices in the archive must be the ones the working tree gives for the same build. Notices
 * made from other files would name the wrong packages, or none.
 */
export function verifyPackagedNotices(root, pkg) {
    assert.ok(pkg.entries.includes(NOTICES_FILE), `Network archive has no ${NOTICES_FILE}`);
    const expected = buildThirdPartyNotices({
        frontendRoot: path.join(root, 'frontend'),
        pluginRoot: path.join(root, 'wp-content/plugins/iarf-network'),
    });
    assert.ok(
        readPackageEntry(pkg, NOTICES_FILE).equals(Buffer.from(expected, 'utf8')),
        `Packaged ${NOTICES_FILE} differs from the notices of the working tree; build the frontend and the calendar again`,
    );
}

/**
 * The metadata the deployment scripts check before they upload a package: the files the site
 * cannot run without, and a plugin version that the deployment can record.
 */
export function checkDeploymentMetadata(pkg) {
    for (const name of [
        'frontend/dist/.vite/manifest.json',
        'frontend/dist/sw.js',
        'frontend/dist/offline.html',
        'frontend/dist/robots.txt',
        'uninstall.php',
    ]) {
        assert.ok(
            pkg.entries.includes(name),
            `Network artifact is missing the critical entry: ${name}`,
        );
    }
    const header = readPackageEntry(pkg, 'iarf-network.php').toString('utf8');
    const match = header.match(/^\s*\*\s*Version:\s*(\S+)\s*$/im);
    assert.ok(match, 'Network artifact does not contain a valid plugin version header.');
    const version = match[1];
    assert.match(
        version,
        /^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/,
        `Network artifact plugin version is invalid: ${version}`,
    );
    return version;
}

export function checkNetworkArtifact(
    archivePath = path.join(repositoryRoot, 'iarf-network.zip'),
    root = repositoryRoot,
) {
    assert.equal(
        path.basename(archivePath),
        'iarf-network.zip',
        'Network artifact must be named iarf-network.zip',
    );
    const pkg = readPackage(archivePath);
    const version = checkDeploymentMetadata(pkg);
    const pluginRoot = path.join(root, 'wp-content/plugins/iarf-network');
    verifyPackageContents(pluginRoot, pkg);
    verifyTranslationRuntime(pluginRoot, pkg);
    verifyPackagedNotices(root, pkg);
    const { entries } = pkg;
    for (const entry of entries) {
        assert.ok(!isUnshippedCalendarSource(entry), `Calendar source in package: ${entry}`);
        assert.ok(
            !/(^|\/)(node_modules|\.git|\.env(?:\.[^/]*)?|\.serena)(\/|$)|\.map$/i.test(entry),
            `Forbidden packaged path: ${entry}`,
        );
    }
    const extract = (entry) => readPackageEntry(pkg, entry);
    for (const entry of [
        'iarf-network.php',
        'uninstall.php',
        'frontend/dist/.vite/manifest.json',
        'frontend/dist/sw.js',
        'vendor/autoload.php',
        'vendor/firebase/php-jwt/LICENSE',
        'assets/identity/google-g.svg',
        'assets/identity/google-button.css',
    ]) {
        const bytes = extract(entry);
        assert.ok(bytes.length > 0, `Empty artifact entry: ${entry}`);
        assert.deepEqual(
            bytes,
            readFileSync(path.join(pluginRoot, entry)),
            `Packaged bytes differ: ${entry}`,
        );
    }
    assert.deepEqual(
        extract('LICENSE'),
        readFileSync(path.join(root, 'LICENSE')),
        'The packaged licence differs from the one of the repository',
    );
    const manifest = JSON.parse(extract('frontend/dist/.vite/manifest.json'));
    assert.ok(
        Object.values(manifest).some((chunk) => chunk.isEntry),
        'Vite manifest has no entrypoint',
    );
    for (const chunk of Object.values(manifest)) {
        for (const asset of [chunk.file, ...(chunk.css ?? []), ...(chunk.assets ?? [])]) {
            assert.ok(
                typeof asset === 'string' && entries.includes(`frontend/dist/${asset}`),
                `Missing manifest asset: ${asset}`,
            );
        }
    }
    console.log(
        `Network archive ${version} passed: ${entries.length} entries; manifest assets and runtime present.`,
    );
    return { entries, bytes: statSync(archivePath).size };
}

const invokedPath = process.argv[1] ? pathToFileURL(path.resolve(process.argv[1])).href : '';
if (import.meta.url === invokedPath) {
    try {
        checkNetworkArtifact();
    } catch (error) {
        console.error(error);
        process.exitCode = 1;
    }
}
