import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    addSection,
    addUnit,
    deleteSection,
    fromServer,
    moveSection,
    moveUnit,
    moveUnitToSection,
    movesToReach,
    normalise,
    rows,
    sameStructure,
    structurePayload,
    updateSection,
    type OutlineSection,
    type OutlineState,
} from '../src/features/lms/pages/CourseWizard/plan/outlineModel.ts';

const section = (
    n: number,
    unitKeys: string[] = [],
    title = `Module ${n}`,
    description = '',
): OutlineSection => ({ key: `s:${n}`, id: n, title, description, unitKeys });

const newSection = (
    key: string,
    unitKeys: string[] = [],
    title = 'New section',
): OutlineSection => ({
    key,
    id: null,
    title,
    description: '',
    unitKeys,
});

const unitKeysOf = (state: OutlineState, key: string): string[] =>
    state.sections.find((candidate) => candidate.key === key)?.unitKeys ?? [];

const sectionOfUnit = (state: OutlineState, unitKey: string): string | null => {
    const row = rows(state).find(
        (candidate) => candidate.kind === 'unit' && candidate.unitKey === unitKey,
    );
    return row && row.kind === 'unit' ? row.sectionKey : null;
};

const snapshotOf = (state: OutlineState): string => JSON.stringify(state);

const units = (...ids: number[]) => ids.map((id) => ({ key: `u${id}`, id }));

test('fromServer maps filled then empty sections, drops unknown ids and defaults a missing description', () => {
    const state = fromServer(
        {
            sections: [
                { id: 1, title: 'One', description: 'First', unit_ids: [13, 11, 999], split: true },
                { id: 2, title: 'Two', unit_ids: [12] },
            ],
            empty_sections: [{ id: 3, title: 'Three', description: 'Later' }],
        },
        units(10, 11, 12, 13, 14, 15),
    );
    assert.deepEqual(state.order, ['u10', 'u11', 'u12', 'u13', 'u14', 'u15']);
    assert.deepEqual(
        state.sections.map((candidate) => candidate.key),
        ['s:1', 's:2', 's:3'],
    );
    assert.deepEqual(unitKeysOf(state, 's:1'), ['u11', 'u13']);
    assert.equal(state.sections[0].description, 'First');
    assert.equal(state.sections[1].description, '');
    assert.deepEqual(state.sections[2], {
        key: 's:3',
        id: 3,
        title: 'Three',
        description: 'Later',
        unitKeys: [],
    });
});

test('fromServer without sections gives no sections', () => {
    assert.deepEqual(fromServer({}, units(11)).sections, []);
    assert.deepEqual(fromServer(undefined, units(11)), { order: ['u11'], sections: [] });
    assert.deepEqual(fromServer(null, units(11)).order, ['u11']);
});

test('a split section from the server keeps its split in the rows', () => {
    const state = fromServer(
        {
            sections: [
                { id: 1, title: 'One', description: '', unit_ids: [11, 13], split: true },
                { id: 2, title: 'Two', description: '', unit_ids: [12], split: false },
            ],
        },
        units(11, 12, 13),
    );
    assert.deepEqual(rows(state), [
        { kind: 'section', sectionKey: 's:1', continued: false, unitCount: 2 },
        { kind: 'unit', unitKey: 'u11', position: 0, sectionKey: 's:1' },
        { kind: 'section', sectionKey: 's:2', continued: false, unitCount: 1 },
        { kind: 'unit', unitKey: 'u12', position: 1, sectionKey: 's:2' },
        { kind: 'section', sectionKey: 's:1', continued: true, unitCount: 2 },
        { kind: 'unit', unitKey: 'u13', position: 2, sectionKey: 's:1' },
    ]);
});

