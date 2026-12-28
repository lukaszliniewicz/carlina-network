import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Link } from 'react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    addStewardSharing,
    getStewardView,
    removeStewardSharing,
    searchStewardRecords,
} from '@/api';
import type { ContactKind, ContactProviderHit, ContactSharingRow, ContactStewardView } from '@/api';
import { Button, Heading, TextField } from '@/shared/components/ui';
import { countryName } from '@/shared/i18n/countryNames';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatCalendarDate } from './contactDates';
import { readContactFailure } from './contactErrors';
import { stewardKey, useContacts } from './contactsContext';
import { ErrorState, InlineNotice, LoadingText, inputClass, quietLinkClass } from './contactUi';
import { stewardStatusText } from './officialText';
import { useRefreshContacts } from './useContactsData';
import { confirmIncludeRecord, confirmRemoveFromGroup } from './officialConfirm';

type Change =
    | { kind: 'add'; hit: ContactProviderHit; mode: 'include' | 'exclude' | 'request' }
    | { kind: 'remove'; sharingId: number };

interface HitAction {
    state: string;
    buttons: Array<{ label: string; change: Change; quiet?: boolean }>;
    note: string;
}

/** What a hit is to this group now, and what this reader may do about it. */
function hitAction(
    hit: ContactProviderHit,
    role: ContactStewardView['role'],
    mayShare: boolean,
    mayRemove: (sharingId: number) => boolean,
): HitAction {
    const group = hit.group;
    const sharing = group?.sharing ?? '';
    const sharingId = group?.sharing_id ?? 0;
    // A steward leaves member and individual records to site administrators, except to ask,
    // unless the group lets its stewards share them.
    const locked = role === 'steward' && hit.admin_only && !mayShare;
    const lockedNote = __(
        'Only a site administrator can change how this record is shared.',
        'iarf-network',
    );
    const remove = (label: string, quiet = true) => ({
        label,
        change: { kind: 'remove' as const, sharingId },
        quiet,
    });
    const add = (label: string, mode: 'include' | 'exclude' | 'request', quiet = false) => ({
        label,
        change: { kind: 'add' as const, hit, mode },
        quiet,
    });

    if (sharing === 'request')
        return {
            state: __('Asked for', 'iarf-network'),
            buttons: [remove(__('Withdraw request', 'iarf-network'))],
            note: __('Waiting for a site administrator.', 'iarf-network'),
        };
    if (sharing === 'declined')
        return {
            state: __('Declined', 'iarf-network'),
            buttons: locked
                ? [add(__('Ask again', 'iarf-network'), 'request', true)]
                : [add(__('Include', 'iarf-network'), 'include')],
            note: '',
        };
    // A site administrator's exclude of a member or individual record stays theirs.
    const fixed = locked || !mayRemove(sharingId);
    if (sharing === 'include')
        return {
            state: __('Included', 'iarf-network'),
            buttons: fixed ? [] : [remove(__('Stop including', 'iarf-network'))],
            note: fixed ? lockedNote : '',
        };
    if (sharing === 'exclude')
        return {
            state: __('Kept out', 'iarf-network'),
            buttons: fixed ? [] : [remove(__('Let it back in', 'iarf-network'))],
            note: fixed ? lockedNote : '',
        };
    if (group?.held)
        return {
            state: __('In the group', 'iarf-network'),
            buttons: locked ? [] : [add(__('Keep out', 'iarf-network'), 'exclude', true)],
            note: locked ? lockedNote : '',
        };
    if (locked)
        return {
            state: '',
            buttons: [add(__('Ask to include', 'iarf-network'), 'request')],
            note: __(
                'A member or individual record: a site administrator decides whether the group holds it.',
                'iarf-network',
            ),
        };
    return { state: '', buttons: [add(__('Include', 'iarf-network'), 'include')], note: '' };
}

