import { useId, useState } from 'react';
import { Link } from 'react-router';
import { useMutation, useQuery } from '@tanstack/react-query';
import {
    getStewardView,
    linkOfficialRecord,
    proposeOfficialRecord,
    searchStewardRecords,
} from '@/api';
import type { ContactProviderHit, ContactRecord } from '@/api';
import { Button, Heading, LoadFailed, TextField } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { countryName } from '@/shared/i18n/countryNames';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { readContactFailure } from './contactErrors';
import { stewardKey, useContacts } from './contactsContext';
import { InlineNotice, LoadingText, labelClass, quietLinkClass } from './contactUi';
import type { OfficialPanel } from './officialMenu';
import { useRefreshContacts } from './useContactsData';

/** Its source keeps at most this many addresses for a record. */
const MAX_OFFICIAL_EMAILS = 3;

function hitFacts(hit: ContactProviderHit): string {
    return [hit.organisation_name, hit.country ? countryName(hit.country) : '', ...hit.emails]
        .filter(Boolean)
        .join(' · ');
}

/** A record of the provider to link to: a button, or why it cannot be one. */
function HitRow({
    hit,
    record,
    lockAdminOnly,
    busy,
    onLink,
}: {
    hit: ContactProviderHit;
    record: ContactRecord;
    /** Whether member and individual records are left to site administrators. */
    lockAdminOnly: boolean;
    busy: boolean;
    onLink: (hit: ContactProviderHit) => void;
}) {
    const { base } = useContacts();
    const elsewhere = hit.group?.contact_id && hit.group.contact_id !== record.id;
    const locked = lockAdminOnly && hit.admin_only;
    const facts = hitFacts(hit);
    return (
        <li className="flex flex-wrap items-start justify-between gap-2 py-2.5 text-sm">
            <span className="min-w-0 space-y-0.5">
                <span className="block font-medium text-gray-900">{hit.display_name}</span>
                {facts && <span className="block break-words text-xs text-gray-500">{facts}</span>}
                {elsewhere ? (
                    <span className="block text-xs text-gray-500">
                        {__('Already in this group as another record.', 'iarf-network')}{' '}
                        <Link to={`${base}/${hit.group?.contact_id}`} className={quietLinkClass}>
                            {__('Open it', 'iarf-network')}
                        </Link>
                    </span>
                ) : (
                    locked && (
                        <span className="block text-xs text-gray-500">
                            {__(
                                'A member or individual record: only a site administrator can link it.',
                                'iarf-network',
                            )}
                        </span>
                    )
                )}
            </span>
            {!elsewhere && !locked && (
                <Button
                    size="sm"
                    variant="soft"
                    label={__('Link', 'iarf-network')}
                    disabled={busy}
                    onClick={() => onLink(hit)}
                />
            )}
        </li>
    );
}

