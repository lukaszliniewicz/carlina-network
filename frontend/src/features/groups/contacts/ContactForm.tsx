import { useId, useMemo, useState } from 'react';
import type { KeyboardEvent, ReactNode } from 'react';
import { Controller, useFieldArray, useForm, useWatch } from 'react-hook-form';
import type { Control, FieldPath, UseFormRegister } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { useNavigate } from 'react-router';
import { useMutation } from '@tanstack/react-query';
import { createContact, createContactLabel, updateContact } from '@/api';
import type { ContactKind, ContactPeople, ContactRecord } from '@/api';
import Icon from '@/shared/components/Icon';
import { Button } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { languageName } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import ContactMatches from './ContactMatches';
import ContactSearchPicker from './ContactSearchPicker';
import { OfficialDetails } from './OfficialMark';
import { ownedFields } from './officialText';
import MemberPicker from './MemberPicker';
import MonthYearSelect from './MonthYearSelect';
import { useUnpickedName } from './unpickedName';
import { SensitivityControl } from './Sensitivity';
import { useLevels } from './useLevels';
import {
    buildContactCreate,
    buildContactPatch,
    emptyContactForm,
    recordToForm,
} from './contactPatch';
import type { ContactFormValues } from './contactPatch';
import { readContactFailure } from './contactErrors';
import { LEVEL_REFUSALS } from './contactRefusals';
import { useContacts } from './contactsContext';
import {
    BackLink,
    Field,
    FieldError,
    InlineNotice,
    LockMark,
    hintClass,
    inputClass,
    labelClass,
    textareaClass,
} from './contactUi';
import { defaultLevel, levelChoices, levelDescription, levelRank, plainLabels } from './levels';
import { useContactMatches } from './useContactMatches';
import { useRefreshContacts } from './useContactsData';
import { LANGUAGE_CODES } from './languageCodes';
import { labelLockText, widenWarning } from './whoCanSee';

const LANGUAGE_CODE = /^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/;
/** An official source keeps at most this many addresses for a record. */
const MAX_OFFICIAL_EMAILS = 3;

const schema = () =>
    z.object({
        kind: z.enum(['person', 'organisation']),
        display_name: z.string().trim().min(1, __('Add a name.', 'iarf-network')),
        sort_name: z.string(),
        stage: z.string(),
        parent: z.custom<ContactFormValues['parent']>(),
        location: z.string(),
        country: z.string(),
        website: z.string(),
        emails: z.array(
            z.object({
                email: z
                    .string()
                    .trim()
                    .refine((value) => value === '' || z.email().safeParse(value).success, {
                        message: __('This does not look like an email address.', 'iarf-network'),
                    }),
                label: z.string(),
                is_primary: z.boolean(),
            }),
        ),
        phones: z.array(z.object({ number: z.string(), label: z.string() })),
        web_profiles: z.array(z.object({ url: z.string(), label: z.string() })),
        languages: z.array(z.string()),
        contact_guidance: z.string(),
        notes: z.string(),
        sources: z.string(),
        verified_month: z.string(),
        known_by: z.array(z.number()),
        lead_user_id: z.number().nullable(),
        next_step: z.string(),
        next_step_due: z.string(),
        labels: z.array(z.number()),
        level: z.number().nullable(),
        affiliations: z.array(z.custom<ContactFormValues['affiliations'][number]>()),
    });

const SERVER_FIELDS: Record<string, FieldPath<ContactFormValues>> = {
    display_name: 'display_name',
    sort_name: 'sort_name',
    stage: 'stage',
    parent_id: 'parent',
    location: 'location',
    country: 'country',
    website: 'website',
    emails: 'emails',
    phones: 'phones',
    web_profiles: 'web_profiles',
    languages: 'languages',
    contact_guidance: 'contact_guidance',
    notes: 'notes',
    sources: 'sources',
    verified_month: 'verified_month',
    known_by: 'known_by',
    lead_user_id: 'lead_user_id',
    next_step: 'next_step',
    next_step_due: 'next_step_due',
    labels: 'labels',
    affiliations: 'affiliations',
};

/**
 * The fields that show a refusal under themselves. A refusal for any other field has no line of its
 * own, so its words go to the footer.
 */
const FIELDS_WITH_ERROR_LINE: ReadonlySet<string> = new Set([
    'display_name',
    'sort_name',
    'parent',
    'affiliations',
    'emails',
    'website',
    'country',
    'lead_user_id',
    'next_step_due',
]);

function Group({ title, children }: { title: string; children: ReactNode }) {
    const id = useId();
    return (
        <section
            aria-labelledby={id}
            className="space-y-4 border-t border-gray-200 py-5 first:border-t-0 first:pt-0"
        >
            <h3 id={id} className="text-sm font-semibold text-gray-900">
                {title}
            </h3>
            {children}
        </section>
    );
}