function Part({
    title,
    intro,
    children,
}: {
    title: string;
    intro?: ReactNode;
    children: ReactNode;
}) {
    const id = useId();
    return (
        <section
            aria-labelledby={id}
            className="flex flex-col gap-3 border-t border-gray-200 py-6 first:border-t-0 first:pt-0"
        >
            <div className="flex flex-col gap-1">
                <Heading as="h4" size="body" weight="bold" id={id}>
                    {title}
                </Heading>
                {intro && (
                    <p className="max-w-2xl text-sm leading-relaxed text-gray-600">{intro}</p>
                )}
            </div>
            {children}
        </section>
    );
}

/** Who did it and when, for a row of the lists below. */
function rowFacts(row: ContactSharingRow): string {
    const by = row.mode === 'declined' ? row.decided_by : row.created_by;
    const at = row.mode === 'declined' ? row.decided_at : row.created_at;
    const when = at ? formatCalendarDate(at, 'long') : '';
    if (row.mode === 'request')
        return by
            ? sprintf(
                  /* translators: 1: a person's name, 2: a date. */
                  __('Asked by %1$s on %2$s', 'iarf-network'),
                  by.name,
                  when,
              )
            : '';
    if (row.mode === 'declined')
        return by
            ? sprintf(
                  /* translators: 1: a person's name, 2: a date. */
                  __('Declined by %1$s on %2$s', 'iarf-network'),
                  by.name,
                  when,
              )
            : '';
    const line = by
        ? sprintf(
              /* translators: 1: a person's name, 2: a date. */
              __('By %1$s on %2$s', 'iarf-network'),
              by.name,
              when,
          )
        : '';
    if (!row.steward_shared || row.reviewed_at) return line;
    const waiting = __('Not yet reviewed by a site administrator', 'iarf-network');
    return line ? `${line} · ${waiting}` : waiting;
}

