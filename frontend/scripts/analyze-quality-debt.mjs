import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import { ESLint } from 'eslint';
import ts from 'typescript';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const jsonOutput = process.argv.includes('--json');
const lintOnly = process.argv.includes('--lint-only');
const typescriptOnly = process.argv.includes('--typescript-only');
const selectedRules =
    process.argv
        .find((argument) => argument.startsWith('--rule='))
        ?.slice('--rule='.length)
        .split(',')
        .filter(Boolean) || [];
const selectedProfile = process.argv
    .find((argument) => argument.startsWith('--profile='))
    ?.slice('--profile='.length);
const selectedFile = process.argv
    .find((argument) => argument.startsWith('--file='))
    ?.slice('--file='.length)
    .replaceAll('\\', '/');
const maximumItems = 20;

if (lintOnly && typescriptOnly) {
    throw new Error('Choose at most one of --lint-only and --typescript-only.');
}
if (selectedRules.length > 0 && typescriptOnly) {
    throw new Error('--rule cannot be combined with --typescript-only.');
}
if ((selectedProfile || selectedFile) && lintOnly) {
    throw new Error('--profile and --file cannot be combined with --lint-only.');
}

const includeLint = !typescriptOnly;
const includeTypescript = !lintOnly;

const normalizePath = (filePath) => path.relative(root, filePath).replaceAll('\\', '/');

const increment = (map, key, amount = 1) => {
    map.set(key, (map.get(key) || 0) + amount);
};

const ranked = (map, limit = maximumItems) =>
    [...map.entries()]
        .sort((left, right) => right[1] - left[1] || left[0].localeCompare(right[0]))
        .slice(0, limit)
        .map(([name, count]) => ({ name, count }));

const qualityArea = (fileName) => {
    const parts = fileName.split('/');
    if (parts[0] === 'src' && parts[1] === 'features' && parts[2]) {
        return `features/${parts[2]}`;
    }
    if (parts[0] === 'src' && parts[1]) {
        return `src/${parts[1]}`;
    }
    if (parts[0] === 'e2e') return 'e2e';
    if (parts[0] === 'tests') return 'tests';
    return parts[0] || '(root)';
};

const lintRules = new Map();
const lintFiles = new Map();
const lintAreas = new Map();
const selectedLintDiagnostics = [];
let lintErrors = 0;
let lintWarnings = 0;

if (includeLint) {
    const eslint = new ESLint({ cwd: root });
    const lintResults = await eslint.lintFiles(['.']);

    for (const result of lintResults) {
        const fileName = normalizePath(result.filePath);
        for (const message of result.messages) {
            const severity = message.severity === 2 ? 'error' : 'warning';
            const ruleId = message.ruleId || '(configuration)';
            increment(lintRules, ruleId, 1);
            increment(lintFiles, fileName, 1);
            increment(lintAreas, qualityArea(fileName), 1);
            if (severity === 'error') lintErrors += 1;
            else lintWarnings += 1;

            if (selectedRules.includes(ruleId)) {
                selectedLintDiagnostics.push({
                    file: fileName,
                    line: message.line,
                    column: message.column,
                    ruleId,
                    severity,
                    message: message.message.split('\n')[0],
                });
            }
        }
    }
}

const strictOverrides = {
    strict: true,
    noImplicitAny: true,
    strictNullChecks: true,
    strictFunctionTypes: true,
    strictBindCallApply: true,
    strictPropertyInitialization: true,
    useUnknownInCatchVariables: true,
    noImplicitThis: true,
    alwaysStrict: true,
    strictBuiltinIteratorReturn: true,
};

const typeProfiles = [
    { name: 'configured', options: {} },
    { name: 'noImplicitAny', options: { noImplicitAny: true } },
    {
        name: 'nullAndCallSafety',
        options: {
            strictNullChecks: true,
            strictFunctionTypes: true,
            strictBindCallApply: true,
            strictPropertyInitialization: true,
            strictBuiltinIteratorReturn: true,
        },
    },
    { name: 'fullStrict', options: strictOverrides },
];

const typeResults = [];
const explicitAnyFiles = new Map();
let explicitAnyCount = 0;
let tsIgnoreCount = 0;
let tsExpectErrorCount = 0;

