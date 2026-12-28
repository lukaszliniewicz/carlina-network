import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { useMutation } from '@tanstack/react-query';
import { createContactLabel, deleteContactLabel, updateContactLabel } from '@/api';
import type { ContactLabelCreateInput } from '@/api';
import type { ContactAudience, ContactLabel, ContactLabelRules, ContactPeople } from '@/api';
import { Button, Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import AudiencePicker from './AudiencePicker';
import { AUDIENCE_REFUSALS, isRefused, readContactFailure } from './contactErrors';
import { useContacts } from './contactsContext';
import {
    ErrorState,
    Field,
    FieldError,
    InlineNotice,
    LoadingText,
    LockMark,
    inputClass,
    ReloadFailure,
} from './contactUi';
import {
    includesSentence,
    isKeptLevel,
    levelDescription,
    plainLabels,
    rankedLabels,
} from './levels';
import { useContactLabels, useRefreshContacts } from './useContactsData';
import {
    EMPTY_AUDIENCE,
    describeAudience,
    isEmptyAudience,
    labelDeletionText,
    labelLockText,
    widenWarning,
    widensAudience,
} from './whoCanSee';

function LimitToggle({
    label,
    legend,
    action,
    value,
    onChange,
    people,
    error,
}: {
    label: string;
    legend: string;
    action: 'see' | 'edit';
    value: ContactAudience | null;
    onChange: (value: ContactAudience | null) => void;
    people: ContactPeople;
    error?: string;
}) {
    const { groupId, currentUserId } = useContacts();
    return (
        <div className="space-y-3">
            <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                <input
                    type="checkbox"
                    className="h-4 w-4 rounded text-primary"
                    checked={value !== null}
                    onChange={(event) =>
                        onChange(event.target.checked ? { ...EMPTY_AUDIENCE } : null)
                    }
                />
                {label}
            </label>
            {value && (
                <div className="ml-7 space-y-2">
                    <AudiencePicker
                        legend={legend}
                        action={action}
                        value={value}
                        onChange={onChange}
                        people={people}
                        groupId={groupId}
                        currentUserId={currentUserId}
                        error={error}
                    />
                    {isEmptyAudience(value) && (
                        <p className="text-sm text-gray-600">
                            {action === 'see'
                                ? __(
                                      'With nobody chosen, only managers can see them.',
                                      'iarf-network',
                                  )
                                : __(
                                      'With nobody chosen, only managers can edit them.',
                                      'iarf-network',
                                  )}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}

function LabelEditor({
    label,
    people,
    onClose,
}: {
    label: ContactLabel;
    people: ContactPeople;
    onClose: () => void;
}) {
    const { groupId, rights } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const nameId = useId();
    // The label as it was when the editor opened: the rules are compared with this copy, and its
    // revision is the one a save or a delete names, so a colleague's later change is not overwritten.
    const [opened] = useState(() => label);
    const [name, setName] = useState(opened.label);
    const [view, setView] = useState(opened.view);
    const [edit, setEdit] = useState(opened.edit);
    const [defaultPerson, setDefaultPerson] = useState(opened.default_person);
    const [defaultOrganisation, setDefaultOrganisation] = useState(opened.default_organisation);
    const [keptFromExternal, setKeptFromExternal] = useState(opened.kept_from_external);
    const [error, setError] = useState<{ field: string; message: string } | null>(null);

    const save = useMutation({
        mutationFn: (rules: ContactLabelRules) =>
            updateContactLabel(groupId, opened.id, opened.revision, rules),
        onSuccess: () => {
            void refresh();
            onClose();
        },
        onError: (failure) => {
            const result = readContactFailure(
                failure,
                __('The label could not be saved.', 'iarf-network'),
            );
            if (result.code === 'contacts_conflict') {
                void refresh();
                setError({
                    field: '',
                    message: __(
                        'Someone else changed this label meanwhile. Close it and open it again to see the current rules.',
                        'iarf-network',
                    ),
                });
            } else if (AUDIENCE_REFUSALS.has(result.code)) {
                setError({
                    field: result.field === 'edit' ? 'edit' : 'view',
                    message: result.message,
                });
            } else {
                setError({
                    field:
                        result.field === 'label' || result.code === 'contacts_label_exists'
                            ? 'label'
                            : '',
                    message: result.message,
                });
            }
        },
    });
    const remove = useMutation({
        mutationFn: () => deleteContactLabel(groupId, opened.id, opened.revision),
        onSuccess: () => {
            void refresh();
            onClose();
        },
        onError: (failure) =>
            toast.error(
                readContactFailure(failure, __('The label could not be deleted.', 'iarf-network'))
                    .message,
            ),
    });

    const submit = async () => {
        setError(null);
        const rules: ContactLabelRules = {};
        if (name.trim() !== opened.label) rules.label = name.trim();
        if (JSON.stringify(view) !== JSON.stringify(opened.view)) rules.view = view;
        if (JSON.stringify(edit) !== JSON.stringify(opened.edit)) rules.edit = edit;
        if (defaultPerson !== opened.default_person) rules.default_person = defaultPerson;
        if (defaultOrganisation !== opened.default_organisation)
            rules.default_organisation = defaultOrganisation;
        if (keptFromExternal !== opened.kept_from_external)
            rules.kept_from_external = keptFromExternal;
        if (Object.keys(rules).length === 0) {
            onClose();
            return;
        }
        if (
            (widensAudience(opened.view, view) || widensAudience(opened.edit, edit)) &&
            !(await confirmDialog({
                title: __('Let more people in?', 'iarf-network'),
                message: widenWarning(),
                confirmLabel: __('Save', 'iarf-network'),
            }))
        )
            return;
        save.mutate(rules);
    };

    return (
        <div className="space-y-4 border-t border-gray-200 bg-gray-50 px-4 py-4">
            <Field
                label={__('Name', 'iarf-network')}
                htmlFor={nameId}
                error={error?.field === 'label' ? error.message : undefined}
            >
                <input
                    type="text"
                    id={nameId}
                    value={name}
                    onChange={(event) => setName(event.target.value)}
                    className={inputClass}
                />
            </Field>
            <LimitToggle
                label={__('Only these people can see contacts with this label', 'iarf-network')}
                legend={__('Who can see contacts with this label', 'iarf-network')}
                action="see"
                value={view}
                onChange={setView}
                people={people}
                error={error?.field === 'view' ? error.message : undefined}
            />
            <LimitToggle
                label={__('Only these people can edit them', 'iarf-network')}
                legend={__('Who can edit contacts with this label', 'iarf-network')}
                action="edit"
                value={edit}
                onChange={setEdit}
                people={people}
                error={error?.field === 'edit' ? error.message : undefined}
            />
            <div className="space-y-1">
                <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                    <input
                        type="checkbox"
                        className="h-4 w-4 rounded text-primary"
                        checked={defaultPerson}
                        onChange={(event) => setDefaultPerson(event.target.checked)}
                    />
                    {__('Apply to every new person', 'iarf-network')}
                </label>
                <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                    <input
                        type="checkbox"
                        className="h-4 w-4 rounded text-primary"
                        checked={defaultOrganisation}
                        onChange={(event) => setDefaultOrganisation(event.target.checked)}
                    />
                    {__('Apply to every new organisation', 'iarf-network')}
                </label>
                {view && (
                    <p className="text-sm text-gray-600">
                        {__(
                            'Because this label limits who can see, new contacts it is applied to start limited too.',
                            'iarf-network',
                        )}
                    </p>
                )}
            </div>
            <KeptFromExternal
                value={keptFromExternal}
                onChange={setKeptFromExternal}
                editable={rights.settings}
            />
            {error?.field === '' && <InlineNotice tone="error">{error.message}</InlineNotice>}
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    variant="primary"
                    label={__('Save', 'iarf-network')}
                    disabled={save.isPending}
                    onClick={() => void submit()}
                />
                <Button variant="ghost" label={__('Cancel', 'iarf-network')} onClick={onClose} />
                {/* Deleting a kept label opens its contacts to agents, so it stays with group admins. */}
                {(rights.settings || !label.kept_from_external) && (
                    <Button
                        variant="danger"
                        className="ml-auto"
                        label={__('Delete label', 'iarf-network')}
                        disabled={remove.isPending}
                        onClick={async () => {
                            if (
                                await confirmDialog({
                                    title: __('Delete this label?', 'iarf-network'),
                                    message: labelDeletionText(label),
                                    confirmLabel: __('Delete label', 'iarf-network'),
                                    tone: 'danger',
                                })
                            )
                                remove.mutate();
                        }}
                    />
                )}
            </div>
        </div>
    );
}

function KeptFromExternal({
    value,
    onChange,
    editable,
}: {
    value: boolean;
    onChange: (value: boolean) => void;
    editable: boolean;
}) {
    return (
        <div>
            <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                <input
                    type="checkbox"
                    className="h-4 w-4 rounded text-primary"
                    checked={value}
                    disabled={!editable}
                    onChange={(event) => onChange(event.target.checked)}
                />
                {__('Keep from agents and connected apps', 'iarf-network')}
            </label>
            {!editable && (
                <p className="ml-7 text-xs text-gray-500">
                    {__('Only a group admin can change this.', 'iarf-network')}
                </p>
            )}
        </div>
    );
}

function AddLabelForm() {
    const { groupId } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const id = useId();
    const [text, setText] = useState('');
    const [error, setError] = useState('');
    const add = useMutation({
        mutationFn: (label: string) => createContactLabel(groupId, { label }),
        onSuccess: () => {
            setText('');
            setError('');
            void refresh();
        },
        onError: (failure) =>
            setError(
                readContactFailure(failure, __('The label could not be added.', 'iarf-network'))
                    .message,
            ),
    });
    return (
        <form
            className="flex flex-wrap items-end gap-2"
            onSubmit={(event) => {
                event.preventDefault();
                if (text.trim()) add.mutate(text.trim());
            }}
        >
            <div className="min-w-[12rem] flex-1">
                <label htmlFor={id} className="block text-sm font-medium text-gray-700">
                    {__('New label', 'iarf-network')}
                </label>
                <input
                    type="text"
                    id={id}
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    className={`mt-1 ${inputClass}`}
                />
            </div>
            <Button
                type="submit"
                label={__('Add label', 'iarf-network')}
                disabled={add.isPending}
            />
            <FieldError message={error} />
        </form>
    );
}

/** One label in a list: its name, what it does, how many contacts carry it, and its editor. */
function LabelRow({
    label,
    detail,
    lock,
    people,
    expanded,
    onToggle,
}: {
    label: ContactLabel;
    detail: string;
    lock?: ReactNode;
    people: ContactPeople;
    expanded: boolean;
    onToggle?: () => void;
}) {
    const row = (
        <>
            <span className="min-w-0 flex-1">
                <span className="flex items-center gap-2 text-sm font-medium text-gray-900">
                    {label.label}
                    {lock}
                </span>
                {detail && <span className="block text-xs text-gray-500">{detail}</span>}
            </span>
            <span className="shrink-0 text-xs text-gray-500">
                {sprintf(
                    /* translators: %d: number of contacts with a label. */
                    _n('%d contact', '%d contacts', label.count, 'iarf-network'),
                    label.count,
                )}
            </span>
        </>
    );
    return (
        <li>
            {onToggle ? (
                <button
                    type="button"
                    aria-expanded={expanded}
                    onClick={onToggle}
                    className="flex min-h-[3rem] w-full items-center gap-3 px-4 py-2.5 text-left hover:bg-gray-50"
                >
                    {row}
                </button>
            ) : (
                <div className="flex min-h-[3rem] items-center gap-3 px-4 py-2.5">{row}</div>
            )}
            {expanded && onToggle && (
                <LabelEditor label={label} people={people} onClose={onToggle} />
            )}
        </li>
    );
}

const listClass = 'divide-y divide-gray-200 rounded-lg border border-gray-200 bg-white';

/**
 * Restricted and Confidential, seen by managers only until someone is named. Only a group admin
 * may keep a label from agents, so a manager's Confidential starts without that and says so.
 */
function useAddLevels(onAdded: (restrictedId: number) => void) {
    const { groupId, rights } = useContacts();
    const refresh = useRefreshContacts(groupId);
    return useMutation({
        // The panel shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: async () => {
            const restricted = await createContactLabel(groupId, {
                label: _x('Restricted', 'sensitivity level', 'iarf-network'),
                rank: 1,
                view: { ...EMPTY_AUDIENCE },
            });
            const confidential: ContactLabelCreateInput = {
                label: _x('Confidential', 'sensitivity level', 'iarf-network'),
                rank: 2,
                view: { ...EMPTY_AUDIENCE },
                edit: { ...EMPTY_AUDIENCE },
            };
            if (rights.settings) confidential.kept_from_external = true;
            try {
                await createContactLabel(groupId, confidential);
            } catch (error) {
                return { restricted, failure: error };
            }
            return { restricted, failure: null };
        },
        onSettled: () => void refresh(),
        onSuccess: ({ restricted }) => onAdded(restricted.id),
    });
}

function SensitivityLevels({
    items,
    people,
    open,
    setOpen,
}: {
    items: ContactLabel[];
    people: ContactPeople;
    open: number;
    setOpen: (id: number) => void;
}) {
    const { rights, currentUserId } = useContacts();
    const headingId = useId();
    const ranked = rankedLabels(items);
    const add = useAddLevels(setOpen);
    const outcome = add.data;
    const keptLater =
        outcome && !outcome.failure && !rights.settings
            ? sprintf(
                  /* translators: %s: the name of a sensitivity level, e.g. "Confidential". */
                  __(
                      'A group admin can keep %s from agents and connected apps by opening it here.',
                      'iarf-network',
                  ),
                  _x('Confidential', 'sensitivity level', 'iarf-network'),
              )
            : '';
    const failure = add.isError
        ? readContactFailure(
              add.error,
              __('The sensitivity levels could not be added.', 'iarf-network'),
          ).message
        : outcome?.failure
          ? sprintf(
                /* translators: 1: a sensitivity level that was added, 2: one that was not, 3: the reason. */
                __('%1$s was added, but %2$s could not be. %3$s', 'iarf-network'),
                _x('Restricted', 'sensitivity level', 'iarf-network'),
                _x('Confidential', 'sensitivity level', 'iarf-network'),
                readContactFailure(outcome.failure, '').message,
            )
          : '';

    return (
        <section className="space-y-3" aria-labelledby={headingId}>
            <div className="max-w-2xl space-y-1">
                <Heading as="h3" size="card" id={headingId} className="text-gray-900">
                    {__('Sensitivity levels', 'iarf-network')}
                </Heading>
                {ranked.length === 0 ? (
                    <p className="text-sm leading-relaxed text-gray-600">
                        {__(
                            'A sensitivity level limits who can see a contact or a history entry, and each level includes the ones below it.',
                            'iarf-network',
                        )}{' '}
                        {rights.loosen
                            ? __(
                                  'Adding them creates Restricted and Confidential, seen only by managers until you name people.',
                                  'iarf-network',
                              )
                            : __('A manager can add them.', 'iarf-network')}
                    </p>
                ) : (
                    ranked.length > 1 && (
                        <p className="text-sm leading-relaxed text-gray-600">
                            {includesSentence(ranked[0].label, ranked[1].label)}
                        </p>
                    )
                )}
            </div>
            {ranked.length === 0 && rights.loosen && (
                <Button
                    label={
                        add.isPending
                            ? __('Adding...', 'iarf-network')
                            : __('Add sensitivity levels', 'iarf-network')
                    }
                    disabled={add.isPending}
                    onClick={() => add.mutate()}
                />
            )}
            {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
            {keptLater && <InlineNotice>{keptLater}</InlineNotice>}
            {ranked.length > 0 && (
                <ul className={listClass}>
                    {ranked.map((label) => (
                        <LabelRow
                            key={label.id}
                            label={label}
                            detail={levelDescription(label, ranked, people, currentUserId)}
                            lock={
                                isKeptLevel(label.rank, ranked) ? (
                                    <LockMark
                                        label={__(
                                            'Kept from agents and connected apps',
                                            'iarf-network',
                                        )}
                                    />
                                ) : undefined
                            }
                            people={people}
                            expanded={open === label.id}
                            onToggle={
                                rights.loosen
                                    ? () => setOpen(open === label.id ? 0 : label.id)
                                    : undefined
                            }
                        />
                    ))}
                </ul>
            )}
        </section>
    );
}

export default function ContactLabelsPage() {
    const { groupId, rights } = useContacts();
    const query = useContactLabels(groupId);
    const [open, setOpen] = useState(0);

    if (query.isLoading) return <LoadingText />;
    if (!query.data || isRefused(query.error))
        return (
            <ErrorState
                message={
                    readContactFailure(
                        query.error,
                        __('The labels could not be loaded.', 'iarf-network'),
                    ).message
                }
                onRetry={() => void query.refetch()}
            />
        );
    const { items, people } = query.data;
    const ordinary = plainLabels(items);
    return (
        <div className="space-y-8">
            {query.isError && (
                <ReloadFailure
                    message={
                        readContactFailure(
                            query.error,
                            __('The labels could not be loaded.', 'iarf-network'),
                        ).message
                    }
                    onRetry={() => void query.refetch()}
                />
            )}
            <SensitivityLevels items={items} people={people} open={open} setOpen={setOpen} />
            <section className="space-y-5 border-t border-gray-200 pt-6">
                <div className="max-w-2xl space-y-1">
                    <Heading as="h3" size="card" className="text-gray-900">
                        {__('Labels', 'iarf-network')}
                    </Heading>
                    <p className="text-sm leading-relaxed text-gray-600">
                        {__(
                            'Labels group contacts. A label can also limit who sees the contacts that carry it.',
                            'iarf-network',
                        )}
                    </p>
                </div>
                {ordinary.length === 0 ? (
                    <p className="text-sm text-gray-500">
                        {__('This group has no labels yet.', 'iarf-network')}
                    </p>
                ) : (
                    <ul className={listClass}>
                        {ordinary.map((label) => (
                            <LabelRow
                                key={label.id}
                                label={label}
                                detail={[
                                    label.view
                                        ? sprintf(
                                              /* translators: %s: a list of roles and member names. */
                                              __('Seen only by %s', 'iarf-network'),
                                              describeAudience(label.view, people),
                                          )
                                        : '',
                                    label.kept_from_external
                                        ? __('Kept from agents and connected apps', 'iarf-network')
                                        : '',
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                                lock={
                                    label.restricting ? (
                                        <LockMark label={labelLockText(label)} />
                                    ) : undefined
                                }
                                people={people}
                                expanded={open === label.id}
                                onToggle={
                                    rights.loosen
                                        ? () => setOpen(open === label.id ? 0 : label.id)
                                        : undefined
                                }
                            />
                        ))}
                    </ul>
                )}
                {rights.edit && <AddLabelForm />}
            </section>
        </div>
    );
}
