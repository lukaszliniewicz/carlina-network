import { useId, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { confirmDialog } from '@/shared/feedback';
import {
    confirmApproveRequest,
    confirmIncludeRecord,
    confirmRemoveFromGroup,
} from './officialConfirm';
import {
    addOfficialSharing,
    decideOfficialRequest,
    designateOfficialGroup,
    endOfficialGroup,
    getContactProviders,
    getOfficialGroup,
    removeOfficialSharing,
    runOfficialReconcile,
    searchContactProvider,
} from '@/api';
import type {
    ContactKind,
    ContactOfficialView,
    ContactProvider,
    ContactProviderHit,
    ContactSharingRow,
} from '@/api';
import { Button, Heading, TextField } from '@/shared/components/ui';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatList } from '@/shared/i18n/locale';
import { countryName } from '@/shared/i18n/countryNames';
import { formatCalendarDate } from './contactDates';
import { conditionText, reconcileText } from './officialText';
import { readContactFailure } from './contactErrors';
import { BackLink, ErrorState, InlineNotice, LoadingText, inputClass } from './contactUi';

const ROOT = String(window.IARF_Settings?.app_root || '/network');
const MEMBER_FILTER_FROM = 12;

const viewKey = (groupId: number) => ['admin-contacts-official', groupId];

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
            className="space-y-4 border-t border-gray-200 py-6 first:border-t-0 first:pt-0"
        >
            <div className="flex flex-col gap-1 text-gray-900">
                <Heading as="h2" size="body" weight="bold" id={id}>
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

function roleLabel(role: 'admin' | 'mod' | 'member'): string {
    if (role === 'admin') return __('group admin', 'iarf-network');
    if (role === 'mod') return __('moderator', 'iarf-network');
    return '';
}

function Conditions({ view, providerName }: { view: ContactOfficialView; providerName: string }) {
    const blocking = view.conditions.filter((condition) => condition.blocking);
    const notes = view.conditions.filter((condition) => !condition.blocking);
    if (blocking.length === 0 && notes.length === 0) return null;
    const official = view.official !== null;
    return (
        <div className="max-w-2xl space-y-3">
            {blocking.length > 0 && (
                <InlineNotice tone={official ? 'warning' : 'error'}>
                    <p className="font-medium">
                        {official
                            ? __(
                                  'Some conditions for an official group no longer hold:',
                                  'iarf-network',
                              )
                            : __('Before this group can be made official:', 'iarf-network')}
                    </p>
                    <ul className="mt-1 list-disc space-y-1 pl-5">
                        {blocking.map((condition) => (
                            <li key={condition.code}>
                                {conditionText(condition.code, providerName)}
                            </li>
                        ))}
                    </ul>
                </InlineNotice>
            )}
            {notes.map((condition) => (
                <InlineNotice key={condition.code}>
                    {conditionText(condition.code, providerName)}
                </InlineNotice>
            ))}
        </div>
    );
}