if (includeTypescript) {
    const configPath = path.join(root, 'tsconfig.json');
    const configFile = ts.readConfigFile(configPath, ts.sys.readFile);
    if (configFile.error) {
        throw new Error(ts.flattenDiagnosticMessageText(configFile.error.messageText, '\n'));
    }

    const parsedConfig = ts.parseJsonConfigFileContent(
        configFile.config,
        ts.sys,
        root,
        undefined,
        configPath,
    );
    if (parsedConfig.errors.length > 0) {
        throw new Error(
            parsedConfig.errors
                .map((diagnostic) => ts.flattenDiagnosticMessageText(diagnostic.messageText, '\n'))
                .join('\n'),
        );
    }

    const profilesToRun = selectedProfile
        ? typeProfiles.filter((profile) => profile.name === selectedProfile)
        : typeProfiles;
    if (profilesToRun.length === 0) {
        throw new Error(`Unknown TypeScript profile: ${selectedProfile}`);
    }

    let syntaxProgram;
    for (const profile of profilesToRun) {
        const program = ts.createProgram({
            rootNames: parsedConfig.fileNames,
            options: { ...parsedConfig.options, ...profile.options },
            projectReferences: parsedConfig.projectReferences,
        });
        syntaxProgram ||= program;

        const diagnostics = ts
            .getPreEmitDiagnostics(program)
            .filter((diagnostic) => diagnostic.category === ts.DiagnosticCategory.Error);
        const codes = new Map();
        const files = new Map();
        const areas = new Map();
        const selectedDiagnostics = [];

        for (const diagnostic of diagnostics) {
            const fileName = diagnostic.file
                ? normalizePath(diagnostic.file.fileName)
                : '(configuration)';
            increment(codes, `TS${diagnostic.code}`);
            increment(files, fileName);
            increment(areas, qualityArea(fileName));

            if (selectedFile && fileName.includes(selectedFile)) {
                const position =
                    diagnostic.file && diagnostic.start !== undefined
                        ? diagnostic.file.getLineAndCharacterOfPosition(diagnostic.start)
                        : undefined;
                selectedDiagnostics.push({
                    file: fileName,
                    line: position ? position.line + 1 : 0,
                    column: position ? position.character + 1 : 0,
                    code: `TS${diagnostic.code}`,
                    message: ts.flattenDiagnosticMessageText(diagnostic.messageText, '\n'),
                });
            }
        }

        typeResults.push({
            name: profile.name,
            diagnostics: diagnostics.length,
            topCodes: ranked(codes),
            topFiles: ranked(files),
            topAreas: ranked(areas),
            selectedDiagnostics,
        });
    }

    for (const sourceFile of syntaxProgram.getSourceFiles()) {
        const relativeFileName = normalizePath(sourceFile.fileName);
        if (sourceFile.isDeclarationFile || !relativeFileName.startsWith('src/')) {
            continue;
        }

        let fileAnyCount = 0;
        const visit = (node) => {
            if (node.kind === ts.SyntaxKind.AnyKeyword) {
                explicitAnyCount += 1;
                fileAnyCount += 1;
            }
            ts.forEachChild(node, visit);
        };
        visit(sourceFile);

        if (fileAnyCount > 0) increment(explicitAnyFiles, relativeFileName, fileAnyCount);
        tsIgnoreCount += sourceFile.text.match(/@ts-ignore\b/g)?.length || 0;
        tsExpectErrorCount += sourceFile.text.match(/@ts-expect-error\b/g)?.length || 0;
    }
}

const report = {
    generatedAt: new Date().toISOString(),
    lint: includeLint
        ? {
              errors: lintErrors,
              warnings: lintWarnings,
              filesWithDiagnostics: lintFiles.size,
              topRules: ranked(lintRules),
              topFiles: ranked(lintFiles),
              topAreas: ranked(lintAreas),
              selectedDiagnostics: selectedLintDiagnostics,
          }
        : null,
    typescript: includeTypescript
        ? {
              profiles: typeResults,
              explicitAny: {
                  count: explicitAnyCount,
                  files: explicitAnyFiles.size,
                  topFiles: ranked(explicitAnyFiles),
              },
              suppressionComments: {
                  tsIgnore: tsIgnoreCount,
                  tsExpectError: tsExpectErrorCount,
              },
          }
        : null,
};

if (jsonOutput) {
    process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
    process.exit(0);
}

const printRanking = (title, items) => {
    console.log(`\n${title}`);
    for (const item of items) {
        console.log(`  ${String(item.count).padStart(5)}  ${item.name}`);
    }
};

if (report.lint) {
    console.log(
        `ESLint: ${lintErrors} errors, ${lintWarnings} warnings in ${lintFiles.size} files.`,
    );
    printRanking('Lint rules', report.lint.topRules);
    printRanking('Lint areas', report.lint.topAreas);
    printRanking('Lint files', report.lint.topFiles);
    if (selectedRules.length > 0) {
        console.log(`\nDiagnostics for ${selectedRules.join(', ')}`);
        for (const diagnostic of selectedLintDiagnostics) {
            console.log(
                `  ${diagnostic.file}:${diagnostic.line}:${diagnostic.column}  ${diagnostic.message}`,
            );
        }
    }
}

if (report.typescript) {
    console.log('\nTypeScript profiles');
    for (const profile of report.typescript.profiles) {
        console.log(`  ${String(profile.diagnostics).padStart(5)}  ${profile.name}`);
        printRanking(`  ${profile.name} diagnostic codes`, profile.topCodes.slice(0, 10));
        printRanking(`  ${profile.name} areas`, profile.topAreas.slice(0, 10));
        printRanking(`  ${profile.name} files`, profile.topFiles.slice(0, 10));
        if (selectedFile) {
            console.log(`\n  ${profile.name} diagnostics matching ${selectedFile}`);
            for (const diagnostic of profile.selectedDiagnostics) {
                console.log(
                    `    ${diagnostic.file}:${diagnostic.line}:${diagnostic.column} ` +
                        `${diagnostic.code} ${diagnostic.message.replaceAll('\n', ' ')}`,
                );
            }
        }
    }

    console.log(
        `\nExplicit any: ${explicitAnyCount} occurrences in ${explicitAnyFiles.size} source files.`,
    );
    console.log(
        `TypeScript suppression comments: ${tsIgnoreCount} @ts-ignore, ` +
            `${tsExpectErrorCount} @ts-expect-error.`,
    );
    printRanking('Explicit-any files', report.typescript.explicitAny.topFiles);
}