test('rows give the leading units no heading and list empty sections last in state order', () => {
    const state: OutlineState = {
        order: ['lead', 'a', 'b', 'c'],
        sections: [section(1, ['a', 'b']), section(3, []), section(2, ['c']), section(4, [])],
    };
    assert.deepEqual(rows(state), [
        { kind: 'unit', unitKey: 'lead', position: 0, sectionKey: null },
        { kind: 'section', sectionKey: 's:1', continued: false, unitCount: 2 },
        { kind: 'unit', unitKey: 'a', position: 1, sectionKey: 's:1' },
        { kind: 'unit', unitKey: 'b', position: 2, sectionKey: 's:1' },
        { kind: 'section', sectionKey: 's:2', continued: false, unitCount: 1 },
        { kind: 'unit', unitKey: 'c', position: 3, sectionKey: 's:2' },
        { kind: 'section', sectionKey: 's:3', continued: false, unitCount: 0 },
        { kind: 'section', sectionKey: 's:4', continued: false, unitCount: 0 },
    ]);
});

test('normalise carries units forward to the section above, leading units stay outside', () => {
    const state: OutlineState = {
        order: ['lead', 'a', 'x', 'y', 'b', 'z'],
        sections: [section(1, ['a']), section(2, ['b'])],
    };
    const before = snapshotOf(state);
    const next = normalise(state);
    assert.deepEqual(unitKeysOf(next, 's:1'), ['a', 'x', 'y']);
    assert.deepEqual(unitKeysOf(next, 's:2'), ['b', 'z']);
    assert.equal(sectionOfUnit(next, 'lead'), null);
    assert.equal(snapshotOf(state), before);
});

test('moveUnit within a run swaps with the neighbour', () => {
    const state: OutlineState = { order: ['a', 'b', 'c'], sections: [section(1, ['a', 'b', 'c'])] };
    const up = moveUnit(state, 'b', -1);
    assert.deepEqual(up.order, ['b', 'a', 'c']);
    assert.deepEqual(unitKeysOf(up, 's:1'), ['b', 'a', 'c']);
    assert.deepEqual(moveUnit(up, 'a', 1).order, ['b', 'c', 'a']);
    assert.notStrictEqual(up, state);
});

test('moveUnit as the first of a run joins the run above without moving', () => {
    const state: OutlineState = {
        order: ['a', 'b', 'c', 'd'],
        sections: [section(1, ['a', 'b']), section(2, ['c', 'd'])],
    };
    const next = moveUnit(state, 'c', -1);
    assert.deepEqual(next.order, ['a', 'b', 'c', 'd']);
    assert.deepEqual(unitKeysOf(next, 's:1'), ['a', 'b', 'c']);
    assert.deepEqual(unitKeysOf(next, 's:2'), ['d']);
});

test('the first unit moving up with nothing above leaves its section', () => {
    const state: OutlineState = { order: ['a', 'b'], sections: [section(1, ['a', 'b'])] };
    const next = moveUnit(state, 'a', -1);
    assert.deepEqual(next.order, ['a', 'b']);
    assert.deepEqual(unitKeysOf(next, 's:1'), ['b']);
    assert.deepEqual(rows(next).slice(0, 2), [
        { kind: 'unit', unitKey: 'a', position: 0, sectionKey: null },
        { kind: 'section', sectionKey: 's:1', continued: false, unitCount: 1 },
    ]);
});

test('moveUnit up at the top and down past the last unit with no empty section are unchanged', () => {
    const outside: OutlineState = {
        order: ['lead', 'a'],
        sections: [section(1, ['a'])],
    };
    assert.strictEqual(moveUnit(outside, 'lead', -1), outside);
    const state: OutlineState = { order: ['a', 'b'], sections: [section(1, ['a', 'b'])] };
    assert.strictEqual(moveUnit(state, 'b', 1), state);
    assert.strictEqual(moveUnit(state, 'missing', -1), state);
});

test('moveUnit as the last of a run joins the run below without moving', () => {
    const state: OutlineState = {
        order: ['a', 'b', 'c'],
        sections: [section(1, ['a', 'b']), section(2, ['c'])],
    };
    const next = moveUnit(state, 'b', 1);
    assert.deepEqual(next.order, ['a', 'b', 'c']);
    assert.deepEqual(unitKeysOf(next, 's:1'), ['a']);
    assert.deepEqual(unitKeysOf(next, 's:2'), ['b', 'c']);
});

