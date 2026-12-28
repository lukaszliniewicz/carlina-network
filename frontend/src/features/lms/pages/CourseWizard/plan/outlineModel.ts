/**
 * The plan outline model (P8b): sections over the top-level unit order, as pure
 * functions over plain state. The order is the form's item order; a section's
 * `unitKeys` are the units under its heading, kept in `order` order.
 *
 * Membership follows the server's rule (`IARF_LMS_Section_Service::resolve()`):
 * a unit in no section after a sectioned unit takes that unit's section, and
 * units before the first heading belong to none. `normalise` materialises that
 * carry-forward and ends every mutating operation below.
 *
 * A unit belongs to the heading above it (the position rule), so moving a unit
 * across a heading changes its section without moving it in the order, and
 * moving a section moves its whole run past the neighbouring run.
 */

export interface OutlineSection {
    key: string;
    id: number | null;
    title: string;
    description: string;
    unitKeys: string[];
}

export interface OutlineState {
    /** Unit keys, top-level, in outline order. */
    order: string[];
    sections: OutlineSection[];
}

export type OutlineRow =
    | { kind: 'section'; sectionKey: string; continued: boolean; unitCount: number }
    | { kind: 'unit'; unitKey: string; position: number; sectionKey: string | null };

/** One section as a working read lists it; `description` is absent only on older payloads. */
export interface OutlineServerSection {
    id: number;
    title: string;
    description?: string;
    unit_ids?: number[];
}

/** The part of a course or structure read that `fromServer` maps onto outline state. */
export interface OutlineServerStructure {
    sections?: OutlineServerSection[];
    empty_sections?: Array<{ id: number; title: string; description?: string }>;
}

const cloneState = (state: OutlineState): OutlineState => ({
    order: [...state.order],
    sections: state.sections.map((section) => ({ ...section, unitKeys: [...section.unitKeys] })),
});

/** Unit key to its section key, first claim winning (a unit is in at most one section). */
const membershipOf = (state: OutlineState): Map<string, string> => {
    const membership = new Map<string, string>();
    for (const section of state.sections) {
        for (const unitKey of section.unitKeys) {
            if (!membership.has(unitKey)) membership.set(unitKey, section.key);
        }
    }
    return membership;
};

/** Put a unit in a section (or in none) on a cloned draft; `normalise` resorts the keys. */
const setSectionOf = (draft: OutlineState, unitKey: string, sectionKey: string | null): void => {
    for (const section of draft.sections) {
        section.unitKeys = section.unitKeys.filter((key) => key !== unitKey);
    }
    if (sectionKey !== null) {
        const section = draft.sections.find((candidate) => candidate.key === sectionKey);
        if (section) section.unitKeys.push(unitKey);
    }
};

/**
 * The server's carry-forward: walking `order`, a unit in no section after a
 * sectioned unit joins that unit's section. Units before the first sectioned
 * unit stay outside every section.
 */
export function normalise(state: OutlineState): OutlineState {
    const own = membershipOf(state);
    const assigned = new Map<string, string>();
    let current: string | null = null;
    for (const unitKey of state.order) {
        const sectionKey = own.get(unitKey);
        if (sectionKey !== undefined) current = sectionKey;
        if (current !== null) assigned.set(unitKey, current);
    }
    return {
        order: [...state.order],
        sections: state.sections.map((section) => ({
            ...section,
            unitKeys: state.order.filter((unitKey) => assigned.get(unitKey) === section.key),
        })),
    };
}

/**
 * Outline state from a server structure read: filled sections in read order, then
 * the empty ones, unit ids mapped to the form's keys (ids with no unit dropped).
 * The server lists resolved membership, so no carry-forward is owed here.
 */
