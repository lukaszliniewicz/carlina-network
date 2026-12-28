import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { installWpI18nStub } from './helpers/wp-i18n-stub.mjs';
import {
    describeAudienceChoice,
    labelLockText,
    whoCanSeeSentences,
    widensAudience,
} from '../src/features/groups/contacts/whoCanSee.ts';
import {
    changeAuthor,
    changeChannel,
    changeSentence,
    fieldLabel,
} from '../src/features/groups/contacts/changeLog.ts';
import {
    buildContactCreate,
    buildContactPatch,
    emptyContactForm,
    recordToForm,
} from '../src/features/groups/contacts/contactPatch.ts';
import {
    buildQuickAddInput,
    buildQuickAddSummary,
} from '../src/features/groups/contacts/quickAddInput.ts';
import {
    classifyFollowUp,
    formatLocalDateTime,
    formatMonth,
    isPast,
    todayIso,
} from '../src/features/groups/contacts/contactDates.ts';
import {
    defaultLevel,
    entryLevelChoices,
    includesSentence,
    isKeptLevel,
    levelChoices,
    levelDescription,
    levelSentences,
    plainLabels,
    rankedLabels,
} from '../src/features/groups/contacts/levels.ts';
import {
    acceptedCount,
    accessSummary,
    adminAgentText,
    adminGroupFacts,
    agentAccessName,
    editRankName,
    fullAccessLine,
    fullAccessState,
    rankName,
    roleText,
    statementCell,
} from '../src/features/groups/contacts/accessText.ts';
import {
    LEVEL_REFUSALS,
    readStatement,
    refusalMessage,
} from '../src/features/groups/contacts/contactRefusals.ts';
import {
    askAgainApplies,
    buildSettingsInput,
    shownPeriod,
    toSettingsValues,
} from '../src/features/groups/contacts/settingsInput.ts';
import { suggestedStatement } from '../src/features/groups/contacts/suggestedStatement.ts';
import {
    conditionText,
    officialStatusText,
    ownedFields,
    reconcileText,
} from '../src/features/groups/contacts/officialText.ts';
import type {
    ContactAccess,
    ContactAccessMember,
    ContactLabel,
    ContactOfficial,
    ContactOfficialView,
    ContactRecord,
    ContactSettings,
    ContactsSiteGroup,
    ContactWhoCanSee,
} from '../src/api/groupContacts.ts';

installWpI18nStub();

const people = {
    '7': { id: 7, name: 'Lena', member: true },
    '8': { id: 8, name: 'Amir', member: true },
    '9': { id: 9, name: 'Jo', member: false },
};

const who = (patch: Partial<ContactWhoCanSee> = {}): ContactWhoCanSee => ({
    group: { roles: ['members'], users: [] },
    labels: [],
    record: null,
    managers: { roles: [], users: [] },
    always: [],
    kept_from_external: false,
    include_inherited: false,
    ...patch,
});

test('who-can-see: open group, then the fixed sentence about admins and managers', () => {
    assert.deepEqual(whoCanSeeSentences(who(), people), [
        'Everyone in this group who can see contacts.',
        'Group admins and contacts managers always see everything, and so can site administrators.',
    ]);
});

test('who-can-see: labels, the record limit, external and inherited lines in order', () => {
    const sentences = whoCanSeeSentences(
        who({
            group: { roles: ['moderators'], users: [8] },
            labels: [
                { id: 3, label: 'Sensitive', roles: [], users: [8, 9] },
                { id: 4, label: 'Board', roles: [], users: [] },
            ],
            record: { roles: [], users: [7] },
            kept_from_external: true,
            include_inherited: true,
        }),
        people,
    );
    assert.deepEqual(sentences, [
        'In this group, contacts are open to the moderators and admins and Amir.',
        "Only people allowed for each of these labels: 'Sensitive' (Amir and Jo) and 'Board' (the managers).",
        'And only: Lena.',
        'Group admins and contacts managers always see everything, and so can site administrators.',
        'Kept from agents and connected apps.',
        'Members who belong through a parent group count as members here.',
    ]);
});

test('who-can-see: an open group is not mentioned once a label or level narrows it', () => {
    assert.deepEqual(
        whoCanSeeSentences(
            who({ labels: [{ id: 2, label: 'Confidential', roles: [], users: [] }] }),
            people,
            ['Sensitivity: Confidential.'],
        ),
        [
            'Sensitivity: Confidential.',
            "Only people allowed for the label 'Confidential': the managers.",
            'Group admins and contacts managers always see everything, and so can site administrators.',
        ],
    );
    assert.deepEqual(whoCanSeeSentences(who(), people, ['Sensitivity: General.']), [
        'Everyone in this group who can see contacts.',
        'Sensitivity: General.',
        'Group admins and contacts managers always see everything, and so can site administrators.',
    ]);
});

