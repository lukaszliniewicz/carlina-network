import { useId, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { updateContact } from '@/api';
import type { ContactAudience, ContactRecord } from '@/api';
import { confirmDialog } from '@/shared/feedback';
import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import AudiencePicker from './AudiencePicker';
import { AUDIENCE_REFUSALS, readContactFailure } from './contactErrors';
import { useContacts } from './contactsContext';
import { InlineNotice, Section } from './contactUi';
import { useLevels } from './useLevels';
import { levelSentences } from './levels';
import { useRefreshContacts } from './useContactsData';
import { startingAudience, whoCanSeeSentences, widenWarning, widensAudience } from './whoCanSee';

function LimitChoice({
    label,
    value,
    onChange,
    canLift,
    saved,
    people,
    ...picker
}: {
    label: string;
    people: ContactRecord['people'];
    value: ContactAudience | null;
    onChange: (value: ContactAudience | null) => void;
    canLift: boolean;
    /** Whether the saved record already has this limit: only a saved limit can be lifted by a non-manager. */
    saved: boolean;
    legend: string;
    action: 'see' | 'edit';
    error?: string;
    lockedUsers: number[];
    note?: string;
}) {
    const { groupId, currentUserId } = useContacts();
    return (
        <div className="space-y-3">
            <label className="flex min-h-[2.75rem] items-center gap-3 text-sm text-gray-800 md:min-h-[2rem]">
                <input
                    type="checkbox"
                    className="h-4 w-4 rounded text-primary"
                    checked={value !== null}
                    disabled={saved && !canLift}
                    onChange={(event) =>
                        onChange(event.target.checked ? startingAudience(currentUserId) : null)
                    }
                />
                {label}
            </label>
            {value && (
                <div className="ml-7">
                    <AudiencePicker
                        {...picker}
                        value={value}
                        onChange={onChange}
                        people={people}
                        groupId={groupId}
                        currentUserId={currentUserId}
                    />
                </div>
            )}
        </div>
    );
}

function RestrictionEditor({ record, onDone }: { record: ContactRecord; onDone: () => void }) {
    const { groupId, currentUserId, rights } = useContacts();
    const refresh = useRefreshContacts(groupId);
    // The record as it was when the editor opened: the limits are compared with this copy, and its
    // revision is the one a save names, so a colleague's later limit is never overwritten by it.
    const [opened] = useState(() => record);
    const manager = record.can.loosen;
    const [view, setView] = useState<ContactAudience | null>(opened.restrictions.view);
    const [edit, setEdit] = useState<ContactAudience | null>(opened.restrictions.edit);
    const [error, setError] = useState<{ field: string; message: string } | null>(null);
    const locked = manager ? [] : [currentUserId];
    const savedView = opened.restrictions.view !== null;
    const savedEdit = opened.restrictions.edit !== null;

    const mutation = useMutation({
        mutationFn: (changes: NonNullable<Parameters<typeof updateContact>[3]['restrictions']>) =>
            updateContact(groupId, opened.id, opened.revision, { restrictions: changes }),
        onSuccess: () => {
            setError(null);
            void refresh();
            onDone();
        },
        onError: (failure) => {
            const result = readContactFailure(
                failure,
                __('The limit could not be saved.', 'iarf-network'),
            );
            if (result.status === 409) {
                void refresh();
                setError({
                    field: '',
                    message: __(
                        'Someone else changed this contact meanwhile. Close this and look again before limiting it.',
                        'iarf-network',
                    ),
                });
                return;
            }
            setError({
                field: AUDIENCE_REFUSALS.has(result.code) ? result.field || 'view' : '',
                message: result.message,
            });
        },
    });

    const save = async () => {
        const changes: { view?: ContactAudience | null; edit?: ContactAudience | null } = {};
        if (JSON.stringify(view) !== JSON.stringify(opened.restrictions.view)) changes.view = view;
        if (JSON.stringify(edit) !== JSON.stringify(opened.restrictions.edit)) changes.edit = edit;
        if (Object.keys(changes).length === 0) {
            onDone();
            return;
        }
        const widens =
            widensAudience(opened.restrictions.view, view) ||
            widensAudience(opened.restrictions.edit, edit);
        if (
            widens &&
            !(await confirmDialog({
                title: __('Let more people in?', 'iarf-network'),
                message: widenWarning(),
                confirmLabel: __('Save', 'iarf-network'),
            }))
        )
            return;
        mutation.mutate(changes);
    };

    const note = manager ? undefined : __('Only a manager can undo this.', 'iarf-network');
    const viewError =
        error && error.field !== 'edit' && error.field !== '' ? error.message : undefined;
    const editError = error && error.field === 'edit' ? error.message : undefined;

    return (
        <div className="mt-4 space-y-4 rounded-lg border border-gray-200 p-4">
            <LimitChoice
                label={__('Only some people can see this contact', 'iarf-network')}
                legend={__('Who can see this contact', 'iarf-network')}
                action="see"
                value={view}
                onChange={setView}
                canLift={manager}
                saved={savedView}
                people={record.people}
                lockedUsers={locked}
                note={savedView ? note : undefined}
                error={viewError}
            />
            <LimitChoice
                label={__('Only some people can edit this contact', 'iarf-network')}
                legend={__('Who can edit this contact', 'iarf-network')}
                action="edit"
                value={edit}
                onChange={setEdit}
                canLift={manager}
                saved={savedEdit}
                people={record.people}
                lockedUsers={locked}
                note={savedEdit ? note : undefined}
                error={editError}
            />
            {error && error.field === '' && (
                <InlineNotice tone="error">{error.message}</InlineNotice>
            )}
            {!rights.loosen && (
                <p className="text-xs text-gray-500">
                    {__('Group admins and contacts managers always keep access.', 'iarf-network')}
                </p>
            )}
            <div className="flex gap-2">
                <Button
                    variant="primary"
                    label={__('Save', 'iarf-network')}
                    disabled={mutation.isPending}
                    onClick={() => void save()}
                />
                <Button variant="ghost" label={__('Cancel', 'iarf-network')} onClick={onDone} />
            </div>
        </div>
    );
}

/** Always the last section of a record: who can see it, and the way to limit it further. */
export default function WhoCanSeeSection({ record }: { record: ContactRecord }) {
    const [open, setOpen] = useState(false);
    const panelId = useId();
    const { ranked } = useLevels();
    const sentences = whoCanSeeSentences(
        record.who_can_see,
        record.people,
        levelSentences(record.level, ranked),
    );
    const alreadyLimited = !!(record.restrictions.view || record.restrictions.edit);
    const canChange =
        record.can.restrict && !record.deleted_at && (record.can.loosen || !alreadyLimited);
    return (
        <Section title={__('Who can see this', 'iarf-network')}>
            <div className="space-y-1.5 text-sm leading-relaxed text-gray-700">
                {sentences.map((sentence) => (
                    <p key={sentence}>{sentence}</p>
                ))}
            </div>
            {record.can.restrict && alreadyLimited && !record.can.loosen && (
                <p className="mt-3 text-sm text-gray-600">
                    {__('Only a manager can change or lift this limit.', 'iarf-network')}
                </p>
            )}
            {canChange && (
                <div className="mt-3">
                    <button
                        type="button"
                        aria-expanded={open}
                        aria-controls={panelId}
                        onClick={() => setOpen((value) => !value)}
                        className="min-h-[2.75rem] text-sm font-medium text-primary hover:underline md:min-h-0"
                    >
                        {__('Limit who can see or edit this contact', 'iarf-network')}
                    </button>
                    <div id={panelId}>
                        {open && (
                            <RestrictionEditor record={record} onDone={() => setOpen(false)} />
                        )}
                    </div>
                </div>
            )}
        </Section>
    );
}
