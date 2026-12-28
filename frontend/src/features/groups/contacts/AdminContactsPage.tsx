import { useId, useState } from 'react';
import type { ReactNode } from 'react';
import { Link, useParams } from 'react-router';
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    decideOfficialRequest,
    getContactsSiteSettings,
    getOfficialHistory,
    getOfficialRequests,
    getStewardShared,
    keepStewardShared,
    removeOfficialSharing,
    undoOfficialChange,
    updateContactsSiteSettings,
} from '@/api';
import type {
    ContactOfficialChange,
    ContactOfficialRequest,
    ContactStewardShared,
    ContactsSiteGroup,
    ContactsSiteSettings,
} from '@/api';
import { Button, Heading, LoadFailed } from '@/shared/components/ui';
import { confirmApproveRequest, confirmRemoveFromGroup } from './officialConfirm';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { formatList } from '@/shared/i18n/locale';
import { adminGroupFacts } from './accessText';
import { formatCalendarDate } from './contactDates';
import { isRefused, readContactFailure } from './contactErrors';
import { fieldLabel } from './changeLog';
import {
    officialChangeAfterword,
    officialChangeByline,
    officialValueText,
} from './officialChangeText';
import { ErrorState, InlineNotice, LoadingText, quietLinkClass, ReloadFailure } from './contactUi';
import AdminOfficialGroupPage from './AdminOfficialGroupPage';

const QUERY_KEY = ['admin-contacts-settings'];
const REQUESTS_KEY = ['admin-contacts-requests'];
const SHARED_KEY = ['admin-contacts-steward-shared'];
const HISTORY_KEY = ['admin-contacts-official-history'];
const HISTORY_PAGE = 20;
const ROOT = String(window.IARF_Settings?.app_root || '/network');
const KEY_CONSTANT = 'IARF_GROUP_CONTACTS_HMAC_KEY';

type Switch = 'on' | 'off';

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

function OnOff({
    legend,
    name,
    value,
    onChange,
    on,
    off,
}: {
    legend: string;
    name: string;
    value: Switch;
    onChange: (value: Switch) => void;
    on: { label: string; detail: string };
    off: { label: string; detail: string };
}) {
    const id = useId();
    return (
        <fieldset className="space-y-1.5">
            <legend className="mb-1 text-sm font-medium text-gray-800">{legend}</legend>
            {(
                [
                    ['on', on],
                    ['off', off],
                ] as const
            ).map(([choice, text]) => (
                <label
                    key={choice}
                    className="flex min-h-[2.75rem] items-start gap-3 py-1 text-sm text-gray-800 md:min-h-0"
                >
                    <input
                        type="radio"
                        name={name}
                        value={choice}
                        checked={value === choice}
                        onChange={() => onChange(choice)}
                        aria-labelledby={`${id}-${choice}`}
                        aria-describedby={`${id}-${choice}-detail`}
                        className="mt-0.5 h-4 w-4 text-primary"
                    />
                    <span>
                        <span id={`${id}-${choice}`} className="block">
                            {text.label}
                        </span>
                        <span
                            id={`${id}-${choice}-detail`}
                            className="block text-xs leading-relaxed text-gray-500"
                        >
                            {text.detail}
                        </span>
                    </span>
                </label>
            ))}
        </fieldset>
    );
}

function usageLine(totals: ContactsSiteSettings['totals']): string {
    if (totals.groups_enabled === 0 && totals.records === 0 && totals.trashed === 0)
        return __('No group has turned contacts on yet.', 'iarf-network');
    const groups = sprintf(
        /* translators: %s: number of groups. */
        _n(
            '%s group has turned contacts on.',
            '%s groups have turned contacts on.',
            totals.groups_enabled,
            'iarf-network',
        ),
        totals.groups_enabled.toLocaleString(),
    );
    const records = sprintf(
        /* translators: 1: number of records, 2: number of records in the trash. */
        _n(
            'Between them, groups hold %1$s record, and %2$s in the trash.',
            'Between them, groups hold %1$s records, and %2$s in the trash.',
            totals.records,
            'iarf-network',
        ),
        totals.records.toLocaleString(),
        totals.trashed.toLocaleString(),
    );
    return `${groups} ${records}`;
}