function RowList({
    rows,
    label,
    action,
    busy,
    onRemove,
}: {
    rows: ContactSharingRow[];
    label: string;
    action: (row: ContactSharingRow) => string;
    busy: boolean;
    onRemove: (row: ContactSharingRow) => void;
}) {
    const { base } = useContacts();
    return (
        <ul
            aria-label={label}
            className="divide-y divide-gray-200 border-y border-gray-200"
            style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
        >
            {rows.map((row) => {
                const actionLabel = action(row);
                const facts = rowFacts(row);
                return (
                    <li
                        key={row.id}
                        className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm"
                    >
                        <span className="min-w-0">
                            <span className="block text-gray-900">
                                {row.contact_id ? (
                                    <Link
                                        to={`${base}/${row.contact_id}`}
                                        className={quietLinkClass}
                                    >
                                        {row.display_name}
                                    </Link>
                                ) : (
                                    row.display_name || `${row.type} ${row.external_id}`
                                )}
                            </span>
                            {facts && <span className="block text-xs text-gray-500">{facts}</span>}
                        </span>
                        {actionLabel && (
                            <Button
                                size="sm"
                                variant="ghost"
                                label={actionLabel}
                                disabled={busy}
                                onClick={() => onRemove(row)}
                            />
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

export default function ContactOfficialPage() {
    const { groupId, base } = useContacts();
    const queryClient = useQueryClient();
    const refreshContacts = useRefreshContacts(groupId);
    const view = useQuery({
        queryKey: stewardKey(groupId),
        queryFn: () => getStewardView(groupId),
        staleTime: 0,
    });
    const [text, setText] = useState('');
    const [kind, setKind] = useState<'' | ContactKind>('');
    const [hits, setHits] = useState<ContactProviderHit[] | null>(null);
    const [failure, setFailure] = useState('');
    const [done, setDone] = useState('');
    const steward = view.data?.role === 'steward';
    const mayShare = view.data?.may_share_admin_only === true;

    const search = useMutation({
        mutationFn: () => searchStewardRecords(groupId, { text: text.trim(), kind }),
        onSuccess: (result) => {
            setFailure('');
            setHits(result);
        },
        onError: (error) =>
            setFailure(readContactFailure(error, __('The search failed.', 'iarf-network')).message),
    });
    const change = useMutation({
        mutationFn: (next: Change) =>
            next.kind === 'remove'
                ? removeStewardSharing(groupId, next.sharingId)
                : addStewardSharing(groupId, {
                      type: next.hit.type,
                      external_id: next.hit.id,
                      mode: next.mode,
                  }),
        onSuccess: (next, request) => {
            setFailure('');
            queryClient.setQueryData(stewardKey(groupId), next);
            void refreshContacts();
            if (request.kind === 'add')
                setDone(
                    request.mode === 'request'
                        ? __(
                              'Asked. A site administrator will see the request in Admin > Contacts.',
                              'iarf-network',
                          )
                        : request.mode === 'include' && request.hit.admin_only && steward
                          ? __(
                                'Included. The record appears in the group’s contacts within a minute or two, and site administrators are told.',
                                'iarf-network',
                            )
                          : request.mode === 'include'
                            ? __(
                                  'Included. The record appears in the group’s contacts within a minute or two.',
                                  'iarf-network',
                              )
                            : __(
                                  'Kept out. The group’s copy goes to the trash as no longer shared.',
                                  'iarf-network',
                              ),
                );
            else setDone('');
            if (text.trim().length >= 2 && hits !== null) search.mutate();
        },
        onError: (error) =>
            setFailure(
                readContactFailure(error, __('The change could not be saved.', 'iarf-network'))
                    .message,
            ),
    });

    if (view.isLoading) return <LoadingText />;
    if (view.isError || !view.data)
        return (
            <ErrorState
                message={
                    readContactFailure(
                        view.error,
                        __('The official records could not be loaded.', 'iarf-network'),
                    ).message
                }
                onRetry={() => void view.refetch()}
            />
        );

    const data = view.data;
    const provider = data.provider_name;
    const rows = (mode: ContactSharingRow['mode']) =>
        data.sharing.filter((row) => row.mode === mode);
    const requests = rows('request');
    const declined = rows('declined');
    const included = rows('include');
    const excluded = rows('exclude');
    // A steward cannot undo a site administrator's choice about a member or individual record,
    // unless the group lets its stewards share those records; even then a site administrator's
    // exclude of one stays theirs. The server says so per row (can_remove).
    const mayUndo = (row: ContactSharingRow) =>
        row.can_remove ?? (!steward || mayShare || row.admin_only === false);
    const mayRemoveId = (sharingId: number) => {
        const row = data.sharing.find((item) => item.id === sharingId);
        return row ? mayUndo(row) : true;
    };
    // Taking a record out of the group, or opening it to more people, is asked about first. Withdrawing
    // a request the steward made takes nothing out of the group, so it is not asked about.
    const askThenChange = async (next: Change) => {
        const row =
            next.kind === 'remove' ? data.sharing.find((item) => item.id === next.sharingId) : null;
        const sure =
            next.kind === 'remove'
                ? row?.mode === 'request' || (await confirmRemoveFromGroup(provider))
                : next.mode === 'include'
                  ? await confirmIncludeRecord()
                  : true;
        if (sure) change.mutate(next);
    };
    const removeRow = (row: ContactSharingRow) =>
        askThenChange({ kind: 'remove', sharingId: row.id });

    return (
        <div>
            <div className="mb-6 flex flex-col gap-1.5">
                <Heading as="h3" size="card" weight="bold">
                    {provider}
                </Heading>
                <p className="max-w-2xl text-sm leading-relaxed text-gray-600">
                    {steward && mayShare
                        ? sprintf(
                              /* translators: %s: the name of a source of official records, such as "IARF records". */
                              __(
                                  'This group holds records from %s, chosen by category. As a steward you can bring in another record or keep one out, members’ and individuals’ records included. Site administrators are told when you include one of those.',
                                  'iarf-network',
                              ),
                              provider,
                          )
                        : steward
                          ? sprintf(
                                /* translators: %s: the name of a source of official records, such as "IARF records". */
                                __(
                                    'This group holds records from %s, chosen by category. As a steward you can bring in another record, keep one out, and ask a site administrator about member and individual records.',
                                    'iarf-network',
                                ),
                                provider,
                            )
                          : sprintf(
                                /* translators: %s: the name of a source of official records, such as "IARF records". */
                                __(
                                    'This group holds records from %s, chosen by category. As a site administrator you can bring in or keep out any record here; the categories and stewards are in Admin > Contacts.',
                                    'iarf-network',
                                ),
                                provider,
                            )}
                </p>
                <p className="text-sm text-gray-800">
                    {sprintf(
                        /* translators: 1: a number of records, 2: the name of a source of official records. */
                        _n(
                            '%1$d record from %2$s is in the group.',
                            '%1$d records from %2$s are in the group.',
                            data.counts.linked,
                            'iarf-network',
                        ),
                        data.counts.linked,
                        provider,
                    )}{' '}
                    <span className="text-gray-600">{stewardStatusText(data)}</span>
                </p>
                {data.writable && (
                    <p className="max-w-2xl text-sm leading-relaxed text-gray-600">
                        {sprintf(
                            /* translators: %s: the name of a source of official records, such as "IARF records". */
                            __(
                                'To join a record the group already has to %s, or to add it there, open the record and choose from its menu.',
                                'iarf-network',
                            ),
                            provider,
                        )}
                    </p>
                )}
            </div>

            <Part
                title={__('Find a record', 'iarf-network')}
                intro={
                    steward
                        ? __(
                              'You see names, organisations and countries. Email addresses stay with site administrators.',
                              'iarf-network',
                          )
                        : undefined
                }
            >
                <form
                    noValidate
                    role="search"
                    className="flex max-w-3xl flex-wrap items-end gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (text.trim().length < 2) {
                            setFailure(__('Type at least two characters.', 'iarf-network'));
                            return;
                        }
                        setDone('');
                        search.mutate();
                    }}
                >
                    <div className="min-w-[14rem] flex-1">
                        <TextField
                            type="search"
                            value={text}
                            onChange={(event) => setText(event.target.value)}
                            placeholder={sprintf(
                                /* translators: %s: the name of a source of official records. */
                                __('Find in %s by name', 'iarf-network'),
                                provider,
                            )}
                            aria-label={__('Find a record by name', 'iarf-network')}
                            icon="search"
                            fieldSize="sm"
                        />
                    </div>
                    <div className="w-full sm:w-52">
                        <select
                            value={kind}
                            onChange={(event) => setKind(event.target.value as '' | ContactKind)}
                            aria-label={__('People or organisations', 'iarf-network')}
                            className={inputClass}
                        >
                            <option value="">
                                {__('People and organisations', 'iarf-network')}
                            </option>
                            <option value="person">{__('People', 'iarf-network')}</option>
                            <option value="organisation">
                                {__('Organisations', 'iarf-network')}
                            </option>
                        </select>
                    </div>
                    <Button
                        type="submit"
                        variant="soft"
                        label={
                            search.isPending
                                ? __('Searching...', 'iarf-network')
                                : __('Search', 'iarf-network')
                        }
                        disabled={search.isPending}
                    />
                </form>
                <div aria-live="polite">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                    {!failure && done && (
                        <InlineNotice onDismiss={() => setDone('')}>{done}</InlineNotice>
                    )}
                </div>
                {hits !== null &&
                    (hits.length === 0 ? (
                        <p className="text-sm text-gray-600">
                            {__('Nothing found.', 'iarf-network')}
                        </p>
                    ) : (
                        <ul
                            className="divide-y divide-gray-200 border-y border-gray-200"
                            style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                        >
                            {hits.map((hit) => {
                                const action = hitAction(hit, data.role, mayShare, mayRemoveId);
                                const facts = [
                                    hit.kind === 'organisation'
                                        ? __('Organisation', 'iarf-network')
                                        : __('Person', 'iarf-network'),
                                    hit.organisation_name,
                                    hit.country ? countryName(hit.country) : '',
                                    ...hit.emails,
                                ].filter(Boolean);
                                const contactId = hit.group?.contact_id ?? 0;
                                return (
                                    <li
                                        key={`${hit.type}:${hit.id}`}
                                        className="flex flex-wrap items-start justify-between gap-2 py-2.5 text-sm"
                                    >
                                        <span className="min-w-0 space-y-0.5">
                                            <span className="block font-medium text-gray-900">
                                                {contactId ? (
                                                    <Link
                                                        to={`${base}/${contactId}`}
                                                        className={quietLinkClass}
                                                    >
                                                        {hit.display_name}
                                                    </Link>
                                                ) : (
                                                    hit.display_name
                                                )}
                                                {action.state && (
                                                    <span className="ml-2 text-xs font-normal text-gray-500">
                                                        {action.state}
                                                    </span>
                                                )}
                                            </span>
                                            <span className="block break-words text-xs text-gray-500">
                                                {facts.join(' · ')}
                                            </span>
                                            {action.note && (
                                                <span className="block text-xs text-gray-500">
                                                    {action.note}
                                                </span>
                                            )}
                                        </span>
                                        {action.buttons.length > 0 && (
                                            <span className="flex flex-wrap gap-1.5">
                                                {action.buttons.map((button) => (
                                                    <Button
                                                        key={button.label}
                                                        size="sm"
                                                        variant={button.quiet ? 'ghost' : 'soft'}
                                                        label={button.label}
                                                        disabled={change.isPending}
                                                        onClick={() =>
                                                            void askThenChange(button.change)
                                                        }
                                                    />
                                                ))}
                                            </span>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    ))}
            </Part>

            {requests.length > 0 && (
                <Part
                    title={__('Waiting for a site administrator', 'iarf-network')}
                    intro={__(
                        'Member and individual records the group has asked for. A site administrator approves or declines each in Admin > Contacts.',
                        'iarf-network',
                    )}
                >
                    <RowList
                        rows={requests}
                        label={__('Waiting for a site administrator', 'iarf-network')}
                        action={() => __('Withdraw request', 'iarf-network')}
                        busy={change.isPending}
                        onRemove={removeRow}
                    />
                </Part>
            )}
            {declined.length > 0 && (
                <Part
                    title={__('Declined', 'iarf-network')}
                    intro={__('Clear a declined request to ask again.', 'iarf-network')}
                >
                    <RowList
                        rows={declined}
                        label={__('Declined', 'iarf-network')}
                        action={() => __('Clear', 'iarf-network')}
                        busy={change.isPending}
                        onRemove={removeRow}
                    />
                </Part>
            )}
            {included.length > 0 && (
                <Part
                    title={__('Also included', 'iarf-network')}
                    intro={__(
                        'Records the group holds although none of its categories brings them in.',
                        'iarf-network',
                    )}
                >
                    <RowList
                        rows={included}
                        label={__('Also included', 'iarf-network')}
                        action={(row) => (mayUndo(row) ? __('Stop including', 'iarf-network') : '')}
                        busy={change.isPending}
                        onRemove={removeRow}
                    />
                </Part>
            )}
            {excluded.length > 0 && (
                <Part
                    title={__('Kept out of this group', 'iarf-network')}
                    intro={__(
                        'Records a category would bring in that the group does not hold.',
                        'iarf-network',
                    )}
                >
                    <RowList
                        rows={excluded}
                        label={__('Kept out of this group', 'iarf-network')}
                        action={(row) => (mayUndo(row) ? __('Let it back in', 'iarf-network') : '')}
                        busy={change.isPending}
                        onRemove={removeRow}
                    />
                </Part>
            )}
        </div>
    );
}
