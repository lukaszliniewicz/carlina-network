import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { BUNDLE_MODULE_LIST } from './bundle-module-list.mjs';
import { detectLicenceFamily, licencesFor, textFamilyOf } from './third-party-licences.mjs';

/** The name the notices file has in the package, at the root of the plugin folder. */
export const NOTICES_FILE = 'THIRD-PARTY-NOTICES.txt';
export const CALENDAR_ROOT = 'inc/modules/events/calendar';
/**
 * The calendar's notice data, written by its build beside the files it makes (calendar/webpack-notices.cjs).
 */
export const CALENDAR_NOTICES_FILE = 'third-party.json';
const BUNDLER_PACKAGES = new Set(['vite', 'rolldown', 'webpack']);
const SHIPPED_FILE = /\.(m?js|css|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|ico)$/i;
const LICENCE_FILE = /^(licen[cs]e|copying)([-._].*)?$/i;
const NOTICE_FILE = /^notice([-._].*)?$/i;
const COPYRIGHT_LINE = /^(copyright\b|\(c\)|©)/i;

const unnoticed = (what) =>
    new Error(
        `${what} has no notice: its package is not a readable package with a licence, or it is not from this project`,
    );

function readJson(file, label) {
    if (!fs.existsSync(file)) throw new Error(`${label} is missing: ${file}`);
    return JSON.parse(fs.readFileSync(file, 'utf8'));
}

function readModuleList(file, label, hint) {
    if (!fs.existsSync(file)) throw new Error(`${label} is missing (${file}). ${hint}`);
    const list = JSON.parse(fs.readFileSync(file, 'utf8'));
    if (list.schema !== 1) throw new Error(`${label} has an unknown schema: ${file}`);
    return list;
}

/** Every file below a folder, as paths relative to it with forward slashes. */
function filesBelow(directory, prefix = '') {
    if (!fs.existsSync(directory)) return [];
    return fs
        .readdirSync(directory, { withFileTypes: true })
        .sort((a, b) => a.name.localeCompare(b.name))
        .flatMap((entry) =>
            entry.isDirectory()
                ? filesBelow(path.join(directory, entry.name), `${prefix}${entry.name}/`)
                : [`${prefix}${entry.name}`],
        );
}

/** The copyright lines a licence file states, from its first lines. */
function copyrightLines(text) {
    const lines = text
        .split(/\r?\n/)
        .slice(0, 40)
        .map((line) => line.trim())
        .filter((line) => COPYRIGHT_LINE.test(line));
    return [...new Set(lines)].slice(0, 5);
}

/** The licence text without its copyright lines: those are given per package in the list. */
const withoutCopyrightLines = (text) =>
    text
        .split(/\r?\n/)
        .filter((line) => !/^\s*(copyright\b|\(c\)|©)/i.test(line))
        .join('\n')
        .trim();

function licenceFilesIn(directory) {
    const names = fs
        .readdirSync(directory, { withFileTypes: true })
        .filter((entry) => entry.isFile())
        .map((entry) => entry.name)
        .sort();
    const read = (name) => ({ name, text: fs.readFileSync(path.join(directory, name), 'utf8') });
    return {
        licence: names.filter((name) => LICENCE_FILE.test(name)).map(read),
        notice: names.filter((name) => NOTICE_FILE.test(name)).map(read),
    };
}

/**
 * What an installed package says about itself, read from its folder: the licence it declares (or
 * the one its licence file is), its copyright lines, its author and the texts it carries. Nothing
 * is checked here. The calendar build records these facts, and the packaging step checks them.
 */
function packageFacts({ directory, name, version, expression, author }) {
    const files = licenceFilesIn(directory);
    const declared =
        expression ??
        files.licence.map((file) => detectLicenceFamily(file.text)).find(Boolean) ??
        null;
    const lines = [...new Set(files.licence.flatMap((file) => copyrightLines(file.text)))].slice(
        0,
        5,
    );
    return {
        name,
        version,
        expression: declared,
        author,
        copyright: lines,
        texts: files.licence
            .map((file) => ({
                family: detectLicenceFamily(file.text),
                text: withoutCopyrightLines(file.text),
            }))
            .filter((entry) => entry.family),
        notices: files.notice,
    };
}

