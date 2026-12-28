import { useEffect, useId, useRef, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { useMutation } from '@tanstack/react-query';
import {
    createContactEntry,
    deleteContactEntry,
    restoreContactEntry,
    updateContactEntry,
} from '@/api';
import type {
    ContactAudience,
    ContactEntry,
    ContactEntryInput,
    ContactEntryKind,
    ContactPeople,
    ContactRecord,
} from '@/api';
import { confirmDialog, toast } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { useUnpickedName } from './unpickedName';
import { Button } from '@/shared/components/ui';
import { formatList } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import AudiencePicker from './AudiencePicker';
import { entryKindLabel } from './entryKind';
import MemberPicker from './MemberPicker';
import { LevelMark, SensitivityControl } from './Sensitivity';
import { useLevels } from './useLevels';
import { formatCalendarDate, todayIso } from './contactDates';
import { AUDIENCE_REFUSALS, readContactFailure } from './contactErrors';
import { useContacts } from './contactsContext';
import {
    ContactLinkAnchor,
    Field,
    InlineNotice,
    LockMark,
    PlainText,
    Section,
    inputClass,
    quietLinkClass,
    textareaClass,
} from './contactUi';
import { entryLevelChoices, levelDescription, levelRank } from './levels';
import { useContactEntries, useRefreshContacts } from './useContactsData';
import {
    describeAudience,
    personName,
    startingAudience,
    widenWarning,
    widensAudience,
} from './whoCanSee';

interface EntryFormValues {
    occurred_on: string;
    kind: ContactEntryKind;
    summary: string;
    participants: number[];
    restricted: ContactAudience | null;
    /** A ranked label above the record's level, or null for the record's own. */
    level: number | null;
}

/** Refusals about an entry's level rather than its own audience. */
const ENTRY_LEVEL_REFUSALS = new Set(['contacts_invalid_level', 'contacts_loosen_forbidden']);

const entrySchema = () =>
    z.object({
        occurred_on: z.string().min(1, __('Choose a date.', 'iarf-network')),
        kind: z.custom<ContactEntryKind>(),
        summary: z.string().trim().min(1, __('Write what happened.', 'iarf-network')),
        participants: z.array(z.number()),
        restricted: z.custom<ContactAudience | null>(),
        level: z.number().nullable(),
    });

function EntryForm({
    record,
    entry,
    onDone,
}: {
    record: ContactRecord;
    entry?: ContactEntry;
    onDone: () => void;
}) {
    const { groupId, currentUserId, rights, entryKinds } = useContacts();
    const { ranked, people: labelPeople } = useLevels();
    const refresh = useRefreshContacts(groupId);
    const formId = useId();
    const ids = {
        date: `${formId}-date`,
        kind: `${formId}-kind`,
        summary: `${formId}-summary`,
        with: `${formId}-with`,
        limit: `${formId}-limit`,
    };
    const [key] = useState(() => crypto.randomUUID());
    const [failure, setFailure] = useState('');
    const [limitError, setLimitError] = useState('');
    const [levelError, setLevelError] = useState('');
    const [known, setKnown] = useState<ContactPeople>({});
    // The entry as it was when the form opened: its values are compared with this copy, and its
    // revision is the one a save names, so a colleague's later change is never sent back over it.
    const [opened] = useState(() => entry);
    const defaults: EntryFormValues = opened
        ? {
              occurred_on: opened.occurred_on,
              kind: opened.kind,
              summary: opened.summary,
              participants: opened.participants,
              restricted: opened.restricted,
              level: opened.level?.id ?? null,
          }
        : {
              occurred_on: todayIso(),
              kind: entryKinds.includes('meeting') ? 'meeting' : (entryKinds[0] ?? 'note'),
              summary: '',
              participants: [],
              restricted: null,
              level: null,
          };
    const {
        register,
        control,
        handleSubmit,
        setError: setFieldError,
        setFocus,
        formState: { errors, isDirty },
    } = useForm<EntryFormValues>({ resolver: zodResolver(entrySchema()), defaultValues: defaults });
    // Opening the form is a request for it, and the button that opened it may be far above:
    // the reader is taken to the form, with the cursor in its first field.
    const formRef = useRef<HTMLFormElement>(null);
    useEffect(() => {
        formRef.current?.scrollIntoView({ block: 'start' });
        setFocus('occurred_on');
    }, [setFocus]);
    const participantName = useUnpickedName(
        __('Pick a name from the list before saving, or clear the field.', 'iarf-network'),
    );
    useUnsavedWork(isDirty);
    // Cancel asks first while the entry holds text that was not saved.
    const cancel = async () => {
        if (!isDirty || (await confirmLeaving())) onDone();
    };
    const restricted = useWatch({ control, name: 'restricted' });
    const level = useWatch({ control, name: 'level' });
    const manager = rights.loosen;
    const entryLevel = opened?.level ?? null;
    const levelOptions = entryLevelChoices(ranked, record.level, entryLevel, manager);
    const levelLabel = ranked.find((label) => label.id === level) ?? null;
    const lockedLimit = !!opened?.restricted && !manager;
    const canLimit = rights.add_restrictions && !lockedLimit;

    const mutation = useMutation({
        mutationFn: (values: EntryFormValues) => {
            if (!opened) {
                const input: ContactEntryInput = {
                    occurred_on: values.occurred_on,
                    kind: values.kind,
                    summary: values.summary.trim(),
                    participants: values.participants,
                };
                if (values.restricted) input.restricted = values.restricted;
                if (values.level) input.level = values.level;
                return createContactEntry(groupId, record.id, input, key);
            }
            const changes: ContactEntryInput = {};
            if (values.occurred_on !== opened.occurred_on) changes.occurred_on = values.occurred_on;
            if (values.kind !== opened.kind) changes.kind = values.kind;
            if (values.summary.trim() !== opened.summary) changes.summary = values.summary.trim();
            if (JSON.stringify(values.participants) !== JSON.stringify(opened.participants))
                changes.participants = values.participants;
            if (JSON.stringify(values.restricted) !== JSON.stringify(opened.restricted))
                changes.restricted = values.restricted;
            if (values.level !== (opened.level?.id ?? null)) changes.level = values.level;
            return updateContactEntry(groupId, opened.id, opened.revision, changes);
        },
        onSuccess: () => {
            void refresh();
            onDone();
        },
        onError: (error, values) => {
            const result = readContactFailure(
                error,
                __('The entry could not be saved.', 'iarf-network'),
            );
            if (result.status === 409) {
                void refresh();
                setFailure(
                    __(
                        'Someone else changed this entry while you were editing. Your text is still here; copy it, then reload the contact.',
                        'iarf-network',
                    ),
                );
            } else if (
                ENTRY_LEVEL_REFUSALS.has(result.code) &&
                values.level !== (opened?.level?.id ?? null)
            ) {
                setLevelError(result.message);
            } else if (AUDIENCE_REFUSALS.has(result.code)) {
                setLimitError(result.message);
            } else if (result.field === 'summary' || result.field === 'occurred_on') {
                setFieldError(result.field, { message: result.message });
            } else {
                setFailure(result.message);
            }
        },
    });

    const submit = handleSubmit(async (values) => {
        if (!participantName.allows()) return;
        setFailure('');
        setLimitError('');
        setLevelError('');
        // An entry is never seen more widely than its record, so compare what actually applies.
        const recordRank = record.level?.rank ?? 0;
        const lowers =
            !!entryLevel &&
            Math.max(levelRank(values.level, ranked), recordRank) <
                Math.max(entryLevel.rank, recordRank);
        if (
            opened &&
            (widensAudience(opened.restricted, values.restricted) || lowers) &&
            !(await confirmDialog({
                title: __('Let more people in?', 'iarf-network'),
                message: widenWarning(),
                confirmLabel: __('Save', 'iarf-network'),
            }))
        )
            return;
        mutation.mutate(values);
    });

    const people = { ...record.people, ...known };

    return (
        <form
            ref={formRef}
            onSubmit={submit}
            noValidate
            className="space-y-3 rounded-lg border border-gray-200 p-4"
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <Field
                    label={__('Date', 'iarf-network')}
                    htmlFor={ids.date}
                    error={errors.occurred_on?.message}
                >
                    <input
                        id={ids.date}
                        type="date"
                        {...register('occurred_on')}
                        className={inputClass}
                    />
                </Field>
                <Field label={__('Kind', 'iarf-network')} htmlFor={ids.kind}>
                    <select id={ids.kind} {...register('kind')} className={inputClass}>
                        {entryKinds.map((kind) => (
                            <option key={kind} value={kind}>
                                {entryKindLabel(kind)}
                            </option>
                        ))}
                    </select>
                </Field>
            </div>
            <Field
                label={__('What happened', 'iarf-network')}
                htmlFor={ids.summary}
                error={errors.summary?.message}
            >
                <textarea
                    id={ids.summary}
                    rows={4}
                    aria-invalid={!!errors.summary}
                    {...register('summary')}
                    className={textareaClass}
                />
            </Field>
            <div>
                <p className="mb-1 text-sm font-medium text-gray-700">
                    {__('With', 'iarf-network')}
                </p>
                <Controller
                    control={control}
                    name="participants"
                    render={({ field }) => (
                        <MemberPicker
                            groupId={groupId}
                            value={field.value}
                            people={people}
                            currentUserId={currentUserId}
                            label={__('Members who took part', 'iarf-network')}
                            {...participantName.pickerProps}
                            onChange={(value, person) => {
                                if (person)
                                    setKnown((current) => ({
                                        ...current,
                                        [String(person.id)]: { ...person, member: true },
                                    }));
                                field.onChange(value);
                            }}
                        />
                    )}
                />
            </div>
            {levelOptions.length > 1 && (
                <Controller
                    control={control}
                    name="level"
                    render={({ field }) => (
                        <SensitivityControl
                            legend={__('Sensitivity of this entry', 'iarf-network')}
                            choices={levelOptions}
                            value={field.value}
                            onChange={(id) => {
                                setLevelError('');
                                field.onChange(id);
                            }}
                            description={
                                levelLabel
                                    ? levelDescription(
                                          levelLabel,
                                          ranked,
                                          labelPeople,
                                          currentUserId,
                                      )
                                    : __('Everyone who can see this contact.', 'iarf-network')
                            }
                            hint={
                                entryLevel && !manager
                                    ? __('Only a manager can lower the level.', 'iarf-network')
                                    : undefined
                            }
                            error={levelError}
                        />
                    )}
                />
            )}
            {canLimit && (
                <Controller
                    control={control}
                    name="restricted"
                    render={({ field }) => (
                        <div className="space-y-3">
                            <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                                <input
                                    type="checkbox"
                                    className="h-4 w-4 rounded text-primary"
                                    checked={restricted !== null}
                                    disabled={!!entry?.restricted && !manager}
                                    onChange={(event) =>
                                        field.onChange(
                                            event.target.checked
                                                ? startingAudience(currentUserId)
                                                : null,
                                        )
                                    }
                                />
                                {__('Limit who can see this entry', 'iarf-network')}
                            </label>
                            {field.value && (
                                <div className="ml-7">
                                    <AudiencePicker
                                        legend={__('Who can see this entry', 'iarf-network')}
                                        value={field.value}
                                        onChange={field.onChange}
                                        people={people}
                                        groupId={groupId}
                                        currentUserId={currentUserId}
                                        lockedUsers={manager ? [] : [currentUserId]}
                                        note={
                                            manager
                                                ? undefined
                                                : __(
                                                      'Only a manager can undo this.',
                                                      'iarf-network',
                                                  )
                                        }
                                        error={limitError}
                                    />
                                </div>
                            )}
                        </div>
                    )}
                />
            )}
            {lockedLimit && (
                <p className="text-sm text-gray-600">
                    {__('Only a manager can change who can see this entry.', 'iarf-network')}
                </p>
            )}
            {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
            <div className="flex gap-2">
                <Button
                    type="submit"
                    variant="primary"
                    disabled={mutation.isPending}
                    label={
                        entry ? __('Save', 'iarf-network') : __('Add to history', 'iarf-network')
                    }
                />
                <Button variant="ghost" label={__('Cancel', 'iarf-network')} onClick={cancel} />
            </div>
        </form>
    );
}

function EntryItem({
    entry,
    people,
    record,
}: {
    entry: ContactEntry;
    people: ContactPeople;
    record: ContactRecord;
}) {
    const { groupId, currentUserId } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const [editing, setEditing] = useState(false);
    // Undo brings the entry back while the daily job has not purged it. It uses the revision the
    // delete reply gave, so a change made meanwhile is answered as a conflict, not overwritten.
    const undoDelete = (revision: number) =>
        restoreContactEntry(groupId, entry.id, revision)
            .then(() => {
                void refresh();
            })
            .catch((error: unknown) => {
                toast.error(
                    readContactFailure(
                        error,
                        __('The entry could not be restored.', 'iarf-network'),
                    ).message,
                );
            });
    const remove = useMutation({
        mutationFn: () => deleteContactEntry(groupId, entry.id, entry.revision),
        onSuccess: (deleted) => {
            void refresh();
            toast.success(__('History entry deleted.', 'iarf-network'), {
                duration: 10000,
                action: {
                    label: __('Undo', 'iarf-network'),
                    onClick: () => undoDelete(deleted.revision),
                },
            });
        },
        onError: (error) =>
            toast.error(
                readContactFailure(error, __('The entry could not be deleted.', 'iarf-network'))
                    .message,
            ),
    });
    if (editing)
        return (
            <li className="py-3">
                <EntryForm record={record} entry={entry} onDone={() => setEditing(false)} />
            </li>
        );
    const names = entry.participants.map((id) => personName(people, id, currentUserId));
    return (
        <li className="py-4">
            <div className="flex flex-wrap items-baseline gap-x-2 gap-y-1 text-sm">
                <span className="font-medium text-gray-900">
                    {formatCalendarDate(entry.occurred_on, 'long')}
                </span>
                <span className="text-gray-500">{entryKindLabel(entry.kind)}</span>
                {entry.level && entry.level.rank > (record.level?.rank ?? 0) && (
                    <LevelMark level={entry.level} />
                )}
                {entry.restricted && (
                    <span className="inline-flex items-center gap-1 text-xs text-gray-500">
                        <LockMark label={__('Limited', 'iarf-network')} />
                        {sprintf(
                            /* translators: %s: a list of roles and member names. */
                            __('Only: %s', 'iarf-network'),
                            describeAudience(entry.restricted, people),
                        )}
                    </span>
                )}
            </div>
            <PlainText text={entry.summary} className="mt-1.5 text-sm" />
            {names.length > 0 && (
                <p className="mt-1.5 text-sm text-gray-600">
                    {sprintf(
                        /* translators: %s: a list of people, e.g. "Amir and Jo". */
                        __('With %s', 'iarf-network'),
                        formatList(names),
                    )}
                </p>
            )}
            {entry.links.length > 0 && (
                <ul className="mt-1.5 space-y-1 text-sm">
                    {entry.links.map((link) => (
                        <li key={link.id}>
                            {link.available && link.url ? (
                                <ContactLinkAnchor url={link.url} className={quietLinkClass}>
                                    {link.label || link.title || link.url}
                                </ContactLinkAnchor>
                            ) : (
                                <span className="text-gray-500">
                                    {__('A meeting you cannot open', 'iarf-network')}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {entry.can.edit && (
                <div className="mt-2 flex gap-4 text-sm">
                    <button
                        type="button"
                        className="min-h-[2.75rem] text-gray-600 hover:text-primary md:min-h-0"
                        onClick={() => setEditing(true)}
                    >
                        {__('Edit', 'iarf-network')}
                    </button>
                    <button
                        type="button"
                        className="min-h-[2.75rem] text-gray-600 hover:text-red-700 md:min-h-0"
                        disabled={remove.isPending}
                        onClick={async () => {
                            if (
                                await confirmDialog({
                                    message: __('Delete this history entry?', 'iarf-network'),
                                    confirmLabel: __('Delete', 'iarf-network'),
                                    tone: 'danger',
                                })
                            )
                                remove.mutate();
                        }}
                    >
                        {__('Delete', 'iarf-network')}
                    </button>
                </div>
            )}
        </li>
    );
}

export default function ContactHistory({
    record,
    adding,
    onAddingChange,
}: {
    record: ContactRecord;
    adding: boolean;
    onAddingChange: (value: boolean) => void;
}) {
    const { groupId, rights } = useContacts();
    const entries = useContactEntries(groupId, record.id);
    const items = entries.data?.pages.flatMap((page) => page.items) ?? [];
    const people = (entries.data?.pages ?? []).reduce<ContactPeople>(
        (all, page) => ({ ...all, ...page.people }),
        { ...record.people },
    );
    const canAdd = rights.edit && !record.deleted_at;
    return (
        <Section
            title={__('History', 'iarf-network')}
            actions={
                canAdd && !adding ? (
                    <button
                        type="button"
                        onClick={() => onAddingChange(true)}
                        className="min-h-[2.75rem] text-sm font-medium text-primary hover:underline md:min-h-0"
                    >
                        {__('Add to history', 'iarf-network')}
                    </button>
                ) : undefined
            }
        >
            {canAdd && adding && <EntryForm record={record} onDone={() => onAddingChange(false)} />}
            {entries.isLoading && (
                <p className="text-sm text-gray-500">{__('Loading...', 'iarf-network')}</p>
            )}
            {entries.isError && (
                <InlineNotice tone="error">
                    {
                        readContactFailure(
                            entries.error,
                            __('The history could not be loaded.', 'iarf-network'),
                        ).message
                    }{' '}
                    <button
                        type="button"
                        className={quietLinkClass}
                        onClick={() => void entries.refetch()}
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                </InlineNotice>
            )}
            {!entries.isLoading && !entries.isError && items.length === 0 && (
                <p className="text-sm text-gray-500">{__('Nothing noted yet.', 'iarf-network')}</p>
            )}
            {items.length > 0 && (
                <ol className="divide-y divide-gray-100">
                    {items.map((entry) => (
                        <EntryItem key={entry.id} entry={entry} people={people} record={record} />
                    ))}
                </ol>
            )}
            {entries.hasNextPage && (
                <Button
                    className="mt-2"
                    label={
                        entries.isFetchingNextPage
                            ? __('Loading...', 'iarf-network')
                            : __('Load more', 'iarf-network')
                    }
                    disabled={entries.isFetchingNextPage}
                    onClick={() => void entries.fetchNextPage()}
                />
            )}
        </Section>
    );
}