/** Why every group's contacts are off for now, and what the tables lack. */
function schemaNotice(missing: string[]): string {
    if (missing.length === 0)
        return __(
            'The contacts tables are not up to date, so groups’ contacts are switched off until they are.',
            'iarf-network',
        );
    return sprintf(
        /* translators: %s: the missing tables or columns, as a list. */
        __(
            'The contacts tables are not up to date, so groups’ contacts are switched off until they are. Missing: %s.',
            'iarf-network',
        ),
        formatList(missing),
    );
}

/** Where a group's official records stand, in a few words for the list. */
function officialLine(official: NonNullable<ContactsSiteGroup['official']>): string {
    if (
        ['provider_unavailable', 'provider_missing', 'unknown_scopes', 'empty_answer'].includes(
            official.status,
        )
    )
        return __('official · needs attention', 'iarf-network');
    if (official.due || official.status === '' || official.status === 'incomplete')
        return __('official · catching up', 'iarf-network');
    return __('official', 'iarf-network');
}

function GroupRow({
    group,
    canMakeOfficial,
}: {
    group: ContactsSiteGroup;
    canMakeOfficial: boolean;
}) {
    const name =
        group.name ||
        sprintf(
            /* translators: %d: a group's number, shown when its name is unknown. */
            __('Group %d', 'iarf-network'),
            group.id,
        );
    const facts = adminGroupFacts(group);
    return (
        <li className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5">
            <span className="min-w-0">
                {group.slug ? (
                    <Link
                        to={`${ROOT}/groups/${group.slug}/address-book`}
                        className="font-medium text-gray-900 underline-offset-2 hover:underline"
                    >
                        {name}
                    </Link>
                ) : (
                    <span className="font-medium text-gray-900">{name}</span>
                )}
                {!group.enabled && (
                    <span className="ml-2 text-xs text-gray-500">
                        {__('contacts turned off, records kept', 'iarf-network')}
                    </span>
                )}
                {group.official && (
                    <span className="ml-2 text-xs font-medium text-gray-700">
                        {officialLine(group.official)}
                    </span>
                )}
                {(group.official?.requests ?? 0) > 0 && (
                    <span className="ml-2 text-xs font-medium text-amber-800">
                        {sprintf(
                            /* translators: %s: a number of stewards' requests. */
                            _n(
                                '%s request waiting',
                                '%s requests waiting',
                                group.official?.requests ?? 0,
                                'iarf-network',
                            ),
                            (group.official?.requests ?? 0).toLocaleString(),
                        )}
                    </span>
                )}
            </span>
            <span className="text-sm tabular-nums text-gray-600">
                {sprintf(
                    /* translators: %s: number of records. */
                    _n('%s record', '%s records', group.records, 'iarf-network'),
                    group.records.toLocaleString(),
                )}
                {group.trashed > 0 &&
                    ` · ${sprintf(
                        /* translators: %s: number of records in the trash. */
                        __('%s in the trash', 'iarf-network'),
                        group.trashed.toLocaleString(),
                    )}`}
            </span>
            <ul
                className="flex w-full flex-wrap gap-x-3 gap-y-0.5 text-xs leading-relaxed text-gray-500"
                style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
            >
                {facts.map((fact) => (
                    <li key={fact}>{fact}</li>
                ))}
            </ul>
            {(group.official || canMakeOfficial) && (
                <Link
                    to={`${ROOT}/admin/contacts/groups/${group.id}`}
                    className="text-xs font-medium text-primary underline-offset-2 hover:underline"
                >
                    {group.official
                        ? __('Official records', 'iarf-network')
                        : __('Make official', 'iarf-network')}
                </Link>
            )}
        </li>
    );
}

