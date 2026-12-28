import ts from 'typescript';

function unwrapParentheses(node) {
    let current = node;
    while (ts.isParenthesizedExpression(current)) current = current.expression;
    return current;
}

function propertyName(property) {
    if (!ts.isPropertyAssignment(property)) return null;
    const name = property.name;
    if (
        ts.isIdentifier(name) ||
        ts.isStringLiteral(name) ||
        ts.isNoSubstitutionTemplateLiteral(name)
    ) {
        return name.text;
    }
    return null;
}

function readLiteral(node, label) {
    const expression = unwrapParentheses(node);
    if (ts.isStringLiteral(expression) || ts.isNoSubstitutionTemplateLiteral(expression)) {
        return expression.text;
    }
    if (expression.kind === ts.SyntaxKind.NullKeyword) return null;
    throw new Error(`${label} must be a string, no-substitution template, or null literal`);
}

function readRecord(record, index) {
    const label = `generated precache entry ${index}`;
    if (!ts.isObjectLiteralExpression(record)) {
        throw new Error(`${label} must be an object literal`);
    }

    const values = new Map();
    for (const property of record.properties) {
        const name = propertyName(property);
        if (name === null || values.has(name)) {
            throw new Error(`${label} has an unsupported or duplicate property`);
        }
        values.set(name, property.initializer);
    }
    if (values.size !== 2 || !values.has('url') || !values.has('revision')) {
        throw new Error(`${label} must contain exactly url and revision properties`);
    }

    const url = readLiteral(values.get('url'), `${label}.url`);
    const revision = readLiteral(values.get('revision'), `${label}.revision`);
    if (typeof url !== 'string') throw new Error(`${label}.url must be a string literal`);
    return { url, revision };
}

function hasRecordKeys(record) {
    if (!ts.isObjectLiteralExpression(record)) return false;
    const names = new Set(record.properties.map(propertyName));
    return names.has('url') && names.has('revision');
}

function findPrecacheLists(sourceFile) {
    const candidates = [];

    function visit(node) {
        if (ts.isCallExpression(node)) {
            for (const argument of node.arguments) {
                const value = unwrapParentheses(argument);
                if (!ts.isArrayLiteralExpression(value) || value.elements.length === 0) continue;

                const first = value.elements[0];
                if (!ts.isSpreadElement(first)) continue;
                const spreadValue = unwrapParentheses(first.expression);
                if (
                    !ts.isArrayLiteralExpression(spreadValue) ||
                    spreadValue.elements.length === 0
                ) {
                    continue;
                }
                if (!spreadValue.elements.every(hasRecordKeys)) continue;
                candidates.push({ output: value, records: spreadValue });
            }
        }
        ts.forEachChild(node, visit);
    }

    visit(sourceFile);
    return candidates;
}

function findVariableDeclarations(sourceFile, name) {
    const declarations = [];

    function visit(node) {
        if (
            ts.isVariableDeclaration(node) &&
            ts.isIdentifier(node.name) &&
            node.name.text === name
        ) {
            declarations.push(node);
        }
        ts.forEachChild(node, visit);
    }

    visit(sourceFile);
    return declarations;
}

// Where the plugin's built files are on a site in the default place. The worker is told another
// place by the server, so the generated code puts that base in front of a file name itself.
const DEFAULT_DIST_BASE = '/wp-content/plugins/iarf-network/frontend/dist/';

function isDistBase(expression, sourceFile) {
    if (!ts.isIdentifier(expression)) return false;
    let bindings = 0;
    let named = 0;
    const visit = (node) => {
        if (
            ts.isBindingElement(node) &&
            ts.isIdentifier(node.name) &&
            node.name.text === expression.text
        ) {
            bindings++;
            if (node.propertyName?.getText(sourceFile) === 'distBase') named++;
        }
        ts.forEachChild(node, visit);
    };
    visit(sourceFile);
    return bindings === 1 && named === 1;
}

// A literal, or the worker's own base followed by a file name. Anything else has no fixed address.
function readUrlInitializer(initializer, sourceFile) {
    if (initializer === undefined) return null;
    if (ts.isStringLiteral(initializer) || ts.isNoSubstitutionTemplateLiteral(initializer)) {
        return initializer.text;
    }
    if (
        ts.isTemplateExpression(initializer) &&
        initializer.head.text === '' &&
        initializer.templateSpans.length === 1 &&
        isDistBase(initializer.templateSpans[0].expression, sourceFile)
    ) {
        return DEFAULT_DIST_BASE + initializer.templateSpans[0].literal.text;
    }
    return null;
}

function readSuffix(entry, sourceFile) {
    if (!ts.isObjectLiteralExpression(entry)) {
        throw new Error('generated precache list has an unsupported suffix');
    }

    const properties = new Map();
    for (const property of entry.properties) {
        const name = propertyName(property);
        if (name === null || properties.has(name)) {
            throw new Error('generated precache suffix has an unsupported or duplicate property');
        }
        properties.set(name, property.initializer);
    }
    if (properties.size !== 2 || !properties.has('url') || !properties.has('revision')) {
        throw new Error(
            'generated precache suffix must contain exactly url and revision properties',
        );
    }

    const urlExpression = unwrapParentheses(properties.get('url'));
    if (!ts.isIdentifier(urlExpression)) {
        throw new Error('generated precache suffix URL must reference a declared identifier');
    }
    const declarations = findVariableDeclarations(sourceFile, urlExpression.text);
    if (declarations.length !== 1) {
        throw new Error(
            `generated precache URL variable is missing or ambiguous: ${urlExpression.text}`,
        );
    }

    const initializer = declarations[0].initializer;
    const url = readUrlInitializer(initializer, sourceFile);
    if (url === null) {
        throw new Error(
            `generated precache URL variable must have a string literal initializer: ${urlExpression.text}`,
        );
    }

    const revision = readLiteral(properties.get('revision'), 'generated precache suffix revision');
    if (typeof revision !== 'string' && revision !== null) {
        throw new Error('generated precache suffix revision must be a string or null literal');
    }
    return { url, revision };
}

export function parseGeneratedPrecache(source) {
    if (typeof source !== 'string')
        throw new TypeError('generated service worker source must be a string');

    const sourceFile = ts.createSourceFile(
        'sw.js',
        source,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.JS,
    );
    if (sourceFile.parseDiagnostics.length > 0) {
        const diagnostic = sourceFile.parseDiagnostics[0];
        const message = ts.flattenDiagnosticMessageText(diagnostic.messageText, '\n');
        throw new Error(`generated service worker JavaScript is invalid: ${message}`);
    }

    const candidates = findPrecacheLists(sourceFile);
    if (candidates.length !== 1) {
        throw new Error(`expected one generated precache list, found ${candidates.length}`);
    }

    const [{ output, records }] = candidates;
    const entries = records.elements.map(readRecord);
    const suffixes = output.elements.slice(1);
    if (suffixes.length > 1) {
        throw new Error('generated precache list has more than one suffix entry');
    }
    if (suffixes.length === 1) entries.push(readSuffix(suffixes[0], sourceFile));
    return entries;
}
