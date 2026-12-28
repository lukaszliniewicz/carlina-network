import ts from 'typescript';

// Which classes make words hard to read, and where they are allowed.
//
// Grey 300 and 400 have a contrast of 1.5 and 2.6 to 1 on white, where 4.5 is asked for, and older
// members cannot read words below 12 px. Capitals are as tall at 11 px as small letters at 15 px.
// Icons are pictures, a counter in its circle holds one or two digits, and large grey signs stand
// in empty lists as decoration. The picture viewer is dark and uses the neutral greys, which are free.
const PALE = /^text-(?:gray|slate)-(?:300|400)$/;
const TINY = /^text-\[(\d+(?:\.\d+)?)px\]$/;
const COUNTER = /^(?:min-w-|w-|size-)(?:3|3\.5|4|5|6|\[1[0-9]px\]|\[2[0-4]px\])/;
const DECORATION = /^text-(?:[3-9]xl|\[[3-9]\dpx\])$/;

const isIcon = (node) => {
    for (let at = node.parent; at; at = at.parent) {
        if (ts.isJsxAttribute(at)) {
            const element = at.parent.parent;
            return /Icon$|^i$|^svg$/.test(element.tagName.getText());
        }
    }
    return false;
};

/** Every string of classes in a file, with the classes in it that are hard to read. */
export function hardToRead(file, text) {
    const source = ts.createSourceFile(file, text, ts.ScriptTarget.Latest, true, ts.ScriptKind.TSX);
    const found = [];
    const visit = (node) => {
        if (
            ts.isStringLiteral(node) ||
            ts.isNoSubstitutionTemplateLiteral(node) ||
            ts.isTemplateHead(node) ||
            ts.isTemplateMiddle(node) ||
            ts.isTemplateTail(node)
        ) {
            const classes = node.text.split(/\s+/);
            const counter =
                classes.includes('rounded-full') && classes.some((c) => COUNTER.test(c));
            const capitals = classes.includes('uppercase');
            const pale = classes.some((c) => DECORATION.test(c))
                ? []
                : classes.filter((c) => PALE.test(c));
            const tiny = classes.filter((c) => {
                const size = Number(c.match(TINY)?.[1] ?? 99);
                return !counter && size < (capitals ? 11 : 12);
            });
            if ((pale.length || tiny.length) && !isIcon(node))
                found.push({
                    line: source.getLineAndCharacterOfPosition(node.getStart()).line + 1,
                    start: node.getStart(),
                    end: node.getEnd(),
                    classes: [...pale, ...tiny],
                    capitals,
                    onGrey: classes.some((c) => /^bg-(?:gray|slate)-(?:100|200)$/.test(c)),
                });
        }
        ts.forEachChild(node, visit);
    };
    visit(source);
    return found;
}
