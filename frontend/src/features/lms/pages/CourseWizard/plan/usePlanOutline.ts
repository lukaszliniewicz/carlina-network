import { useCallback, useMemo, useState } from 'react';
import type { CourseStructure } from '@/types';
import {
    addSection as addSectionTo,
    addUnit as addUnitTo,
    joinSectionOf as joinSectionOfIn,
    deleteSection as deleteSectionFrom,
    fromServer,
    moveSection as moveSectionIn,
    moveUnit as moveUnitIn,
    moveUnitToSection as moveUnitToSectionIn,
    movesToReach,
    normalise,
    rows as outlineRows,
    sameStructure,
    updateSection as updateSectionIn,
    type OutlineSection,
    type OutlineState,
} from './outlineModel';

export interface OutlineField {
    fieldId: string;
    id?: number | string | null;
    outline_key?: string;
}

/** A plan item's outline key: stable across form resets, `id:<n>` once saved. */
export const outlineKeyOf = (field: OutlineField) => field.outline_key || field.fieldId;

let sequence = 0;
/** A key for a unit created in this editor, before the server gives it an id. */
export const newOutlineKey = () => `new:${Date.now().toString(36)}-${(sequence += 1)}`;

/**
 * A unit dropped just before or after another joins that unit's section there
 * (the position rule: a unit belongs to the heading above it).
 */
export function dropUnitNear(
    state: OutlineState,
    key: string,
    targetKey: string,
    place: 'before' | 'after',
): OutlineState {
    if (key === targetKey || !state.order.includes(targetKey)) return state;
    const target =
        state.sections.find((section) => section.unitKeys.includes(targetKey))?.key ?? null;
    const rest = state.order.filter((unit) => unit !== key);
    const at = rest.indexOf(targetKey) + (place === 'after' ? 1 : 0);
    const order = [...rest.slice(0, at), key, ...rest.slice(at)];
    const next = normalise({
        order,
        sections: state.sections.map((section) => {
            const members = new Set(section.unitKeys.filter((unit) => unit !== key));
            if (section.key === target) members.add(key);
            return { ...section, unitKeys: order.filter((unit) => members.has(unit)) };
        }),
    });
    return next.order.join('\u0000') === state.order.join('\u0000') && sameStructure(next, state)
        ? state
        : next;
}

/** Sections saved by the plan save but refused by the structure save, kept for a retry. */
export interface PendingStructure {
    sections: { id?: number; title: string; description: string; unit_ids: number[] }[];
    /** Release dates (P10), the whole list, present only when they changed. */
    available_at?: Array<{ syllabus_id: number; at: string | null }>;
    /**
     * The sections token the first structure save fences with (the one the
     * plan save left behind). A retry drops it and fences with the token of
     * the fresh read it makes first, once the author has seen the refusal.
     */
    structure_revision?: string;
    state: 'saving' | 'failed';
    message: string;
}

interface Input {
    fields: OutlineField[];
    move: (from: number, to: number) => void;
    structure: CourseStructure | undefined;
    /** Bumped each time the form is reset from the server read. */
    hydration: number;
    pending: PendingStructure | null;
}

const idOfField = (field: OutlineField) => {
    const id = Number(field.id || 0);
    return id > 0 ? id : null;
};

/** A release date, compared as an instant: the server and the form spell it differently. */
const releaseInstant = (value: string | null | undefined): string | null => {
    if (!value) return null;
    const ms = Date.parse(value);
    return Number.isFinite(ms) ? new Date(ms).toISOString() : null;
};

/** Saved release dates by outline key (P10). */
function releasesFrom(
    fields: OutlineField[],
    structure: CourseStructure | undefined,
): Record<string, string> {
    const keyOfId = new Map(
        fields.flatMap((field) => {
            const id = idOfField(field);
            return id ? [[id, outlineKeyOf(field)] as const] : [];
        }),
    );
    const out: Record<string, string> = {};
    for (const entry of structure?.available_at ?? []) {
        const key = keyOfId.get(Number(entry.syllabus_id));
        const at = releaseInstant(entry.at);
        if (key && at) out[key] = at;
    }
    return out;
}

function baseFrom(
    fields: OutlineField[],
    structure: CourseStructure | undefined,
    pending: PendingStructure | null,
): OutlineState {
    const units = fields.map((field) => ({ key: outlineKeyOf(field), id: idOfField(field) }));
    if (!pending) return fromServer(structure ?? {}, units);
    // A refused structure save: show what the author asked for, not what is saved.
    const keyOfId = new Map(units.flatMap((unit) => (unit.id ? [[unit.id, unit.key]] : [])));
    return normalise({
        order: units.map((unit) => unit.key),
        sections: pending.sections.map((section, index) => ({
            key: section.id ? `s:${section.id}` : `pending:${index}`,
            id: section.id ?? null,
            title: section.title,
            description: section.description,
            unitKeys: section.unit_ids.flatMap((id) => {
                const key = keyOfId.get(id);
                return key ? [key] : [];
            }),
        })),
    });
}

/**
 * The outline's section state over the plan form's unit order. The form's
 * field array stays the source of truth for order; this hook keeps section
 * membership by unit key and turns every model operation into form moves.
 */