test('who-can-see: an unknown id reads as a former member', () => {
    const [line] = whoCanSeeSentences(
        who({ labels: [{ id: 1, label: 'X', roles: [], users: [99] }] }),
        people,
    );
    assert.equal(line, "Only people allowed for the label 'X': a former member.");
});

test('audience choice line names the viewer first and admins and managers last', () => {
    // The list follows the display locale, which may or may not use a serial comma.
    assert.match(
        describeAudienceChoice({ roles: [], users: [8, 7] }, people, 7),
        /^Only you, Amir,? and the group's admins and managers will see this\.$/,
    );
    assert.equal(
        describeAudienceChoice({ roles: [], users: [] }, people, 7),
        "Only the group's admins and managers will see this.",
    );
    assert.equal(
        describeAudienceChoice({ roles: ['members'], users: [] }, people, 7),
        'Everyone who can see contacts will see this.',
    );
    assert.equal(
        describeAudienceChoice({ roles: ['moderators'], users: [] }, people, 7, 'edit'),
        "Only the moderators and the group's admins and managers can edit this.",
    );
});

test('widening: lifting or adding people widens, narrowing does not', () => {
    assert.equal(widensAudience(null, { roles: [], users: [7] }), false);
    assert.equal(widensAudience({ roles: [], users: [7] }, null), true);
    assert.equal(widensAudience({ roles: [], users: [7] }, { roles: [], users: [7, 8] }), true);
    assert.equal(widensAudience({ roles: [], users: [7, 8] }, { roles: [], users: [7] }), false);
    assert.equal(
        widensAudience({ roles: [], users: [7] }, { roles: ['moderators'], users: [7] }),
        true,
    );
    assert.equal(
        widensAudience({ roles: ['members'], users: [] }, { roles: ['moderators'], users: [] }),
        false,
    );
});

test('a label lock names what the label restricts, sight before editing before agents', () => {
    const none = { roles: [], users: [] };
    assert.equal(labelLockText({ view: none, edit: none }), 'This label limits who can see');
    assert.equal(labelLockText({ view: null, edit: none }), 'This label limits who can edit');
    assert.equal(labelLockText({ view: null, edit: null }), 'Kept from agents and connected apps');
});

test('change sentences cover every action and fall back for unknown ones', () => {
    assert.equal(changeSentence({ object_type: 'contact', action: 'update' }), 'Edited a contact');
    assert.equal(changeSentence({ object_type: 'label', action: 'create' }), 'Added a label');
    assert.equal(
        changeSentence({ object_type: 'contact', action: 'loosen' }),
        'Changed who can see a contact',
    );
    assert.equal(
        changeSentence({ object_type: 'contact', action: 'address_refused' }),
        'Refused an address',
    );
    assert.equal(
        changeSentence({ object_type: 'entry', action: 'link_add' }),
        'Added a link to a history entry',
    );
    assert.equal(
        changeSentence({ object_type: 'settings', action: 'member_cleared' }),
        'Tidied up after a member left',
    );
    assert.equal(
        changeSentence({ object_type: 'contact', action: 'teleport' }),
        'Changed something',
    );
});

test('change author, channel and field names', () => {
    assert.equal(changeAuthor({ via: 'app', user_id: 8 }, people), 'Amir');
    assert.equal(changeAuthor({ via: 'app', user_id: 41 }, people), 'Someone who has left');
    assert.equal(changeAuthor({ via: 'system', user_id: 0 }, people), 'The system');
    assert.equal(changeChannel('agent'), 'By an agent');
    assert.equal(changeChannel('api'), 'Through a connected app');
    assert.equal(changeChannel('system'), 'Automatically');
    assert.equal(fieldLabel('next_step_due'), 'Follow-up date');
    assert.equal(fieldLabel('mystery_field'), 'mystery_field');
});

const record = (): ContactRecord => ({
    id: 5,
    group_id: 1,
    kind: 'person',
    display_name: 'Maria Rossi',
    sort_name: 'Rossi, Maria',
    stage: 'active',
    parent: null,
    location: 'Geneva',
    country: 'CH',
    website: '',
    emails: [{ email: 'maria@example.org', label: 'work', is_primary: true }],
    phones: [],
    web_profiles: [],
    languages: ['it', 'fr'],
    contact_guidance: '',
    notes: 'Met at the council.',
    sources: '',
    verified_month: '2026-11',
    known_by: [8],
    lead_user_id: 7,
    next_step: 'Send the report',
    next_step_due: '2026-12-01',
    labels: [3],
    affiliations: [
        {
            id: 11,
            person: { id: 5, display_name: 'Maria Rossi' },
            organisation: { id: 20, display_name: 'Geneva Riverstone Interfaith Circle' },
            role_title: 'Secretary',
            is_current: true,
            note: '',
        },
    ],
    restrictions: { view: null, edit: null },
    who_can_see: who(),
    can: { edit: true, restrict: true, loosen: false },
    revision: 4,
    created_by: 7,
    created_at: '2026-10-01 09:00:00',
    updated_by: 7,
    updated_at: '2026-11-20 09:00:00',
    deleted_by: null,
    deleted_at: null,
    restricted: false,
    level: null,
    links: [],
    people,
    official: null,
});

