import path from 'node:path';
import process from 'node:process';
import { fileURLToPath } from 'node:url';

import ts from 'typescript';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const configPath = path.join(root, 'tsconfig.json');
const strictOptionNames = [
    'noImplicitAny',
    'strictNullChecks',
    'strictFunctionTypes',
    'strictBindCallApply',
    'strictPropertyInitialization',
    'useUnknownInCatchVariables',
    'noImplicitThis',
    'alwaysStrict',
    'strictBuiltinIteratorReturn',
];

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

const disabledStrictOptions = strictOptionNames.filter(
    (name) => (parsedConfig.options[name] ?? parsedConfig.options.strict) !== true,
);
if (parsedConfig.options.strict !== true) disabledStrictOptions.unshift('strict');

const program = ts.createProgram({
    rootNames: parsedConfig.fileNames,
    options: parsedConfig.options,
    projectReferences: parsedConfig.projectReferences,
});
const compilerDiagnostics = ts
    .getPreEmitDiagnostics(program)
    .filter((diagnostic) => diagnostic.category === ts.DiagnosticCategory.Error);

let explicitAnyCount = 0;
let tsIgnoreCount = 0;
let tsExpectErrorCount = 0;
let tsNoCheckCount = 0;

for (const sourceFile of program.getSourceFiles()) {
    const relativeFileName = path.relative(root, sourceFile.fileName).replaceAll('\\', '/');
    if (sourceFile.isDeclarationFile || !relativeFileName.startsWith('src/')) continue;

    const visit = (node) => {
        if (node.kind === ts.SyntaxKind.AnyKeyword) explicitAnyCount += 1;
        ts.forEachChild(node, visit);
    };
    visit(sourceFile);

    tsIgnoreCount += sourceFile.text.match(/@ts-ignore\b/g)?.length || 0;
    tsExpectErrorCount += sourceFile.text.match(/@ts-expect-error\b/g)?.length || 0;
    tsNoCheckCount += sourceFile.text.match(/@ts-nocheck\b/g)?.length || 0;
}

console.log(
    `Full strict configuration: ${disabledStrictOptions.length === 0 ? 'enabled' : 'incomplete'}.`,
);
console.log(`Compiler diagnostics: ${compilerDiagnostics.length}.`);
console.log(`Explicit any annotations: ${explicitAnyCount}.`);
console.log(
    `TypeScript suppression comments: ${tsIgnoreCount} @ts-ignore, ` +
        `${tsExpectErrorCount} @ts-expect-error, ${tsNoCheckCount} @ts-nocheck.`,
);

if (disabledStrictOptions.length > 0) {
    console.error(`Disabled strict options: ${disabledStrictOptions.join(', ')}.`);
    process.exitCode = 1;
}
if (compilerDiagnostics.length > 0) {
    process.stderr.write(
        ts.formatDiagnostics(compilerDiagnostics, {
            getCanonicalFileName: (fileName) => fileName,
            getCurrentDirectory: () => root,
            getNewLine: () => '\n',
        }),
    );
    console.error('TypeScript diagnostics are not allowed.');
    process.exitCode = 1;
}
if (explicitAnyCount > 0) {
    console.error('Explicit any annotations are not allowed in source files.');
    process.exitCode = 1;
}
if (tsIgnoreCount + tsExpectErrorCount + tsNoCheckCount > 0) {
    console.error('TypeScript suppression comments are not allowed in source files.');
    process.exitCode = 1;
}
