#!/usr/bin/env node
/**
 * Ratchets untranslated member-facing text in frontend sources.
 *
 * Counts plain JSX text, untranslated accessibility/label attributes,
 * message-call literals and direct DOM text writes, then compares each
 * in-scope file with its checked-in baseline. `--update` lowers or raises the
 * baseline; out-of-scope files are reported but never enforced.
 */
import { readFile, readdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import ts from 'typescript';

const SOURCE_ROOT = 'src';
const DEFAULT_CONFIG = 'i18n-coverage.json';
const MESSAGE_ATTRIBUTES = new Set([
    'aria-label',
    'aria-description',
    'placeholder',
    'title',
    'alt',
    'label',
    'description',
    'message',
    'help',
    'detail',
    'eyebrow',
    'subtext',
    'heading',
    'subtitle',
    'caption',
    'legend',
    'tooltip',
]);
const MESSAGE_SUFFIXES = [
    'Label',
    'Title',
    'Description',
    'Message',
    'Placeholder',
    'Help',
    'Text',
];
const PROPERTY_NAMES = new Set(['desc', 'body', 'badge', 'note']);
const DOM_TEXT_PROPERTIES = new Set(['textContent', 'innerText']);
const DOM_ATTRIBUTES = new Set([
    'title',
    'placeholder',
    'aria-label',
    'aria-description',
    'aria-roledescription',
    'aria-valuetext',
    'aria-placeholder',
]);
const BRANCH_OPERATORS = new Set([
    ts.SyntaxKind.AmpersandAmpersandToken,
    ts.SyntaxKind.BarBarToken,
    ts.SyntaxKind.QuestionQuestionToken,
]);
const CATEGORIES = {
    jsxText: 'jsx text',
    attributes: 'attributes',
    childExpressions: 'child expressions',
    objectProperties: 'object properties',
    templates: 'templates',
    messageCalls: 'message calls',
    dom: 'dom',
};

function letters(value) {
    return (value.match(/\p{L}/gu) ?? []).length;
}

/** Markup tags carry no reader-facing words of their own. */
function visibleText(value) {
    return value.replace(/<[^>]*>/g, ' ');
}

/** CSS rule blocks and lists of class names are code, not interface text. */
function looksLikeCode(value) {
    const text = value.trim();
    if (/\{[^{}]*:[^{}]*\}/.test(text)) return true;
    const tokens = text.split(/\s+/);
    return (
        tokens.length >= 2 &&
        tokens.every((token) => /^[a-z0-9!:/[\].#%_-]+$/.test(token) && token.includes('-'))
    );
}

function isTranslatable(value) {
    return (
        typeof value === 'string' &&
        !looksLikeCode(value) &&
        letters(visibleText(value).trim()) >= 2
    );
}

function isTemplateTranslatable(value) {
    return !looksLikeCode(value) && letters(visibleText(value)) >= 2 && value.includes(' ');
}

function isMessageName(name, withPropertyExtras = false) {
    if (!name || name.endsWith('ClassName')) return false;
    if (MESSAGE_ATTRIBUTES.has(name)) return true;
    if (withPropertyExtras && PROPERTY_NAMES.has(name)) return true;
    return MESSAGE_SUFFIXES.some((suffix) => name.endsWith(suffix));
}

function isObjectText(value) {
    return value.includes(' ') || /^\p{Lu}/u.test(value.trim());
}

function stringValue(node) {
    if (!node) return null;
    if (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) return node.text;
    return null;
}

function branchLiterals(node, accept = () => true) {
    const found = { literals: 0, templates: 0 };
    function collect(value) {
        if (!value) return;
        if (ts.isParenthesizedExpression(value)) return collect(value.expression);
        if (ts.isConditionalExpression(value)) {
            collect(value.whenTrue);
            collect(value.whenFalse);
            return;
        }
        if (ts.isBinaryExpression(value) && BRANCH_OPERATORS.has(value.operatorToken.kind)) {
            collect(value.left);
            collect(value.right);
            return;
        }
        const text = stringValue(value);
        if (text !== null) {
            if (accept(text) && isTranslatable(text)) found.literals++;
            return;
        }
        if (ts.isTemplateExpression(value)) {
            const statics = [
                value.head.text,
                ...value.templateSpans.map((span) => span.literal.text),
            ].join('');
            if (accept(statics) && isTemplateTranslatable(statics)) found.templates++;
        }
    }
    collect(node);
    return found;
}

function propertyName(name) {
    if (ts.isIdentifier(name)) return name.text;
    if (ts.isStringLiteral(name) || ts.isNoSubstitutionTemplateLiteral(name)) return name.text;
    return null;
}

function calleeName(node) {
    if (!node) return null;
    if (ts.isIdentifier(node)) return node.text;
    if (ts.isPropertyAccessExpression(node)) {
        const owner = calleeName(node.expression);
        return owner ? `${owner}.${node.name.text}` : null;
    }
    return null;
}

export function isOutOfScope(relativePath, patterns = []) {
    return patterns.some((pattern) => globToRegExp(pattern).test(relativePath));
}

function globToRegExp(pattern) {
    let expression = '';
    for (let index = 0; index < pattern.length; index++) {
        const character = pattern[index];
        if (character === '*') {
            if (pattern[index + 1] === '*') {
                expression += '.*';
                index++;
            } else {
                expression += '[^/]*';
            }
        } else if (character === '?') {
            expression += '[^/]';
        } else {
            expression += character.replace(/[.+^${}()|[\]\\]/g, '\\$&');
        }
    }
    return new RegExp(`^${expression}$`);
}

export function countSource(filename, source, config) {
    const file = ts.createSourceFile(
        filename,
        source,
        ts.ScriptTarget.Latest,
        true,
        filename.endsWith('x') ? ts.ScriptKind.TSX : ts.ScriptKind.TS,
    );
    const messageCalls = new Set(config.messageCalls ?? []);
    const categories = Object.fromEntries(Object.keys(CATEGORIES).map((name) => [name, 0]));

    function visit(node) {
        if (ts.isJsxText(node) && isTranslatable(node.text)) categories.jsxText++;

        if (ts.isJsxAttribute(node) && isMessageName(node.name.getText(file))) {
            const initializer = node.initializer;
            const value =
                initializer && ts.isJsxExpression(initializer)
                    ? initializer.expression
                    : initializer;
            const found = branchLiterals(value);
            categories.attributes += found.literals;
            categories.templates += found.templates;
        }

        if (
            ts.isJsxExpression(node) &&
            node.expression &&
            node.parent &&
            (ts.isJsxElement(node.parent) || ts.isJsxFragment(node.parent))
        ) {
            const found = branchLiterals(node.expression);
            categories.childExpressions += found.literals;
            categories.templates += found.templates;
        }

        if (ts.isPropertyAssignment(node) && isMessageName(propertyName(node.name), true)) {
            const found = branchLiterals(node.initializer, isObjectText);
            categories.objectProperties += found.literals;
            categories.templates += found.templates;
        }

        if (ts.isCallExpression(node)) {
            const name = calleeName(node.expression);
            if (name && messageCalls.has(name) && isTranslatable(stringValue(node.arguments[0])))
                categories.messageCalls++;

            if (
                ts.isPropertyAccessExpression(node.expression) &&
                node.expression.name.text === 'setAttribute' &&
                node.arguments.length >= 2
            ) {
                const attribute = stringValue(node.arguments[0]);
                if (
                    attribute &&
                    DOM_ATTRIBUTES.has(attribute) &&
                    isTranslatable(stringValue(node.arguments[1]))
                )
                    categories.dom++;
            }
        }

        if (
            ts.isBinaryExpression(node) &&
            node.operatorToken.kind === ts.SyntaxKind.EqualsToken &&
            ts.isPropertyAccessExpression(node.left)
        ) {
            const property = node.left.name.text;
            const documentTitle =
                property === 'title' &&
                ts.isIdentifier(node.left.expression) &&
                node.left.expression.text === 'document';
            if (DOM_TEXT_PROPERTIES.has(property) || documentTitle) {
                const found = branchLiterals(node.right);
                categories.dom += found.literals;
                categories.templates += found.templates;
            }
        }

        ts.forEachChild(node, visit);
    }

    visit(file);
    return {
        total: Object.values(categories).reduce((sum, count) => sum + count, 0),
        categories,
    };
}

const TEST_PATH = /(?:^|\/)(?:__tests__|tests)\/|\.(?:test|spec)\.[cm]?[jt]sx?$|\.d\.[cm]?ts$/;

async function collectFiles(root) {
    const found = [];
    async function visit(directory) {
        for (const entry of await readdir(directory, { withFileTypes: true })) {
            const absolute = path.join(directory, entry.name);
            const relative = path.relative(root, absolute).split(path.sep).join('/');
            if (entry.isDirectory()) {
                if (entry.name !== '__tests__' && entry.name !== 'tests') await visit(absolute);
            } else if (/\.(?:ts|tsx)$/.test(entry.name) && !TEST_PATH.test(relative)) {
                found.push(relative);
            }
        }
    }
    await visit(path.join(root, SOURCE_ROOT));
    return found.sort();
}

export function evaluateCoverage(counts, config) {
    const inScope = [];
    const outOfScope = [];
    for (const [file, count] of counts) {
        (isOutOfScope(file, config.outOfScope) ? outOfScope : inScope).push([file, count]);
    }
    const baseline = config.baseline ?? {};
    const increased = inScope.filter(([file, count]) => count > (baseline[file] ?? 0));
    const decreased = inScope.filter(([file, count]) => count < (baseline[file] ?? 0));
    return { inScope, outOfScope, increased, decreased };
}

function totals(entries) {
    return entries.reduce((sum, [, count]) => sum + count, 0);
}

function directorySummary(entries) {
    const directories = new Map();
    for (const [file, count] of entries) {
        const directory = path.posix.dirname(file);
        directories.set(directory, (directories.get(directory) ?? 0) + count);
    }
    return [...directories].sort((a, b) => b[1] - a[1]).slice(0, 25);
}

export async function checkCoverage({ root, configPath, update = false }) {
    const config = JSON.parse(await readFile(configPath, 'utf8'));
    const files = await collectFiles(root);
    const counts = new Map();
    const details = new Map();
    for (const file of files) {
        const scanned = countSource(file, await readFile(path.join(root, file), 'utf8'), config);
        if (scanned.total > 0) {
            counts.set(file, scanned.total);
            details.set(file, scanned.categories);
        }
    }
    const result = evaluateCoverage(counts, config);
    const lines = [];
    lines.push(
        `in scope: ${totals(result.inScope)} untranslated strings in ${result.inScope.length} files`,
    );
    lines.push(
        `out of scope: ${totals(result.outOfScope)} untranslated strings in ${result.outOfScope.length} files`,
    );
    lines.push('categories:');
    const categoryTotals = Object.fromEntries(Object.keys(CATEGORIES).map((name) => [name, 0]));
    for (const [file] of result.inScope) {
        const categories = details.get(file);
        if (!categories) continue;
        for (const name of Object.keys(categoryTotals)) categoryTotals[name] += categories[name];
    }
    for (const [name, label] of Object.entries(CATEGORIES))
        lines.push(`  ${label}: ${categoryTotals[name]}`);
    lines.push('top directories:');
    for (const [directory, count] of directorySummary(result.inScope))
        lines.push(`  ${directory}: ${count}`);
    if (result.decreased.length) {
        lines.push('below baseline:');
        for (const [file, count] of result.decreased.sort())
            lines.push(`  ${file}: ${count} < ${config.baseline[file]}`);
    }

    if (update) {
        const baseline = {};
        for (const file of [...counts.keys()].sort()) {
            if (!isOutOfScope(file, config.outOfScope)) baseline[file] = counts.get(file);
        }
        await writeFile(configPath, `${JSON.stringify({ ...config, baseline }, null, 4)}\n`);
        lines.push(`baseline updated: ${Object.keys(baseline).length} files`);
    } else if (result.increased.length) {
        lines.push('untranslated strings above baseline:');
        for (const [file, count] of result.increased)
            lines.push(`  ${file}: ${count} > ${config.baseline[file] ?? 0}`);
    }

    return { result, lines, failed: !update && result.increased.length > 0 };
}

async function main() {
    const args = process.argv.slice(2);
    const update = args.includes('--update');
    const configIndex = args.indexOf('--config');
    const configPath = path.resolve(configIndex >= 0 ? args[configIndex + 1] : DEFAULT_CONFIG);
    const root = path.dirname(configPath);
    const { lines, failed } = await checkCoverage({ root, configPath, update });
    for (const line of lines) console.log(line);
    if (failed) process.exitCode = 1;
}

if (process.argv[1] && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url)
    await main().catch((error) => {
        console.error(`i18n coverage: ${error instanceof Error ? error.message : error}`);
        process.exitCode = 1;
    });