test('patch carries only changed fields, tidied', () => {
    const original = recordToForm(record());
    assert.deepEqual(buildContactPatch(original, structuredClone(original)), {});
    const draft = structuredClone(original);
    draft.notes = 'Met at the council.\nFollow up in spring. ';
    draft.next_step_due = '';
    draft.emails.push({ email: '  ', label: '', is_primary: false });
    assert.deepEqual(buildContactPatch(original, draft), {
        notes: 'Met at the council.\nFollow up in spring.',
        next_step_due: null,
    });
});

test('patch sends whole lists when one item changes and keeps one primary email', () => {
    const original = recordToForm(record());
    const draft = structuredClone(original);
    draft.emails = [
        { email: 'maria@example.org', label: 'work', is_primary: false },
        { email: 'm.rossi@example.net', label: '', is_primary: false },
    ];
    draft.affiliations[0].role_title = 'Chair';
    const patch = buildContactPatch(original, draft);
    assert.deepEqual(Object.keys(patch).sort(), ['affiliations', 'emails']);
    assert.deepEqual(
        patch.emails?.map((row) => row.is_primary),
        [true, false],
    );
    assert.deepEqual(patch.affiliations, [
        { id: 11, organisation_id: 20, role_title: 'Chair', is_current: true, note: '' },
    ]);
});

test('renaming without a sort name sends the new sort name too', () => {
    const base = record();
    base.sort_name = base.display_name;
    const original = recordToForm(base);
    const draft = { ...structuredClone(original), display_name: 'Maria R. Rossi' };
    assert.deepEqual(buildContactPatch(original, draft), {
        display_name: 'Maria R. Rossi',
        sort_name: 'Maria R. Rossi',
    });
});

test('create sends only filled-in fields', () => {
    const values = emptyContactForm('organisation');
    values.display_name = ' Geneva Riverstone Interfaith Circle ';
    values.parent = { id: 30, display_name: 'Alder Valley Interfaith Network' };
    values.languages = ['fr'];
    assert.deepEqual(buildContactCreate(values), {
        kind: 'organisation',
        display_name: 'Geneva Riverstone Interfaith Circle',
        parent_id: 30,
        languages: ['fr'],
    });
});

test('quick add keeps the member words, one per line, and never invents an organisation', () => {
    assert.equal(
        buildQuickAddSummary(' Geneva Forum ', ' Keen on the youth programme '),
        'Geneva Forum\nKeen on the youth programme',
    );
    assert.equal(buildQuickAddSummary('', 'Only a note'), 'Only a note');
    assert.deepEqual(
        buildQuickAddInput({
            name: 'Amina',
            organisation: { existing: { id: 20, display_name: 'Council' } },
            where: 'Geneva Forum',
            date: '2026-12-02',
            note: 'Keen',
            level: null,
        }),
        {
            kind: 'person',
            display_name: 'Amina',
            affiliations: [{ organisation_id: 20, is_current: true }],
            first_entry: {
                occurred_on: '2026-12-02',
                kind: 'event',
                summary: 'Geneva Forum\nKeen',
            },
        },
    );
    assert.deepEqual(
        buildQuickAddInput({
            name: 'Amina',
            organisation: { create: 'New Org' },
            where: '',
            date: '2026-12-02',
            note: '',
            level: null,
        }),
        { kind: 'person', display_name: 'Amina', new_organisation: { display_name: 'New Org' } },
    );
    assert.deepEqual(
        buildQuickAddInput({
            name: 'Amina',
            organisation: null,
            where: '',
            date: '2026-12-02',
            note: '',
            level: null,
        }),
        { kind: 'person', display_name: 'Amina' },
    );
});

test('follow-ups are due on their day and after it', () => {
    assert.equal(classifyFollowUp('2026-12-02', '2026-12-02'), 'due');
    assert.equal(classifyFollowUp('2026-11-30', '2026-12-02'), 'due');
    assert.equal(classifyFollowUp('2026-12-03', '2026-12-02'), 'upcoming');
    assert.equal(classifyFollowUp(null, '2026-12-02'), 'none');
    assert.equal(classifyFollowUp('soon', '2026-12-02'), 'none');
    assert.equal(todayIso(new Date(2026, 0, 5, 23, 30)), '2026-01-05');
    assert.equal(formatMonth('2026-11'), 'November 2026');
});