/** A package, described and checked against the licence policy and given its copyright holder. */
function describeFacts(facts) {
    const label = `${facts.name} ${facts.version}`;
    if (!facts.expression) {
        throw new Error(
            `${label} declares no licence, and none of its licence files is one this check recognises`,
        );
    }
    const licences = licencesFor(facts.expression, label);
    if (!facts.copyright.length && !facts.author) {
        throw new Error(`${label} names no copyright holder, in its licence files or its metadata`);
    }
    return {
        name: facts.name,
        version: facts.version,
        licences,
        copyright: facts.copyright.length ? facts.copyright : [facts.author],
        copyrightFromAuthor: !facts.copyright.length,
        texts: facts.texts,
        notices: facts.notices,
        usedIn: new Set(),
    };
}

function authorOf(metadata) {
    const author = metadata.author ?? metadata.authors?.[0];
    const name = typeof author === 'string' ? author.replace(/\s*[<(].*$/, '') : author?.name;
    return name?.trim() || null;
}

function npmExpression(metadata) {
    if (typeof metadata.license === 'string') return metadata.license;
    if (typeof metadata.license?.type === 'string') return metadata.license.type;
    if (Array.isArray(metadata.licenses) && metadata.licenses.length) {
        return metadata.licenses.map((item) => item.type ?? item).join(' OR ');
    }
    return null;
}

/** Every package named by a folder of packages, nested ones included. */
function packageFoldersIn(nodeModules) {
    if (!fs.existsSync(nodeModules)) return [];
    return fs
        .readdirSync(nodeModules, { withFileTypes: true })
        .filter((entry) => entry.isDirectory() && !entry.name.startsWith('.'))
        .sort((a, b) => a.name.localeCompare(b.name))
        .flatMap((entry) => {
            if (entry.name.startsWith('@')) {
                const scope = path.join(nodeModules, entry.name);
                return fs
                    .readdirSync(scope, { withFileTypes: true })
                    .filter((child) => child.isDirectory())
                    .sort((a, b) => a.name.localeCompare(b.name))
                    .flatMap((child) => packageFolder(path.join(scope, child.name)));
            }
            return packageFolder(path.join(nodeModules, entry.name));
        });
}

function packageFolder(directory) {
    return [directory, ...packageFoldersIn(path.join(directory, 'node_modules'))];
}

/** The package a module belongs to, or the first-party or bundler meaning of an id. */
function ownerOf(moduleId, { nodeModules, firstParty }) {
    const id = moduleId.replace(/\?.*$/, '').replace(/\\/g, '/');
    if (id.startsWith('\0')) {
        const bundler = id.slice(1).split('/')[0];
        if (!BUNDLER_PACKAGES.has(bundler)) throw unnoticed(`Module ${moduleId}`);
        return { kind: 'package', directory: path.join(nodeModules, bundler) };
    }
    const marker = '/node_modules/';
    const index = id.lastIndexOf(marker);
    if (index !== -1) {
        const [first, second] = id.slice(index + marker.length).split('/');
        const name = first.startsWith('@') ? `${first}/${second}` : first;
        const directory = path.join(id.slice(0, index), 'node_modules', name);
        if (!fs.existsSync(path.join(directory, 'package.json'))) {
            throw unnoticed(`Module ${moduleId}`);
        }
        return { kind: 'package', directory };
    }
    if (firstParty.some((root) => id.startsWith(`${root}/`))) return { kind: 'first-party' };
    throw unnoticed(`Module ${moduleId}`);
}

/** Collects the packages and the entries they produce, keyed by name and version. */
class Inventory {
    #entries = new Map();
    #folders = new Map();

    /** A package folder, read once, with the label it is used under added to it. */
    addFolder(directory, usedIn, read) {
        if (!this.#folders.has(directory)) {
            this.#folders.set(directory, read());
        }
        const entry = this.#folders.get(directory);
        const key = `${entry.name}@${entry.version}`;
        if (!this.#entries.has(key)) this.#entries.set(key, entry);
        this.#entries.get(key).usedIn.add(usedIn);
        return entry;
    }

    /** A package already described, with the label it is used under added to it. */
    addEntry(entry, usedIn) {
        const key = `${entry.name}@${entry.version}`;
        if (!this.#entries.has(key)) this.#entries.set(key, entry);
        this.#entries.get(key).usedIn.add(usedIn);
    }

    entries() {
        return [...this.#entries.values()].sort(
            (a, b) =>
                a.name.localeCompare(b.name, 'en') || a.version.localeCompare(b.version, 'en'),
        );
    }
}

/** The facts of an installed package, read from its folder. Nothing is checked here. */
export function readPackageFacts(directory) {
    const metadata = readJson(path.join(directory, 'package.json'), 'A package.json');
    if (!metadata.name || !metadata.version) {
        throw new Error(`The package.json in ${directory} has no name or no version`);
    }
    return packageFacts({
        directory,
        name: metadata.name,
        version: metadata.version,
        expression: npmExpression(metadata),
        author: authorOf(metadata),
    });
}

/** One installed package, described and checked against the licence policy. */
export function readNpmPackage(directory) {
    return describeFacts(readPackageFacts(directory));
}

function sha256Of(file) {
    return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

/**
 * The calendar's notice data, as its build wrote it. Every file of the build must be named in it
 * with its checksum, every named file must be there unchanged, and every package must point at
 * files it names. A calendar built without its notice data, or changed since, cannot be packed.
 */
export function readCalendarNotices(buildDirectory) {
    const file = path.join(buildDirectory, CALENDAR_NOTICES_FILE);
    if (!fs.existsSync(file)) {
        throw new Error(
            `The calendar's notice data is missing (${file}). Run npm run build in the calendar folder.`,
        );
    }
    const notices = readJson(file, 'The calendar notice data');
    if (notices.schema !== 1) {
        throw new Error(
            `The calendar notice data has schema ${notices.schema}; this check reads schema 1.`,
        );
    }
    const named = new Map(notices.files.map((entry) => [entry.name, entry.sha256]));
    for (const [name, sha256] of named) {
        const target = path.join(buildDirectory, name);
        if (!fs.existsSync(target)) {
            throw new Error(
                `The calendar notice data names ${name}, which the calendar build does not hold. Build the calendar again.`,
            );
        }
        if (sha256Of(target) !== sha256) {
            throw new Error(
                `${name} in the calendar build differs from the calendar notice data. Build the calendar again.`,
            );
        }
    }
    for (const name of filesBelow(buildDirectory)) {
        if (name !== CALENDAR_NOTICES_FILE && !named.has(name)) {
            throw new Error(
                `The calendar build holds ${name}, which the calendar notice data does not name. Build the calendar again.`,
            );
        }
    }
    for (const pkg of notices.packages) {
        const label = `${pkg.name} ${pkg.version}`;
        for (const name of pkg.in) {
            if (!named.has(name)) {
                throw new Error(
                    `${label} is in ${name}, which the calendar notice data does not name.`,
                );
            }
        }
        for (const family of pkg.families) {
            if (!(family in notices.licenceTexts)) {
                throw new Error(
                    `The calendar notice data has no licence text for ${family} (${label}).`,
                );
            }
        }
    }
    return notices;
}

/** A package of the calendar build, as its notice data records it, with its licence texts. */
export function calendarPackageFacts(record, licenceTexts) {
    return {
        name: record.name,
        version: record.version,
        expression: record.expression,
        author: record.author,
        copyright: record.copyright,
        texts: record.families.map((family) => ({ family, text: licenceTexts[family] })),
        notices: record.notices,
    };
}

/**
 * Add the packages one build holds, from its module list, and check that its files are listed.
 * The bundler gives some asset sources relative to the project that built them (`sourceRoot`).
 */
function addBuildPackages(
    inventory,
    { build, usedIn, owners, directory, listed, publicCopies, sourceRoot },
) {
    const visit = (moduleId) => {
        const owner = ownerOf(moduleId, owners);
        if (owner.kind === 'package')
            inventory.addFolder(owner.directory, usedIn, () => readNpmPackage(owner.directory));
    };
    for (const output of build.outputs) output.moduleIds.forEach(visit);
    for (const asset of build.assets) {
        // A stylesheet, font or image has to name the sources it came from. A right-to-left
        // stylesheet is made from its base stylesheet, which is checked on its own.
        const needsSource =
            SHIPPED_FILE.test(asset.fileName) && !asset.fileName.endsWith('-rtl.css');
        if (needsSource && asset.originalFileNames.length === 0) {
            throw new Error(
                `${usedIn} asset ${asset.fileName} names no source in the module list, so it has no notice`,
            );
        }
        asset.originalFileNames.map((name) => path.resolve(sourceRoot, name)).forEach(visit);
    }
    assertShippedFilesListed({ directory, listed, publicCopies, label: usedIn });
}

/** Every script, stylesheet, font and image in a folder must be named by the module list. */
function assertShippedFilesListed({ directory, listed, publicCopies, label }) {
    for (const name of filesBelow(directory)) {
        if (!SHIPPED_FILE.test(name) || listed.has(name) || publicCopies.has(name)) continue;
        const sourceStylesheet = name.replace(/-rtl\.css$/, '.css');
        if (sourceStylesheet !== name && listed.has(sourceStylesheet)) continue;
        throw new Error(`${label} file ${name} is not in the module list, so it has no notice`);
    }
}

function listedFiles(builds) {
    const outputs = builds.flatMap((build) => build.outputs.map((output) => output.fileName));
    const assets = builds.flatMap((build) => build.assets.map((asset) => asset.fileName));
    return new Set([...outputs, ...assets]);
}

function assertOutputsExist(builds, directory, label) {
    for (const build of builds) {
        for (const output of build.outputs) {
            if (!fs.existsSync(path.join(directory, output.fileName))) {
                throw new Error(`${label} lists ${output.fileName}, which is not in ${directory}`);
            }
        }
    }
}

function publicCopiesOf(frontendRoot) {
    return new Set(filesBelow(path.join(frontendRoot, 'public')));
}

/** Composer's own records: each folder under vendor/ must be named in installed.json, and back. */
function addComposerPackages(inventory, vendor) {
    const installed = readJson(path.join(vendor, 'composer/installed.json'), 'installed.json');
    const byName = new Map(installed.packages.map((item) => [item.name, item]));
    const seen = new Set();
    const usedIn = 'PHP vendor folder';

    for (const top of fs
        .readdirSync(vendor, { withFileTypes: true })
        .sort((a, b) => a.name.localeCompare(b.name))) {
        if (top.name === 'autoload.php' && top.isFile()) continue;
        if (top.name === 'composer' && top.isDirectory()) {
            inventory.addFolder(path.join(vendor, 'composer'), usedIn, () =>
                composerRuntime(path.join(vendor, 'composer')),
            );
            continue;
        }
        if (!top.isDirectory()) throw unnoticed(`vendor/${top.name}`);
        for (const pkg of fs
            .readdirSync(path.join(vendor, top.name), { withFileTypes: true })
            .sort((a, b) => a.name.localeCompare(b.name))) {
            const name = `${top.name}/${pkg.name}`;
            const meta = byName.get(name);
            if (!meta || !pkg.isDirectory()) throw unnoticed(`vendor/${name}`);
            seen.add(name);
            inventory.addFolder(path.join(vendor, name), usedIn, () =>
                describeFacts(
                    packageFacts({
                        directory: path.join(vendor, name),
                        name,
                        version: meta.version,
                        expression: meta.license?.length ? meta.license.join(' OR ') : null,
                        author: authorOf(meta),
                    }),
                ),
            );
        }
    }
    for (const name of byName.keys()) {
        if (!seen.has(name)) throw new Error(`${name} is in installed.json but not in vendor/`);
    }
}

/** The Composer autoloader is generated by Composer and carries Composer's own licence. */
function composerRuntime(directory) {
    return describeFacts(
        packageFacts({
            directory,
            name: 'composer/composer',
            version: 'generated',
            expression: null,
            author: 'Nils Adermann, Jordi Boggiano',
        }),
    );
}

/**
 * The notices for the plugin package: the frontend build and its service worker, the calendar
 * build, the Composer vendor folder. Throws for any module, file or package it cannot name.
 */
export function buildThirdPartyNotices({
    frontendRoot: frontendPath,
    pluginRoot: pluginPath,
    bundleListFile,
}) {
    // Module ids are real paths, so the roots are compared as real paths too.
    const frontendRoot = fs.realpathSync(frontendPath);
    const pluginRoot = fs.realpathSync(pluginPath);
    const calendarRoot = path.join(pluginRoot, CALENDAR_ROOT);
    const inventory = new Inventory();
    const frontendList = readModuleList(
        bundleListFile ?? path.join(frontendRoot, BUNDLE_MODULE_LIST),
        'The frontend module list',
        'Run npm run build in frontend/ first.',
    );

    // A build the list lacks names nothing, so the files it made are reported as unnamed below.
    const none = { outputs: [], assets: [] };
    const frontendBuilds = [
        ['frontend build', frontendList.builds.app ?? none],
        ['service worker', frontendList.builds['service-worker'] ?? none],
    ];
    const frontendDist = path.join(pluginRoot, 'frontend/dist');
    assertOutputsExist(
        frontendBuilds.map(([, build]) => build),
        frontendDist,
        'The frontend build',
    );
    // The plugin's config and inc folders hold the data and code the app imports. They are this
    // project's own, so they are named as first-party.
    const frontendOwners = {
        nodeModules: path.join(frontendRoot, 'node_modules'),
        firstParty: [frontendRoot, path.join(pluginRoot, 'config'), path.join(pluginRoot, 'inc')],
    };
    const frontendListed = listedFiles(frontendBuilds.map(([, build]) => build));
    for (const [usedIn, build] of frontendBuilds) {
        addBuildPackages(inventory, {
            build,
            usedIn,
            owners: frontendOwners,
            directory: frontendDist,
            listed: frontendListed,
            publicCopies: publicCopiesOf(frontendRoot),
            sourceRoot: frontendRoot,
        });
    }

    // The calendar's packages come from the notice data its build wrote beside its files, so the
    // calendar's node_modules are not needed to pack the plugin.
    const calendarNotices = readCalendarNotices(path.join(calendarRoot, 'build'));
    for (const record of calendarNotices.packages) {
        const facts = calendarPackageFacts(record, calendarNotices.licenceTexts);
        inventory.addEntry(describeFacts(facts), 'calendar build');
    }

    addComposerPackages(inventory, path.join(pluginRoot, 'vendor'));
    return renderNotices(inventory.entries(), {
        intro: 'This package includes the third-party software listed below. For each package the list gives its version, the licence it is used under, and the copyright line from its licence file. Where a licence file states no copyright line, the author named in the package metadata is given. The licence texts follow the list, once for each licence. NOTICE files are reproduced where a package has one.',
    });
}

/** The notices for the chat relay's own folder, from the packages installed beside it. */
export function buildRelayNotices(relayRoot) {
    const inventory = new Inventory();
    const nodeModules = path.join(relayRoot, 'node_modules');
    if (!fs.existsSync(nodeModules)) {
        throw new Error(
            `The relay has no node_modules (${nodeModules}). Run npm ci --omit=dev there.`,
        );
    }
    for (const directory of packageFoldersIn(nodeModules)) {
        inventory.addFolder(directory, 'relay (socket-server)', () => readNpmPackage(directory));
    }
    return renderNotices(inventory.entries(), {
        intro: 'This relay includes the third-party software listed below. For each package the list gives its version, the licence it is used under, and the copyright line from its licence file. Where a licence file states no copyright line, the author named in the package metadata is given. The licence texts follow the list, once for each licence.',
    });
}

/** The notices as text: the list of packages, then each licence text once, then NOTICE files. */
export function renderNotices(entries, { intro }) {
    const counts = new Map();
    for (const entry of entries) {
        const licence = entry.licences.join(' AND ');
        counts.set(licence, (counts.get(licence) ?? 0) + 1);
    }
    const summary = [...counts]
        .sort(([a], [b]) => a.localeCompare(b, 'en'))
        .map(([licence, count]) => `${licence} ${count}`)
        .join(', ');
    const lines = [
        'THIRD-PARTY NOTICES',
        '',
        intro,
        '',
        `Packages: ${entries.length} (${summary})`,
        '',
        'PACKAGES',
    ];
    for (const entry of entries) {
        const holder = entry.copyrightFromAuthor
            ? 'Copyright holder (author in the package metadata; no copyright line in its licence)'
            : 'Copyright';
        lines.push(
            '',
            `${entry.name} ${entry.version}`,
            `  Licence: ${entry.licences.join(' AND ')}`,
            `  ${holder}: ${entry.copyright.join('; ')}`,
            `  Used in: ${[...entry.usedIn].sort().join(', ')}`,
        );
    }

    const families = new Map();
    for (const entry of entries) {
        for (const licence of entry.licences) {
            const family = textFamilyOf(licence);
            if (families.has(family)) continue;
            const source = entries
                .flatMap((candidate) => candidate.texts)
                .find((text) => text.family === family);
            if (!source) {
                throw new Error(`No licence text for ${family} in the packaged files`);
            }
            families.set(family, source.text);
        }
    }
    lines.push('', '', 'LICENCE TEXTS');
    for (const [family, text] of [...families].sort(([a], [b]) => a.localeCompare(b, 'en'))) {
        lines.push('', family, '='.repeat(family.length), '', text);
    }

    const notices = entries.flatMap((entry) => entry.notices.map((notice) => ({ entry, notice })));
    if (notices.length) {
        lines.push('', '', 'NOTICE FILES');
        for (const { entry, notice } of notices) {
            const heading = `${entry.name} ${entry.version}, ${notice.name}`;
            lines.push('', heading, '='.repeat(heading.length), '', notice.text.trim());
        }
    }
    return `${lines.join('\n')}\n`;
}

/** The archive's notices file, written where the packaging step puts it. */
export function writeThirdPartyNotices({ frontendRoot, pluginRoot, outFile }) {
    const text = buildThirdPartyNotices({ frontendRoot, pluginRoot });
    fs.mkdirSync(path.dirname(outFile), { recursive: true });
    fs.writeFileSync(outFile, text);
    return text;
}

const invokedPath = process.argv[1] ? pathToFileURL(path.resolve(process.argv[1])).href : '';
if (import.meta.url === invokedPath) {
    const frontendRoot = path.resolve(import.meta.dirname, '..');
    const relayIndex = process.argv.indexOf('--relay');
    try {
        if (relayIndex !== -1) {
            const relayRoot = path.resolve(process.argv[relayIndex + 1] ?? '');
            const text = buildRelayNotices(relayRoot);
            fs.writeFileSync(path.join(relayRoot, NOTICES_FILE), text);
            console.log(`Wrote ${path.join(relayRoot, NOTICES_FILE)}`);
        } else {
            const pluginRoot = path.resolve(frontendRoot, '../wp-content/plugins/iarf-network');
            const outFile = path.join(frontendRoot, '.build-inventory', NOTICES_FILE);
            writeThirdPartyNotices({ frontendRoot, pluginRoot, outFile });
            console.log(`Wrote ${outFile}`);
        }
    } catch (error) {
        console.error(error instanceof Error ? error.message : error);
        process.exitCode = 1;
    }
}
