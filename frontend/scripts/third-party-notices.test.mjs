import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { BUNDLE_MODULE_LIST } from './bundle-module-list.mjs';
import {
    buildRelayNotices,
    buildThirdPartyNotices,
    CALENDAR_NOTICES_FILE,
} from './third-party-notices.mjs';

const MIT_TEXT = (holder) =>
    `MIT License\n\nCopyright (c) ${holder}\n\nPermission is hereby granted, free of charge, to any person obtaining a copy\nof this software, to deal in the Software without restriction.\n`;

const ISC_TEXT = (holder) =>
    `ISC License\n\nCopyright (c) ${holder}\n\nPermission to use, copy, modify, and/or distribute this software for any\npurpose with or without fee is hereby granted, provided that the above\ncopyright notice and this permission notice appear in all copies.\n`;

function writeFiles(root, files) {
    for (const [name, content] of Object.entries(files)) {
        const file = path.join(root, name);
        fs.mkdirSync(path.dirname(file), { recursive: true });
        fs.writeFileSync(file, content);
    }
}

/** A package folder with its metadata and, when given, its licence and NOTICE files. */
function writePackage(nodeModules, name, { version = '1.0.0', licence, notice, ...metadata } = {}) {
    const directory = path.join(nodeModules, name);
    writeFiles(directory, {
        'package.json': JSON.stringify({ name, version, ...metadata }),
        ...(licence === undefined ? {} : { LICENSE: licence }),
        ...(notice === undefined ? {} : { NOTICE: notice }),
    });
    return directory;
}

const sha256 = (file) => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');

/** The calendar's notice data, as its build writes it: every file of the build, with its checksum. */
function writeCalendarNotices(calendarBuild, { packages = [], licenceTexts = {} } = {}) {
    const names = fs
        .readdirSync(calendarBuild)
        .filter((name) => name !== CALENDAR_NOTICES_FILE)
        .sort();
    const notices = {
        schema: 1,
        files: names.map((name) => ({ name, sha256: sha256(path.join(calendarBuild, name)) })),
        packages,
        licenceTexts,
    };
    fs.writeFileSync(
        path.join(calendarBuild, CALENDAR_NOTICES_FILE),
        `${JSON.stringify(notices, null, 2)}\n`,
    );
}

/** A calendar package's record, as the calendar build writes it. */
const calendarRecord = (overrides = {}) => ({
    name: 'example-calendar-dependency',
    version: '2.0.0',
    expression: 'MIT',
    author: 'Example Author',
    copyright: [],
    families: ['MIT'],
    notices: [],
    in: ['index.js'],
    ...overrides,
});

/** A plugin-shaped tree with a frontend, a calendar build and a vendor folder, all empty. */
function setUp(run) {
    const base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-notices-')));
    try {
        const frontend = path.join(base, 'frontend');
        const plugin = path.join(base, 'plugin');
        const calendar = path.join(plugin, 'inc/modules/events/calendar');
        writeFiles(frontend, {
            'src/main.ts': '',
            'public/robots.txt': 'User-agent: *\n',
            'node_modules/.keep': '',
        });
        writeFiles(path.join(plugin, 'frontend/dist'), {
            'assets/index.js': 'console.log(1);\n',
            'sw.js': 'self.skipWaiting();\n',
            'robots.txt': 'User-agent: *\n',
            'index.html': '<!doctype html>\n',
        });
        // Composer writes its autoloader with its own licence file beside installed.json.
        writeFiles(path.join(plugin, 'vendor/composer'), {
            'installed.json': JSON.stringify({ packages: [] }),
            LICENSE: MIT_TEXT('Nils Adermann, Jordi Boggiano'),
        });
        writeFiles(path.join(calendar, 'build'), { 'index.js': 'calendar();\n' });
        writeCalendarNotices(path.join(calendar, 'build'));
        const lists = {
            frontend: path.join(frontend, BUNDLE_MODULE_LIST),
        };
        const writeList = (file, builds) => {
            fs.mkdirSync(path.dirname(file), { recursive: true });
            fs.writeFileSync(file, JSON.stringify({ schema: 1, builds }));
        };
        const defaultBuilds = () => ({
            app: {
                outputs: [
                    {
                        fileName: 'assets/index.js',
                        isEntry: true,
                        moduleIds: [path.join(frontend, 'src/main.ts')],
                    },
                ],
                assets: [],
            },
            'service-worker': {
                outputs: [{ fileName: 'sw.js', isEntry: true, moduleIds: [] }],
                assets: [],
            },
        });
        writeList(lists.frontend, defaultBuilds());
        return run({ base, frontend, plugin, calendar, lists, writeList, defaultBuilds });
    } finally {
        fs.rmSync(base, { recursive: true, force: true });
    }
}

