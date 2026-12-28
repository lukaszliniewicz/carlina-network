/**
 * Finding a part in the reader's form (anatomy 3.12): a part stays while its words hold
 * every word typed, compared without case or accents, both sides folded alike, and as one
 * string in text written without spaces. Pure, as the theme's suggest-find.js is.
 */

/** Letters that carry their accent in themselves, so NFD leaves them whole. */
const OWN_ACCENTS: Record<string, string> = {
    ł: 'l',
    ø: 'o',
    đ: 'd',
    ħ: 'h',
    ŀ: 'l',
    ß: 'ss',
    æ: 'ae',
    œ: 'oe',
    ı: 'i',
};

/** Text folded for the filter: NFKC, lower case in the language, marks removed, ł to l. */
export function fold(text: string, lang?: string): string {
    let lower: string;
    try {
        lower = String(text)
            .normalize('NFKC')
            .toLocaleLowerCase(lang || undefined);
    } catch {
        lower = String(text).normalize('NFKC').toLowerCase();
    }
    return lower
        .normalize('NFD')
        .replace(/\p{Mn}/gu, '')
        .replace(/[łøđħŀßæœı]/gu, (letter) => OWN_ACCENTS[letter] ?? letter);
}

/**
 * Where each word of `query` is in `text`, as merged [start, end) ranges of `text`; null
 * when a word is missing, [] for an empty query. Text is folded a character at a time, so
 * a match maps back to the characters shown.
 */
export function findWords(text: string, query: string, lang?: string): [number, number][] | null {
    const words = fold(query, lang).split(/\s+/u).filter(Boolean);
    if (!words.length) return [];
    let folded = '';
    const from: [number, number][] = [];
    let offset = 0;
    for (const char of String(text)) {
        const each = fold(char, lang);
        folded += each;
        for (let i = 0; i < each.length; i += 1) from.push([offset, offset + char.length]);
        offset += char.length;
    }
    const ranges: [number, number][] = [];
    for (const word of words) {
        let at = folded.indexOf(word);
        if (at < 0) return null;
        while (at >= 0) {
            const start = from[at];
            const end = from[at + word.length - 1];
            if (start && end) ranges.push([start[0], end[1]]);
            at = folded.indexOf(word, at + word.length);
        }
    }
    ranges.sort((a, b) => a[0] - b[0]);
    const merged: [number, number][] = [];
    for (const range of ranges) {
        const last = merged[merged.length - 1];
        if (last && range[0] <= last[1]) last[1] = Math.max(last[1], range[1]);
        else merged.push([range[0], range[1]]);
    }
    return merged;
}

/** Words selected on the page, as they start the field: white space collapsed, at most 200. */
export function selectedWords(text: string | null | undefined): string {
    return Array.from(
        String(text || '')
            .replace(/\s+/gu, ' ')
            .trim(),
    )
        .slice(0, 200)
        .join('')
        .trim();
}
