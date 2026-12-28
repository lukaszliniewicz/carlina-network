import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const srcRoot = path.join(repoRoot, 'src');
const read = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');

function sourceFiles(dir) {
    const entries = fs.readdirSync(dir, { withFileTypes: true });
    return entries.flatMap((entry) => {
        const fullPath = path.join(dir, entry.name);
        if (entry.isDirectory()) return sourceFiles(fullPath);
        return /\.(tsx|jsx|ts|js)$/.test(entry.name) ? [fullPath] : [];
    });
}

function iconMapNames() {
    const iconSource = read('src/shared/components/Icon.tsx');
    const mapMatch = iconSource.match(/const icons:[^{]+{([\s\S]*?)\n};/);
    assert.ok(mapMatch, 'Icon map should be readable');

    const names = new Set();
    for (const match of mapMatch[1].matchAll(/['"]([^'"]+)['"]\s*:/g)) {
        names.add(match[1]);
    }
    for (const match of mapMatch[1].matchAll(/^\s*([A-Za-z_$][\w$]*)\s*:/gm)) {
        names.add(match[1]);
    }
    return names;
}

function iconNamesFromExpression(expression) {
    const names = [];

    if (!expression) return names;

    if (ts.isStringLiteral(expression) || ts.isNoSubstitutionTemplateLiteral(expression)) {
        names.push(expression.text);
    }

    if (ts.isParenthesizedExpression(expression)) {
        names.push(...iconNamesFromExpression(expression.expression));
    }

    if (ts.isConditionalExpression(expression)) {
        names.push(...iconNamesFromExpression(expression.whenTrue));
        names.push(...iconNamesFromExpression(expression.whenFalse));
    }

    return names;
}

function literalIconNames(source, file) {
    const sourceFile = ts.createSourceFile(
        file,
        source,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const names = [];

    function visit(node) {
        if (ts.isJsxOpeningLikeElement(node) && node.tagName.getText(sourceFile) === 'Icon') {
            const nameAttribute = node.attributes.properties.find(
                (attribute) =>
                    ts.isJsxAttribute(attribute) && attribute.name.getText(sourceFile) === 'name',
            );

            if (nameAttribute?.initializer) {
                if (ts.isStringLiteral(nameAttribute.initializer)) {
                    names.push(nameAttribute.initializer.text);
                } else if (ts.isJsxExpression(nameAttribute.initializer)) {
                    names.push(...iconNamesFromExpression(nameAttribute.initializer.expression));
                }
            }
        }

        ts.forEachChild(node, visit);
    }

    visit(sourceFile);
    return names;
}

test('literal Network icon names are defined in the Lucide wrapper', () => {
    const allowed = iconMapNames();
    const failures = [];

    for (const file of sourceFiles(srcRoot)) {
        if (file.endsWith(path.join('shared', 'components', 'Icon.tsx'))) continue;
        const relative = path.relative(repoRoot, file);
        const source = fs.readFileSync(file, 'utf8');

        for (const name of literalIconNames(source, file)) {
            if (!allowed.has(name)) failures.push(`${relative}: ${name}`);
        }
    }

    assert.deepEqual(failures, []);
});

test('Font Awesome style weights are not used as icon names', () => {
    const failures = [];

    for (const file of sourceFiles(srcRoot)) {
        if (file.endsWith(path.join('shared', 'components', 'Icon.tsx'))) continue;
        const relative = path.relative(repoRoot, file);
        const source = fs.readFileSync(file, 'utf8');

        for (const name of literalIconNames(source, file)) {
            if (name === 'solid' || name === 'regular') failures.push(`${relative}: ${name}`);
        }
    }

    assert.deepEqual(failures, []);
});

test('Network Lucide wrapper squares width-only and height-only utility sizes', () => {
    const iconSource = read('src/shared/components/Icon.tsx');

    assert.match(iconSource, /function\s+getIconClassInfo/);
    assert.match(iconSource, /function\s+getInlineIconSize/);
    assert.match(iconSource, /function\s+getTailwindSizeValue/);
    assert.match(iconSource, /squareSizeClassPattern/);
    assert.match(iconSource, /squareHeightClassPattern/);
    assert.match(iconSource, /squareDimensionClassPattern/);
    assert.match(iconSource, /additions\.push\(`\$\{widthMatch\[1\]\}h-\$\{widthMatch\[2\]\}`\)/);
    assert.match(iconSource, /additions\.push\(`\$\{heightMatch\[1\]\}w-\$\{heightMatch\[2\]\}`\)/);
    assert.match(iconSource, /width:\s*width\s*\?\?\s*height/);
    assert.match(iconSource, /height:\s*height\s*\?\?\s*width/);
    assert.match(iconSource, /data-iarf-icon=\{name\}/);
});