function KeyStatus({ suppression }: { suppression: ContactsSiteSettings['suppression'] }) {
    const keptOut = suppression.kept_out.site + suppression.kept_out.groups;
    let tone: 'info' | 'warning' | 'error' = 'info';
    let text: ReactNode;
    if (suppression.key === 'dedicated') {
        text = __('A dedicated key is configured for these fingerprints.', 'iarf-network');
    } else if (suppression.key === 'derived') {
        tone = 'warning';
        text = sprintf(
            /* translators: %s: the name of a configuration constant. */
            __(
                'The key is derived from the site’s security salts. It works, but if the salts are ever changed, the fingerprints stop matching and erased people could be recorded again. Define %s in wp-config.php, at least 32 characters long. Fingerprints made with one key do not match another, so do it before anyone is erased.',
                'iarf-network',
            ),
            KEY_CONSTANT,
        );
    } else {
        tone = 'error';
        text = sprintf(
            /* translators: %s: the name of a configuration constant. */
            __(
                'There is no key, so nobody can be kept out. Define %s in wp-config.php, at least 32 characters long.',
                'iarf-network',
            ),
            KEY_CONSTANT,
        );
    }
    return (
        <div className="max-w-2xl space-y-3">
            <InlineNotice tone={tone}>
                <span className="break-words">{text}</span>
            </InlineNotice>
            {suppression.dedicated_key_rejected && (
                <InlineNotice tone="warning">
                    {sprintf(
                        /* translators: %s: the name of a configuration constant. */
                        __(
                            '%s is defined but shorter than 32 characters, so the site ignores it.',
                            'iarf-network',
                        ),
                        KEY_CONSTANT,
                    )}
                </InlineNotice>
            )}
            <p className="text-sm text-gray-600">
                {keptOut === 0
                    ? __('No address is kept out yet.', 'iarf-network')
                    : sprintf(
                          /* translators: 1: total addresses, 2: addresses kept out of every group, 3: addresses kept out of one group. */
                          _n(
                              '%1$s address is kept out: %2$s from every group, %3$s from a single group.',
                              '%1$s addresses are kept out: %2$s from every group, %3$s from a single group.',
                              keptOut,
                              'iarf-network',
                          ),
                          keptOut.toLocaleString(),
                          suppression.kept_out.site.toLocaleString(),
                          suppression.kept_out.groups.toLocaleString(),
                      )}
            </p>
        </div>
    );
}