// Sensitivity levels, the access table, the agent setting and the statement (phase 1c).

const none = { roles: [], users: [] };
const label = (
    patch: Partial<ContactLabel> & Pick<ContactLabel, 'id' | 'label'>,
): ContactLabel => ({
    rank: 0,
    view: null,
    edit: null,
    kept_from_external: false,
    default_person: false,
    default_organisation: false,
    restricting: false,
    count: 0,
    revision: 1,
    ...patch,
});
const confidential = label({
    id: 22,
    label: 'Confidential',
    rank: 2,
    view: none,
    edit: none,
    kept_from_external: true,
    restricting: true,
});
const restricted = label({
    id: 21,
    label: 'Restricted',
    rank: 1,
    view: { roles: [], users: [8] },
    restricting: true,
});
const funders = label({ id: 4, label: 'Funders' });
const labels = [confidential, funders, restricted];

test('levels: ranked labels in rank order, ordinary labels apart', () => {
    assert.deepEqual(
        rankedLabels(labels).map((item) => item.label),
        ['Restricted', 'Confidential'],
    );
    assert.deepEqual(
        plainLabels(labels).map((item) => item.label),
        ['Funders'],
    );
});

test('levels: every level from the lowest kept one up is kept from agents', () => {
    const ranked = rankedLabels(labels);
    assert.equal(isKeptLevel(0, ranked), false);
    assert.equal(isKeptLevel(1, ranked), false);
    assert.equal(isKeptLevel(2, ranked), true);
    const lowKept = [
        { ...restricted, kept_from_external: true },
        { ...confidential, kept_from_external: false },
    ];
    assert.equal(isKeptLevel(2, lowKept), true, 'a kept level below makes a higher one kept');
});

test('levels: the default for a kind, and no choice below a floor', () => {
    const ranked = rankedLabels([{ ...restricted, default_person: true }, confidential]);
    assert.equal(defaultLevel(ranked, 'person')?.id, 21);
    assert.equal(defaultLevel(ranked, 'organisation'), null);
    assert.deepEqual(
        levelChoices(ranked, 1).map((choice) => [choice.id, choice.name, choice.disabled]),
        [
            [null, 'General', true],
            [21, 'Restricted', false],
            [22, 'Confidential', false],
        ],
    );
    assert.ok(levelChoices(ranked, 0).every((choice) => !choice.disabled));
});

test('levels: an entry offers the record level, then only the levels above it', () => {
    const ranked = rankedLabels(labels);
    const general = entryLevelChoices(ranked, null, null, false);
    assert.deepEqual(
        general.map((choice) => [choice.id, choice.name, choice.disabled]),
        [
            [null, 'Same as the record (General)', false],
            [21, 'Restricted', false],
            [22, 'Confidential', false],
        ],
    );
    const onRestricted = entryLevelChoices(
        ranked,
        { id: 21, name: 'Restricted', rank: 1 },
        null,
        false,
    );
    assert.deepEqual(
        onRestricted.map((choice) => choice.name),
        ['Same as the record (Restricted)', 'Confidential'],
    );
    // Without the right to loosen, an entry at Confidential stays there.
    const raised = entryLevelChoices(
        ranked,
        null,
        { id: 22, name: 'Confidential', rank: 2 },
        false,
    );
    assert.deepEqual(
        raised.map((choice) => choice.disabled),
        [true, true, false],
    );
    assert.ok(
        entryLevelChoices(ranked, null, { id: 22, name: 'Confidential', rank: 2 }, true).every(
            (choice) => !choice.disabled,
        ),
    );
    // The record was raised past the entry: the entry's own level stays on offer.
    assert.deepEqual(
        entryLevelChoices(
            ranked,
            { id: 22, name: 'Confidential', rank: 2 },
            { id: 21, name: 'Restricted', rank: 1 },
            true,
        ).map((choice) => choice.name),
        ['Same as the record (Confidential)', 'Restricted'],
    );
});

test('levels: the line under the control says who sees the level', () => {
    const ranked = rankedLabels(labels);
    assert.equal(
        levelDescription(null, ranked, people, 7),
        'Everyone who can see this group’s contacts.',
    );
    assert.equal(
        levelDescription(confidential, ranked, people, 7),
        "Only the group's admins and managers will see this. Kept from agents and connected apps.",
    );
    assert.equal(
        levelDescription(restricted, ranked, people, 7),
        "Only Amir and the group's admins and managers will see this.",
    );
});

