/**
 * The licences that third-party code in the package may carry. Each one fits with GPL 3 or later,
 * which the combined package needs: Action Scheduler is GPL-3.0-or-later, and the Apache-2.0
 * libraries are compatible with GPL-3.0 only. A package under any other licence stops the
 * packaging until someone decides on it. The reasons are the one-line case for each entry.
 */
export const ALLOWED_LICENCES = new Map([
    ['MIT', 'Permissive and GPL-compatible; its notice goes into the notices file.'],
    ['ISC', 'Permissive, in substance the same as MIT, and GPL-compatible.'],
    ['BSD-2-Clause', 'Permissive with a notice condition only, and GPL-compatible.'],
    [
        'BSD-3-Clause',
        'Permissive with a notice and a no-endorsement condition, and GPL-compatible.',
    ],
    ['0BSD', 'Permissive with no conditions, and GPL-compatible.'],
    [
        'Apache-2.0',
        'Compatible with GPL-3.0 (not GPL-2.0), so the package is distributed as GPL-3.0-or-later.',
    ],
    [
        'MPL-2.0',
        'File-level copyleft whose Secondary Licences include the GPL, so it may sit in a GPL-3 work.',
    ],
    [
        'GPL-2.0-or-later',
        'May be used under GPL-3.0-or-later, which is how the package is distributed.',
    ],
    [
        'GPL-3.0-or-later',
        'The same licence family as the package, and what the combined work needs.',
    ],
    ['LGPL-2.1-or-later', 'GPL-compatible through its "or later" clause.'],
    ['LGPL-3.0-or-later', 'GPL-3.0 with extra permissions, so it combines with GPL-3.0 code.'],
    ['CC0-1.0', 'A public-domain dedication with no conditions, and GPL-compatible.'],
    ['Unlicense', 'A public-domain dedication with no conditions, and GPL-compatible.'],
    [
        'Python-2.0',
        'The Python Software Foundation licence, which the FSF lists as GPL-compatible.',
    ],
    [
        'OFL-1.1',
        'Fonts only, shipped as separate files; the FSF lists it as incompatible with the GPL.',
    ],
]);

/** The licence each SPDX identifier's text is found under, when the two differ. */
const TEXT_FAMILY = new Map([
    ['GPL-2.0-or-later', 'GPL-2.0'],
    ['GPL-3.0-or-later', 'GPL-3.0'],
    ['LGPL-2.1-or-later', 'LGPL-2.1'],
    ['LGPL-3.0-or-later', 'LGPL-3.0'],
]);

export const textFamilyOf = (licence) => TEXT_FAMILY.get(licence) ?? licence;

/** Wording that identifies a licence file. Order matters: the BSD-3 clauses contain BSD-2's. */
const SIGNATURES = [
    ['MIT', /Permission is hereby granted, free of charge, to any person obtaining a copy/],
    [
        'ISC',
        /Permission to use, copy, modify, and\/or distribute this software for any\s+purpose with or without fee is hereby granted, provided that the above/,
    ],
    ['Apache-2.0', /Apache License\s+Version 2\.0, January 2004/],
    [
        'BSD-3-Clause',
        /Neither the name of[\s\S]*?may be used to endorse or promote products derived from this software/,
    ],
    [
        'BSD-2-Clause',
        /Redistribution and use in source and binary forms, with or without modification, are permitted provided that the following conditions are met/,
    ],
    ['CC0-1.0', /CC0 1\.0 Universal/],
    ['Unlicense', /This is free and unencumbered software released into the public domain/],
    ['MPL-2.0', /Mozilla Public License,? Version 2\.0/],
    ['GPL-3.0', /GNU GENERAL PUBLIC LICENSE\s+Version 3, 29 June 2007/],
    ['GPL-2.0', /GNU GENERAL PUBLIC LICENSE\s+Version 2, June 1991/],
    ['LGPL-3.0', /GNU LESSER GENERAL PUBLIC LICENSE\s+Version 3, 29 June 2007/],
    ['LGPL-2.1', /GNU LESSER GENERAL PUBLIC LICENSE\s+Version 2\.1, February 1999/],
    ['OFL-1.1', /SIL OPEN FONT LICENSE Version 1\.1/i],
    ['Python-2.0', /PYTHON SOFTWARE FOUNDATION LICENSE VERSION 2/],
];

/** The licence family a licence file's wording belongs to, or null when no signature matches. */
export function detectLicenceFamily(text) {
    // Licence files wrap their lines, so the wording is compared with every run of spaces as one.
    const flat = text.replace(/\s+/g, ' ');
    return SIGNATURES.find(([, pattern]) => pattern.test(flat))?.[0] ?? null;
}

const TOKENS = /\(|\)|[^\s()]+/g;

/** Read an SPDX expression: AND binds tighter than OR, and parentheses group. */
function parseExpression(expression) {
    const tokens = expression.match(TOKENS) ?? [];
    let position = 0;
    const next = () => tokens[position];
    const take = () => tokens[position++];
    const fail = () => new Error(`Cannot read the licence expression "${expression}"`);
    const parseAtom = () => {
        if (next() === '(') {
            take();
            const inner = parseOr();
            if (take() !== ')') throw fail();
            return inner;
        }
        const id = take();
        if (!id || /^(AND|OR|WITH|\))$/.test(id)) throw fail();
        if (next() === 'WITH')
            throw new Error(`Licence exceptions are not supported: ${expression}`);
        return { id };
    };
    const parseAnd = () => {
        const parts = [parseAtom()];
        while (next() === 'AND') {
            take();
            parts.push(parseAtom());
        }
        return parts.length === 1 ? parts[0] : { op: 'AND', parts };
    };
    const parseOr = () => {
        const parts = [parseAnd()];
        while (next() === 'OR') {
            take();
            parts.push(parseAnd());
        }
        return parts.length === 1 ? parts[0] : { op: 'OR', parts };
    };
    const tree = parseOr();
    if (position !== tokens.length) throw fail();
    return tree;
}

/** The licences a package is used under, or null when the expression needs one not allowed. */
function pick(node) {
    if (node.id) return ALLOWED_LICENCES.has(node.id) ? [node.id] : null;
    if (node.op === 'AND') {
        const picks = node.parts.map(pick);
        return picks.every(Boolean) ? picks.flat() : null;
    }
    // An OR lets the package be used under whichever alternative is allowed; the first one is taken.
    for (const part of node.parts) {
        const chosen = pick(part);
        if (chosen) return chosen;
    }
    return null;
}

/** The licences to name for a package, from its SPDX expression. Throws for any other licence. */
export function licencesFor(expression, label) {
    const chosen = pick(parseExpression(expression));
    if (!chosen) {
        throw new Error(
            `${label} is under "${expression}", which is not an allowed licence (${[
                ...ALLOWED_LICENCES.keys(),
            ].join(', ')}). Decide on it before packaging.`,
        );
    }
    return [...new Set(chosen)];
}