function SettingsForm({ settings }: { settings: ContactsSiteSettings }) {
    const queryClient = useQueryClient();
    // The settings as they were when the form opened, or as this form last saved them. The switches
    // are compared with this copy and its revision is the one a save names; a refetch moves neither.
    const [opened, setOpened] = useState(settings);
    const initial = {
        available: (opened.available ? 'on' : 'off') as Switch,
        suppression: (opened.suppression.enabled ? 'on' : 'off') as Switch,
        agents: (opened.agents_site_routes ? 'on' : 'off') as Switch,
    };
    const hasProviders = (settings.providers ?? []).length > 0;
    // Only the switch the administrator touched is held here; the others keep the copy's value.
    const [draft, setDraft] = useState<Partial<typeof initial>>({});
    const values = { ...initial, ...draft };
    const setValue = <Key extends keyof typeof initial>(key: Key, value: (typeof initial)[Key]) =>
        setDraft((current) => ({ ...current, [key]: value }));
    const [failure, setFailure] = useState('');
    const [saved, setSaved] = useState('');
    const dirty =
        values.available !== initial.available ||
        values.suppression !== initial.suppression ||
        values.agents !== initial.agents;

    const save = useMutation({
        mutationFn: () => {
            const changes: {
                available?: boolean;
                suppression?: boolean;
                agents_site_routes?: boolean;
            } = {};
            if (values.available !== initial.available)
                changes.available = values.available === 'on';
            if (values.suppression !== initial.suppression)
                changes.suppression = values.suppression === 'on';
            if (values.agents !== initial.agents)
                changes.agents_site_routes = values.agents === 'on';
            return updateContactsSiteSettings(opened.revision, changes);
        },
        onSuccess: (next) => {
            setFailure('');
            setSaved(__('Settings saved.', 'iarf-network'));
            setOpened(next);
            setDraft({});
            queryClient.setQueryData(QUERY_KEY, next);
        },
        onError: (error) => {
            setSaved('');
            const result = readContactFailure(
                error,
                __('The settings could not be saved.', 'iarf-network'),
            );
            setFailure(
                result.status === 409
                    ? __(
                          'Another administrator changed these settings in the meantime. Reload to see them.',
                          'iarf-network',
                      )
                    : result.message,
            );
        },
    });

    const changedBy =
        settings.updated_by && settings.updated_at
            ? sprintf(
                  /* translators: 1: a person's name, 2: a date. */
                  __('Last changed here by %1$s on %2$s.', 'iarf-network'),
                  settings.updated_by.name || __('a former administrator', 'iarf-network'),
                  formatCalendarDate(settings.updated_at, 'long'),
              )
            : '';

    return (
        <form
            noValidate
            onSubmit={(event) => {
                event.preventDefault();
                if (!dirty) return;
                setSaved('');
                save.mutate();
            }}
            className="max-w-3xl"
        >
            <Part
                title={__('Contacts for groups', 'iarf-network')}
                intro={__(
                    'A group can keep a directory of the people and organisations it works with, behind its own rules on who sees and edits what. Each group decides whether to use it.',
                    'iarf-network',
                )}
            >
                <OnOff
                    legend={__('Offer contacts to groups', 'iarf-network')}
                    name="available"
                    value={values.available}
                    onChange={(available) => setValue('available', available)}
                    on={{
                        label: __('On', 'iarf-network'),
                        detail: __(
                            'Group admins can turn on the Contacts tab in their group’s settings.',
                            'iarf-network',
                        ),
                    }}
                    off={{
                        label: __('Off', 'iarf-network'),
                        detail: __(
                            'No group sees its contacts. Nothing is deleted: switching on again brings every directory back as it was.',
                            'iarf-network',
                        ),
                    }}
                />
                <div className="space-y-2">
                    {settings.schema_current === false && (
                        <div className="max-w-2xl">
                            <InlineNotice tone="warning">
                                {schemaNotice(settings.schema_missing ?? [])}
                            </InlineNotice>
                        </div>
                    )}
                    <p className="text-sm text-gray-700">{usageLine(settings.totals)}</p>
                    {settings.groups.length > 0 && (
                        <ul
                            className="max-w-2xl divide-y divide-gray-200 border-y border-gray-200"
                            style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                        >
                            {settings.groups.map((group) => (
                                <GroupRow
                                    key={group.id}
                                    group={group}
                                    canMakeOfficial={hasProviders && group.enabled}
                                />
                            ))}
                        </ul>
                    )}
                </div>
            </Part>
            <Part
                title={__('People who must not be recorded again', 'iarf-network')}
                intro={__(
                    'When someone is erased from contacts, or asks not to be recorded, the site keeps a keyed fingerprint of their email address, never the address itself, and refuses to record that address again.',
                    'iarf-network',
                )}
            >
                <OnOff
                    legend={__('Keep them out', 'iarf-network')}
                    name="suppression"
                    value={values.suppression}
                    onChange={(suppression) => setValue('suppression', suppression)}
                    on={{
                        label: __('On', 'iarf-network'),
                        detail: __(
                            'Their addresses are refused in every group they were kept out of.',
                            'iarf-network',
                        ),
                    }}
                    off={{
                        label: __('Off', 'iarf-network'),
                        detail: __(
                            'The fingerprints are kept but not checked, so erased people could be recorded again.',
                            'iarf-network',
                        ),
                    }}
                />
                <KeyStatus suppression={settings.suppression} />
            </Part>
            {hasProviders && (
                <Part
                    title={__('Agents and official records', 'iarf-network')}
                    intro={__(
                        'Whatever is chosen here, agents and connected apps can read official groups, search official records and ask for a group to be brought up to date. They never change the switches on this page.',
                        'iarf-network',
                    )}
                >
                    <OnOff
                        legend={__('Official groups and records', 'iarf-network')}
                        name="agents"
                        value={values.agents}
                        onChange={(agents) => setValue('agents', agents)}
                        on={{
                            label: __('Agents may change them', 'iarf-network'),
                            detail: __(
                                'They can also make a group official, choose its categories and stewards, include or keep out single records and change official details, as the person they work for could. A steward’s agent also needs the group to let agents do everything.',
                                'iarf-network',
                            ),
                        }}
                        off={{
                            label: __('In the app only', 'iarf-network'),
                            detail: __(
                                'Those changes are made in the app, by administrators and stewards themselves.',
                                'iarf-network',
                            ),
                        }}
                    />
                </Part>
            )}
            <div className="space-y-3 border-t border-gray-200 pt-4">
                <div aria-live="assertive">
                    {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
                </div>
                <p aria-live="polite" className={saved ? 'text-sm text-gray-600' : 'sr-only'}>
                    {saved}
                </p>
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <div className="flex gap-2">
                        <Button
                            type="submit"
                            variant="primary"
                            label={
                                save.isPending
                                    ? __('Saving...', 'iarf-network')
                                    : __('Save settings', 'iarf-network')
                            }
                            disabled={save.isPending || !dirty}
                        />
                        {dirty && (
                            <Button
                                variant="ghost"
                                label={__('Undo changes', 'iarf-network')}
                                onClick={() => setDraft({})}
                            />
                        )}
                    </div>
                    {changedBy && <p className="text-xs text-gray-500">{changedBy}</p>}
                </div>
            </div>
        </form>
    );
}

export default function AdminContactsPage() {
    const { groupId } = useParams();
    const id = Number(groupId);
    if (groupId !== undefined && Number.isInteger(id) && id > 0)
        return <AdminOfficialGroupPage key={id} groupId={id} />;
    return <SiteContactsPage />;
}

/** Stewards' requests for member and individual records, across every official group. */
function StewardRequests() {
    const queryClient = useQueryClient();
    const [failure, setFailure] = useState('');
    const requests = useQuery({
        queryKey: REQUESTS_KEY,
        queryFn: getOfficialRequests,
        staleTime: 0,
    });
    const decide = useMutation({
        mutationFn: (choice: {
            request: ContactOfficialRequest;
            decision: 'approve' | 'decline';
        }) => decideOfficialRequest(choice.request.group.id, choice.request.id, choice.decision),
        onSuccess: () => {
            setFailure('');
            void queryClient.invalidateQueries({ queryKey: REQUESTS_KEY });
            void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
        },
        onError: (error) =>
            setFailure(
                readContactFailure(error, __('The answer could not be saved.', 'iarf-network'))
                    .message,
            ),
    });
    // A list that could not be loaded is not an empty list: say so, and offer another try.
    if (requests.isError && !requests.data)
        return (
            <Part title={__('Requests from stewards', 'iarf-network')}>
                <LoadFailed
                    query={requests}
                    message={__('The requests from stewards could not be loaded.', 'iarf-network')}
                />
            </Part>
        );
    const items = requests.data ?? [];
    if (items.length === 0) return null;
    return (
        <Part
            title={__('Requests from stewards', 'iarf-network')}
            intro={__(
                'Stewards of official groups ask for member and individual records, which only site administrators may share. Approving includes the record in that group.',
                'iarf-network',
            )}
        >
            <ul
                className="divide-y divide-gray-200 border-y border-gray-200"
                style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
            >
                {items.map((request) => (
                    <li
                        key={request.id}
                        className="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm"
                    >
                        <span className="min-w-0">
                            <span className="block font-medium text-gray-900">
                                {request.display_name || `${request.type} ${request.external_id}`}
                            </span>
                            <span className="block text-xs text-gray-500">
                                <Link
                                    to={`${ROOT}/admin/contacts/groups/${request.group.id}`}
                                    className={quietLinkClass}
                                >
                                    {request.group.name}
                                </Link>
                                {request.requested_by &&
                                    ` · ${sprintf(
                                        /* translators: 1: a person's name, 2: a date. */
                                        __('Asked by %1$s on %2$s', 'iarf-network'),
                                        request.requested_by.name,
                                        request.requested_at
                                            ? formatCalendarDate(request.requested_at, 'long')
                                            : '',
                                    )}`}
                            </span>
                        </span>
                        <span className="flex gap-1.5">
                            <Button
                                size="sm"
                                variant="soft"
                                label={__('Approve', 'iarf-network')}
                                disabled={decide.isPending}
                                onClick={async () => {
                                    if (await confirmApproveRequest())
                                        decide.mutate({ request, decision: 'approve' });
                                }}
                            />
                            <Button
                                size="sm"
                                variant="ghost"
                                label={__('Decline', 'iarf-network')}
                                disabled={decide.isPending}
                                onClick={() => decide.mutate({ request, decision: 'decline' })}
                            />
                        </span>
                    </li>
                ))}
            </ul>
            <div aria-live="assertive">
                {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
            </div>
        </Part>
    );
}

/** Members' and individuals' records that stewards included themselves, until an administrator reviews each. */
function StewardShared() {
    const queryClient = useQueryClient();
    const [failure, setFailure] = useState('');
    const shared = useQuery({ queryKey: SHARED_KEY, queryFn: getStewardShared, staleTime: 0 });
    const review = useMutation({
        mutationFn: (choice: { item: ContactStewardShared; decision: 'keep' | 'remove' }) =>
            choice.decision === 'keep'
                ? keepStewardShared(choice.item.group.id, choice.item.id)
                : removeOfficialSharing(choice.item.group.id, choice.item.id),
        onSuccess: () => {
            setFailure('');
            void queryClient.invalidateQueries({ queryKey: SHARED_KEY });
            void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
        },
        onError: (error) =>
            setFailure(
                readContactFailure(error, __('The answer could not be saved.', 'iarf-network'))
                    .message,
            ),
    });
    if (shared.isError && !shared.data)
        return (
            <Part title={__('Included by stewards', 'iarf-network')}>
                <LoadFailed
                    query={shared}
                    message={__(
                        'The records stewards included could not be loaded.',
                        'iarf-network',
                    )}
                />
            </Part>
        );
    const items = shared.data ?? [];
    if (items.length === 0) return null;
    return (
        <Part
            title={__('Included by stewards', 'iarf-network')}
            intro={__(
                'Stewards of these groups may share members’ and individuals’ records themselves. Keep each one, or remove it from the group.',
                'iarf-network',
            )}
        >
            <ul
                className="divide-y divide-gray-200 border-y border-gray-200"
                style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
            >
                {items.map((item) => (
                    <li
                        key={item.id}
                        className="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm"
                    >
                        <span className="min-w-0">
                            <span className="block font-medium text-gray-900">
                                {item.display_name || `${item.type} ${item.external_id}`}
                            </span>
                            <span className="block text-xs text-gray-500">
                                <Link
                                    to={`${ROOT}/admin/contacts/groups/${item.group.id}`}
                                    className={quietLinkClass}
                                >
                                    {item.group.name}
                                </Link>
                                {item.shared_by &&
                                    ` · ${sprintf(
                                        /* translators: 1: a person's name, 2: a date. */
                                        __('Included by %1$s on %2$s', 'iarf-network'),
                                        item.shared_by.name,
                                        item.shared_at
                                            ? formatCalendarDate(item.shared_at, 'long')
                                            : '',
                                    )}`}
                            </span>
                        </span>
                        <span className="flex gap-1.5">
                            <Button
                                size="sm"
                                variant="soft"
                                label={__('Keep', 'iarf-network')}
                                disabled={review.isPending}
                                onClick={() => review.mutate({ item, decision: 'keep' })}
                            />
                            <Button
                                size="sm"
                                variant="ghost"
                                label={__('Remove from this group', 'iarf-network')}
                                disabled={review.isPending}
                                onClick={async () => {
                                    if (await confirmRemoveFromGroup())
                                        review.mutate({ item, decision: 'remove' });
                                }}
                            />
                        </span>
                    </li>
                ))}
            </ul>
            <div aria-live="assertive">
                {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
            </div>
        </Part>
    );
}

function ChangeRow({
    change,
    undoing,
    onUndo,
}: {
    change: ContactOfficialChange;
    undoing: boolean;
    onUndo: (change: ContactOfficialChange) => void;
}) {
    const afterword = officialChangeAfterword(change);
    return (
        <li className="space-y-2 py-3 text-sm">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <span className="min-w-0">
                    <span className="block font-medium text-gray-900">
                        {change.display_name || `${change.type} ${change.external_id}`}
                    </span>
                    <span className="block text-xs leading-relaxed text-gray-500">
                        {change.group ? (
                            <Link
                                to={`${ROOT}/admin/contacts/groups/${change.group.id}`}
                                className={quietLinkClass}
                            >
                                {change.group.name}
                            </Link>
                        ) : (
                            __('Outside any group', 'iarf-network')
                        )}
                        {` · ${officialChangeByline(change)}`}
                    </span>
                </span>
                {change.can_undo && (
                    <Button
                        size="sm"
                        variant="ghost"
                        label={
                            undoing ? __('Undoing...', 'iarf-network') : __('Undo', 'iarf-network')
                        }
                        disabled={undoing}
                        onClick={() => onUndo(change)}
                    />
                )}
            </div>
            {/* Every cell sets all its padding, its background and its border: the theme's
                .entry-content table rules otherwise pad each cell by 16px and tint the head. */}
            <table className="mb-0 w-full table-fixed text-left text-xs">
                <thead className="text-gray-500">
                    <tr>
                        <th
                            scope="col"
                            className="w-1/2 border-0 bg-transparent pb-1 pl-0 pr-3 pt-0 font-medium text-gray-500"
                        >
                            {__('Before', 'iarf-network')}
                        </th>
                        <th
                            scope="col"
                            className="w-1/2 border-0 bg-transparent px-0 pb-1 pt-0 font-medium text-gray-500"
                        >
                            {__('After', 'iarf-network')}
                        </th>
                    </tr>
                </thead>
                {change.fields.map((field) => (
                    <tbody key={field} className="align-top">
                        <tr>
                            <th
                                scope="rowgroup"
                                colSpan={2}
                                className="border-0 bg-transparent px-0 pb-0.5 pt-1.5 font-medium text-gray-700"
                            >
                                {fieldLabel(field)}
                            </th>
                        </tr>
                        <tr>
                            <td className="break-words border-0 bg-transparent py-0 pl-0 pr-3 text-gray-500">
                                {officialValueText(field, change.before[field])}
                            </td>
                            <td className="break-words border-0 bg-transparent px-0 py-0 text-gray-800">
                                {officialValueText(field, change.after[field])}
                            </td>
                        </tr>
                    </tbody>
                ))}
            </table>
            {afterword && <p className="text-xs text-gray-500">{afterword}</p>}
        </li>
    );
}

/** Writes to the official source made through this site, for as long as the site keeps them. */
function OfficialHistory() {
    const queryClient = useQueryClient();
    const [failure, setFailure] = useState('');
    const [done, setDone] = useState('');
    const history = useInfiniteQuery({
        queryKey: HISTORY_KEY,
        queryFn: ({ pageParam }) =>
            getOfficialHistory(
                pageParam > 0
                    ? { limit: HISTORY_PAGE, before_id: pageParam }
                    : { limit: HISTORY_PAGE },
            ),
        initialPageParam: 0,
        getNextPageParam: (last) => last.next_before_id ?? undefined,
        staleTime: 0,
    });
    const undo = useMutation({
        mutationFn: (change: ContactOfficialChange) => undoOfficialChange(change.id),
        onSuccess: (result) => {
            setFailure('');
            setDone(
                sprintf(
                    /* translators: %s: the name of a person or organisation. */
                    __('The change to %s was undone.', 'iarf-network'),
                    result.undone.display_name,
                ),
            );
            void queryClient.invalidateQueries({ queryKey: HISTORY_KEY });
        },
        onError: (error) => {
            setDone('');
            const result = readContactFailure(
                error,
                __('The change could not be undone.', 'iarf-network'),
            );
            setFailure(
                result.code === 'contacts_history_changed_since'
                    ? __(
                          'The record has changed since, so this change can no longer be undone. Change it back by hand if it is still needed.',
                          'iarf-network',
                      )
                    : result.message,
            );
            void queryClient.invalidateQueries({ queryKey: HISTORY_KEY });
        },
    });
    const items = history.data?.pages.flatMap((page) => page.items) ?? [];
    return (
        <Part
            title={__('Changes to official records', 'iarf-network')}
            intro={__(
                'What was changed in official records through this site in the last 90 days, by whom and how. Undoing a change puts back what it replaced, in the official record and in every group that holds it, unless the record has changed since.',
                'iarf-network',
            )}
        >
            {history.isError && !!history.data && !isRefused(history.error) && (
                <div className="mb-3">
                    <ReloadFailure
                        message={
                            readContactFailure(
                                history.error,
                                __('The changes could not be loaded.', 'iarf-network'),
                            ).message
                        }
                        onRetry={() => void history.refetch()}
                    />
                </div>
            )}
            {history.isLoading ? (
                <LoadingText />
            ) : history.isError && (!history.data || isRefused(history.error)) ? (
                <ErrorState
                    message={
                        readContactFailure(
                            history.error,
                            __('The changes could not be loaded.', 'iarf-network'),
                        ).message
                    }
                    onRetry={() => void history.refetch()}
                />
            ) : items.length === 0 ? (
                <p className="text-sm text-gray-600">
                    {__(
                        'No official record has been changed through this site in the last 90 days.',
                        'iarf-network',
                    )}
                </p>
            ) : (
                <>
                    <ul
                        className="divide-y divide-gray-200 border-y border-gray-200"
                        style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                    >
                        {items.map((change) => (
                            <ChangeRow
                                key={change.id}
                                change={change}
                                undoing={undo.isPending && undo.variables?.id === change.id}
                                onUndo={(target) => {
                                    setDone('');
                                    undo.mutate(target);
                                }}
                            />
                        ))}
                    </ul>
                    {history.hasNextPage && (
                        <Button
                            size="sm"
                            variant="ghost"
                            label={
                                history.isFetchingNextPage
                                    ? __('Loading...', 'iarf-network')
                                    : __('Show older changes', 'iarf-network')
                            }
                            disabled={history.isFetchingNextPage}
                            onClick={() => void history.fetchNextPage()}
                        />
                    )}
                </>
            )}
            <div aria-live="assertive">
                {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
            </div>
            <p aria-live="polite" className={done ? 'text-sm text-gray-600' : 'sr-only'}>
                {done}
            </p>
        </Part>
    );
}

function SiteContactsPage() {
    const query = useQuery({
        queryKey: QUERY_KEY,
        queryFn: getContactsSiteSettings,
        staleTime: 0,
    });
    return (
        <div className="mx-auto max-w-4xl space-y-6 px-4 py-8">
            <div className="flex flex-col gap-1 text-primary">
                <Heading as="h1" size="section" weight="bold">
                    {__('Contacts', 'iarf-network')}
                </Heading>
                <p className="max-w-2xl text-sm text-gray-600">
                    {__(
                        'These settings apply to every group. Agents and connected apps working for an administrator can read them but not change them.',
                        'iarf-network',
                    )}
                </p>
            </div>
            {query.isError && !!query.data && !isRefused(query.error) && (
                <div className="mb-3">
                    <ReloadFailure
                        message={
                            readContactFailure(
                                query.error,
                                __('The settings could not be loaded.', 'iarf-network'),
                            ).message
                        }
                        onRetry={() => void query.refetch()}
                    />
                </div>
            )}
            {query.isLoading ? (
                <LoadingText />
            ) : !query.data || isRefused(query.error) ? (
                <ErrorState
                    message={
                        readContactFailure(
                            query.error,
                            __('The settings could not be loaded.', 'iarf-network'),
                        ).message
                    }
                    onRetry={() => void query.refetch()}
                />
            ) : (
                <>
                    <StewardRequests />
                    <StewardShared />
                    <SettingsForm settings={query.data} />
                    {(query.data.providers ?? []).length > 0 && (
                        <div className="max-w-3xl border-t border-gray-200 pt-6">
                            <OfficialHistory />
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