export function fromServer(
    structure: OutlineServerStructure | null | undefined,
    units: { key: string; id: number | null }[],
): OutlineState {
    const order = units.map((unit) => unit.key);
    const positionOf = new Map(order.map((key, index) => [key, index]));
    const keyById = new Map<number, string>();
    for (const unit of units) {
        if (unit.id !== null && !keyById.has(unit.id)) keyById.set(unit.id, unit.key);
    }
    const claimed = new Set<string>();
    const toSection = (
        entry: { id: number; title: string; description?: string },
        unitIds: number[] | undefined,
    ): OutlineSection => {
        const unitKeys: string[] = [];
        for (const id of unitIds ?? []) {
            const key = keyById.get(id);
            if (key !== undefined && !claimed.has(key)) {
                claimed.add(key);
                unitKeys.push(key);
            }
        }
        unitKeys.sort((a, b) => (positionOf.get(a) ?? 0) - (positionOf.get(b) ?? 0));
        return {
            key: `s:${entry.id}`,
            id: entry.id,
            title: entry.title,
            description: entry.description ?? '',
            unitKeys,
        };
    };
    return {
        order,
        sections: [
            ...(structure?.sections ?? []).map((entry) => toSection(entry, entry.unit_ids)),
            ...(structure?.empty_sections ?? []).map((entry) => toSection(entry, [])),
        ],
    };
}

/**
 * The rows to show: walking `order`, a heading whenever the unit's section
 * differs from the previous unit's (`continued` when the section already had a
 * heading, so a split section shows twice), then the unit row. Units in no
 * section have no heading. Sections with no units follow, in state order.
 */
export function rows(state: OutlineState): OutlineRow[] {
    const membership = membershipOf(state);
    const counts = new Map<string, number>();
    for (const unitKey of state.order) {
        const sectionKey = membership.get(unitKey);
        if (sectionKey !== undefined) counts.set(sectionKey, (counts.get(sectionKey) ?? 0) + 1);
    }
    const result: OutlineRow[] = [];
    const headed = new Set<string>();
    let previous: string | null = null;
    state.order.forEach((unitKey, position) => {
        const sectionKey = membership.get(unitKey) ?? null;
        if (sectionKey !== null && sectionKey !== previous) {
            result.push({
                kind: 'section',
                sectionKey,
                continued: headed.has(sectionKey),
                unitCount: counts.get(sectionKey) ?? 0,
            });
            headed.add(sectionKey);
        }
        result.push({ kind: 'unit', unitKey, position, sectionKey });
        previous = sectionKey;
    });
    for (const section of state.sections) {
        if ((counts.get(section.key) ?? 0) === 0) {
            result.push({
                kind: 'section',
                sectionKey: section.key,
                continued: false,
                unitCount: 0,
            });
        }
    }
    return result;
}

/**
 * Move a unit one step by the position rule: within its run it swaps with the
 * neighbour; as the first unit of a run moving up it joins the run above (or
 * leaves its section when nothing is above); as the last unit of a run moving
 * down it joins the run below, and past the last unit the first empty section.
 * Anything else is unchanged, and returns the same state.
 */
export function moveUnit(state: OutlineState, unitKey: string, direction: -1 | 1): OutlineState {
    const index = state.order.indexOf(unitKey);
    if (index < 0 || (direction !== -1 && direction !== 1)) return state;
    const membership = membershipOf(state);
    const sectionOf = (key: string): string | null => membership.get(key) ?? null;
    const current = sectionOf(unitKey);

    if (direction === -1) {
        if (index === 0) {
            if (current === null) return state;
            const draft = cloneState(state);
            setSectionOf(draft, unitKey, null);
            return normalise(draft);
        }
        const above = sectionOf(state.order[index - 1]);
        const draft = cloneState(state);
        if (above === current) {
            [draft.order[index - 1], draft.order[index]] = [
                draft.order[index],
                draft.order[index - 1],
            ];
        } else {
            setSectionOf(draft, unitKey, above);
        }
        return normalise(draft);
    }

    if (index === state.order.length - 1) {
        const counts = new Map<string, number>();
        for (const key of state.order) {
            const sectionKey = membership.get(key);
            if (sectionKey !== undefined) counts.set(sectionKey, (counts.get(sectionKey) ?? 0) + 1);
        }
        const empty = state.sections.find((section) => (counts.get(section.key) ?? 0) === 0);
        if (!empty) return state;
        const draft = cloneState(state);
        setSectionOf(draft, unitKey, empty.key);
        return normalise(draft);
    }
    const below = sectionOf(state.order[index + 1]);
    const draft = cloneState(state);
    if (below === current) {
        [draft.order[index], draft.order[index + 1]] = [draft.order[index + 1], draft.order[index]];
    } else {
        setSectionOf(draft, unitKey, below);
    }
    return normalise(draft);
}