function DesignationForm({
    view,
    providers,
    groupId,
    saved,
    setSaved,
}: {
    view: ContactOfficialView;
    providers: ContactProvider[];
    groupId: number;
    /** Held by the page: the form is remounted on each new revision, and the message must outlive that. */
    saved: string;
    /** The message belongs to the revision it reports; any other revision hides it. */
    setSaved: (message: string, revision?: number) => void;
}) {
    const queryClient = useQueryClient();
    const official = view.official;
    const [providerKey, setProviderKey] = useState(official?.provider ?? providers[0]?.key ?? '');
    const provider = providers.find((item) => item.key === providerKey) ?? null;
    const [scopes, setScopes] = useState<string[]>(official?.scopes.map((scope) => scope.id) ?? []);
    const [stewards, setStewards] = useState<number[]>(view.stewards.map((steward) => steward.id));
    const initialShare = official?.stewards_share_admin_only ?? false;
    const [share, setShare] = useState(initialShare);
    const [filter, setFilter] = useState('');
    const [failure, setFailure] = useState('');
    const blocked = view.conditions.some((condition) => condition.blocking);
    const scopeLegendId = useId();
    const stewardLegendId = useId();

    // Scopes the source no longer lists stay visible, so an administrator can see and untick them.
    // When the source could not answer, nothing is known to be gone: the stored scopes stay as they are
    // and cannot be changed until it answers again.
    const sourceDown = Boolean(provider?.error);
    const scopeChoices = useMemo(() => {
        const listed = provider?.scopes ?? [];
        const missing = (official?.scopes ?? [])
            .filter((scope) => !listed.some((item) => item.id === scope.id))
            .map((scope) => ({
                id: scope.id,
                label: scope.label,
                description: '',
                gone: !sourceDown && !scope.known,
            }));
        return [...listed.map((scope) => ({ ...scope, gone: false })), ...missing];
    }, [provider, official, sourceDown]);

    const members = useMemo(() => {
        const order = { admin: 0, mod: 1, member: 2 } as const;
        const needle = filter.trim().toLocaleLowerCase();
        return [...view.members]
            .sort((a, b) => order[a.role] - order[b.role] || a.name.localeCompare(b.name))
            .filter(
                (member) =>
                    needle === '' ||
                    stewards.includes(member.id) ||
                    member.name.toLocaleLowerCase().includes(needle),
            );
    }, [view.members, filter, stewards]);

    // A steward the members list no longer holds stays a steward until unticked, and the server refuses
    // to keep one who is not eligible. Their row is shown, ticked, so the admin sees why the save fails.
    const ineligible = useMemo(() => {
        const eligible = new Set(view.members.map((member) => member.id));
        return view.stewards.filter((steward) => !eligible.has(steward.id));
    }, [view.members, view.stewards]);

    const initialScopes = (official?.scopes.map((scope) => scope.id) ?? []).sort().join(',');
    const initialStewards = view.stewards
        .map((steward) => steward.id)
        .sort((a, b) => a - b)
        .join(',');
    const dirty =
        official === null ||
        [...scopes].sort().join(',') !== initialScopes ||
        [...stewards].sort((a, b) => a - b).join(',') !== initialStewards ||
        share !== initialShare;

    const save = useMutation({
        mutationFn: () =>
            designateOfficialGroup(groupId, official?.revision ?? 0, {
                provider: providerKey,
                scopes,
                stewards,
                stewards_share_admin_only: share,
            }),
        onSuccess: (next) => {
            setFailure('');
            setSaved(
                official
                    ? __('Changes saved. The group catches up in the background.', 'iarf-network')
                    : __(
                          'The group is now official. It is filled in the background; this can take a few minutes.',
                          'iarf-network',
                      ),
                next.official?.revision ?? 0,
            );
            queryClient.setQueryData(viewKey(groupId), next);
            void queryClient.invalidateQueries({ queryKey: ['admin-contacts-settings'] });
        },
        onError: (error) => {
            setSaved('');
            const result = readContactFailure(
                error,
                __('The changes could not be saved.', 'iarf-network'),
            );
            if (result.code === 'contacts_conflict') {
                setFailure(
                    __(
                        'Another administrator changed this group in the meantime. Reload to see it.',
                        'iarf-network',
                    ),
                );
            } else if (result.code === 'contacts_official_blocked') {
                setFailure(
                    __(
                        'The group no longer meets the conditions listed above. Reload to see them.',
                        'iarf-network',
                    ),
                );
            } else {
                setFailure(result.message);
            }
        },
    });

    if (providers.length === 0) {
        return (
            <p className="max-w-2xl text-sm text-gray-600">
                {__(
                    'No source of official records is active on this site, so no group can be made official.',
                    'iarf-network',
                )}
            </p>
        );
    }

    const toggle = <T,>(list: T[], value: T): T[] =>
        list.includes(value) ? list.filter((item) => item !== value) : [...list, value];

    return (
        <form
            noValidate
            className="max-w-2xl space-y-6"
            onSubmit={async (event) => {
                event.preventDefault();
                if (!dirty || (blocked && !official)) return;
                // Records that came in only under a dropped category leave the group, so the member is asked first.
                const dropped = (official?.scopes ?? []).filter(
                    (scope) => !scopes.includes(scope.id),
                );
                if (
                    dropped.length > 0 &&
                    !(await confirmDialog({
                        title: __('Remove these categories from this group?', 'iarf-network'),
                        message: sprintf(
                            /* translators: 1: a list of category names, 2: the name of a source of official records. */
                            __(
                                'Records that came in only under %1$s leave the group: their copies go to the trash as no longer shared. %2$s keeps them.',
                                'iarf-network',
                            ),
                            dropped.map((scope) => scope.label).join(', '),
                            provider?.name ?? '',
                        ),
                        confirmLabel: __('Remove', 'iarf-network'),
                    }))
                )
                    return;
                setSaved('');
                save.mutate();
            }}
        >
            {providers.length > 1 && !official && (
                <label className="block space-y-1 text-sm">
                    <span className="font-medium text-gray-800">
                        {__('Source', 'iarf-network')}
                    </span>
                    <select
                        value={providerKey}
                        onChange={(event) => {
                            setProviderKey(event.target.value);
                            setScopes([]);
                        }}
                        className={inputClass}
                    >
                        {providers.map((item) => (
                            <option key={item.key} value={item.key}>
                                {item.name}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            {provider?.error && (
                <InlineNotice tone="warning">
                    {sprintf(
                        /* translators: %s: the name of a source of official records. */
                        __(
                            '%s could not be read just now, so its categories are not listed. Try again shortly.',
                            'iarf-network',
                        ),
                        provider.name,
                    )}
                </InlineNotice>
            )}
            <fieldset aria-labelledby={scopeLegendId} disabled={sourceDown} className="space-y-2">
                <legend id={scopeLegendId} className="text-sm font-medium text-gray-800">
                    {__('Categories', 'iarf-network')}
                </legend>
                <p className="text-xs leading-relaxed text-gray-500">
                    {sprintf(
                        /* translators: %s: the name of a source of official records. */
                        __(
                            'The group holds every record %s files under the categories ticked here, with the designated and primary contacts of each organisation among them. You can also include or keep out single records below.',
                            'iarf-network',
                        ),
                        provider?.name ?? '',
                    )}
                </p>
                {scopeChoices.length === 0 ? (
                    <p className="text-sm text-gray-600">
                        {__('No categories yet.', 'iarf-network')}
                    </p>
                ) : (
                    <ul
                        className="space-y-1"
                        style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                    >
                        {scopeChoices.map((scope) => (
                            <li key={scope.id}>
                                <label className="flex min-h-[2.75rem] items-start gap-3 py-1 text-sm text-gray-800 md:min-h-0">
                                    <input
                                        type="checkbox"
                                        checked={scopes.includes(scope.id)}
                                        onChange={() => setScopes(toggle(scopes, scope.id))}
                                        className="mt-0.5 h-4 w-4 shrink-0 text-primary"
                                    />
                                    <span>
                                        <span className="block">{scope.label}</span>
                                        {scope.gone ? (
                                            <span className="block text-xs text-amber-800">
                                                {__(
                                                    'No longer exists in the source. Untick it.',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        ) : (
                                            scope.description && (
                                                <span className="block text-xs leading-relaxed text-gray-500">
                                                    {scope.description}
                                                </span>
                                            )
                                        )}
                                    </span>
                                </label>
                            </li>
                        ))}
                    </ul>
                )}
            </fieldset>
            <fieldset aria-labelledby={stewardLegendId} className="space-y-2">
                <legend id={stewardLegendId} className="text-sm font-medium text-gray-800">
                    {__('Stewards', 'iarf-network')}
                </legend>
                <p className="text-xs leading-relaxed text-gray-500">
                    {__(
                        'Members trusted with the group’s official records, usually some or all of its admins. They include or keep out records and change their official details. The details of members’ and individuals’ records stay with site administrators.',
                        'iarf-network',
                    )}
                </p>
                {view.members.length >= MEMBER_FILTER_FROM && (
                    <TextField
                        type="search"
                        value={filter}
                        onChange={(event) => setFilter(event.target.value)}
                        placeholder={__('Find a member', 'iarf-network')}
                        aria-label={__('Find a member', 'iarf-network')}
                        icon="search"
                        fieldSize="sm"
                    />
                )}
                <ul
                    className="max-h-80 space-y-1 overflow-y-auto"
                    style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                >
                    {ineligible.map((steward) => (
                        <li key={`former-${steward.id}`}>
                            <label className="flex min-h-[2.75rem] items-center gap-3 py-1 text-sm text-gray-800 md:min-h-0">
                                <input
                                    type="checkbox"
                                    checked={stewards.includes(steward.id)}
                                    onChange={() => setStewards(toggle(stewards, steward.id))}
                                    className="h-4 w-4 shrink-0 text-primary"
                                />
                                <span>
                                    {steward.name}
                                    <span className="ml-2 text-xs text-amber-800">
                                        {__('No longer eligible', 'iarf-network')}
                                    </span>
                                </span>
                            </label>
                        </li>
                    ))}
                    {members.map((member) => (
                        <li key={member.id}>
                            <label className="flex min-h-[2.75rem] items-center gap-3 py-1 text-sm text-gray-800 md:min-h-0">
                                <input
                                    type="checkbox"
                                    checked={stewards.includes(member.id)}
                                    onChange={() => setStewards(toggle(stewards, member.id))}
                                    className="h-4 w-4 shrink-0 text-primary"
                                />
                                <span>
                                    {member.name}
                                    {roleLabel(member.role) && (
                                        <span className="ml-2 text-xs text-gray-500">
                                            {roleLabel(member.role)}
                                        </span>
                                    )}
                                </span>
                            </label>
                        </li>
                    ))}
                </ul>
            </fieldset>
            <label className="flex min-h-[2.75rem] items-start gap-3 text-sm text-gray-800 md:min-h-0">
                <input
                    type="checkbox"
                    checked={share}
                    onChange={() => setShare(!share)}
                    aria-describedby={`${stewardLegendId}-share`}
                    className="mt-0.5 h-4 w-4 shrink-0 text-primary"
                />
                <span>
                    <span className="block">
                        {__('Stewards may share members’ and individuals’ records', 'iarf-network')}
                    </span>
                    <span
                        id={`${stewardLegendId}-share`}
                        className="block text-xs leading-relaxed text-gray-500"
                    >
                        {__(
                            'They include and keep out those records themselves, without asking. Site administrators are told, and can keep or remove each one in Admin > Contacts.',
                            'iarf-network',
                        )}
                    </span>
                </span>
            </label>
            <div className="space-y-3">
                <div aria-live="assertive">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                </div>
                <p aria-live="polite" className={saved ? 'text-sm text-gray-600' : 'sr-only'}>
                    {saved}
                </p>
                <Button
                    type="submit"
                    variant="primary"
                    label={
                        save.isPending
                            ? __('Saving...', 'iarf-network')
                            : official
                              ? __('Save changes', 'iarf-network')
                              : __('Make official', 'iarf-network')
                    }
                    disabled={save.isPending || !dirty || (blocked && !official)}
                />
            </div>
        </form>
    );
}

function KeepingInStep({ view, groupId }: { view: ContactOfficialView; groupId: number }) {
    const queryClient = useQueryClient();
    const [outcome, setOutcome] = useState('');
    const official = view.official;
    const run = useMutation({
        mutationFn: () => runOfficialReconcile(groupId),
        onSuccess: (next) => {
            queryClient.setQueryData(viewKey(groupId), next.view);
            setOutcome(
                next.result.remaining
                    ? __(
                          'Checked part of the records; the rest follows in the background.',
                          'iarf-network',
                      )
                    : __('Checked.', 'iarf-network'),
            );
        },
        onError: (error) =>
            setOutcome(
                readContactFailure(error, __('The check could not be run.', 'iarf-network'))
                    .message,
            ),
    });
    if (!official) return null;
    const { reconcile } = official;
    const tone =
        reconcile.status === 'provider_unavailable' ||
        reconcile.status === 'provider_missing' ||
        reconcile.status === 'unknown_scopes' ||
        reconcile.status === 'empty_answer'
            ? 'warning'
            : 'info';
    const unknown = official.scopes.filter((scope) => !scope.known).map((scope) => scope.label);
    return (
        <Part title={__('Keeping in step', 'iarf-network')}>
            <div className="max-w-2xl space-y-3">
                <InlineNotice tone={tone}>
                    <p>{reconcileText(official)}</p>
                    {unknown.length > 0 && (
                        <p className="mt-1">
                            {sprintf(
                                /* translators: 1: the name of a source of official records, 2: a list of category names. */
                                __('No longer in %1$s: %2$s.', 'iarf-network'),
                                official.provider_name,
                                formatList(unknown),
                            )}
                        </p>
                    )}
                </InlineNotice>
                <ul
                    className="space-y-1 text-sm text-gray-700"
                    style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                >
                    <li>
                        {sprintf(
                            /* translators: %s: number of records. */
                            _n(
                                '%s record is kept in step with the source.',
                                '%s records are kept in step with the source.',
                                view.mirrors.linked,
                                'iarf-network',
                            ),
                            view.mirrors.linked.toLocaleString(),
                        )}
                    </li>
                    {view.mirrors.departed > 0 && (
                        <li>
                            {sprintf(
                                /* translators: %s: number of records. */
                                _n(
                                    '%s record is in the group’s trash as no longer shared; a manager can restore it as the group’s own within 30 days.',
                                    '%s records are in the group’s trash as no longer shared; a manager can restore them as the group’s own within 30 days.',
                                    view.mirrors.departed,
                                    'iarf-network',
                                ),
                                view.mirrors.departed.toLocaleString(),
                            )}
                        </li>
                    )}
                    {reconcile.suppressed > 0 && (
                        <li>
                            {sprintf(
                                /* translators: %s: number of records. */
                                _n(
                                    '%s record is not shared because an address on it must not be recorded again.',
                                    '%s records are not shared because an address on them must not be recorded again.',
                                    reconcile.suppressed,
                                    'iarf-network',
                                ),
                                reconcile.suppressed.toLocaleString(),
                            )}
                        </li>
                    )}
                </ul>
                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        variant="soft"
                        label={
                            run.isPending
                                ? __('Checking...', 'iarf-network')
                                : __('Check now', 'iarf-network')
                        }
                        onClick={() => {
                            setOutcome('');
                            run.mutate();
                        }}
                        disabled={run.isPending}
                    />
                    <p aria-live="polite" className="text-sm text-gray-600">
                        {outcome}
                    </p>
                </div>
            </div>
        </Part>
    );
}

type AdminMode = 'include' | 'exclude';

function hitAction(hit: ContactProviderHit): {
    label: string;
    mode: AdminMode | null;
    removeId: number | null;
} {
    const sharing = hit.group?.sharing ?? '';
    // Including a record a steward asked for approves the request.
    if (sharing === 'request')
        return {
            label: __('Approve the request', 'iarf-network'),
            mode: 'include',
            removeId: null,
        };
    if (sharing === 'exclude')
        return {
            label: __('Share again', 'iarf-network'),
            mode: null,
            removeId: hit.group?.sharing_id ?? null,
        };
    if (sharing === 'include')
        return {
            label: __('Stop including', 'iarf-network'),
            mode: null,
            removeId: hit.group?.sharing_id ?? null,
        };
    if (hit.group?.held)
        return {
            label: __('Keep out of this group', 'iarf-network'),
            mode: 'exclude',
            removeId: null,
        };
    return { label: __('Include', 'iarf-network'), mode: 'include', removeId: null };
}

function OneByOne({
    view,
    groupId,
    provider,
}: {
    view: ContactOfficialView;
    groupId: number;
    provider: ContactProvider | null;
}) {
    const queryClient = useQueryClient();
    const [text, setText] = useState('');
    const [kind, setKind] = useState<'' | ContactKind>('');
    const [hits, setHits] = useState<ContactProviderHit[] | null>(null);
    const [failure, setFailure] = useState('');
    const includedHeadingId = useId();
    const excludedHeadingId = useId();
    const requestsHeadingId = useId();
    const declinedHeadingId = useId();
    const official = view.official;

    const search = useMutation({
        mutationFn: () =>
            searchContactProvider(official?.provider ?? '', {
                text: text.trim(),
                kind,
                limit: 20,
                group_id: groupId,
            }),
        onSuccess: (result) => {
            setFailure('');
            setHits(result);
        },
        onError: (error) =>
            setFailure(readContactFailure(error, __('The search failed.', 'iarf-network')).message),
    });
    const change = useMutation({
        mutationFn: (action: {
            mode: AdminMode | null;
            removeId: number | null;
            hit?: ContactProviderHit;
            decide?: { id: number; decision: 'approve' | 'decline' };
        }) =>
            action.decide
                ? decideOfficialRequest(groupId, action.decide.id, action.decide.decision)
                : action.removeId !== null
                  ? removeOfficialSharing(groupId, action.removeId)
                  : addOfficialSharing(groupId, {
                        type: action.hit?.type ?? '',
                        external_id: action.hit?.id ?? '',
                        mode: action.mode ?? 'include',
                    }),
        onSuccess: (next) => {
            setFailure('');
            queryClient.setQueryData(viewKey(groupId), next);
            if (text.trim().length >= 2) search.mutate();
        },
        onError: (error) =>
            setFailure(
                readContactFailure(error, __('The change could not be saved.', 'iarf-network'))
                    .message,
            ),
    });
    if (!official) return null;

    const included = view.sharing.filter((row) => row.mode === 'include');
    const excluded = view.sharing.filter((row) => row.mode === 'exclude');
    const requests = view.sharing.filter((row) => row.mode === 'request');
    const declined = view.sharing.filter((row) => row.mode === 'declined');
    const asked = (row: ContactSharingRow) =>
        row.created_by
            ? sprintf(
                  /* translators: 1: a person's name, 2: a date. */
                  __('Asked by %1$s on %2$s', 'iarf-network'),
                  row.created_by.name,
                  row.created_at ? formatCalendarDate(row.created_at, 'long') : '',
              )
            : '';
    // A members' or individuals' record a steward included themselves, until it is kept here.
    const unreviewed = (row: ContactSharingRow) =>
        row.steward_shared && !row.reviewed_at
            ? [
                  row.created_by
                      ? sprintf(
                            /* translators: 1: a person's name, 2: a date. */
                            __('Included by %1$s on %2$s', 'iarf-network'),
                            row.created_by.name,
                            row.created_at ? formatCalendarDate(row.created_at, 'long') : '',
                        )
                      : '',
                  __('Not yet reviewed by a site administrator', 'iarf-network'),
              ]
                  .filter(Boolean)
                  .join(' · ')
            : '';
    const list = (rows: ContactSharingRow[], label: string, headingId: string, asks: Asks) => (
        <ul
            aria-labelledby={headingId}
            className="divide-y divide-gray-200 border-y border-gray-200"
            style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
        >
            {rows.map((row) => (
                <li
                    key={row.id}
                    className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm"
                >
                    <span className="min-w-0">
                        <span className="block text-gray-900">
                            {row.display_name || `${row.type} ${row.external_id}`}
                        </span>
                        {unreviewed(row) && (
                            <span className="block text-xs text-gray-500">{unreviewed(row)}</span>
                        )}
                    </span>
                    <Button
                        size="sm"
                        variant="ghost"
                        label={label}
                        disabled={change.isPending}
                        onClick={() => void askThenChange({ mode: null, removeId: row.id }, asks)}
                    />
                </li>
            ))}
        </ul>
    );

    type ChangeInput = Parameters<typeof change.mutate>[0];
    // Approving, taking a record out of the group and opening it to more people are asked about first.
    // `asks` names the question for a row or action that only carries a sharing id.
    type Asks = 'remove' | 'include' | 'none';
    const askThenChange = async (next: ChangeInput, asks: Asks = 'none') => {
        const sure =
            next.decide?.decision === 'approve'
                ? await confirmApproveRequest()
                : asks === 'include' || next.mode === 'include'
                  ? await confirmIncludeRecord()
                  : asks === 'remove'
                    ? await confirmRemoveFromGroup(provider?.name ?? '')
                    : true;
        if (sure) change.mutate(next);
    };

    return (
        <Part
            title={__('Single records', 'iarf-network')}
            intro={__(
                'Include a record the categories do not bring in, or keep one out of this group although its category brings it in. A record kept out goes to the group’s trash as no longer shared.',
                'iarf-network',
            )}
        >
            <div className="max-w-2xl space-y-5">
                {requests.length > 0 && (
                    <div className="flex flex-col gap-2 text-gray-800">
                        <Heading as="h3" size="widget" id={requestsHeadingId}>
                            {__('Asked for by stewards', 'iarf-network')}
                        </Heading>
                        <p className="text-sm leading-relaxed text-gray-600">
                            {__(
                                'Member and individual records the group’s stewards would like it to hold. Approving includes the record; declining tells the stewards.',
                                'iarf-network',
                            )}
                        </p>
                        <ul
                            aria-labelledby={requestsHeadingId}
                            className="divide-y divide-gray-200 border-y border-gray-200"
                            style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                        >
                            {requests.map((row) => (
                                <li
                                    key={row.id}
                                    className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm"
                                >
                                    <span className="min-w-0">
                                        <span className="block text-gray-900">
                                            {row.display_name || `${row.type} ${row.external_id}`}
                                        </span>
                                        {asked(row) && (
                                            <span className="block text-xs text-gray-500">
                                                {asked(row)}
                                            </span>
                                        )}
                                    </span>
                                    <span className="flex gap-1.5">
                                        <Button
                                            size="sm"
                                            variant="soft"
                                            label={__('Approve', 'iarf-network')}
                                            disabled={change.isPending}
                                            onClick={() =>
                                                askThenChange({
                                                    mode: null,
                                                    removeId: null,
                                                    decide: { id: row.id, decision: 'approve' },
                                                })
                                            }
                                        />
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            label={__('Decline', 'iarf-network')}
                                            disabled={change.isPending}
                                            onClick={() =>
                                                change.mutate({
                                                    mode: null,
                                                    removeId: null,
                                                    decide: { id: row.id, decision: 'decline' },
                                                })
                                            }
                                        />
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {included.length > 0 && (
                    <div className="flex flex-col gap-2 text-gray-800">
                        <Heading as="h3" size="widget" id={includedHeadingId}>
                            {__('Also included', 'iarf-network')}
                        </Heading>
                        {list(
                            included,
                            __('Stop including', 'iarf-network'),
                            includedHeadingId,
                            'remove',
                        )}
                    </div>
                )}
                {excluded.length > 0 && (
                    <div className="flex flex-col gap-2 text-gray-800">
                        <Heading as="h3" size="widget" id={excludedHeadingId}>
                            {__('Kept out of this group', 'iarf-network')}
                        </Heading>
                        {list(
                            excluded,
                            __('Share again', 'iarf-network'),
                            excludedHeadingId,
                            'include',
                        )}
                    </div>
                )}
                {declined.length > 0 && (
                    <div className="flex flex-col gap-2 text-gray-800">
                        <Heading as="h3" size="widget" id={declinedHeadingId}>
                            {__('Requests declined', 'iarf-network')}
                        </Heading>
                        {list(declined, __('Clear', 'iarf-network'), declinedHeadingId, 'none')}
                    </div>
                )}
                <form
                    noValidate
                    role="search"
                    className="flex flex-wrap items-end gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (text.trim().length < 2) {
                            setFailure(__('Type at least two characters.', 'iarf-network'));
                            return;
                        }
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
                                __('Find in %s: a name or an email address', 'iarf-network'),
                                provider?.name ?? official.provider_name,
                            )}
                            aria-label={__(
                                'Find a record by name or email address',
                                'iarf-network',
                            )}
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
                <div aria-live="assertive">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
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
                                const action = hitAction(hit);
                                const facts = [
                                    hit.organisation_name,
                                    hit.country ? countryName(hit.country) : '',
                                    ...hit.emails,
                                ].filter(Boolean);
                                return (
                                    <li
                                        key={`${hit.type}:${hit.id}`}
                                        className="flex flex-wrap items-start justify-between gap-2 py-2.5 text-sm"
                                    >
                                        <span className="min-w-0 space-y-0.5">
                                            <span className="block font-medium text-gray-900">
                                                {hit.display_name}
                                                {hit.group?.held && (
                                                    <span className="ml-2 text-xs font-normal text-gray-500">
                                                        {__('held by this group', 'iarf-network')}
                                                    </span>
                                                )}
                                            </span>
                                            {facts.length > 0 && (
                                                <span className="block break-words text-xs text-gray-500">
                                                    {facts.join(' · ')}
                                                </span>
                                            )}
                                            {hit.admin_only && (
                                                <span className="block text-xs text-gray-500">
                                                    {__(
                                                        'Only site administrators may share this record.',
                                                        'iarf-network',
                                                    )}
                                                </span>
                                            )}
                                        </span>
                                        <Button
                                            size="sm"
                                            variant={action.mode === 'exclude' ? 'ghost' : 'soft'}
                                            label={action.label}
                                            disabled={change.isPending}
                                            onClick={() =>
                                                askThenChange(
                                                    {
                                                        mode: action.mode,
                                                        removeId: action.removeId,
                                                        hit,
                                                    },
                                                    action.removeId === null
                                                        ? 'none'
                                                        : hit.group?.sharing === 'exclude'
                                                          ? 'include'
                                                          : 'remove',
                                                )
                                            }
                                        />
                                    </li>
                                );
                            })}
                        </ul>
                    ))}
            </div>
        </Part>
    );
}

function EndOfficial({ view, groupId }: { view: ContactOfficialView; groupId: number }) {
    const queryClient = useQueryClient();
    const [confirming, setConfirming] = useState(false);
    const [failure, setFailure] = useState('');
    const end = useMutation({
        mutationFn: () => endOfficialGroup(groupId, view.official?.revision ?? 0),
        onSuccess: (next) => {
            setConfirming(false);
            setFailure('');
            queryClient.setQueryData(viewKey(groupId), next);
            void queryClient.invalidateQueries({ queryKey: ['admin-contacts-settings'] });
        },
        onError: (error) => {
            const result = readContactFailure(
                error,
                __('The group could not be changed.', 'iarf-network'),
            );
            setFailure(
                result.status === 409 && result.code !== 'contacts_official_busy'
                    ? __(
                          'Another administrator changed this group in the meantime. Reload to see it.',
                          'iarf-network',
                      )
                    : result.message,
            );
        },
    });
    if (!view.official) return null;
    return (
        <Part
            title={__('End official status', 'iarf-network')}
            intro={__(
                'Every official record leaves the group: it goes to the group’s trash marked as no longer shared, where a manager can restore it as the group’s own record within 30 days. The categories, stewards and single records chosen here are forgotten.',
                'iarf-network',
            )}
        >
            <div className="max-w-2xl space-y-3">
                <div aria-live="assertive">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                </div>
                {confirming ? (
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            variant="danger"
                            label={
                                end.isPending
                                    ? __('Ending...', 'iarf-network')
                                    : __('Yes, end official status', 'iarf-network')
                            }
                            onClick={() => end.mutate()}
                            disabled={end.isPending}
                        />
                        <Button
                            variant="ghost"
                            label={__('Cancel', 'iarf-network')}
                            onClick={() => setConfirming(false)}
                        />
                    </div>
                ) : (
                    <Button
                        variant="warning"
                        label={__('End official status', 'iarf-network')}
                        onClick={() => setConfirming(true)}
                    />
                )}
            </div>
        </Part>
    );
}

export default function AdminOfficialGroupPage({ groupId }: { groupId: number }) {
    const view = useQuery({
        queryKey: viewKey(groupId),
        queryFn: () => getOfficialGroup(groupId),
        staleTime: 0,
    });
    const providers = useQuery({
        queryKey: ['admin-contacts-providers'],
        queryFn: getContactProviders,
        staleTime: 60_000,
    });
    const [saved, setSaved] = useState({ message: '', revision: -1 });
    const back = <BackLink to={`${ROOT}/admin/contacts`} label={__('Contacts', 'iarf-network')} />;

    if (view.isLoading || providers.isLoading)
        return (
            <div className="mx-auto max-w-4xl space-y-6 px-4 py-8">
                {back}
                <LoadingText />
            </div>
        );
    if (view.isError || !view.data || providers.isError || !providers.data)
        return (
            <div className="mx-auto max-w-4xl space-y-6 px-4 py-8">
                {back}
                <ErrorState
                    message={
                        readContactFailure(
                            view.error ?? providers.error,
                            __('This group could not be loaded.', 'iarf-network'),
                        ).message
                    }
                    onRetry={() => {
                        void view.refetch();
                        void providers.refetch();
                    }}
                />
            </div>
        );

    const data = view.data;
    const official = data.official;
    const provider = providers.data.find((item) => item.key === official?.provider) ?? null;
    const providerName = official?.provider_name ?? providers.data[0]?.name ?? '';
    const since =
        official &&
        sprintf(
            /* translators: 1: the name of a source of official records, 2: a date, 3: a person's name. */
            __(
                'Official since %2$s: records from %1$s are kept in step with this group. Made official by %3$s.',
                'iarf-network',
            ),
            official.provider_name,
            formatCalendarDate(official.official_at, 'long'),
            official.official_by?.name || __('a former administrator', 'iarf-network'),
        );

    return (
        <div className="mx-auto max-w-4xl space-y-6 px-4 py-8">
            {back}
            <div className="flex flex-col gap-1 text-primary">
                <Heading as="h1" size="section" weight="bold">
                    {data.group.name ||
                        sprintf(
                            /* translators: %d: a group's number, shown when its name is unknown. */
                            __('Group %d', 'iarf-network'),
                            data.group.id,
                        )}
                </Heading>
                <p className="max-w-2xl text-sm text-gray-600">
                    {since ||
                        __(
                            'An official group holds the organisation’s own records on the people and organisations it works with, kept in step with their source. Its members see them among the group’s contacts, under the group’s own rules, and cannot change their official details.',
                            'iarf-network',
                        )}
                </p>
            </div>
            <Conditions view={data} providerName={providerName} />
            <div className="max-w-3xl">
                <Part
                    title={
                        official
                            ? __('What the group holds', 'iarf-network')
                            : __('Make this group official', 'iarf-network')
                    }
                >
                    <DesignationForm
                        key={`${official?.revision ?? 0}`}
                        view={data}
                        providers={providers.data}
                        groupId={groupId}
                        saved={saved.revision === (official?.revision ?? 0) ? saved.message : ''}
                        setSaved={(message, revision = -1) => setSaved({ message, revision })}
                    />
                </Part>
                <KeepingInStep view={data} groupId={groupId} />
                <OneByOne view={data} groupId={groupId} provider={provider} />
                <EndOfficial view={data} groupId={groupId} />
            </div>
        </div>
    );
}