function TextRows<Name extends 'phones' | 'web_profiles'>({
    name,
    control,
    register,
    valueKey,
    valueLabel,
    addLabel,
    inputType,
}: {
    name: Name;
    control: Control<ContactFormValues>;
    register: UseFormRegister<ContactFormValues>;
    valueKey: Name extends 'phones' ? 'number' : 'url';
    valueLabel: string;
    addLabel: string;
    inputType: 'tel' | 'url';
}) {
    const rows = useFieldArray({ control, name });
    return (
        <div className="space-y-2">
            {rows.fields.map((row, index) => (
                <div key={row.id} className="flex items-end gap-2">
                    <label className="min-w-0 flex-[2]">
                        <span className="sr-only">{valueLabel}</span>
                        <input
                            autoComplete="off"
                            type={inputType}
                            placeholder={valueLabel}
                            {...register(
                                `${name}.${index}.${valueKey}` as FieldPath<ContactFormValues>,
                            )}
                            className={inputClass}
                        />
                    </label>
                    <label className="min-w-0 flex-1">
                        <span className="sr-only">{__('Label', 'iarf-network')}</span>
                        <input
                            autoComplete="off"
                            type="text"
                            placeholder={__('Label, e.g. work', 'iarf-network')}
                            {...register(`${name}.${index}.label` as FieldPath<ContactFormValues>)}
                            className={inputClass}
                        />
                    </label>
                    <RemoveButton
                        label={__('Remove', 'iarf-network')}
                        onClick={() => rows.remove(index)}
                    />
                </div>
            ))}
            <AddButton
                label={addLabel}
                onClick={() =>
                    rows.append(
                        (valueKey === 'number'
                            ? { number: '', label: '' }
                            : { url: '', label: '' }) as never,
                    )
                }
            />
        </div>
    );
}

function RemoveButton({ label, onClick }: { label: string; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-label={label}
            title={label}
            className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-100 hover:text-gray-800"
        >
            <Icon name="xmark" aria-hidden="true" />
        </button>
    );
}

function AddButton({ label, onClick }: { label: string; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="inline-flex min-h-[2.75rem] items-center gap-1.5 text-sm font-medium text-primary hover:underline md:min-h-0"
        >
            <Icon name="plus" aria-hidden="true" />
            {label}
        </button>
    );
}