/**
 * Move a unit into a section: out of its place and in after the target section's
 * last unit (a section with no units takes it at the end of the order); `null`
 * puts it outside every section, at the start.
 */
export function moveUnitToSection(
    state: OutlineState,
    unitKey: string,
    sectionKey: string | null,
): OutlineState {
    if (!state.order.includes(unitKey)) return state;
    if (sectionKey !== null && !state.sections.some((section) => section.key === sectionKey)) {
        return state;
    }
    const draft = cloneState(state);
    draft.order = draft.order.filter((key) => key !== unitKey);
    setSectionOf(draft, unitKey, null);
    if (sectionKey === null) {
        draft.order.unshift(unitKey);
        return normalise(draft);
    }
    const target = draft.sections.find((section) => section.key === sectionKey);
    if (!target) return state;
    target.unitKeys.push(unitKey);
    if (target.unitKeys.length === 1) {
        draft.order.push(unitKey);
        return normalise(draft);
    }
    const targetKeys = new Set(target.unitKeys);
    let insertAt = draft.order.length;
    draft.order.forEach((key, index) => {
        if (targetKeys.has(key) && key !== unitKey) insertAt = index + 1;
    });
    draft.order.splice(insertAt, 0, unitKey);
    return normalise(draft);
}

/**
 * Move a whole section, as a block, before the previous run or after the next
 * run. A split or empty section, and a section with no run to pass, is unchanged.
 */
export function moveSection(
    state: OutlineState,
    sectionKey: string,
    direction: -1 | 1,
): OutlineState {
    if (direction !== -1 && direction !== 1) return state;
    const membership = membershipOf(state);
    const sectionOf = (key: string): string | null => membership.get(key) ?? null;
    const positions = state.order
        .map((key, index) => (sectionOf(key) === sectionKey ? index : -1))
        .filter((index) => index >= 0);
    if (positions.length === 0) return state;
    const start = positions[0];
    const end = positions[positions.length - 1];
    if (end - start + 1 !== positions.length) return state;

    const draft = cloneState(state);
    const block = state.order.slice(start, end + 1);
    if (direction === -1) {
        if (start === 0) return state;
        const above = sectionOf(state.order[start - 1]);
        let runStart = start - 1;
        while (runStart > 0 && sectionOf(state.order[runStart - 1]) === above) runStart -= 1;
        draft.order = [
            ...state.order.slice(0, runStart),
            ...block,
            ...state.order.slice(runStart, start),
            ...state.order.slice(end + 1),
        ];
        return normalise(draft);
    }
    if (end === state.order.length - 1) return state;
    const below = sectionOf(state.order[end + 1]);
    let runEnd = end + 1;
    while (runEnd + 1 < state.order.length && sectionOf(state.order[runEnd + 1]) === below) {
        runEnd += 1;
    }
    draft.order = [
        ...state.order.slice(0, start),
        ...state.order.slice(end + 1, runEnd + 1),
        ...block,
        ...state.order.slice(runEnd + 1),
    ];
    return normalise(draft);
}

/** A new empty section at the end; its key is the first free `new:<n>`. */
export function addSection(state: OutlineState, title: string): OutlineState {
    let n = 1;
    while (state.sections.some((section) => section.key === `new:${n}`)) n += 1;
    const draft = cloneState(state);
    draft.sections.push({ key: `new:${n}`, id: null, title, description: '', unitKeys: [] });
    return normalise(draft);
}

export function updateSection(
    state: OutlineState,
    key: string,
    patch: { title?: string; description?: string },
): OutlineState {
    const existing = state.sections.find((section) => section.key === key);
    if (!existing || (patch.title === undefined && patch.description === undefined)) return state;
    const draft = cloneState(state);
    const section = draft.sections.find((candidate) => candidate.key === key);
    if (!section) return state;
    if (patch.title !== undefined) section.title = patch.title;
    if (patch.description !== undefined) section.description = patch.description;
    return normalise(draft);
}

/** Delete a section; its units then carry forward under `normalise`. */
export function deleteSection(state: OutlineState, key: string): OutlineState {
    if (!state.sections.some((section) => section.key === key)) return state;
    const draft = cloneState(state);
    draft.sections = draft.sections.filter((section) => section.key !== key);
    return normalise(draft);
}

/**
 * A new unit and where it goes in: after the section's last unit; a section with
 * no units, an unknown section, or `null` takes it at the end of the order.
 * `insertAt` is the index in the returned order.
 */
