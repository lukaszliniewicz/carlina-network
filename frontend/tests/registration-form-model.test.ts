import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { groupChoices } from '../src/features/directory/fields/choiceGroups.ts';
import {
    copyLinksAreValid,
    copyParts,
    linkTarget,
} from '../src/features/directory/fields/copyLinks.ts';
import {
    registrationFieldState,
    resolveExclusiveSelection,
    visibleRegistrationAnswers,
} from '../src/features/directory/fields/registrationFieldState.ts';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';
import type {
    CompiledField,
    CompiledRegistrationSchema,
} from '../src/features/directory/fields/schema.ts';
import {
    LINK_ERROR,
    assignChoiceGroup,
    copyProblem,
    setChoiceDescription,
    staleChoiceValues,
    tidyPresentation,
    REQUIRED_FIELD_REFUSAL,
    refusalItem,
    withoutStaleChoices,
} from '../src/features/directory/management/builder/registrationBuilderModel.ts';

installWpI18nStub();

const vectors = JSON.parse(
    readFileSync(
        new URL('../../tests/fixtures/registration-copy-links.json', import.meta.url),
        'utf8',
    ),
) as { valid: string[]; invalid: string[] };

test('link grammar matches the server fixture', () => {
    for (const text of vectors.valid) assert.equal(copyLinksAreValid(text), true, text);
    for (const text of vectors.invalid) assert.equal(copyLinksAreValid(text), false, text);
});

test('copy problems mirror the server: markup, length in characters, links', () => {
    assert.equal(copyProblem('Plain words', 120), '');
    assert.match(copyProblem('Use <your name> here', 500), /angle brackets/);
    assert.match(copyProblem('Note <!-- hidden -->', 500), /angle brackets/);
    assert.equal(copyProblem('1 < 2 and 3 > 2', 500), '');
    assert.equal(copyProblem('\u{1F30D}'.repeat(120), 120), '', 'emoji count once, as code points');
    assert.match(copyProblem('x'.repeat(121), 120), /120 characters/);
    assert.equal(copyProblem('Read [this](relative)', 500), LINK_ERROR);
    assert.match(copyProblem('See [the guide](/guide/)', 120, 'refused'), /plain text/);
    assert.equal(copyProblem('See [the guide](/guide/)', 200, 'literal'), '');
});

test('only valid link tokens become links; site paths resolve against the site', () => {
    assert.equal(
        linkTarget('/our-vision/', 'https://example.org'),
        'https://example.org/our-vision/',
    );
    assert.equal(linkTarget('//evil.example/x', 'https://example.org'), null);
    assert.deepEqual(copyParts('Read [our vision](/vision/).'), [
        { text: 'Read ' },
        { text: 'our vision', href: '/vision/' },
        { text: '.' },
    ]);
    assert.deepEqual(copyParts('[x](javascript:alert(1))'), [{ text: '[x](javascript:alert(1))' }]);
});

const choices = [
    { value: 'org', label: 'Member organisation' },
    { value: 'chapter', label: 'IARF chapter' },
    { value: 'individual', label: 'Individual member' },
    { value: 'values', label: "I share IARF's values" },
    { value: 'invited', label: "I've been invited" },
];
const order = choices.map((choice) => choice.value);

test('groups keep their order, list answers as the question does, and skip stale values', () => {
    const blocks = groupChoices(
        choices,
        [
            {
                title: "I'm not an IARF member",
                description: '',
                values: ['invited', 'values', 'gone'],
            },
            { title: 'Empty', description: '', values: ['gone'] },
            { title: "I'm an IARF member", description: 'Members', values: ['org', 'chapter'] },
        ],
        [{ value: 'values', description: 'Free and liberal religion.' }],
    );
    assert.deepEqual(
        blocks.map((block) => [block.title, block.choices.map((choice) => choice.value)]),
        [
            ["I'm not an IARF member", ['values', 'invited']],
            ["I'm an IARF member", ['org', 'chapter']],
            ['', ['individual']],
        ],
    );
    assert.equal(blocks[0].choices[0].description, 'Free and liberal religion.');
    assert.equal(blocks[0].choices[0].index, 3);
});

test('builder presentation helpers', () => {
    let presentation = tidyPresentation({
        width: 'full',
        choice_groups: [
            { title: 'Members', description: '', values: [] },
            { title: 'Others', description: '', values: [] },
        ],
    });
    presentation = assignChoiceGroup(presentation, 'chapter', 0, order);
    presentation = assignChoiceGroup(presentation, 'org', 0, order);
    presentation = assignChoiceGroup(presentation, 'invited', 1, order);
    presentation = assignChoiceGroup(presentation, 'org', 1, order);
    assert.deepEqual(
        presentation.choice_groups?.map((group) => group.values),
        [['chapter'], ['org', 'invited']],
    );
    presentation = assignChoiceGroup(presentation, 'org', null, order);
    assert.deepEqual(presentation.choice_groups?.[1].values, ['invited']);

    presentation = setChoiceDescription(presentation, 'invited', 'For example a speaker.', order);
    presentation = setChoiceDescription(presentation, 'org', 'Belongs to one.', order);
    assert.deepEqual(
        presentation.choice_descriptions?.map((entry) => entry.value),
        ['org', 'invited'],
    );
    presentation = setChoiceDescription(presentation, 'org', '', order);
    assert.deepEqual(presentation.choice_descriptions, [
        { value: 'invited', description: 'For example a speaker.' },
    ]);
    assert.deepEqual(
        tidyPresentation({ width: 'half', choice_groups: [], choice_descriptions: [] }),
        {
            width: 'half',
        },
    );

    const stale = {
        width: 'full' as const,
        choice_groups: [
            { title: 'Old', description: '', values: ['gone'] },
            { title: 'New', description: '', values: [] },
        ],
        choice_descriptions: [{ value: 'gone', description: 'x' }],
    };
    assert.deepEqual(staleChoiceValues(stale, order), ['gone']);
    assert.deepEqual(withoutStaleChoices(stale, order), {
        width: 'full',
        choice_groups: [{ title: 'New', description: '', values: [] }],
    });
});

