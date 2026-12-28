import { joinDescriptionSegments } from '../translationDescriptionSegments';
import { mergeBlocks } from './translationMerge';
import { splitBlocks } from './translationPassages';

export type Text = { title: string; description: string; reviewNotes: string };
export type SaveState = 'saved' | 'unsaved' | 'syncing' | 'conflict' | 'error';

/**
 * What is typed for one item, and what the server holds of it. The server rewrites what it
 * stores (a trimmed title, `<br />`), so the two are kept apart: `synced` is the typed form of
 * what was last sent or received, `base` the server's own. A save never rewrites the fields.
 */
export type Draft = Text & {
    synced: Text;
    base: Text;
    /** The last value of the read behind the screen, so that an old cache cannot undo a save. */
    observed: string;
    status: SaveState;
    /** What somebody else saved in a place this draft also changed: the person chooses. */
    conflict?: Text;
};

export const textIsDirty = (draft: Draft) =>
    draft.title !== draft.synced.title || draft.description !== draft.synced.description;
// The server trims notes on save, so surrounding whitespace alone is not a change.
export const notesAreDirty = (draft: Draft) =>
    draft.reviewNotes.trim() !== draft.synced.reviewNotes.trim();
export const isDirty = (draft: Draft) => textIsDirty(draft) || notesAreDirty(draft);
export const failed = (draft: Draft) => draft.status === 'error' || draft.status === 'conflict';

const comparable = {
    title: (value: string) => value.trim(),
    description: (value: string) => splitBlocks(value).join('\n'),
    reviewNotes: (value: string) => value.trim(),
};
export const FIELDS = ['title', 'description', 'reviewNotes'] as const;
export const sameField = (field: keyof Text, a: string, b: string) =>
    comparable[field](a) === comparable[field](b);
export const sameText = (a: Text, b: Text) =>
    FIELDS.every((field) => sameField(field, a[field], b[field]));

const textOf = (value: Text): Text => ({
    title: value.title,
    description: value.description,
    reviewNotes: value.reviewNotes,
});

export const settled = (draft: Draft): Draft => ({
    ...draft,
    status: isDirty(draft) ? (failed(draft) ? draft.status : 'unsaved') : 'saved',
});

/** One field as it stands after somebody else's save, preferring one side where both wrote. */
function mergeField(draft: Draft, held: Text, field: keyof Text, prefer: 'mine' | 'theirs') {
    const mine = draft[field];
    if (sameField(field, held[field], draft.base[field])) return { value: mine, clash: false };
    if (mine === draft.synced[field] || sameField(field, mine, held[field]))
        return { value: held[field], clash: false };
    if (field === 'description') {
        const merged = mergeBlocks(
            splitBlocks(draft.synced.description),
            splitBlocks(mine),
            splitBlocks(held.description),
            prefer,
        );
        return { value: joinDescriptionSegments(merged.blocks), clash: merged.clash };
    }
    return { value: prefer === 'mine' ? mine : held[field], clash: true };
}

/** `held` is now the common ground: what differs from it is what is left to save. */
function rebase(draft: Draft, held: Text, prefer: 'mine' | 'theirs') {
    const next: Draft = {
        ...draft,
        synced: textOf(held),
        base: textOf(held),
        conflict: undefined,
        status: 'unsaved',
    };
    const clashes: (keyof Text)[] = [];
    for (const field of FIELDS) {
        const { value, clash } = mergeField(draft, held, field, prefer);
        next[field] = value;
        if (sameField(field, value, held[field])) next.synced[field] = value;
        // A field the other person left alone keeps its own typed form of what was sent.
        else if (sameField(field, held[field], draft.base[field]))
            next.synced[field] = draft.synced[field];
        if (clash) clashes.push(field);
    }
    return { next: settled(next), clashes };
}

/**
 * Takes in what the server holds now. Passages only one side changed are merged; where both
 * changed the same one nothing on screen moves and the other version is kept beside it.
 */
export function absorb(draft: Draft, held: Text): Draft {
    if (sameText(held, draft.base))
        return draft.conflict ? rebase(draft, held, 'mine').next : draft;
    const { next, clashes } = rebase(draft, held, 'mine');
    return clashes.length ? { ...draft, conflict: textOf(held), status: 'conflict' } : next;
}

/** The person's answer to a conflict. Passages only one side changed are kept either way. */
export const resolve = (draft: Draft, prefer: 'mine' | 'theirs'): Draft =>
    draft.conflict ? rebase(draft, draft.conflict, prefer).next : draft;

/** The fields that differ between the two versions of a conflict. */
export const clashingFields = (draft: Draft): (keyof Text)[] =>
    draft.conflict ? rebase(draft, draft.conflict, 'mine').clashes : [];

export function hydrate(draft: Draft | undefined, incoming: Text): Draft {
    const observed = JSON.stringify(incoming);
    if (!draft) return { ...incoming, synced: incoming, base: incoming, observed, status: 'saved' };
    if (draft.observed === observed) return draft;
    return { ...absorb(draft, incoming), observed };
}

/** `sent` reached the server, which now holds `held`. What was typed since stays unsaved. */
export function acknowledge(latest: Draft, sent: Text, held: Text): Draft {
    const next: Draft = {
        ...latest,
        synced: textOf(sent),
        base: textOf(held),
        conflict: undefined,
        status: 'saved',
    };
    return settled(next);
}

export function edit(draft: Draft, field: keyof Text, value: string): Draft {
    const next = { ...draft, [field]: value };
    if (next.conflict) return next;
    return { ...next, status: isDirty(next) ? 'unsaved' : 'saved' };
}