test('levels: who-can-see states the level and that it includes the one below', () => {
    const ranked = rankedLabels(labels);
    assert.deepEqual(levelSentences(null, []), []);
    assert.deepEqual(levelSentences(null, ranked), ['Sensitivity: General.']);
    assert.deepEqual(levelSentences({ id: 21, name: 'Restricted', rank: 1 }, ranked), [
        'Sensitivity: Restricted.',
    ]);
    assert.deepEqual(levelSentences({ id: 22, name: 'Confidential', rank: 2 }, ranked), [
        'Sensitivity: Confidential.',
        includesSentence('Restricted', 'Confidential'),
    ]);
    assert.equal(
        includesSentence('Restricted', 'Confidential'),
        'Each level includes the one below: someone who cannot see Restricted records cannot see Confidential ones either.',
    );
});

test('patch: the level joins the ordinary labels on the way out', () => {
    const base = { ...record(), labels: [3, 21], level: { id: 21, name: 'Restricted', rank: 1 } };
    const original = recordToForm(base);
    assert.deepEqual(original.labels, [3]);
    assert.equal(original.level, 21);
    assert.deepEqual(buildContactPatch(original, structuredClone(original)), {});
    assert.deepEqual(buildContactPatch(original, { ...structuredClone(original), level: 22 }), {
        labels: [3, 22],
    });
    assert.deepEqual(buildContactPatch(original, { ...structuredClone(original), level: null }), {
        labels: [3],
    });
});

test('create: the default level is left to the server, a higher one is sent', () => {
    const values = { ...emptyContactForm('person'), display_name: 'Noor', level: 21 };
    assert.deepEqual(buildContactCreate(values, 21), { kind: 'person', display_name: 'Noor' });
    assert.deepEqual(buildContactCreate({ ...values, level: 22 }, 21), {
        kind: 'person',
        display_name: 'Noor',
        labels: [22],
    });
    assert.deepEqual(buildContactCreate({ ...values, level: 22 }), {
        kind: 'person',
        display_name: 'Noor',
        labels: [22],
    });
    const quick = { name: 'Noor', organisation: null, where: '', date: '2026-12-05', note: '' };
    assert.deepEqual(buildQuickAddInput({ ...quick, level: 21 }, 21), {
        kind: 'person',
        display_name: 'Noor',
    });
    assert.deepEqual(buildQuickAddInput({ ...quick, level: 22 }, 21), {
        kind: 'person',
        display_name: 'Noor',
        labels: [22],
    });
});