function LanguageTags({
    value,
    onChange,
}: {
    value: string[];
    onChange: (value: string[]) => void;
}) {
    const id = useId();
    const listId = useId();
    const [text, setText] = useState('');
    const [error, setError] = useState('');
    const names = useMemo(
        () => LANGUAGE_CODES.map((code) => ({ code, name: languageName(code, code) })),
        [],
    );
    const add = () => {
        const typed = text.trim();
        if (!typed) return;
        const byName = names.find(
            (item) => item.name.toLocaleLowerCase() === typed.toLocaleLowerCase(),
        );
        const code = byName?.code || (LANGUAGE_CODE.test(typed) ? typed : '');
        if (!code) {
            setError(
                __(
                    'Choose a language from the list, or type its code, such as fr.',
                    'iarf-network',
                ),
            );
            return;
        }
        setError('');
        if (!value.includes(code)) onChange([...value, code]);
        setText('');
    };
    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            add();
        }
    };
    return (
        <div>
            <label htmlFor={id} className={labelClass}>
                {__('Languages', 'iarf-network')}
            </label>
            {value.length > 0 && (
                <ul
                    className="mt-1.5 flex flex-wrap gap-1.5"
                    aria-label={__('Chosen languages', 'iarf-network')}
                >
                    {value.map((code) => (
                        <li
                            key={code}
                            className="inline-flex items-center gap-1 rounded-full border border-gray-200 py-0.5 pl-2.5 pr-1 text-sm text-gray-800"
                        >
                            {languageName(code, code)}
                            <button
                                type="button"
                                onClick={() => onChange(value.filter((item) => item !== code))}
                                className="inline-flex h-7 w-7 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100"
                                aria-label={sprintf(
                                    /* translators: %s: a language name. */
                                    __('Remove %s', 'iarf-network'),
                                    languageName(code, code),
                                )}
                            >
                                <Icon name="xmark" aria-hidden="true" className="h-3.5 w-3.5" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <div className="mt-1.5 flex gap-2">
                <input
                    type="text"
                    id={id}
                    list={listId}
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    onKeyDown={onKeyDown}
                    className={inputClass}
                    aria-describedby={`${id}-error`}
                />
                <datalist id={listId}>
                    {names.map((item) => (
                        <option key={item.code} value={item.name} />
                    ))}
                </datalist>
                <Button label={__('Add', 'iarf-network')} onClick={add} />
            </div>
            <FieldError id={`${id}-error`} message={error} />
        </div>
    );
}

function AddLabel({ onAdded }: { onAdded: (id: number) => void }) {
    const { groupId } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const id = useId();
    const [text, setText] = useState('');
    const [error, setError] = useState('');
    const mutation = useMutation({
        mutationFn: (label: string) => createContactLabel(groupId, { label }),
        onSuccess: (label) => {
            setText('');
            setError('');
            void refresh();
            onAdded(label.id);
        },
        onError: (failure) =>
            setError(
                readContactFailure(failure, __('The label could not be added.', 'iarf-network'))
                    .message,
            ),
    });
    const add = () => {
        if (text.trim()) mutation.mutate(text.trim());
    };
    return (
        <div>
            <label htmlFor={id} className="text-sm text-gray-700">
                {__('New label', 'iarf-network')}
            </label>
            <div className="mt-1 flex gap-2">
                <input
                    type="text"
                    id={id}
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            add();
                        }
                    }}
                    className={inputClass}
                />
                <Button
                    label={__('Add label', 'iarf-network')}
                    disabled={mutation.isPending}
                    onClick={add}
                />
            </div>
            <FieldError message={error} />
        </div>
    );
}

export default function ContactForm({
    record,
    initialKind = 'person',
    onCancelPath,
    listPath,
}: {
    record?: ContactRecord;
    initialKind?: ContactKind;
    onCancelPath: string;
    listPath: string;
}) {
    const { groupId, base, stages, labels, rights, currentUserId, showNotice, official } =
        useContacts();
    const { ranked, people: labelPeople } = useLevels();
    const navigate = useNavigate();
    const refresh = useRefreshContacts(groupId);
    const creating = !record;
    // The record as it was when the form opened. What the values are compared with, the fields an
    // official source owns and the revision a save names all come from this copy, so a refetch
    // that brings someone else's change is never sent back over it.
    const [opened] = useState(() => record);
    // What an official source owns on this record. A steward or site administrator may change
    // some of it, which is saved in the source too; the rest is shown, not editable, never sent.
    const owned = ownedFields(opened);
    const writable = owned.length ? (opened?.official?.writable ?? []) : [];
    const locked = owned.filter((field) => !writable.includes(field));
    const owns = (field: string) => locked.includes(field);
    const writesThrough = writable.length > 0;
    const providerName = official?.provider_name ?? '';
    const officialAffiliations = (record?.affiliations ?? []).filter(
        (affiliation) => affiliation.source === 'provider',
    );
    // Until the member picks a level, a new record follows the default for its kind.
    const [levelTouched, setLevelTouched] = useState(false);
    const [original] = useState<ContactFormValues>(() =>
        opened ? recordToForm(opened) : emptyContactForm(initialKind),
    );
    const [key] = useState(() => crypto.randomUUID());
    const [failure, setFailure] = useState('');
    const [known, setKnown] = useState<ContactPeople>({});
    const formId = useId();
    const ids = {
        name: `${formId}-name`,
        sortName: `${formId}-sortName`,
        parent: `${formId}-parent`,
        stage: `${formId}-stage`,
        location: `${formId}-location`,
        country: `${formId}-country`,
        website: `${formId}-website`,
        nextStep: `${formId}-nextStep`,
        due: `${formId}-due`,
        guidance: `${formId}-guidance`,
        notes: `${formId}-notes`,
        sources: `${formId}-sources`,
        verified: `${formId}-verified`,
    };
    const {
        register,
        control,
        handleSubmit,
        setError: setFieldError,
        setValue,
        clearErrors,
        getValues,
        formState: { errors, isDirty },
    } = useForm<ContactFormValues>({ resolver: zodResolver(schema()), defaultValues: original });
    // Until it is saved, the contact is the member's own words: every way out of the page asks.
    useUnsavedWork(isDirty);
    const kind = useWatch({ control, name: 'kind' });
    const name = useWatch({ control, name: 'display_name' });
    const watchedEmails = useWatch({ control, name: 'emails' });
    const emailList = (watchedEmails ?? []).map((row) => row.email.trim()).filter(Boolean);
    const emailRows = useFieldArray({ control, name: 'emails' });
    const affiliationRows = useFieldArray({ control, name: 'affiliations' });
    const [parentTyped, setParentTyped] = useState('');
    const leadName = useUnpickedName(
        __('Pick a name from the list before saving, or clear the field.', 'iarf-network'),
    );
    const knownName = useUnpickedName(
        __('Pick a name from the list before saving, or clear the field.', 'iarf-network'),
    );
    const duplicates = useContactMatches(name, emailList, kind, creating);
    const chosenLevel = useWatch({ control, name: 'level' });
    const startLevel = creating ? defaultLevel(ranked, kind) : null;
    const recordRank = opened?.level?.rank ?? 0;
    // New records cannot start below the group's default; an existing one goes down only with a manager.
    const floor = creating ? (startLevel?.rank ?? 0) : rights.loosen ? 0 : recordRank;
    const level =
        creating && (!levelTouched || levelRank(chosenLevel, ranked) < floor)
            ? (startLevel?.id ?? null)
            : chosenLevel;
    const levelLabel = ranked.find((label) => label.id === level) ?? null;
    const levelHint = startLevel
        ? sprintf(
              kind === 'organisation'
                  ? /* translators: %s: a sensitivity level, e.g. "Restricted". */
                    __('New organisations start at %s in this group.', 'iarf-network')
                  : /* translators: %s: a sensitivity level, e.g. "Restricted". */
                    __('New people start at %s in this group.', 'iarf-network'),
              startLevel.label,
          )
        : !creating && !rights.loosen && recordRank > 0
          ? __('Only a manager can lower the level.', 'iarf-network')
          : undefined;
    const people = { ...(record?.people ?? {}), ...known };
    const rememberPerson = (person?: { id: number; name: string }) => {
        if (person)
            setKnown((current) => ({
                ...current,
                [String(person.id)]: { ...person, member: true },
            }));
    };

    const applyFailure = (error: unknown, values: ContactFormValues) => {
        const result = readContactFailure(
            error,
            __('The contact could not be saved.', 'iarf-network'),
        );
        const sentLevel = creating
            ? values.level !== (defaultLevel(ranked, values.kind)?.id ?? null)
            : values.level !== original.level;
        if (sentLevel && LEVEL_REFUSALS.has(result.code)) {
            setFieldError('level', { message: result.message });
            setFailure(__('Some details need another look.', 'iarf-network'));
            return;
        }
        // The official record changed first, or is being brought up to date: the server says which.
        if (
            result.code === 'contacts_official_conflict' ||
            result.code === 'contacts_official_busy'
        ) {
            setFailure(result.message);
            return;
        }
        if (result.code === 'contacts_conflict') {
            void refresh();
            setFailure(
                __(
                    'Someone else changed this contact while you were editing. Your changes are still here; reload the contact to see theirs.',
                    'iarf-network',
                ),
            );
            return;
        }
        if (result.code === 'contacts_address_unavailable') {
            setFieldError('emails', { message: result.message });
            return;
        }
        const field = SERVER_FIELDS[result.field.split('.')[0]];
        if (field && FIELDS_WITH_ERROR_LINE.has(field)) {
            setFieldError(field, { message: result.message });
            setFailure(__('Some details need another look.', 'iarf-network'));
            return;
        }
        setFailure(result.message);
    };

    const save = useMutation({
        mutationFn: async (values: ContactFormValues) => {
            if (opened) {
                const patch = buildContactPatch(original, values, locked);
                if (Object.keys(patch).length === 0)
                    return { id: opened.id, unchanged: true as const };
                const saved = await updateContact(groupId, opened.id, opened.revision, patch);
                return { id: saved.id, unchanged: false as const };
            }
            return createContact(
                groupId,
                buildContactCreate(values, defaultLevel(ranked, values.kind)?.id ?? null),
                key,
            );
        },
        onSuccess: (result) => {
            setFailure('');
            void refresh();
            if ('visible' in result && !result.visible) {
                showNotice(
                    result.notice ||
                        __(
                            'The contact was saved, but this group keeps it from you.',
                            'iarf-network',
                        ),
                );
                navigate(listPath);
                return;
            }
            navigate(`${base}/${result.id}`);
        },
        onError: (error, values) => applyFailure(error, values),
    });

    const onSubmit = handleSubmit(
        async (values) => {
            // A name typed but not picked would be dropped from the save. Refuse it, and say so at each field.
            const unpicked = values.affiliations.flatMap((row, index) =>
                (row.pending ?? '').trim() ? [index] : [],
            );
            if (unpicked.length > 0 || parentTyped.trim()) {
                const message = __(
                    'Pick a name from the list before saving, or clear the field.',
                    'iarf-network',
                );
                for (const index of unpicked)
                    setFieldError(`affiliations.${index}.pending`, { type: 'manual', message });
                if (parentTyped.trim()) setFieldError('parent', { type: 'manual', message });
                setFailure(__('Some details need another look.', 'iarf-network'));
                return;
            }
            if (![leadName.allows(), knownName.allows()].every(Boolean)) {
                setFailure(__('Some details need another look.', 'iarf-network'));
                return;
            }
            const next = { ...values, level };
            if (
                record &&
                levelRank(next.level, ranked) < recordRank &&
                !(await confirmDialog({
                    title: __('Let more people in?', 'iarf-network'),
                    message: widenWarning(),
                    confirmLabel: __('Save', 'iarf-network'),
                }))
            )
                return;
            save.mutate(next);
        },
        () => setFailure(__('Some details need another look.', 'iarf-network')),
    );

    const otherKind: ContactKind = kind === 'person' ? 'organisation' : 'person';
    const ordinaryLabels = plainLabels(labels);
    const emailError =
        (errors.emails?.message as string | undefined) ||
        (duplicates.unavailable
            ? __('This address cannot be added to this group’s contacts.', 'iarf-network')
            : undefined);

    return (
        <form onSubmit={onSubmit} noValidate className="px-4 pb-10 pt-3 md:px-6 md:pt-5">
            <BackLink
                to={onCancelPath}
                label={
                    record
                        ? __('Back to the contact', 'iarf-network')
                        : __('All contacts', 'iarf-network')
                }
            />
            <h2 className="mb-5 mt-2 text-2xl font-semibold text-gray-900">
                {record
                    ? sprintf(
                          /* translators: %s: a contact's name. */
                          __('Edit %s', 'iarf-network'),
                          record.display_name,
                      )
                    : __('New contact', 'iarf-network')}
            </h2>
            {owned.length > 0 && (
                <div className="mb-5">
                    <InlineNotice>
                        {writesThrough
                            ? sprintf(
                                  /* translators: %s: the name of a source of official records, such as "IARF records". */
                                  __(
                                      'This record is kept in step with %s. Changes to its name and contact details are saved there too, so every group that holds it sees them. Everything else is the group’s own.',
                                      'iarf-network',
                                  ),
                                  providerName,
                              )
                            : __(
                                  'Some details are kept in step with the official record. They are shown here and changed at the source; everything else is the group’s own.',
                                  'iarf-network',
                              )}
                    </InlineNotice>
                </div>
            )}

            <Group title={__('Who', 'iarf-network')}>
                {creating && (
                    <fieldset>
                        <legend className={labelClass}>{__('This is', 'iarf-network')}</legend>
                        <div className="mt-1.5 flex gap-5">
                            {(['person', 'organisation'] as const).map((value) => (
                                <label
                                    key={value}
                                    className="flex min-h-[2.75rem] items-center gap-2 text-sm text-gray-800 md:min-h-0"
                                >
                                    <input
                                        type="radio"
                                        value={value}
                                        {...register('kind')}
                                        className="h-4 w-4 text-primary"
                                    />
                                    {value === 'person'
                                        ? __('A person', 'iarf-network')
                                        : __('An organisation', 'iarf-network')}
                                </label>
                            ))}
                        </div>
                    </fieldset>
                )}
                <Field
                    label={__('Name', 'iarf-network')}
                    htmlFor={ids.name}
                    error={errors.display_name?.message}
                    hint={
                        owns('display_name')
                            ? __('From the official record.', 'iarf-network')
                            : undefined
                    }
                >
                    <input
                        type="text"
                        id={ids.name}
                        autoComplete="off"
                        readOnly={owns('display_name')}
                        aria-invalid={!!errors.display_name}
                        maxLength={255}
                        {...register('display_name')}
                        className={`${inputClass} read-only:bg-gray-50 read-only:text-gray-700`}
                    />
                </Field>
                <Field
                    label={__('Sort as', 'iarf-network')}
                    htmlFor={ids.sortName}
                    hint={__('For example the family name first', 'iarf-network')}
                    error={errors.sort_name?.message}
                >
                    <input
                        type="text"
                        id={ids.sortName}
                        autoComplete="off"
                        maxLength={190}
                        {...register('sort_name')}
                        className={inputClass}
                    />
                </Field>
                {ranked.length > 0 && (
                    <SensitivityControl
                        legend={__('Sensitivity', 'iarf-network')}
                        choices={levelChoices(ranked, floor)}
                        value={level}
                        onChange={(id) => {
                            setLevelTouched(true);
                            setValue('level', id, { shouldDirty: true });
                        }}
                        description={levelDescription(
                            levelLabel,
                            ranked,
                            labelPeople,
                            currentUserId,
                        )}
                        hint={levelHint}
                        error={errors.level?.message}
                    />
                )}
                {creating && <ContactMatches matches={duplicates.matches} />}
            </Group>

            <Group
                title={
                    kind === 'person'
                        ? __('Role and organisation', 'iarf-network')
                        : __('People and parent organisation', 'iarf-network')
                }
            >
                {officialAffiliations.length > 0 && (
                    <ul
                        className="space-y-1 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm"
                        style={{ listStyle: 'none', margin: 0 }}
                    >
                        {officialAffiliations.map((affiliation) => (
                            <li key={affiliation.id} className="text-gray-800">
                                {
                                    (kind === 'person'
                                        ? affiliation.organisation
                                        : affiliation.person
                                    ).display_name
                                }
                                {affiliation.role_title && `, ${affiliation.role_title}`}
                                <span className="ml-2 text-xs text-gray-500">
                                    {__('from the official record', 'iarf-network')}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
                {affiliationRows.fields.map((row, index) => (
                    <div key={row.id} className="space-y-2 rounded-lg border border-gray-200 p-3">
                        <Controller
                            control={control}
                            name={`affiliations.${index}.other`}
                            render={({ field }) => (
                                <div>
                                    <p className={labelClass}>
                                        {kind === 'person'
                                            ? __('Organisation', 'iarf-network')
                                            : __('Person', 'iarf-network')}
                                    </p>
                                    <div className="mt-1">
                                        <ContactSearchPicker
                                            groupId={groupId}
                                            kind={otherKind}
                                            label={
                                                kind === 'person'
                                                    ? __('Organisation', 'iarf-network')
                                                    : __('Person', 'iarf-network')
                                            }
                                            value={field.value ? { existing: field.value } : null}
                                            onChange={(value) =>
                                                field.onChange(
                                                    value && 'existing' in value
                                                        ? value.existing
                                                        : null,
                                                )
                                            }
                                            excludeId={record?.id}
                                            onTypedChange={(typed) => {
                                                setValue(`affiliations.${index}.pending`, typed);
                                                clearErrors(`affiliations.${index}.pending`);
                                            }}
                                            error={errors.affiliations?.[index]?.pending?.message}
                                        />
                                    </div>
                                </div>
                            )}
                        />
                        <div className="flex flex-wrap items-end gap-3">
                            <label className="min-w-[12rem] flex-1">
                                <span className={labelClass}>{__('Role', 'iarf-network')}</span>
                                <input
                                    autoComplete="off"
                                    type="text"
                                    {...register(`affiliations.${index}.role_title`)}
                                    className={`mt-1 ${inputClass}`}
                                />
                            </label>
                            <label className="flex min-h-[2.75rem] items-center gap-2 text-sm text-gray-800">
                                <input
                                    type="checkbox"
                                    {...register(`affiliations.${index}.is_current`)}
                                    className="h-4 w-4 rounded text-primary"
                                />
                                {__('Current', 'iarf-network')}
                            </label>
                            <button
                                type="button"
                                onClick={() => affiliationRows.remove(index)}
                                className="min-h-[2.75rem] text-sm text-gray-600 hover:text-red-700"
                            >
                                {__('Remove', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                ))}
                <AddButton
                    label={
                        kind === 'person'
                            ? __('Add an organisation', 'iarf-network')
                            : __('Add a person', 'iarf-network')
                    }
                    onClick={() =>
                        affiliationRows.append({
                            other: null,
                            role_title: '',
                            is_current: true,
                            note: '',
                        })
                    }
                />
                <FieldError message={errors.affiliations?.message as string | undefined} />
                {kind === 'organisation' && owns('parent_id') && (
                    <div>
                        <p className={labelClass}>{__('Part of', 'iarf-network')}</p>
                        <p className="mt-1 text-sm text-gray-800">
                            {record?.parent?.display_name || __('None', 'iarf-network')}
                        </p>
                        <p className={hintClass}>
                            {__('From the official record.', 'iarf-network')}
                        </p>
                    </div>
                )}
                {kind === 'organisation' && !owns('parent_id') && (
                    <Field
                        label={__('Part of', 'iarf-network')}
                        htmlFor={ids.parent}
                        error={errors.parent?.message as string | undefined}
                    >
                        <Controller
                            control={control}
                            name="parent"
                            render={({ field }) => (
                                <ContactSearchPicker
                                    groupId={groupId}
                                    kind="organisation"
                                    inputId={ids.parent}
                                    label={__('Part of', 'iarf-network')}
                                    value={field.value ? { existing: field.value } : null}
                                    onChange={(value) =>
                                        field.onChange(
                                            value && 'existing' in value ? value.existing : null,
                                        )
                                    }
                                    excludeId={record?.id}
                                    onTypedChange={(typed) => {
                                        setParentTyped(typed);
                                        clearErrors('parent');
                                    }}
                                />
                            )}
                        />
                    </Field>
                )}
            </Group>

            <Group title={__('Contact details', 'iarf-network')}>
                {record && owns('emails') ? (
                    <OfficialDetails
                        record={record}
                        owned={locked.filter((field) => field !== 'verified_month')}
                    />
                ) : (
                    <>
                        <div>
                            <p className={labelClass}>{__('Email addresses', 'iarf-network')}</p>
                            <div className="mt-1.5 space-y-2">
                                {emailRows.fields.map((row, index) => (
                                    <div key={row.id} className="flex flex-wrap items-center gap-2">
                                        <label className="min-w-[12rem] flex-[2]">
                                            <span className="sr-only">
                                                {__('Email address', 'iarf-network')}
                                            </span>
                                            <input
                                                autoComplete="off"
                                                type="email"
                                                inputMode="email"
                                                placeholder={__('name@example.org', 'iarf-network')}
                                                aria-invalid={!!errors.emails?.[index]?.email}
                                                maxLength={190}
                                                {...register(`emails.${index}.email`)}
                                                className={inputClass}
                                            />
                                        </label>
                                        <label className="min-w-[7rem] flex-1">
                                            <span className="sr-only">
                                                {__('Label', 'iarf-network')}
                                            </span>
                                            <input
                                                autoComplete="off"
                                                type="text"
                                                placeholder={__('Label, e.g. work', 'iarf-network')}
                                                {...register(`emails.${index}.label`)}
                                                className={inputClass}
                                            />
                                        </label>
                                        <Controller
                                            control={control}
                                            name={`emails.${index}.is_primary`}
                                            render={({ field }) => (
                                                <label className="flex min-h-[2.75rem] items-center gap-2 text-sm text-gray-800 md:min-h-0">
                                                    <input
                                                        type="radio"
                                                        name="primary-email"
                                                        checked={field.value}
                                                        onChange={() =>
                                                            getValues('emails').forEach(
                                                                (_row, other) =>
                                                                    setValue(
                                                                        `emails.${other}.is_primary`,
                                                                        other === index,
                                                                        {
                                                                            shouldDirty: true,
                                                                        },
                                                                    ),
                                                            )
                                                        }
                                                        className="h-4 w-4 text-primary"
                                                    />
                                                    {__('Primary', 'iarf-network')}
                                                </label>
                                            )}
                                        />
                                        <RemoveButton
                                            label={__('Remove this address', 'iarf-network')}
                                            onClick={() => emailRows.remove(index)}
                                        />
                                        <FieldError
                                            message={errors.emails?.[index]?.email?.message}
                                        />
                                    </div>
                                ))}
                                {writable.includes('emails') &&
                                emailRows.fields.length >= MAX_OFFICIAL_EMAILS ? (
                                    <p className={hintClass}>
                                        {sprintf(
                                            /* translators: %s: the name of a source of official records, such as "IARF records". */
                                            __(
                                                '%s keeps at most three email addresses for a record.',
                                                'iarf-network',
                                            ),
                                            providerName,
                                        )}
                                    </p>
                                ) : (
                                    <AddButton
                                        label={__('Add an email address', 'iarf-network')}
                                        onClick={() =>
                                            emailRows.append({
                                                email: '',
                                                label: '',
                                                is_primary: emailRows.fields.length === 0,
                                            })
                                        }
                                    />
                                )}
                                <FieldError message={emailError} />
                            </div>
                        </div>
                        <div>
                            <p className={labelClass}>{__('Phone numbers', 'iarf-network')}</p>
                            <div className="mt-1.5">
                                <TextRows
                                    name="phones"
                                    control={control}
                                    register={register}
                                    valueKey="number"
                                    valueLabel={__('Phone number', 'iarf-network')}
                                    addLabel={__('Add a phone number', 'iarf-network')}
                                    inputType="tel"
                                />
                            </div>
                        </div>
                        <Field
                            label={__('Website', 'iarf-network')}
                            htmlFor={ids.website}
                            error={errors.website?.message}
                        >
                            <input
                                autoComplete="off"
                                id={ids.website}
                                type="url"
                                inputMode="url"
                                maxLength={500}
                                {...register('website')}
                                className={inputClass}
                            />
                        </Field>
                        <div>
                            <p className={labelClass}>{__('Web profiles', 'iarf-network')}</p>
                            <div className="mt-1.5">
                                <TextRows
                                    name="web_profiles"
                                    control={control}
                                    register={register}
                                    valueKey="url"
                                    valueLabel={__('Web address', 'iarf-network')}
                                    addLabel={__('Add a web profile', 'iarf-network')}
                                    inputType="url"
                                />
                            </div>
                        </div>
                    </>
                )}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Field
                        label={__('Location', 'iarf-network')}
                        htmlFor={ids.location}
                        hint={__('A city or region', 'iarf-network')}
                    >
                        <input
                            autoComplete="off"
                            type="text"
                            id={ids.location}
                            maxLength={190}
                            {...register('location')}
                            className={inputClass}
                        />
                    </Field>
                    {!owns('country') && (
                        <Field
                            label={__('Country', 'iarf-network')}
                            htmlFor={ids.country}
                            error={errors.country?.message}
                        >
                            <input
                                autoComplete="off"
                                type="text"
                                id={ids.country}
                                maxLength={100}
                                {...register('country')}
                                className={inputClass}
                            />
                        </Field>
                    )}
                </div>
                {!owns('languages') && (
                    <Controller
                        control={control}
                        name="languages"
                        render={({ field }) => (
                            <LanguageTags value={field.value} onChange={field.onChange} />
                        )}
                    />
                )}
            </Group>

            <Group title={__('Working with them', 'iarf-network')}>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Field label={__('Stage', 'iarf-network')} htmlFor={ids.stage}>
                        <select id={ids.stage} {...register('stage')} className={inputClass}>
                            <option value="">{__('Not set', 'iarf-network')}</option>
                            {stages.map((stage) => (
                                <option key={stage.id} value={stage.id}>
                                    {stage.label}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <div>
                        <p className={labelClass}>{__('Lead', 'iarf-network')}</p>
                        <div className="mt-1">
                            <Controller
                                control={control}
                                name="lead_user_id"
                                render={({ field }) => (
                                    <MemberPicker
                                        groupId={groupId}
                                        single
                                        value={field.value ? [field.value] : []}
                                        people={people}
                                        currentUserId={currentUserId}
                                        label={__('Lead', 'iarf-network')}
                                        {...leadName.pickerProps}
                                        onChange={(value, person) => {
                                            rememberPerson(person);
                                            field.onChange(value[0] ?? null);
                                        }}
                                    />
                                )}
                            />
                        </div>
                        <FieldError message={errors.lead_user_id?.message} />
                    </div>
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-[1fr_12rem]">
                    <Field label={__('Next step', 'iarf-network')} htmlFor={ids.nextStep}>
                        <input
                            autoComplete="off"
                            type="text"
                            id={ids.nextStep}
                            maxLength={1000}
                            {...register('next_step')}
                            className={inputClass}
                        />
                    </Field>
                    <Field
                        label={__('Follow-up date', 'iarf-network')}
                        htmlFor={ids.due}
                        error={errors.next_step_due?.message}
                    >
                        <input
                            id={ids.due}
                            type="date"
                            {...register('next_step_due')}
                            className={inputClass}
                        />
                    </Field>
                </div>
                <div>
                    <p className={labelClass}>{__('Known by', 'iarf-network')}</p>
                    <div className="mt-1">
                        <Controller
                            control={control}
                            name="known_by"
                            render={({ field }) => (
                                <MemberPicker
                                    groupId={groupId}
                                    value={field.value}
                                    people={people}
                                    currentUserId={currentUserId}
                                    label={__('Members who know them', 'iarf-network')}
                                    {...knownName.pickerProps}
                                    onChange={(value, person) => {
                                        rememberPerson(person);
                                        field.onChange(value);
                                    }}
                                />
                            )}
                        />
                    </div>
                </div>
                <Field
                    label={__('How to contact them', 'iarf-network')}
                    htmlFor={ids.guidance}
                    hint={__('How they prefer to be contacted, and what to avoid', 'iarf-network')}
                >
                    <textarea
                        autoComplete="off"
                        id={ids.guidance}
                        rows={2}
                        maxLength={2000}
                        {...register('contact_guidance')}
                        className={textareaClass}
                    />
                </Field>
            </Group>

            <Group title={__('Notes', 'iarf-network')}>
                <label htmlFor={ids.notes} className="sr-only">
                    {__('Notes', 'iarf-network')}
                </label>
                <textarea
                    autoComplete="off"
                    id={ids.notes}
                    rows={6}
                    maxLength={20000}
                    {...register('notes')}
                    className={textareaClass}
                />
            </Group>

            <Group title={__('Labels', 'iarf-network')}>
                {ordinaryLabels.length === 0 && (
                    <p className="text-sm text-gray-500">
                        {__('This group has no labels yet.', 'iarf-network')}
                    </p>
                )}
                <Controller
                    control={control}
                    name="labels"
                    render={({ field }) => (
                        <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2">
                            {ordinaryLabels.map((label) => (
                                <label
                                    key={label.id}
                                    className="flex min-h-[2.75rem] items-center gap-2.5 text-sm text-gray-800 md:min-h-[2rem]"
                                >
                                    <input
                                        type="checkbox"
                                        className="h-4 w-4 rounded text-primary"
                                        checked={field.value.includes(label.id)}
                                        onChange={(event) =>
                                            field.onChange(
                                                event.target.checked
                                                    ? [...field.value, label.id]
                                                    : field.value.filter((id) => id !== label.id),
                                            )
                                        }
                                    />
                                    {label.label}
                                    {label.restricting && <LockMark label={labelLockText(label)} />}
                                </label>
                            ))}
                        </div>
                    )}
                />
                {rights.edit && (
                    <AddLabel
                        onAdded={(id) =>
                            setValue('labels', [...getValues('labels'), id], { shouldDirty: true })
                        }
                    />
                )}
            </Group>

            <Group title={__('Sources', 'iarf-network')}>
                <Field
                    label={__('Sources', 'iarf-network')}
                    htmlFor={ids.sources}
                    hint={__('Where the details come from, with a date', 'iarf-network')}
                >
                    <textarea
                        autoComplete="off"
                        id={ids.sources}
                        rows={2}
                        maxLength={2000}
                        {...register('sources')}
                        className={textareaClass}
                    />
                </Field>
                <Field
                    label={__('Details last checked', 'iarf-network')}
                    htmlFor={ids.verified}
                    className="sm:max-w-[14rem]"
                    hint={
                        owns('verified_month')
                            ? __('From the official record.', 'iarf-network')
                            : undefined
                    }
                >
                    <Controller
                        control={control}
                        name="verified_month"
                        render={({ field }) => (
                            <MonthYearSelect
                                id={ids.verified}
                                value={field.value}
                                disabled={owns('verified_month')}
                                className={`${inputClass} disabled:bg-gray-50 disabled:text-gray-700`}
                                onChange={field.onChange}
                            />
                        )}
                    />
                </Field>
            </Group>

            <div className="sticky bottom-0 -mx-4 mt-2 space-y-3 border-t border-gray-200 bg-white px-4 py-3 md:-mx-6 md:px-6">
                <div aria-live="assertive">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                </div>
                <div className="flex gap-2">
                    <Button
                        type="submit"
                        variant="primary"
                        disabled={save.isPending}
                        label={
                            save.isPending
                                ? __('Saving...', 'iarf-network')
                                : creating
                                  ? __('Add contact', 'iarf-network')
                                  : __('Save changes', 'iarf-network')
                        }
                    />
                    <Button
                        variant="ghost"
                        label={__('Cancel', 'iarf-network')}
                        onClick={async () => {
                            // A button that leaves by navigate() asks for itself.
                            if (!isDirty || (await confirmLeaving())) navigate(onCancelPath);
                        }}
                    />
                </div>
            </div>
        </form>
    );
}