const generate = ({ frontend, plugin }) =>
    buildThirdPartyNotices({ frontendRoot: frontend, pluginRoot: plugin });

/** Name a module of the app build, after the packages it is in. */
function withAppModules(fixture, moduleIds, extra = {}) {
    const builds = fixture.defaultBuilds();
    builds.app.outputs[0].moduleIds = moduleIds;
    Object.assign(builds.app, extra);
    fixture.writeList(fixture.lists.frontend, builds);
}

test('names each package with its licence and copyright, and each licence text once', () => {
    setUp((fixture) => {
        const nodeModules = path.join(fixture.frontend, 'node_modules');
        const alpha = writePackage(nodeModules, 'alpha', {
            licence: MIT_TEXT('2015 Alpha Authors'),
        });
        const beta = writePackage(nodeModules, 'beta', {
            version: '2.0.0',
            licence: MIT_TEXT('2019 Beta Team'),
            license: 'MIT',
        });
        withAppModules(fixture, [
            path.join(alpha, 'index.js'),
            path.join(beta, 'index.js'),
            path.join(fixture.frontend, 'src/main.ts'),
        ]);
        const notices = generate(fixture);
        assert.match(notices, /^alpha 1\.0\.0$/m);
        assert.match(notices, /^beta 2\.0\.0$/m);
        assert.match(notices, /Licence: MIT\n {2}Copyright: Copyright \(c\) 2015 Alpha Authors/);
        assert.match(notices, /Copyright \(c\) 2019 Beta Team/);
        assert.equal(notices.split('Permission is hereby granted').length - 1, 1);
        assert.ok(!notices.includes(fixture.base), 'the notices name no path of the build machine');
    });
});

test('a module with no package behind it stops the build', () => {
    setUp((fixture) => {
        fs.mkdirSync(path.join(fixture.frontend, 'node_modules/ghost'), { recursive: true });
        withAppModules(fixture, [path.join(fixture.frontend, 'node_modules/ghost/index.js')]);
        assert.throws(() => generate(fixture), /ghost\/index\.js has no notice/);
    });
});

test('a module from outside the project and its packages stops the build', () => {
    setUp((fixture) => {
        withAppModules(fixture, ['/elsewhere/unknown.js']);
        assert.throws(() => generate(fixture), /elsewhere\/unknown\.js has no notice/);
    });
});

test('a licence outside the allowed list stops the build and names the package', () => {
    setUp((fixture) => {
        const epl = writePackage(path.join(fixture.frontend, 'node_modules'), 'elk-like', {
            license: 'EPL-2.0',
            licence: 'Eclipse Public License - v 2.0',
        });
        withAppModules(fixture, [path.join(epl, 'index.js')]);
        assert.throws(() => generate(fixture), /elk-like 1\.0\.0 is under "EPL-2\.0"/);
    });
});

test('an OR expression is used under its first allowed alternative', () => {
    setUp((fixture) => {
        const dual = writePackage(path.join(fixture.frontend, 'node_modules'), 'dual', {
            license: '(GPL-2.0-only OR MIT)',
            licence: MIT_TEXT('2020 Dual Authors'),
        });
        withAppModules(fixture, [path.join(dual, 'index.js')]);
        assert.match(generate(fixture), /^dual 1\.0\.0\n {2}Licence: MIT$/m);
    });
});