/** Below a record's header: find its counterpart in the source, or add it there. */
export function OfficialRecordPanel({
    record,
    panel,
    onClose,
}: {
    record: ContactRecord;
    panel: OfficialPanel;
    onClose: () => void;
}) {
    const { groupId, official } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const headingId = useId();
    const view = useQuery({
        queryKey: stewardKey(groupId),
        queryFn: () => getStewardView(groupId),
        staleTime: 0,
    });
    const [text, setText] = useState(record.display_name);
    const [hits, setHits] = useState<ContactProviderHit[] | null>(null);
    const [scope, setScope] = useState('');
    const [matches, setMatches] = useState<ContactProviderHit[] | null>(null);
    const [failure, setFailure] = useState('');
    const provider = official?.provider_name ?? '';

    const search = useMutation({
        mutationFn: () => searchStewardRecords(groupId, { text: text.trim(), kind: record.kind }),
        onSuccess: (result) => {
            setFailure('');
            setHits(result);
        },
        onError: (error) =>
            setFailure(readContactFailure(error, __('The search failed.', 'iarf-network')).message),
    });
    const done = (message: string) => {
        void refresh();
        toast.success(message, { duration: 4000 });
        onClose();
    };
    const link = useMutation({
        mutationFn: (hit: ContactProviderHit) =>
            linkOfficialRecord(groupId, record.id, { type: hit.type, external_id: hit.id }),
        onSuccess: () =>
            done(
                sprintf(
                    /* translators: %s: the name of a source of official records, such as "IARF records". */
                    __('Linked. Its details now come from %s.', 'iarf-network'),
                    provider,
                ),
            ),
        onError: (error) =>
            setFailure(
                readContactFailure(error, __('The records could not be linked.', 'iarf-network'))
                    .message,
            ),
    });
    const propose = useMutation({
        mutationFn: (confirmNew: boolean) =>
            proposeOfficialRecord(groupId, record.id, {
                scope_id: scope || (view.data?.scopes[0]?.id ?? ''),
                confirm_new: confirmNew,
            }),
        onSuccess: () =>
            done(
                sprintf(
                    /* translators: %s: the name of a source of official records, such as "IARF records". */
                    __('Added to %s and linked.', 'iarf-network'),
                    provider,
                ),
            ),
        onError: (error) => {
            const result = readContactFailure(
                error,
                __('The record could not be added.', 'iarf-network'),
            );
            const found = result.data.matches;
            if (result.code === 'contacts_official_duplicate' && Array.isArray(found)) {
                setFailure('');
                setMatches(found as ContactProviderHit[]);
                return;
            }
            setFailure(result.message);
        },
    });
    const askToLink = async (hit: ContactProviderHit) => {
        if (
            await confirmDialog({
                title: __('Link these records?', 'iarf-network'),
                message: sprintf(
                    /* translators: 1: a contact's name, 2: the name of a source of official records. */
                    __(
                        '%1$s will take its name and contact details from %2$s from now on, replacing the ones it has here. The group’s notes, history, labels and links stay.',
                        'iarf-network',
                    ),
                    record.display_name,
                    provider,
                ),
                confirmLabel: __('Link', 'iarf-network'),
            })
        )
            link.mutate(hit);
    };

    if (!official) return null;
    // Stewards leave member and individual records to site administrators unless the group lets them share those.
    const lockAdminOnly =
        view.data?.role !== 'site_admin' && view.data?.may_share_admin_only !== true;
    const busy = link.isPending || propose.isPending;
    const emails = [...record.emails].sort((a, b) => Number(b.is_primary) - Number(a.is_primary));
    const tooManyEmails = emails.length > MAX_OFFICIAL_EMAILS;
    const scopes = view.data?.scopes ?? [];
    const sent: Array<[string, string]> = [
        [__('Name', 'iarf-network'), record.display_name],
        [__('Email addresses', 'iarf-network'), emails.map((email) => email.email).join(', ')],
        [
            __('Phone numbers', 'iarf-network'),
            record.phones.map((phone) => phone.number).join(', '),
        ],
        [
            __('On the web', 'iarf-network'),
            [record.website, ...record.web_profiles.map((profile) => profile.url)]
                .filter(Boolean)
                .join(', '),
        ],
        [__('Country', 'iarf-network'), record.country ? countryName(record.country) : ''],
    ];

    return (
        <section
            aria-labelledby={headingId}
            className="mb-5 flex flex-col gap-3 rounded-xl border border-gray-200 bg-gray-50 p-4"
        >
            <div className="flex items-start justify-between gap-3">
                <Heading as="h3" size="body" weight="bold" id={headingId}>
                    {panel === 'link'
                        ? sprintf(
                              /* translators: %s: the name of a source of official records, such as "IARF records". */
                              __('Link to a record in %s', 'iarf-network'),
                              provider,
                          )
                        : sprintf(
                              /* translators: %s: the name of a source of official records, such as "IARF records". */
                              __('Add to %s', 'iarf-network'),
                              provider,
                          )}
                </Heading>
                <Button
                    size="sm"
                    variant="ghost"
                    label={__('Close', 'iarf-network')}
                    onClick={onClose}
                />
            </div>

            {panel === 'link' && (
                <>
                    <p className="text-sm leading-relaxed text-gray-700">
                        {sprintf(
                            /* translators: %s: the name of a source of official records, such as "IARF records". */
                            __(
                                'Find the record in %s for the same person or organisation. Once linked, its name and contact details stay in step with that record.',
                                'iarf-network',
                            ),
                            provider,
                        )}
                    </p>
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
                                aria-label={__('Find a record by name', 'iarf-network')}
                                icon="search"
                                fieldSize="sm"
                            />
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
                                {hits.map((hit) => (
                                    <HitRow
                                        key={`${hit.type}:${hit.id}`}
                                        hit={hit}
                                        record={record}
                                        lockAdminOnly={lockAdminOnly}
                                        busy={busy}
                                        onLink={(chosen) => void askToLink(chosen)}
                                    />
                                ))}
                            </ul>
                        ))}
                </>
            )}

            {panel === 'propose' && view.isLoading && <LoadingText />}
            {panel === 'propose' && view.isError && !view.data && (
                <LoadFailed
                    query={view}
                    message={__(
                        'The options for proposing a record could not be loaded.',
                        'iarf-network',
                    )}
                />
            )}
            {panel === 'propose' && view.data && matches === null && (
                <>
                    <p className="text-sm leading-relaxed text-gray-700">
                        {sprintf(
                            /* translators: %s: the name of a source of official records, such as "IARF records". */
                            __(
                                '%s gets a new record with these details, and this record is linked to it. Notes, history, labels and links stay in the group.',
                                'iarf-network',
                            ),
                            provider,
                        )}
                    </p>
                    <dl className="space-y-1.5 text-sm">
                        {sent.map(([label, value]) => (
                            <div key={label} className="grid gap-x-3 sm:grid-cols-[10rem_1fr]">
                                <dt className={labelClass}>{label}</dt>
                                <dd className="break-words text-gray-800">
                                    {value || __('None', 'iarf-network')}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    {tooManyEmails && (
                        <InlineNotice tone="warning">
                            {sprintf(
                                /* translators: %s: the name of a source of official records, such as "IARF records". */
                                __(
                                    '%s keeps at most three email addresses for a record. Remove one first.',
                                    'iarf-network',
                                ),
                                provider,
                            )}
                        </InlineNotice>
                    )}
                    {scopes.length > 1 ? (
                        <fieldset>
                            <legend className={labelClass}>
                                {__('File it under', 'iarf-network')}
                            </legend>
                            <div className="mt-1.5 flex flex-col gap-1">
                                {scopes.map((item) => (
                                    <label
                                        key={item.id}
                                        className="flex min-h-[2.75rem] items-center gap-2 text-sm text-gray-800 md:min-h-0"
                                    >
                                        <input
                                            type="radio"
                                            name={`${headingId}-scope`}
                                            value={item.id}
                                            checked={scope === item.id}
                                            onChange={() => setScope(item.id)}
                                            className="h-4 w-4 text-primary"
                                        />
                                        {item.label}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    ) : (
                        scopes[0] && (
                            <p className="text-sm text-gray-700">
                                {sprintf(
                                    /* translators: %s: the name of a category. */
                                    __('Filed under %s.', 'iarf-network'),
                                    scopes[0].label,
                                )}
                            </p>
                        )
                    )}
                    <div>
                        <Button
                            variant="primary"
                            label={
                                propose.isPending
                                    ? __('Adding...', 'iarf-network')
                                    : sprintf(
                                          /* translators: %s: the name of a source of official records, such as "IARF records". */
                                          __('Add to %s', 'iarf-network'),
                                          provider,
                                      )
                            }
                            disabled={
                                busy ||
                                tooManyEmails ||
                                (scopes.length > 1 && !scope) ||
                                !scopes.length
                            }
                            onClick={() => propose.mutate(false)}
                        />
                    </div>
                </>
            )}
            {panel === 'propose' && matches !== null && (
                <>
                    <p className="text-sm leading-relaxed text-gray-700">
                        {sprintf(
                            /* translators: %s: the name of a source of official records, such as "IARF records". */
                            __(
                                '%s may already have this record. Link to it if it is the same, or add a new one.',
                                'iarf-network',
                            ),
                            provider,
                        )}
                    </p>
                    <ul
                        className="divide-y divide-gray-200 border-y border-gray-200"
                        style={{ listStyle: 'none', margin: 0, paddingLeft: 0 }}
                    >
                        {matches.map((hit) => (
                            <HitRow
                                key={`${hit.type}:${hit.id}`}
                                hit={hit}
                                record={record}
                                lockAdminOnly={lockAdminOnly}
                                busy={busy}
                                onLink={(chosen) => void askToLink(chosen)}
                            />
                        ))}
                    </ul>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="default"
                            label={__('Add as a new record', 'iarf-network')}
                            disabled={busy}
                            onClick={() => propose.mutate(true)}
                        />
                        <Button
                            variant="ghost"
                            label={__('Back', 'iarf-network')}
                            disabled={busy}
                            onClick={() => setMatches(null)}
                        />
                    </div>
                </>
            )}
            <div aria-live="assertive">
                {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
            </div>
        </section>
    );
}