export function usePlanOutline({ fields, move, structure, hydration, pending }: Input) {
    const available = Array.isArray(structure?.sections);
    const [base, setBase] = useState(() => ({
        hydration,
        pending,
        state: baseFrom(fields, structure, null),
        sections: baseFrom(fields, structure, pending).sections,
    }));
    if (base.hydration !== hydration || base.pending !== pending) {
        const saved = baseFrom(fields, structure, null);
        setBase({
            hydration,
            pending,
            state: saved,
            sections: pending ? baseFrom(fields, structure, pending).sections : saved.sections,
        });
    }

    const order = useMemo(() => fields.map(outlineKeyOf), [fields]);
    const state = useMemo<OutlineState>(() => {
        const known = new Set(order);
        return normalise({
            order,
            sections: base.sections.map((section) => ({
                ...section,
                unitKeys: section.unitKeys.filter((key) => known.has(key)),
            })),
        });
    }, [order, base.sections]);

    const rows = useMemo(() => outlineRows(state), [state]);

    // Release dates (P10) sit beside the sections and are saved with them.
    const savedReleases = useMemo(() => releasesFrom(fields, structure), [fields, structure]);
    // Folded sections live with the outline, so that a save which stops at a session can open its section.
    const [collapsed, setCollapsed] = useState<Record<string, boolean>>({});
    const [releaseEdits, setReleaseEdits] = useState(() => ({
        hydration,
        edits: {} as Record<string, string | null>,
    }));
    if (releaseEdits.hydration !== hydration) setReleaseEdits({ hydration, edits: {} });
    const releaseOf = (key: string): string | null =>
        key in releaseEdits.edits
            ? releaseInstant(releaseEdits.edits[key])
            : (savedReleases[key] ?? null);
    const releasesDirty =
        available &&
        Object.keys(releaseEdits.edits).some(
            (key) => releaseInstant(releaseEdits.edits[key]) !== (savedReleases[key] ?? null),
        );
    const dirty = available && (!sameStructure(state, base.state) || releasesDirty);

    /** Applies a model result; the next state, or null when nothing changed. */
    const apply = useCallback(
        (next: OutlineState): OutlineState | null => {
            if (next === state) return null;
            for (const step of movesToReach(state.order, next.order)) move(step.from, step.to);
            setBase((current) => ({ ...current, sections: next.sections }));
            return next;
        },
        [move, state],
    );

    return {
        available,
        state,
        rows,
        dirty,
        releasesDirty,
        /** A unit's release date (ISO 8601 UTC), edited or saved. */
        releaseOf,
        setRelease: (key: string, at: string | null) =>
            setReleaseEdits((current) => ({
                ...current,
                edits: { ...current.edits, [key]: at },
            })),
        /** Every unit's release date by key, for the structure save. */
        releasesByKey: (): Record<string, string | null> =>
            Object.fromEntries(state.order.map((key) => [key, releaseOf(key)])),
        /** Whether the plan save must be followed by a structure save. */
        needsStructureSave: () =>
            available &&
            (dirty ||
                pending !== null ||
                state.order.join('\u0000') !== base.state.order.join('\u0000')),
        collapsed,
        setCollapsed,
        /** Opens the section that a unit is in, so that the unit is drawn. */
        revealUnit: (key: string) => {
            const section = state.sections.find((candidate) => candidate.unitKeys.includes(key));
            if (section) setCollapsed((current) => ({ ...current, [section.key]: false }));
        },
        sectionOf: (key: string): OutlineSection | null =>
            state.sections.find((section) => section.unitKeys.includes(key)) ?? null,
        moveUnit: (key: string, direction: -1 | 1) => apply(moveUnitIn(state, key, direction)),
        moveUnitToSection: (key: string, sectionKey: string | null) =>
            apply(moveUnitToSectionIn(state, key, sectionKey)),
        moveSection: (key: string, direction: -1 | 1) =>
            apply(moveSectionIn(state, key, direction)),
        addSection: (title: string) => apply(addSectionTo(state, title)),
        /** A copy takes the section of the unit it was made from; its place in the order is set already. */
        joinSectionOf: (sourceKey: string, key: string) => {
            const next = joinSectionOfIn(state, sourceKey, key);
            if (next !== state) setBase((current) => ({ ...current, sections: next.sections }));
        },
        updateSection: (key: string, patch: { title?: string; description?: string }) =>
            apply(updateSectionIn(state, key, patch)),
        deleteSection: (key: string) => apply(deleteSectionFrom(state, key)),
        dropUnit: (key: string, targetKey: string, place: 'before' | 'after') =>
            apply(dropUnitNear(state, key, targetKey, place)),
        /**
         * Where a new unit for this section goes in the form, with its key
         * already a member: the caller inserts an item with that outline_key.
         */
        placeNewUnit: (sectionKey: string | null) => {
            const key = newOutlineKey();
            const placed = addUnitTo(state, key, sectionKey);
            setBase((current) => ({ ...current, sections: placed.state.sections }));
            return { key, insertAt: placed.insertAt };
        },
    };
}

export type PlanOutline = ReturnType<typeof usePlanOutline>;