test('moveUnit past the last unit joins the first section without units', () => {
    const state: OutlineState = {
        order: ['a', 'b'],
        sections: [section(1, ['a', 'b']), section(2, []), section(3, [])],
    };
    const next = moveUnit(state, 'b', 1);
    assert.deepEqual(next.order, ['a', 'b']);
    assert.deepEqual(unitKeysOf(next, 's:1'), ['a']);
    assert.deepEqual(unitKeysOf(next, 's:2'), ['b']);
    assert.deepEqual(rows(next), [
        { kind: 'section', sectionKey: 's:1', continued: false, unitCount: 1 },
        { kind: 'unit', unitKey: 'a', position: 0, sectionKey: 's:1' },
        { kind: 'section', sectionKey: 's:2', continued: false, unitCount: 1 },
        { kind: 'unit', unitKey: 'b', position: 1, sectionKey: 's:2' },
        { kind: 'section', sectionKey: 's:3', continued: false, unitCount: 0 },
    ]);
});

test('moving into and out of an empty section by moveUnitToSection', () => {
    const state: OutlineState = {
        order: ['a', 'b', 'c'],
        sections: [section(1, ['a', 'b']), section(2, ['c']), section(3, [])],
    };
    const intoEmpty = moveUnitToSection(state, 'a', 's:3');
    assert.deepEqual(intoEmpty.order, ['b', 'c', 'a']);
    assert.deepEqual(unitKeysOf(intoEmpty, 's:3'), ['a']);

    const outside = moveUnitToSection(intoEmpty, 'a', null);
    assert.deepEqual(outside.order, ['a', 'b', 'c']);
    assert.equal(sectionOfUnit(outside, 'a'), null);

    const back = moveUnitToSection(outside, 'a', 's:1');
    assert.deepEqual(back.order, ['b', 'a', 'c']);
    assert.deepEqual(unitKeysOf(back, 's:1'), ['b', 'a']);

    const intoFilled = moveUnitToSection(state, 'c', 's:1');
    assert.deepEqual(intoFilled.order, ['a', 'b', 'c']);
    assert.deepEqual(unitKeysOf(intoFilled, 's:1'), ['a', 'b', 'c']);
    assert.deepEqual(unitKeysOf(intoFilled, 's:2'), []);
});

test('moveUnitToSection of an unknown unit or section is unchanged', () => {
    const state: OutlineState = { order: ['a'], sections: [section(1, ['a'])] };
    assert.strictEqual(moveUnitToSection(state, 'missing', 's:1'), state);
    assert.strictEqual(moveUnitToSection(state, 'a', 's:9'), state);
});

test('moveSection moves a contiguous section as a block past the neighbouring run', () => {
    const state: OutlineState = {
        order: ['a', 'b', 'c', 'd'],
        sections: [section(1, ['a']), section(2, ['b', 'c']), section(3, ['d'])],
    };
    const up = moveSection(state, 's:2', -1);
    assert.deepEqual(up.order, ['b', 'c', 'a', 'd']);
    assert.deepEqual(unitKeysOf(up, 's:2'), ['b', 'c']);
    const down = moveSection(state, 's:2', 1);
    assert.deepEqual(down.order, ['a', 'd', 'b', 'c']);
    assert.deepEqual(unitKeysOf(down, 's:2'), ['b', 'c']);
});

test('moveSection leaves a split, empty, or edge section unchanged', () => {
    const split: OutlineState = {
        order: ['a', 'b', 'c'],
        sections: [section(1, ['a', 'c']), section(2, ['b'])],
    };
    assert.strictEqual(moveSection(split, 's:1', -1), split);
    assert.strictEqual(moveSection(split, 's:1', 1), split);

    const state: OutlineState = {
        order: ['a', 'b'],
        sections: [section(1, ['a']), section(2, ['b']), section(3, [])],
    };
    assert.strictEqual(moveSection(state, 's:3', -1), state);
    assert.strictEqual(moveSection(state, 's:1', -1), state);
    assert.strictEqual(moveSection(state, 's:2', 1), state);
});