const membership: CompiledField = {
    id: 'membership',
    kind: 'control',
    key: 'iarf.membership',
    value_kind: 'multi_choice',
    label: 'Your connection to IARF',
    help: '',
    required: true,
    native_required: false,
    when: null,
    required_when: null,
    widget: 'multi_choice',
    choices,
    constraints: {},
    selection: {
        min: 1,
        max: null,
        exclusive_groups: [
            ['org', 'individual', 'values', 'invited'],
            ['chapter', 'individual', 'values', 'invited'],
        ],
        exclude_when: [],
    },
    presentation: { width: 'full' },
};
const schema: CompiledRegistrationSchema = {
    schema_version: 2,
    form_key: 'main',
    title: 'Join',
    description: '',
    revision: 'r',
    catalogue_revision: 'c',
    sections: [{ id: 'membership', title: 'You', description: '', items: [membership] }],
};

test('selection errors say what to change', () => {
    const errors = (value: string[]) =>
        registrationFieldState(schema, { membership: value }).selectionErrors.membership;
    assert.equal(errors([]), 'Choose at least one option.');
    assert.equal(errors(['org', 'chapter']), undefined);
    assert.equal(
        errors(['org', 'values']),
        "Member organisation and I share IARF's values can't be chosen together.",
    );
});

test('a new choice unticks conflicting ones and reports both sides', () => {
    const result = resolveExclusiveSelection(
        membership.selection,
        ['org', 'chapter'],
        ['org', 'chapter', 'values'],
    );
    assert.deepEqual(result.value, ['values']);
    assert.deepEqual(result.removed, ['org', 'chapter']);
    assert.deepEqual(result.added, ['values']);
    assert.equal(result.cleared, true);
});

test('two clashing answers added in one change keep the later one', () => {
    const result = resolveExclusiveSelection(membership.selection, [], ['org', 'values']);
    assert.deepEqual(result.value, ['values']);
    assert.deepEqual(result.removed, ['org']);
    assert.deepEqual(result.added, ['values']);
});

const nickname = {
    id: 'nickname',
    kind: 'profile',
    key: 'profile.nickname',
    value_kind: 'text',
    label: 'Nickname',
    help: '',
    required: false,
    native_required: false,
    when: null,
    required_when: null,
    widget: 'textbox',
    choices: [],
    constraints: {},
} as CompiledField;
const reveal = {
    ...nickname,
    id: 'reveal',
    key: 'profile.reveal',
    label: 'Reveal',
    when: { item_id: 'nickname', op: 'eq', value: 'Maria' },
} as CompiledField;

test('a condition compares a typed answer as the member typed it, ignoring spaces around it', () => {
    const withNickname = {
        ...schema,
        sections: [{ id: 'you', title: 'You', description: '', items: [nickname, reveal] }],
    } as CompiledRegistrationSchema;
    for (const answer of ['Maria', 'Maria ', ' Maria\t'])
        assert.equal(
            registrationFieldState(withNickname, { nickname: answer }).visible.has('reveal'),
            true,
            `${JSON.stringify(answer)} meets the condition`,
        );
    assert.equal(
        registrationFieldState(withNickname, { nickname: 'Marianne' }).visible.has('reveal'),
        false,
    );
    assert.deepEqual(visibleRegistrationAnswers(withNickname, { nickname: ' Maria ' }), {
        nickname: 'Maria',
    });
});

test('a refused required field is named by its label and says what to do', () => {
    const item = refusalItem(
        'buddypress.1',
        'This required field is not available for registration.',
        { 'buddypress.1': REQUIRED_FIELD_REFUSAL },
        { 'buddypress.1': { label: 'Name' } },
        undefined,
    );
    assert.equal(item.label, 'Name');
    assert.equal(item.linksToField, true);
    assert.match(item.text, /Allow registration in its field settings/);
});

test('the current field label wins, and a refusal without a code keeps the server text', () => {
    const renamed = refusalItem(
        'name',
        'This required field is not available for registration.',
        { name: REQUIRED_FIELD_REFUSAL },
        { name: { label: 'Old name' } },
        'Full name',
    );
    assert.equal(renamed.label, 'Full name');
    assert.deepEqual(
        refusalItem('form', 'Registration form is invalid.', undefined, undefined, undefined),
        {
            label: 'Form',
            text: 'Registration form is invalid.',
            linksToField: false,
        },
    );
});
