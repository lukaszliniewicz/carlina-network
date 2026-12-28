/**
 * A three-way merge of two people's passages: what only one of them changed is taken from
 * that one. Where both changed the same passage, `prefer` decides and `clash` says so.
 */
export function mergeBlocks(
    base: string[],
    mine: string[],
    theirs: string[],
    prefer: 'mine' | 'theirs',
): { blocks: string[]; clash: boolean } {
    let clash = false;
    const pick = (b: string, m: string, t: string) => {
        if (m === b || m === t) return t;
        if (t === b) return m;
        clash = true;
        return prefer === 'mine' ? m : t;
    };
    const chunk = (b: string[], m: string[], t: string[]): string[] => {
        const [was, own, other] = [b.join('\n'), m.join('\n'), t.join('\n')];
        if (own === was || own === other) return t;
        if (other === was) return m;
        // Neighbouring passages changed by different people pair up one to one.
        if (b.length === m.length && b.length === t.length)
            return b.map((block, at) => pick(block, m[at], t[at]));
        clash = true;
        return prefer === 'mine' ? m : t;
    };
    const inMine = commonBlocks(base, mine);
    const inTheirs = commonBlocks(base, theirs);
    const blocks: string[] = [];
    let [b, m, t] = [0, 0, 0];
    for (let at = 0; at <= base.length; at += 1) {
        const end = at === base.length;
        const own = end ? mine.length : inMine.get(at);
        const other = end ? theirs.length : inTheirs.get(at);
        if (own === undefined || other === undefined) continue;
        blocks.push(...chunk(base.slice(b, at), mine.slice(m, own), theirs.slice(t, other)));
        if (!end) blocks.push(base[at]);
        [b, m, t] = [at + 1, own + 1, other + 1];
    }
    return { blocks, clash };
}

/** The longest common subsequence, as positions in `a` mapped to positions in `b`. */
function commonBlocks(a: string[], b: string[]): Map<number, number> {
    const length = Array.from({ length: a.length + 1 }, () =>
        new Array<number>(b.length + 1).fill(0),
    );
    for (let i = a.length - 1; i >= 0; i -= 1)
        for (let j = b.length - 1; j >= 0; j -= 1)
            length[i][j] =
                a[i] === b[j]
                    ? length[i + 1][j + 1] + 1
                    : Math.max(length[i + 1][j], length[i][j + 1]);
    const pairs = new Map<number, number>();
    for (let i = 0, j = 0; i < a.length && j < b.length;) {
        if (a[i] === b[j]) pairs.set(i++, j++);
        else if (length[i + 1][j] >= length[i][j + 1]) i += 1;
        else j += 1;
    }
    return pairs;
}