test('addSection appends an empty section with a free new key, updateSection edits in place', () => {
    const state: OutlineState = { order: ['a'], sections: [section(1, ['a'])] };
    const one = addSection(state, 'Extra');
    assert.deepEqual(one.sections[1], newSection('new:1', [], 'Extra'));
    const two = addSection(one, 'More');
    assert.equal(two.sections[2].key, 'new:2');
    const recycled = addSection(deleteSection(two, 'new:1'), 'Again');
    assert.ok(recycled.sections.some((candidate) => candidate.key === 'new:1'));

    const renamed = updateSection(two, 'new:1', { title: 'Renamed', description: 'Words' });
    assert.equal(renamed.sections[1].title, 'Renamed');
    assert.equal(renamed.sections[1].description, 'Words');
    const retitled = updateSection(renamed, 'new:1', { title: 'Only title' });
    assert.equal(retitled.sections[1].description, 'Words');
    assert.strictEqual(updateSection(two, 's:9', { title: 'Nope' }), two);
});

test('deleteSection carries its units forward to the section above', () => {
    const state: OutlineState = {
        order: ['a', 'b', 'c', 'd'],
        sections: [section(1, ['a']), section(2, ['b', 'c']), section(3, ['d'])],
    };
    const next = deleteSection(state, 's:2');
    assert.deepEqual(
        next.sections.map((candidate) => candidate.key),
        ['s:1', 's:3'],
    );
    assert.deepEqual(unitKeysOf(next, 's:1'), ['a', 'b', 'c']);
    assert.deepEqual(next.order, ['a', 'b', 'c', 'd']);

    const firstGone = deleteSection(state, 's:1');
    assert.equal(sectionOfUnit(firstGone, 'a'), null);
    assert.deepEqual(unitKeysOf(firstGone, 's:2'), ['b', 'c']);
    assert.strictEqual(deleteSection(state, 's:9'), state);
});

test('addUnit inserts after the section last unit and reports the index', () => {
    const state: OutlineState = {
        order: ['a', 'b', 'c', 'd'],
        sections: [section(1, ['a', 'b']), section(2, ['c']), section(3, ['d']), section(4, [])],
    };
    const inSection = addUnit(state, 'new', 's:2');
    assert.equal(inSection.insertAt, 3);
    assert.deepEqual(inSection.state.order, ['a', 'b', 'c', 'new', 'd']);
    assert.deepEqual(unitKeysOf(inSection.state, 's:2'), ['c', 'new']);

    const inEmpty = addUnit(state, 'new', 's:4');
    assert.equal(inEmpty.insertAt, 4);
    assert.deepEqual(unitKeysOf(inEmpty.state, 's:4'), ['new']);

    const atEnd = addUnit(state, 'new', null);
    assert.equal(atEnd.insertAt, 4);
    assert.deepEqual(atEnd.state.order, ['a', 'b', 'c', 'd', 'new']);
});

test('addUnit at the end carries forward into the last section, and stays outside with no sections', () => {
    const state: OutlineState = { order: ['a'], sections: [section(1, ['a'])] };
    const carried = addUnit(state, 'new', null);
    assert.deepEqual(unitKeysOf(carried.state, 's:1'), ['a', 'new']);

    const flat: OutlineState = { order: ['a'], sections: [] };
    const added = addUnit(flat, 'new', null);
    assert.equal(added.insertAt, 1);
    assert.deepEqual(added.state.order, ['a', 'new']);
    assert.equal(sectionOfUnit(added.state, 'new'), null);

    assert.strictEqual(addUnit(state, 'a', 's:1').state, state);
    assert.equal(addUnit(state, 'a', 's:1').insertAt, 0);
});