test('agent setting: names, periods and how Admin > Contacts says them', () => {
    const now = new Date('2026-12-05T12:00:00Z');
    assert.equal(agentAccessName('read_write'), 'Add and edit');
    assert.equal(agentAccessName('full'), 'Everything the member may do');
    assert.equal(fullAccessState('read', null, now), 'none');
    assert.equal(fullAccessState('full', null, now), 'always');
    assert.equal(fullAccessState('full', '2026-12-05T13:00:00Z', now), 'until');
    assert.equal(fullAccessState('full', '2026-12-05T11:00:00Z', now), 'ended');
    assert.equal(fullAccessLine('full', null, now), 'Until switched off');
    assert.equal(
        fullAccessLine('full', '2026-12-05T13:00:00Z', now),
        `Until ${formatLocalDateTime('2026-12-05T13:00:00Z')}`,
    );
    assert.match(
        fullAccessLine('full', '2026-12-05T11:00:00Z', now),
        /now work as with “Add and edit”/,
    );
    assert.equal(fullAccessLine('read_write', null, now), '');
    // The server's effective value wins over the reader's clock where it is given.
    assert.equal(fullAccessState('full', '2026-12-05T13:00:00Z', now, 'read_write'), 'ended');
    assert.equal(fullAccessState('full', '2026-12-05T11:00:00Z', now, 'full'), 'until');
    assert.equal(adminAgentText('read', null, now), 'Agents: Read only');
    assert.match(
        adminAgentText('full', '2026-12-05T11:00:00Z', now),
        /^Agents: Add and edit \(everything ended /,
    );
});

test('dates: a stored moment reads the same with or without its zone, and can be past', () => {
    assert.equal(
        formatLocalDateTime('2026-12-05 14:00:00'),
        formatLocalDateTime('2026-12-05T14:00:00Z'),
    );
    assert.match(formatLocalDateTime('2026-12-05T14:00:00Z'), /2026/);
    assert.equal(formatLocalDateTime(null), '');
    assert.equal(isPast('2026-12-05T11:00:00Z', new Date('2026-12-05T12:00:00Z')), true);
    assert.equal(isPast('2026-12-05T13:00:00Z', new Date('2026-12-05T12:00:00Z')), false);
    assert.equal(isPast(null), false);
});

const member = (patch: Partial<ContactAccessMember>): ContactAccessMember => ({
    user_id: 1,
    name: 'Someone',
    role: 'member',
    manager: false,
    view_rank: 0,
    edit_rank: null,
    statement_accepted_at: null,
    statement_current: false,
    ...patch,
});

test('access table: ranks, roles, statement and the summary line', () => {
    const levels: ContactAccess['levels'] = [
        { id: 22, rank: 2, name: 'Confidential' },
        { id: 21, rank: 1, name: 'Restricted' },
    ];
    assert.equal(rankName(null, levels), 'No access');
    assert.equal(rankName(0, levels), 'General');
    assert.equal(rankName(1, levels), 'Restricted');
    assert.equal(rankName(4, levels), 'Confidential');
    assert.equal(rankName(3, []), 'General');
    assert.equal(editRankName({ view_rank: 0, edit_rank: null }, levels), 'Cannot edit');
    assert.equal(editRankName({ view_rank: null, edit_rank: null }, levels), 'No access');
    assert.equal(editRankName({ view_rank: 2, edit_rank: 1 }, levels), 'Restricted');
    assert.equal(roleText({ role: 'admin', manager: true }), 'Admin');
    assert.equal(roleText({ role: 'mod', manager: true }), 'Moderator, manager');
    assert.equal(roleText({ role: 'member', manager: false }), 'Member');
    assert.equal(statementCell(member({}), false), '');
    assert.equal(statementCell(member({}), true), 'Not yet');
    assert.equal(
        statementCell(
            member({ statement_accepted_at: '2026-11-03T10:00:00Z', statement_current: false }),
            true,
        ),
        'Not yet',
    );
    assert.match(
        statementCell(
            member({ statement_accepted_at: '2026-11-03T10:00:00Z', statement_current: true }),
            true,
        ),
        /^Accepted .*2026$/,
    );
    const members = [
        member({ user_id: 1, view_rank: 2, statement_current: true }),
        member({ user_id: 2, view_rank: 1 }),
        member({ user_id: 3, view_rank: 0, statement_current: true }),
        member({ user_id: 4, view_rank: null }),
    ];
    assert.equal(
        accessSummary({ levels, members }),
        '3 members can open contacts. 1 can see Confidential records.',
    );
    assert.equal(
        accessSummary({ levels: [], members: members.slice(3) }),
        '0 members can open contacts.',
    );
    assert.equal(acceptedCount({ members }), '2 of 4 members have accepted it.');
});

test('admin rows: viewers, records by level, agents, statement and admins', () => {
    const group: ContactsSiteGroup = {
        id: 11,
        name: 'Advocacy',
        slug: 'advocacy',
        enabled: true,
        records: 16,
        trashed: 0,
        viewers: 12,
        levels: [
            { rank: 2, name: 'Confidential', records: 1 },
            { rank: 1, name: 'Restricted', records: 3 },
        ],
        general_records: 12,
        admins: [{ id: 1, name: 'Ines Varga' }],
        api_access: 'read_write',
        api_full_until: null,
        statement_required: true,
    };
    assert.deepEqual(adminGroupFacts(group), [
        '12 members can open contacts',
        '12 General, 3 Restricted, 1 Confidential',
        'Agents: Add and edit',
        'Statement required',
        'Admins: Ines Varga',
    ]);
    assert.deepEqual(
        adminGroupFacts({
            ...group,
            levels: [],
            statement_required: false,
            admins: [],
            viewers: 1,
        }),
        ['1 member can open contacts', 'Agents: Add and edit'],
    );
    // While the contacts tables are not up to date the server leaves the figures out.
    const { id, name, slug, enabled, records, trashed, admins } = group;
    const bare: ContactsSiteGroup = { id, name, slug, enabled, records, trashed, admins };
    assert.deepEqual(adminGroupFacts(bare), ['Admins: Ines Varga']);
});

test('refusals: our own words for the new codes, and the statement they carry', () => {
    assert.equal(
        refusalMessage('contacts_one_level'),
        'A contact can have only one sensitivity level.',
    );
    assert.equal(
        refusalMessage('contacts_statement_changed'),
        'The statement changed while you were reading. Please read the new version.',
    );
    assert.equal(
        refusalMessage('contacts_statement_empty'),
        'Write the statement before asking members to accept it.',
    );
    // Sent for settings and for label audiences, ranks and deletion alike: it names no field.
    assert.equal(
        refusalMessage('contacts_setting_app_only'),
        'This can be changed in the app only.',
    );
    assert.equal(refusalMessage('contacts_conflict'), null);
    assert.ok(LEVEL_REFUSALS.has('contacts_invalid_level'));
    assert.deepEqual(readStatement({ status: 409, statement: 'Be kind.', version: 3 }), {
        statement: 'Be kind.',
        version: 3,
    });
    assert.equal(readStatement({ status: 403 }), null);
    assert.equal(readStatement(null), null);
});

const settingsFixture = (patch: Partial<ContactSettings> = {}): ContactSettings => ({
    revision: 3,
    configured: true,
    restrict_by: 'editors',
    entry_editing: 'authors',
    include_inherited: true,
    api_access: 'read_write',
    api_full_until: null,
    api_access_effective: 'read_write',
    calendar: 'neutral',
    guidance: 'Be kind.',
    statement: 'We keep contacts carefully.',
    statement_required: true,
    statement_version: 2,
    audiences: { view: { roles: ['members'], users: [] }, edit: none, manage: none },
    members: [],
    suppression: { enabled: true, available: true },
    warnings: [],
    people,
    ...patch,
});

test('settings: the agent setting and the statement go only when they change', () => {
    const settings = settingsFixture();
    const values = toSettingsValues(settings);
    const unchanged = buildSettingsInput(settings, values);
    assert.deepEqual(Object.keys(unchanged).sort(), [
        'audiences',
        'calendar',
        'entry_editing',
        'guidance',
        'include_inherited',
        'restrict_by',
    ]);
    assert.equal(
        buildSettingsInput(settings, { ...values, api_access: 'read' }).api_access,
        'read',
    );
    // Switching "everything" on starts with an hour unless another period is picked.
    assert.equal(shownPeriod(settings, { api_access: 'full', api_full_for: '' }), 'hour');
    const full = buildSettingsInput(settings, { ...values, api_access: 'full' });
    assert.equal(full.api_access, 'full');
    assert.equal(full.api_full_for, 'hour');
    assert.equal(
        buildSettingsInput(settings, { ...values, api_access: 'full', api_full_for: 'day' })
            .api_full_for,
        'day',
    );
    // Already on: saving something else must not restart or drop the period.
    const onNow = settingsFixture({ api_access: 'full', api_full_until: '2026-12-05T13:00:00Z' });
    const kept = buildSettingsInput(onNow, toSettingsValues(onNow));
    assert.equal('api_access' in kept, false);
    assert.equal('api_full_for' in kept, false);
    const renewed = buildSettingsInput(onNow, {
        ...toSettingsValues(onNow),
        api_full_for: 'always',
    });
    assert.equal(renewed.api_access, 'full');
    assert.equal(renewed.api_full_for, 'always');
});

test('settings: asking everyone again only for a changed text members had to accept', () => {
    const settings = settingsFixture();
    const values = toSettingsValues(settings);
    assert.equal(askAgainApplies(settings, values), false);
    const edited = { ...values, statement: 'We keep contacts very carefully.' };
    assert.equal(askAgainApplies(settings, edited), true);
    assert.deepEqual(
        Object.entries(
            buildSettingsInput(settings, { ...edited, statement_ask_again: true }),
        ).filter(([key]) => key.startsWith('statement')),
        [
            ['statement', 'We keep contacts very carefully.'],
            ['statement_ask_again', true],
        ],
    );
    const never = settingsFixture({ statement_version: 0, statement_required: false });
    const first = {
        ...toSettingsValues(never),
        statement_required: true,
        statement_ask_again: true,
    };
    assert.equal(askAgainApplies(never, first), false);
    assert.deepEqual(
        Object.keys(buildSettingsInput(never, first)).filter((key) => key.startsWith('statement')),
        ['statement_required'],
    );
});

test('change log: accepting the statement, and the new field names', () => {
    assert.equal(
        changeSentence({
            object_type: 'settings',
            action: 'edit',
            changed_fields: ['statement_accepted'],
        }),
        'Accepted the statement',
    );
    assert.equal(fieldLabel('rank'), 'Sensitivity level');
    assert.equal(fieldLabel('level'), 'Sensitivity');
    assert.equal(fieldLabel('statement_required'), 'Statement required');
});

test('the suggested statement: five paragraphs, a blank line between them, within the limit', () => {
    const text = suggestedStatement();
    const paragraphs = text.split('\n\n');
    assert.equal(paragraphs.length, 5);
    assert.ok(
        paragraphs.every((paragraph) => paragraph.trim() === paragraph && paragraph.length > 0),
    );
    assert.ok(!text.includes('\n\n\n'));
    assert.ok(text.length < 4000);
    assert.ok(!text.includes('—'));
    assert.match(paragraphs[0], /^This directory holds the details/);
    assert.match(paragraphs[4], /do not keep copies\.$/);
});

const linked = (patch: Partial<ContactOfficial> = {}): ContactOfficial => ({
    badge: 'EXT',
    status: 'linked',
    scopes: ['Member groups'],
    owned: ['display_name', 'sort_name', 'emails', 'country', 'website', 'affiliations'],
    url: '',
    ...patch,
});

test('official: owned fields are never patched, the group’s own fields still are', () => {
    const base = { ...record(), official: linked() };
    const original = recordToForm(base);
    const draft = structuredClone(original);
    draft.display_name = 'Maria R.';
    draft.country = 'IT';
    draft.notes = 'Spoke in December.';
    assert.deepEqual(buildContactPatch(original, draft, ownedFields(base)), {
        notes: 'Spoke in December.',
    });
    // Without the owned list (not linked) the same edit goes out whole.
    assert.deepEqual(Object.keys(buildContactPatch(original, draft)).sort(), [
        'country',
        'display_name',
        'notes',
    ]);
});

test('official: the source’s affiliation stays out of the form, the group’s own is still sent', () => {
    const base = record();
    base.official = linked();
    base.affiliations = [
        { ...base.affiliations[0], id: 11, source: 'provider' },
        {
            id: 12,
            person: { id: 5, display_name: 'Maria Rossi' },
            organisation: { id: 21, display_name: 'Lakeside Fellowship' },
            role_title: 'Volunteer',
            is_current: true,
            note: '',
            source: '',
        },
    ];
    const original = recordToForm(base);
    assert.deepEqual(
        original.affiliations.map((affiliation) => affiliation.id),
        [12],
    );
    const draft = structuredClone(original);
    draft.affiliations[0].role_title = 'Trustee';
    const patch = buildContactPatch(original, draft, ownedFields(base));
    assert.deepEqual(Object.keys(patch), ['affiliations']);
    assert.equal(patch.affiliations?.length, 1);
});

test('official: owned fields apply only while the record is linked', () => {
    assert.deepEqual(ownedFields(null), []);
    assert.deepEqual(ownedFields({ official: null }), []);
    assert.deepEqual(ownedFields({ official: linked({ status: 'departed' }) }), []);
    assert.deepEqual(ownedFields({ official: linked({ status: 'remembered' }) }), []);
    assert.ok(ownedFields({ official: linked() }).includes('display_name'));
});

test('official: one line per status, and an unknown condition falls back to its code', () => {
    assert.match(officialStatusText(linked()), /changed there, not here/);
    assert.match(officialStatusText(linked({ status: 'departed' })), /^No longer shared/);
    assert.match(officialStatusText(linked({ status: 'remembered' })), /now the group’s own/);
    assert.equal(conditionText('something_new', 'Example Registry'), 'something_new');
    assert.match(conditionText('provider_missing', ''), /^No source of official records/);
    assert.match(
        conditionText('provider_missing', 'Example Registry'),
        /^Example Registry is not active/,
    );
    assert.match(conditionText('key_not_dedicated', ''), /IARF_GROUP_CONTACTS_HMAC_KEY/);
});

const officialView = (
    reconcile: Partial<NonNullable<ContactOfficialView['official']>['reconcile']>,
): NonNullable<ContactOfficialView['official']> => ({
    provider: 'registry',
    provider_name: 'Example Registry',
    scopes: [{ id: '4', label: 'Member groups', known: true }],
    revision: 2,
    official_by: { id: 1, name: 'Ines Varga' },
    official_at: '2026-12-06T09:00:00Z',
    reconcile: {
        status: 'ok',
        due: false,
        reconciled_at: '2026-12-06T10:00:00Z',
        unknown_scopes: [],
        suppressed: 0,
        counts: {},
        ...reconcile,
    },
});

test('official: keeping in step reads the guards, catching up and done apart', () => {
    assert.match(reconcileText(officialView({ status: '' })), /being filled in the background/);
    assert.match(reconcileText(officialView({ status: 'incomplete' })), /^Catching up/);
    assert.match(reconcileText(officialView({ due: true })), /^Catching up/);
    assert.match(reconcileText(officialView({})), /^Up to date\. Last checked /);
    assert.equal(reconcileText(officialView({ reconciled_at: null })), 'Up to date.');
    assert.match(reconcileText(officialView({ status: 'unknown_scopes' })), /none is removed/);
    assert.match(reconcileText(officialView({ status: 'empty_answer' })), /Nothing was removed/);
    assert.match(
        reconcileText(officialView({ status: 'provider_unavailable' })),
        /^Example Registry could not be read/,
    );
});

test('the change log words every action and field the server writes', () => {
    // tests/group_contacts_change_vocabulary_test.php keeps this fixture equal to the server's lists.
    const vocabulary: { actions: Record<string, string[]>; fields: string[] } = JSON.parse(
        readFileSync(
            new URL('../../tests/fixtures/change-log-vocabulary.json', import.meta.url),
            'utf8',
        ),
    );
    for (const [objectType, actions] of Object.entries(vocabulary.actions)) {
        for (const action of actions) {
            assert.notEqual(
                changeSentence({ object_type: objectType, action } as Parameters<
                    typeof changeSentence
                >[0]),
                'Changed something',
                `${objectType} ${action} has no sentence`,
            );
        }
    }
    for (const field of vocabulary.fields) {
        assert.notEqual(fieldLabel(field), field, `${field} has no label`);
    }
});
