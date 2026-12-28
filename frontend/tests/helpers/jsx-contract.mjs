import ts from 'typescript';

// Structural policy guards should observe JSX ownership, not nearby character counts.
export function jsxElements(source, tag) {
    const file = ts.createSourceFile(
        'contract.tsx',
        source,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const elements = [];
    function visit(node) {
        if (
            (ts.isJsxOpeningElement(node) || ts.isJsxSelfClosingElement(node)) &&
            node.tagName.getText(file) === tag
        ) {
            const attributes = {};
            for (const attribute of node.attributes.properties) {
                if (!ts.isJsxAttribute(attribute)) continue;
                const value = attribute.initializer;
                attributes[attribute.name.getText(file)] = !value
                    ? true
                    : ts.isStringLiteral(value)
                      ? value.text
                      : ts.isJsxExpression(value)
                        ? value.expression?.getText(file).replace(/\s+/g, ' ').trim()
                        : value.getText(file);
            }
            elements.push(attributes);
        }
        ts.forEachChild(node, visit);
    }
    visit(file);
    return elements;
}

// A button hidden from screen readers (one that repeats what the row beside it does) needs no name.
const NAME_ATTRIBUTES = new Set(['aria-label', 'aria-labelledby', 'aria-hidden', 'title']);

// A component other than an icon may render text (a label), so it counts as content; a native element counts
// as content when its own content does.
const isIconComponent = (tag) => /Icon$/.test(tag);
const hasContentText = (children, file) =>
    children.some((child) => {
        if (ts.isJsxText(child)) return child.text.trim() !== '';
        if (ts.isJsxExpression(child)) return child.expression !== undefined;
        if (ts.isJsxFragment(child)) return hasContentText(child.children, file);
        if (ts.isJsxSelfClosingElement(child)) {
            const tag = child.tagName.getText(file);
            return !isIconComponent(tag) && !/^[a-z]/.test(tag);
        }
        if (ts.isJsxElement(child)) {
            const tag = child.openingElement.tagName.getText(file);
            if (/^[A-Z]/.test(tag) && !isIconComponent(tag)) return true;
            return hasContentText(child.children, file);
        }
        return false;
    });

/**
 * The lines of the <button> elements in `source` that have no name: no aria-label, aria-labelledby or
 * title, and no text in their content. A button that spreads props is not reported, because the spread
 * may carry the name.
 */
export function unnamedButtonLines(source) {
    const file = ts.createSourceFile(
        'contract.tsx',
        source,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const lines = [];
    const isNamed = (attributes) =>
        attributes.properties.some(
            (attribute) =>
                ts.isJsxSpreadAttribute(attribute) ||
                (ts.isJsxAttribute(attribute) && NAME_ATTRIBUTES.has(attribute.name.getText(file))),
        );
    const report = (node) =>
        lines.push(file.getLineAndCharacterOfPosition(node.getStart(file)).line + 1);
    function visit(node) {
        if (
            ts.isJsxElement(node) &&
            node.openingElement.tagName.getText(file) === 'button' &&
            !isNamed(node.openingElement.attributes) &&
            !hasContentText(node.children, file)
        ) {
            report(node);
        }
        if (
            ts.isJsxSelfClosingElement(node) &&
            node.tagName.getText(file) === 'button' &&
            !isNamed(node.attributes)
        ) {
            report(node);
        }
        ts.forEachChild(node, visit);
    }
    visit(file);
    return lines;
}