test('an AND expression needs every part to be allowed', () => {
    setUp((fixture) => {
        const mixed = writePackage(path.join(fixture.frontend, 'node_modules'), 'mixed', {
            license: '(MIT AND EPL-2.0)',
            licence: MIT_TEXT('2020 Mixed Authors'),
        });
        withAppModules(fixture, [path.join(mixed, 'index.js')]);
        assert.throws(() => generate(fixture), /mixed 1\.0\.0 is under "\(MIT AND EPL-2\.0\)"/);
    });
});

test('a package that names no licence is read from its licence file', () => {
    setUp((fixture) => {
        const khroma = writePackage(path.join(fixture.frontend, 'node_modules'), 'khroma-like', {
            licence: MIT_TEXT('2018 Colour Authors'),
        });
        withAppModules(fixture, [path.join(khroma, 'index.js')]);
        assert.match(generate(fixture), /^khroma-like 1\.0\.0\n {2}Licence: MIT$/m);
    });
});

test('a package with no copyright line gives its author as the holder, without the e-mail', () => {
    setUp((fixture) => {
        const bare = writePackage(path.join(fixture.frontend, 'node_modules'), 'bare', {
            license: 'MIT',
            author: 'Sam Example <sam@example.org> (https://example.org)',
        });
        withAppModules(fixture, [path.join(bare, 'index.js')]);
        const notices = generate(fixture);
        assert.match(notices, /Copyright holder \(author in the package metadata/);
        assert.match(notices, /: Sam Example\n/);
        assert.ok(!notices.includes('sam@example.org'));
    });
});

test('a package with neither a copyright line nor an author stops the build', () => {
    setUp((fixture) => {
        const anonymous = writePackage(path.join(fixture.frontend, 'node_modules'), 'anonymous', {
            license: 'MIT',
        });
        withAppModules(fixture, [path.join(anonymous, 'index.js')]);
        assert.throws(
            () => generate(fixture),
            /anonymous 1\.0\.0 names no copyright holder, in its licence files or its metadata/,
        );
    });
});

test('a package whose licence has no text in the packaged files stops the build', () => {
    setUp((fixture) => {
        const copyleft = writePackage(path.join(fixture.frontend, 'node_modules'), 'copyleft', {
            license: 'GPL-3.0-or-later',
            author: 'Pat Example',
        });
        withAppModules(fixture, [path.join(copyleft, 'index.js')]);
        assert.throws(
            () => generate(fixture),
            /No licence text for GPL-3\.0 in the packaged files/,
        );
    });
});

test('a script in the build that the module list does not name stops the build', () => {
    setUp((fixture) => {
        const builds = fixture.defaultBuilds();
        delete builds['service-worker'];
        fixture.writeList(fixture.lists.frontend, builds);
        assert.throws(
            () => generate(fixture),
            /frontend build file sw\.js is not in the module list/,
        );
    });
});

test('a font or image in the build that the module list does not name stops the build', () => {
    setUp((fixture) => {
        writeFiles(path.join(fixture.plugin, 'frontend/dist/assets'), {
            'icon-font.woff2': 'font',
        });
        assert.throws(
            () => generate(fixture),
            /frontend build file assets\/icon-font\.woff2 is not in the module list/,
        );
    });
});

test('a module list that names a file the build lacks stops the build', () => {
    setUp((fixture) => {
        const builds = fixture.defaultBuilds();
        builds.app.outputs.push({ fileName: 'assets/gone.js', isEntry: false, moduleIds: [] });
        fixture.writeList(fixture.lists.frontend, builds);
        assert.throws(() => generate(fixture), /lists assets\/gone\.js/);
    });
});

test('the calendar build needs its notice data', () => {
    setUp((fixture) => {
        fs.rmSync(path.join(fixture.calendar, 'build', CALENDAR_NOTICES_FILE));
        assert.throws(() => generate(fixture), /The calendar's notice data is missing/);
    });
});

test('the calendar packages are named from its notice data, without its node_modules', () => {
    setUp((fixture) => {
        writeCalendarNotices(path.join(fixture.calendar, 'build'), {
            packages: [calendarRecord({ copyright: ['Copyright (c) Example Authors'] })],
            licenceTexts: { MIT: MIT_TEXT('Example Authors') },
        });
        assert.equal(fs.existsSync(path.join(fixture.calendar, 'node_modules')), false);
        const notices = generate(fixture);
        assert.match(notices, /example-calendar-dependency 2\.0\.0/);
        assert.match(notices, /Used in: calendar build/);
    });
});

test('a calendar file that its notice data does not name stops the build', () => {
    setUp((fixture) => {
        const build = path.join(fixture.calendar, 'build');
        writeCalendarNotices(build);
        fs.writeFileSync(path.join(build, 'extra.js'), 'extra();\n');
        assert.throws(() => generate(fixture), /The calendar build holds extra\.js/);
    });
});

test('a calendar file the notice data names but the build lacks stops the build', () => {
    setUp((fixture) => {
        const build = path.join(fixture.calendar, 'build');
        writeCalendarNotices(build);
        fs.rmSync(path.join(build, 'index.js'));
        assert.throws(
            () => generate(fixture),
            /names index\.js, which the calendar build does not hold/,
        );
    });
});

test('a calendar file changed since its notice data was written stops the build', () => {
    setUp((fixture) => {
        const build = path.join(fixture.calendar, 'build');
        writeCalendarNotices(build);
        fs.writeFileSync(path.join(build, 'index.js'), 'changed();\n');
        assert.throws(() => generate(fixture), /index\.js in the calendar build differs/);
    });
});

test('a calendar package in a file its notice data does not name stops the build', () => {
    setUp((fixture) => {
        writeCalendarNotices(path.join(fixture.calendar, 'build'), {
            packages: [calendarRecord({ in: ['elsewhere.js'] })],
            licenceTexts: { MIT: MIT_TEXT('Example Authors') },
        });
        assert.throws(
            () => generate(fixture),
            /is in elsewhere\.js, which the calendar notice data does not name/,
        );
    });
});

test('a calendar package with no licence text in its notice data stops the build', () => {
    setUp((fixture) => {
        writeCalendarNotices(path.join(fixture.calendar, 'build'), {
            packages: [calendarRecord()],
        });
        assert.throws(() => generate(fixture), /has no licence text for MIT/);
    });
});

test('a calendar package under a licence outside the policy stops the packaging', () => {
    setUp((fixture) => {
        writeCalendarNotices(path.join(fixture.calendar, 'build'), {
            packages: [calendarRecord({ expression: 'CC-BY-4.0', families: [] })],
        });
        assert.throws(() => generate(fixture), /not an allowed licence/);
    });
});

test('a Composer folder must be named in installed.json, and the reverse too', () => {
    setUp((fixture) => {
        const vendor = path.join(fixture.plugin, 'vendor');
        writeFiles(path.join(vendor, 'acme/tool'), { LICENSE: MIT_TEXT('2021 Acme') });
        writeFiles(path.join(vendor, 'composer'), {
            'installed.json': JSON.stringify({ packages: [] }),
        });
        assert.throws(() => generate(fixture), /vendor\/acme\/tool has no notice/);
    });
});

test('installed.json naming a package that is not in vendor/ stops the build', () => {
    setUp((fixture) => {
        writeFiles(path.join(fixture.plugin, 'vendor/composer'), {
            'installed.json': JSON.stringify({
                packages: [{ name: 'acme/gone', version: '1.0.0', license: ['MIT'] }],
            }),
        });
        assert.throws(
            () => generate(fixture),
            /acme\/gone is in installed\.json but not in vendor/,
        );
    });
});

test('a Composer package is named from installed.json and its licence file', () => {
    setUp((fixture) => {
        const vendor = path.join(fixture.plugin, 'vendor');
        writeFiles(path.join(vendor, 'brick/math'), { LICENSE: MIT_TEXT('2015 Brick') });
        writeFiles(path.join(vendor, 'composer'), {
            'installed.json': JSON.stringify({
                packages: [
                    {
                        name: 'brick/math',
                        version: '0.17.2',
                        license: ['MIT'],
                        authors: [{ name: 'Brick' }],
                    },
                ],
            }),
        });
        const notices = generate(fixture);
        assert.match(notices, /^brick\/math 0\.17\.2$/m);
        assert.match(notices, /Used in: PHP vendor folder/);
        assert.match(
            notices,
            /^composer\/composer generated$/m,
            'the Composer autoloader is named',
        );
    });
});

test('a virtual module of the bundler is named under the bundler, and any other stops the build', () => {
    setUp((fixture) => {
        writePackage(path.join(fixture.frontend, 'node_modules'), 'vite', {
            licence: MIT_TEXT('2019 Vite Team'),
            license: 'MIT',
        });
        withAppModules(fixture, ['\0vite/preload-helper.js']);
        assert.match(generate(fixture), /^vite 1\.0\.0$/m);

        withAppModules(fixture, ['\0mystery/helper.js']);
        assert.throws(() => generate(fixture), /mystery\/helper\.js has no notice/);
    });
});

test('the relay notices name every package in its node_modules, nested and scoped included', () => {
    setUp((fixture) => {
        const relay = path.join(fixture.base, 'relay');
        const nodeModules = path.join(relay, 'node_modules');
        writePackage(nodeModules, '@scope/pkg', {
            license: 'ISC',
            licence: ISC_TEXT('2022 Scope'),
        });
        const outer = writePackage(nodeModules, 'outer', {
            license: 'MIT',
            licence: MIT_TEXT('2021 Outer Authors'),
        });
        writePackage(path.join(outer, 'node_modules'), 'inner', {
            version: '3.1.0',
            license: 'MIT',
            author: 'Inner Authors',
        });
        const notices = buildRelayNotices(relay);
        assert.match(notices, /^@scope\/pkg 1\.0\.0$/m);
        assert.match(notices, /^inner 3\.1\.0$/m);
        assert.match(notices, /Used in: relay \(socket-server\)/);
    });
});

test('a stylesheet the module list names no source for stops the build', () => {
    setUp((fixture) => {
        const builds = fixture.defaultBuilds();
        builds.app.assets = [{ fileName: 'assets/style-AbCdEf12.css', originalFileNames: [] }];
        fixture.writeList(fixture.lists.frontend, builds);
        writeFiles(path.join(fixture.plugin, 'frontend/dist'), {
            'assets/style-AbCdEf12.css': 'a{}',
        });
        assert.throws(
            () => generate(fixture),
            /frontend build asset assets\/style-AbCdEf12\.css names no source in the module list/,
        );
    });
});

test('the plugin config and inc files the app imports are named as first-party', () => {
    setUp((fixture) => {
        withAppModules(fixture, [
            path.join(fixture.plugin, 'config/lms-page-vocabulary.json'),
            path.join(fixture.plugin, 'inc/profiles/data/languages.json'),
        ]);
        assert.doesNotThrow(() => generate(fixture));
    });
});

test('an asset source given relative to the frontend folder is found in that folder', () => {
    setUp((fixture) => {
        const builds = fixture.defaultBuilds();
        builds.app.assets = [
            { fileName: 'assets/index-AbCdEf12.css', originalFileNames: ['src/index.css'] },
        ];
        fixture.writeList(fixture.lists.frontend, builds);
        writeFiles(path.join(fixture.plugin, 'frontend/dist'), {
            'assets/index-AbCdEf12.css': 'a{}',
        });
        assert.doesNotThrow(() => generate(fixture));
    });
});

test('the same build gives the same bytes', () => {
    setUp((fixture) => {
        const alpha = writePackage(path.join(fixture.frontend, 'node_modules'), 'alpha', {
            licence: MIT_TEXT('2015 Alpha'),
            notice: 'Alpha includes a notice.\n',
            license: 'MIT',
        });
        withAppModules(fixture, [path.join(alpha, 'index.js')]);
        const first = generate(fixture);
        assert.equal(generate(fixture), first);
        assert.match(
            first,
            /NOTICE FILES\n\nalpha 1\.0\.0, NOTICE\n=+\n\nAlpha includes a notice\./,
        );
    });
});