export function addUnit(
    state: OutlineState,
    newKey: string,
    sectionKey: string | null,
): { state: OutlineState; insertAt: number } {
    const existingIndex = state.order.indexOf(newKey);
    if (existingIndex >= 0) return { state, insertAt: existingIndex };
    const draft = cloneState(state);
    const section =
        sectionKey === null
            ? undefined
            : draft.sections.find((candidate) => candidate.key === sectionKey);
    let insertAt = draft.order.length;
    if (section) {
        if (section.unitKeys.length > 0) {
            const keys = new Set(section.unitKeys);
            let last = -1;
            draft.order.forEach((key, index) => {
                if (keys.has(key)) last = index;
            });
            insertAt = last >= 0 ? last + 1 : draft.order.length;
        }
        section.unitKeys.push(newKey);
    }
    draft.order.splice(insertAt, 0, newKey);
    return { state: normalise(draft), insertAt };
}

/**
 * Records `key` in the section that `sourceKey` is in now. The order is left alone: the caller has
 * already placed the unit, and a unit recorded in a section stays there when its neighbours change.
 */
export function joinSectionOf(state: OutlineState, sourceKey: string, key: string): OutlineState {
    const home = normalise(state).sections.find((section) => section.unitKeys.includes(sourceKey));
    if (!home) return state;
    const draft = cloneState(state);
    const section = draft.sections.find((candidate) => candidate.key === home.key);
    if (!section || section.unitKeys.includes(key)) return state;
    section.unitKeys.push(key);
    return draft;
}

/**
 * Single moves (remove at `from`, insert at `to`, as react-hook-form's `move`)
 * that turn `from` into `to`, applied in order. Both are the same keys.
 */
export function movesToReach(from: string[], to: string[]): { from: number; to: number }[] {
    const working = [...from];
    const moves: { from: number; to: number }[] = [];
    to.forEach((key, index) => {
        if (working[index] === key) return;
        const at = working.indexOf(key, index + 1);
        if (at < 0) return;
        moves.push({ from: at, to: index });
        const [moved] = working.splice(at, 1);
        working.splice(index, 0, moved);
    });
    return moves;
}

/**
 * The `PUT` body's sections: every section in state order, unit keys mapped to
 * server ids. A sectioned unit with no server id yet cannot be saved, so this
 * throws rather than dropping it.
 */
export function structurePayload(
    state: OutlineState,
    idOf: (key: string) => number | null,
): Array<{ id?: number; title: string; description: string; unit_ids: number[] }> {
    return state.sections.map((section) => {
        const unit_ids = section.unitKeys.map((unitKey) => {
            const id = idOf(unitKey);
            if (id === null) {
                throw new Error(
                    `Unit ${unitKey} is in section ${section.key} but has no server id`,
                );
            }
            return id;
        });
        return {
            ...(section.id !== null ? { id: section.id } : {}),
            title: section.title,
            description: section.description,
            unit_ids,
        };
    });
}

/**
 * The structure save's release dates (lessons plan P10): the whole list, in unit
 * order, only units with a date. A unit with no server id yet is left out; the
 * structure save runs after the plan save, so every unit has one by then.
 */
export function releasePayload(
    order: string[],
    idOf: (key: string) => number | null,
    releases: Record<string, string | null>,
): Array<{ syllabus_id: number; at: string }> {
    return order.flatMap((key) => {
        const syllabusId = idOf(key);
        const at = releases[key] ?? null;
        return syllabusId && at ? [{ syllabus_id: syllabusId, at }] : [];
    });
}

/**
 * Whether two states hold the same sections (keys, titles, descriptions) with
 * the same membership. Unit order is the syllabus save's business, not this.
 */
export function sameStructure(a: OutlineState, b: OutlineState): boolean {
    if (a.sections.length !== b.sections.length) return false;
    const byKey = new Map(b.sections.map((section) => [section.key, section]));
    return a.sections.every((section) => {
        const other = byKey.get(section.key);
        if (!other || other.title !== section.title || other.description !== section.description) {
            return false;
        }
        if (other.unitKeys.length !== section.unitKeys.length) return false;
        const membership = new Set(other.unitKeys);
        return section.unitKeys.every((unitKey) => membership.has(unitKey));
    });
}