test('movesToReach turns one order into another, move by move', () => {
    const apply = (from: string[], moves: { from: number; to: number }[]): string[] => {
        const working = [...from];
        for (const move of moves) {
            const [moved] = working.splice(move.from, 1);
            working.splice(move.to, 0, moved);
        }
        return working;
    };
    assert.deepEqual(movesToReach(['a', 'b'], ['a', 'b']), []);
    assert.deepEqual(apply(['a', 'b', 'c'], movesToReach(['a', 'b', 'c'], ['c', 'b', 'a'])), [
        'c',
        'b',
        'a',
    ]);

    let seed = 42;
    const next = (): number => {
        seed = (seed * 1103515245 + 12345) % 2147483648;
        return seed / 2147483648;
    };
    for (let size = 0; size <= 9; size += 1) {
        for (let round = 0; round < 25; round += 1) {
            const from = Array.from({ length: size }, (_, index) => `u${index}`);
            const to = [...from];
            for (let index = to.length - 1; index > 0; index -= 1) {
                const other = Math.floor(next() * (index + 1));
                [to[index], to[other]] = [to[other], to[index]];
            }
            assert.deepEqual(apply(from, movesToReach(from, to)), to);
        }
    }
});

test('structurePayload maps ids, omits the id of a new section, and throws on a sectioned unit without one', () => {
    const state: OutlineState = {
        order: ['lead', 'a', 'new'],
        sections: [
            section(1, ['a'], 'Module 1', 'Foundations'),
            newSection('new:1', ['new'], 'Module 2'),
        ],
    };
    const ids = new Map([
        ['a', 11],
        ['new', 99],
        ['lead', null],
    ]);
    const idOf = (key: string): number | null => ids.get(key) ?? null;
    assert.deepEqual(structurePayload(state, idOf), [
        { id: 1, title: 'Module 1', description: 'Foundations', unit_ids: [11] },
        { title: 'Module 2', description: '', unit_ids: [99] },
    ]);

    const missing: OutlineState = {
        order: ['a'],
        sections: [section(1, ['a'])],
    };
    assert.throws(() => structurePayload(missing, () => null), /no server id/);
});

test('sameStructure compares sections and membership, not unit order', () => {
    const state: OutlineState = {
        order: ['a', 'b', 'c'],
        sections: [section(1, ['a', 'b']), section(2, ['c'])],
    };
    assert.equal(sameStructure(state, structuredClone(state)), true);
    assert.equal(sameStructure(state, { ...state, order: ['b', 'a', 'c'] }), true);
    assert.equal(sameStructure(state, updateSection(state, 's:1', { title: 'Other' })), false);
    assert.equal(
        sameStructure(state, updateSection(state, 's:1', { description: 'Words' })),
        false,
    );
    assert.equal(sameStructure(state, moveUnitToSection(state, 'b', 's:2')), false);
    assert.equal(sameStructure(state, addSection(state, 'Extra')), false);
    assert.equal(sameStructure(state, deleteSection(state, 's:2')), false);
});

test('no operation mutates the state it was given', () => {
    const state: OutlineState = {
        order: ['lead', 'a', 'b', 'c', 'd'],
        sections: [section(1, ['a', 'b']), section(2, ['c']), section(3, []), section(4, ['d'])],
    };
    const before = snapshotOf(state);
    normalise(state);
    rows(state);
    moveUnit(state, 'b', -1);
    moveUnit(state, 'c', -1);
    moveUnit(state, 'b', 1);
    moveUnitToSection(state, 'a', 's:3');
    moveUnitToSection(state, 'a', null);
    moveSection(state, 's:2', -1);
    moveSection(state, 's:2', 1);
    addSection(state, 'Extra');
    updateSection(state, 's:1', { title: 'Renamed' });
    deleteSection(state, 's:2');
    addUnit(state, 'new', 's:1');
    movesToReach(state.order, [...state.order].reverse());
    structurePayload(state, () => 1);
    sameStructure(state, state);
    assert.equal(snapshotOf(state), before);
});
