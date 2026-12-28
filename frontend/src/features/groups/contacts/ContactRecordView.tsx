import { useState } from 'react';
import type { ReactNode } from 'react';
import { Link, useNavigate } from 'react-router';
import { useMutation } from '@tanstack/react-query';
import { deleteContact, restoreContact } from '@/api';
import type { ContactAffiliation, ContactRecord } from '@/api';
import Icon from '@/shared/components/Icon';
import { Button, IconButton } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { countryName } from '@/shared/i18n/countryNames';
import { formatList, languageName } from '@/shared/i18n/locale';
import { interpolate } from '@/shared/i18n/interpolate';
import { __, sprintf } from '@/shared/i18n/wordpress';
import ContactHistory from './ContactHistory';
import ContactLinks from './ContactLinks';
import WhoCanSeeSection from './ContactRestrictions';
import { LevelMark } from './Sensitivity';
import { formatCalendarDate, formatMonth } from './contactDates';
import { isRefused, readContactFailure } from './contactErrors';
import { OfficialMark } from './OfficialMark';
import { OfficialRecordPanel } from './OfficialRecordPanel';
import { useOfficialMenuItems } from './officialMenu';
import type { OfficialPanel } from './officialMenu';
import { useContacts } from './contactsContext';
import {
    BackLink,
    Chip,
    ErrorState,
    FollowUpDate,
    InlineNotice,
    LoadingText,
    LockMark,
    Menu,
    PlainText,
    ReloadFailure,
    Section,
    StageText,
    quietLinkClass,
} from './contactUi';
import { useContactRecord, useRefreshContacts } from './useContactsData';
import { plainLabels } from './levels';
import { labelLockText, personName } from './whoCanSee';

function CopyButton({ value, label }: { value: string; label: string }) {
    return (
        <IconButton
            variant="ghost"
            size="xs"
            icon="copy"
            aria-label={label}
            title={label}
            onClick={() => {
                navigator.clipboard
                    .writeText(value)
                    .then(() => toast.success(__('Copied', 'iarf-network'), { duration: 2000 }))
                    .catch(() => toast.error(__('Could not copy.', 'iarf-network')));
            }}
        />
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="grid grid-cols-1 gap-0.5 py-1 sm:grid-cols-[8rem_1fr] sm:gap-4">
            <dt className="text-sm text-gray-500">{label}</dt>
            <dd className="min-w-0 text-sm text-gray-900">{children}</dd>
        </div>
    );
}

function GetInTouch({ record }: { record: ContactRecord }) {
    const emails = [...record.emails].sort((a, b) => Number(b.is_primary) - Number(a.is_primary));
    const place = [record.location, record.country ? countryName(record.country) : '']
        .filter(Boolean)
        .join(', ');
    const has =
        emails.length ||
        record.phones.length ||
        record.website ||
        record.web_profiles.length ||
        place ||
        record.languages.length ||
        record.contact_guidance;
    if (!has) return null;
    return (
        <Section title={__('Get in touch', 'iarf-network')}>
            <dl>
                {emails.length > 0 && (
                    <Row
                        label={
                            emails.length > 1
                                ? __('Emails', 'iarf-network')
                                : __('Email', 'iarf-network')
                        }
                    >
                        <ul>
                            {emails.map((email) => (
                                <li key={email.email} className="flex min-w-0 items-center gap-1">
                                    <a
                                        href={`mailto:${email.email}`}
                                        className={`truncate ${quietLinkClass}`}
                                    >
                                        {email.email}
                                    </a>
                                    {email.label && (
                                        <span className="text-gray-500">({email.label})</span>
                                    )}
                                    <CopyButton
                                        value={email.email}
                                        label={sprintf(
                                            /* translators: %s: an email address. */
                                            __('Copy %s', 'iarf-network'),
                                            email.email,
                                        )}
                                    />
                                </li>
                            ))}
                        </ul>
                    </Row>
                )}
                {record.phones.length > 0 && (
                    <Row label={__('Phone', 'iarf-network')}>
                        <ul>
                            {record.phones.map((phone) => (
                                <li key={phone.number} className="flex items-center gap-1">
                                    <a
                                        href={`tel:${phone.number.replace(/\s+/g, '')}`}
                                        className={quietLinkClass}
                                    >
                                        {phone.number}
                                    </a>
                                    {phone.label && (
                                        <span className="text-gray-500">({phone.label})</span>
                                    )}
                                    <CopyButton
                                        value={phone.number}
                                        label={sprintf(
                                            /* translators: %s: a phone number. */
                                            __('Copy %s', 'iarf-network'),
                                            phone.number,
                                        )}
                                    />
                                </li>
                            ))}
                        </ul>
                    </Row>
                )}
                {(record.website || record.web_profiles.length > 0) && (
                    <Row label={__('On the web', 'iarf-network')}>
                        <ul className="space-y-0.5">
                            {record.website && (
                                <li>
                                    <a
                                        href={record.website}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className={`break-all ${quietLinkClass}`}
                                    >
                                        {record.website
                                            .replace(/^https?:\/\//, '')
                                            .replace(/\/$/, '')}
                                    </a>
                                </li>
                            )}
                            {record.web_profiles.map((profile) => (
                                <li key={profile.url}>
                                    <a
                                        href={profile.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className={`break-all ${quietLinkClass}`}
                                    >
                                        {profile.label || profile.url.replace(/^https?:\/\//, '')}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </Row>
                )}
                {place && <Row label={__('Based in', 'iarf-network')}>{place}</Row>}
                {record.languages.length > 0 && (
                    <Row label={__('Languages', 'iarf-network')}>
                        {formatList(record.languages.map((code) => languageName(code, code)))}
                    </Row>
                )}
            </dl>
            {record.contact_guidance && (
                <blockquote className="mx-0 mb-0 mt-3 border-l-2 border-gray-300 pl-3 text-sm italic leading-relaxed text-gray-700">
                    <PlainText text={record.contact_guidance} className="text-gray-700" />
                </blockquote>
            )}
        </Section>
    );
}

function FollowUp({ record, editPath }: { record: ContactRecord; editPath: string }) {
    const { rights, currentUserId } = useContacts();
    const lead = record.lead_user_id ? record.people[String(record.lead_user_id)] : undefined;
    if (
        !record.next_step &&
        !record.next_step_due &&
        !record.lead_user_id &&
        record.known_by.length === 0
    )
        return null;
    const formerLead = !!record.lead_user_id && (!lead || !lead.member);
    return (
        <Section title={__('Follow-up', 'iarf-network')}>
            <dl>
                {record.next_step && (
                    <Row label={__('Next step', 'iarf-network')}>
                        <PlainText text={record.next_step} className="text-sm" />
                    </Row>
                )}
                {record.next_step_due && (
                    <Row label={__('By', 'iarf-network')}>
                        <FollowUpDate
                            date={record.next_step_due}
                            style="long"
                            className="text-sm"
                        />
                    </Row>
                )}
                {record.lead_user_id && (
                    <Row label={__('Lead', 'iarf-network')}>
                        {lead
                            ? record.lead_user_id === currentUserId
                                ? __('You', 'iarf-network')
                                : lead.name
                            : ''}
                        {formerLead && (
                            <span className="text-gray-500">
                                {lead ? ' ' : ''}
                                {__('(former member)', 'iarf-network')}
                            </span>
                        )}
                        {formerLead && rights.edit && record.can.edit && (
                            <Link to={editPath} className={`ml-2 ${quietLinkClass}`}>
                                {__('Choose a new lead', 'iarf-network')}
                            </Link>
                        )}
                    </Row>
                )}
                {record.known_by.length > 0 && (
                    <Row label={__('Known by', 'iarf-network')}>
                        {formatList(
                            record.known_by.map((id) =>
                                personName(record.people, id, currentUserId),
                            ),
                        )}
                    </Row>
                )}
            </dl>
        </Section>
    );
}

function Affiliations({ record }: { record: ContactRecord }) {
    const { base } = useContacts();
    if (record.affiliations.length === 0) return null;
    const person = record.kind === 'person';
    const sorted = [...record.affiliations].sort(
        (a, b) => Number(b.is_current) - Number(a.is_current),
    );
    const other = (item: ContactAffiliation) => (person ? item.organisation : item.person);
    return (
        <Section
            title={person ? __('Organisations', 'iarf-network') : __('People', 'iarf-network')}
        >
            <ul className="space-y-1.5 text-sm">
                {sorted.map((item) => (
                    <li key={item.id} className="leading-relaxed">
                        <Link to={`${base}/${other(item).id}`} className={quietLinkClass}>
                            {other(item).display_name}
                        </Link>
                        {item.role_title && (
                            <span className="text-gray-700">{`, ${item.role_title}`}</span>
                        )}
                        {item.source === 'provider' && (
                            <span className="ml-2 text-xs text-gray-500">
                                {__('from the official record', 'iarf-network')}
                            </span>
                        )}
                        {!item.is_current && (
                            <span className="ml-2 text-xs text-gray-500">
                                {__('past', 'iarf-network')}
                            </span>
                        )}
                        {item.note && <span className="block text-gray-600">{item.note}</span>}
                    </li>
                ))}
            </ul>
        </Section>
    );
}

function Subtitle({ record }: { record: ContactRecord }) {
    const { base } = useContacts();
    if (record.kind === 'organisation') {
        return (
            <p className="text-sm text-gray-600">
                {__('Organisation', 'iarf-network')}
                {record.parent && (
                    <>
                        {' · '}
                        {interpolate(
                            /* translators: the organisation another one belongs to. */
                            __('Part of <parent/>', 'iarf-network'),
                            {
                                parent: (
                                    <Link
                                        to={`${base}/${record.parent.id}`}
                                        className={quietLinkClass}
                                    >
                                        {record.parent.display_name}
                                    </Link>
                                ),
                            },
                        )}
                    </>
                )}
            </p>
        );
    }
    const current = record.affiliations.find((item) => item.is_current);
    if (!current) return null;
    const link = (
        <Link to={`${base}/${current.organisation.id}`} className={quietLinkClass}>
            {current.organisation.display_name}
        </Link>
    );
    if (!current.role_title) return <p className="text-sm text-gray-600">{link}</p>;
    return (
        <p className="text-sm text-gray-600">
            {interpolate(
                /* translators: a role at an organisation, e.g. "Secretary at Geneva Interfaith Council". */
                __('<role/> at <organisation/>', 'iarf-network'),
                { role: <span>{current.role_title}</span>, organisation: link },
            )}
        </p>
    );
}

export default function ContactRecordView({
    contactId,
    listPath,
    listState,
}: {
    contactId: number;
    listPath: string;
    listState: unknown;
}) {
    const { groupId, base, rights, stages, labels, options } = useContacts();
    const navigate = useNavigate();
    const refresh = useRefreshContacts(groupId);
    const query = useContactRecord(groupId, contactId);
    const [adding, setAdding] = useState(false);
    const [officialPanel, setOfficialPanel] = useState<OfficialPanel | null>(null);
    const officialItems = useOfficialMenuItems(query.data, setOfficialPanel, () =>
        navigate(listPath, { state: listState }),
    );

    const trash = useMutation({
        mutationFn: ({
            record,
            forever,
            permanent,
        }: {
            record: ContactRecord;
            forever: boolean;
            permanent?: boolean;
        }) => deleteContact(groupId, record.id, record.revision, forever, permanent),
        onSuccess: (_result, { forever, permanent }) => {
            void refresh();
            toast.success(
                forever || permanent
                    ? __('Deleted for good.', 'iarf-network')
                    : __('Moved to the trash.', 'iarf-network'),
                { duration: 3000 },
            );
            navigate(listPath, { state: listState });
        },
        onError: (error) =>
            toast.error(
                readContactFailure(error, __('The contact could not be deleted.', 'iarf-network'))
                    .message,
            ),
    });
    const restore = useMutation({
        mutationFn: () => restoreContact(groupId, contactId),
        onSuccess: (restored) => {
            void refresh();
            toast.success(restored.notice || __('Restored.', 'iarf-network'), {
                duration: restored.notice ? 6000 : 3000,
            });
        },
        onError: (error) =>
            toast.error(
                readContactFailure(error, __('The contact could not be restored.', 'iarf-network'))
                    .message,
            ),
    });

    if (query.isLoading) return <LoadingText />;
    if (!query.data || isRefused(query.error)) {
        const failure = readContactFailure(
            query.error,
            __('This contact could not be loaded.', 'iarf-network'),
        );
        if (failure.status === 404)
            return (
                <div className="p-6">
                    <InlineNotice>{failure.message}</InlineNotice>
                </div>
            );
        return <ErrorState message={failure.message} onRetry={() => void query.refetch()} />;
    }

    const record = query.data;
    const editPath = `${base}/${record.id}/edit`;
    const inTrash = !!record.deleted_at;
    // A record kept in step with an official source leaves the group only through an administrator.
    const linked = record.official?.status === 'linked';
    const departed = record.official?.status === 'departed';
    // The level stands next to the name, so only ordinary labels are listed as labels.
    const recordLabels = plainLabels(labels).filter((label) => record.labels.includes(label.id));
    const menuItems = inTrash
        ? []
        : linked
          ? officialItems
          : [
                ...officialItems,
                ...(record.can.edit
                    ? [
                          {
                              key: 'trash',
                              label: __('Move to trash', 'iarf-network'),
                              onSelect: async () => {
                                  if (
                                      await confirmDialog({
                                          message: __(
                                              'Move this contact to the trash? A manager can restore it for 30 days.',
                                              'iarf-network',
                                          ),
                                          confirmLabel: __('Move to trash', 'iarf-network'),
                                      })
                                  )
                                      trash.mutate({ record, forever: false });
                              },
                          },
                      ]
                    : []),
                ...(rights.loosen && options.suppression && record.emails.length > 0
                    ? [
                          {
                              key: 'forever',
                              label: __('Delete and never record again…', 'iarf-network'),
                              tone: 'danger' as const,
                              onSelect: async () => {
                                  if (
                                      await confirmDialog({
                                          title: __(
                                              'Delete and never record again?',
                                              'iarf-network',
                                          ),
                                          message: __(
                                              'The contact and its history are removed for good, and its email addresses can never be added to this group again. This cannot be undone.',
                                              'iarf-network',
                                          ),
                                          confirmLabel: __('Delete for good', 'iarf-network'),
                                          tone: 'danger',
                                      })
                                  )
                                      trash.mutate({ record, forever: true });
                              },
                          },
                      ]
                    : []),
                // Without an address nothing is kept out, so the promise is not offered: only a plain deletion.
                ...(rights.loosen && record.emails.length === 0
                    ? [
                          {
                              key: 'permanent',
                              label: __('Delete for good…', 'iarf-network'),
                              tone: 'danger' as const,
                              onSelect: async () => {
                                  if (
                                      await confirmDialog({
                                          title: __('Delete for good?', 'iarf-network'),
                                          message: __(
                                              'The contact and its history are removed for good. Nothing prevents someone from entering this person again, because the contact has no email address to keep out. This cannot be undone.',
                                              'iarf-network',
                                          ),
                                          confirmLabel: __('Delete for good', 'iarf-network'),
                                          tone: 'danger',
                                      })
                                  )
                                      trash.mutate({ record, forever: false, permanent: true });
                              },
                          },
                      ]
                    : []),
            ];

    return (
        <article className="px-4 pb-8 pt-3 md:px-6 md:pt-5">
            <div className="md:hidden">
                <BackLink
                    to={listPath}
                    state={listState}
                    label={__('All contacts', 'iarf-network')}
                />
            </div>
            {query.isError && (
                <div className="mb-4">
                    <ReloadFailure
                        message={
                            readContactFailure(
                                query.error,
                                __('This contact could not be loaded.', 'iarf-network'),
                            ).message
                        }
                        onRetry={() => void query.refetch()}
                    />
                </div>
            )}
            {inTrash && (
                <div className="mb-4">
                    <InlineNotice tone="warning">
                        <p>
                            {sprintf(
                                /* translators: %s: the date a contact was moved to the trash. */
                                __(
                                    'In the trash since %s. It is removed for good 30 days after that.',
                                    'iarf-network',
                                ),
                                formatCalendarDate(record.deleted_at, 'long'),
                            )}
                        </p>
                        {rights.loosen && (
                            <Button
                                className="mt-2"
                                label={
                                    departed
                                        ? __('Restore as the group’s own', 'iarf-network')
                                        : __('Restore', 'iarf-network')
                                }
                                disabled={restore.isPending}
                                onClick={async () => {
                                    if (
                                        departed &&
                                        !(await confirmDialog({
                                            title: __(
                                                'Restore as the group’s own record?',
                                                'iarf-network',
                                            ),
                                            message: __(
                                                'It is no longer shared from the official records, so its official details (email addresses, phone numbers, web addresses, country) are removed. The name and the group’s own notes, history, labels and links stay.',
                                                'iarf-network',
                                            ),
                                            confirmLabel: __('Restore', 'iarf-network'),
                                        }))
                                    )
                                        return;
                                    restore.mutate();
                                }}
                            />
                        )}
                    </InlineNotice>
                </div>
            )}
            <header className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3 pb-4">
                <div className="w-full min-w-0 space-y-1 sm:w-auto sm:flex-1">
                    <h2 className="flex flex-wrap items-baseline gap-x-2.5 gap-y-1 text-2xl font-semibold leading-tight text-gray-900">
                        <span className="break-words">{record.display_name}</span>
                        {record.level ? (
                            <LevelMark level={record.level} large />
                        ) : (
                            record.restricted && <LockMark />
                        )}
                    </h2>
                    <Subtitle record={record} />
                    <StageText stage={record.stage} stages={stages} />
                    {record.official && <OfficialMark official={record.official} />}
                </div>
                {!inTrash && (
                    <div className="flex items-center gap-2">
                        {record.can.edit && (
                            <Link
                                to={editPath}
                                className="iarf-ui-button iarf-ui-button--default iarf-ui-button--sm"
                            >
                                <Icon
                                    name="pen-to-square"
                                    aria-hidden="true"
                                    className="iarf-ui-button__icon"
                                />
                                <span className="iarf-ui-button__label">
                                    {__('Edit', 'iarf-network')}
                                </span>
                            </Link>
                        )}
                        {rights.edit && (
                            <Button
                                size="sm"
                                variant="default"
                                label={__('Add to history', 'iarf-network')}
                                onClick={() => setAdding(true)}
                            />
                        )}
                        {menuItems.length > 0 && (
                            <Menu
                                label={__('More actions', 'iarf-network')}
                                items={menuItems}
                                trigger={(props) => (
                                    <IconButton
                                        {...props}
                                        size="sm"
                                        variant="ghost"
                                        icon="ellipsis-vertical"
                                        aria-label={__('More actions', 'iarf-network')}
                                    />
                                )}
                            />
                        )}
                    </div>
                )}
            </header>
            {officialPanel && !inTrash && !linked && (
                <OfficialRecordPanel
                    record={record}
                    panel={officialPanel}
                    onClose={() => setOfficialPanel(null)}
                />
            )}
            <GetInTouch record={record} />
            <FollowUp record={record} editPath={editPath} />
            {record.notes && (
                <Section title={__('Notes', 'iarf-network')}>
                    <PlainText text={record.notes} className="text-sm" />
                </Section>
            )}
            <Affiliations record={record} />
            {recordLabels.length > 0 && (
                <Section title={__('Labels', 'iarf-network')}>
                    <ul className="flex flex-wrap gap-1.5">
                        {recordLabels.map((label) => (
                            <li key={label.id}>
                                <Chip>
                                    {label.restricting && <LockMark label={labelLockText(label)} />}
                                    {label.label}
                                </Chip>
                            </li>
                        ))}
                    </ul>
                </Section>
            )}
            <ContactHistory record={record} adding={adding} onAddingChange={setAdding} />
            <ContactLinks record={record} />
            {(record.sources || record.verified_month) && (
                <Section title={__('Sources', 'iarf-network')}>
                    {record.sources && <PlainText text={record.sources} className="text-sm" />}
                    {record.verified_month && (
                        <p className="mt-1.5 text-sm text-gray-600">
                            {sprintf(
                                /* translators: %s: a month and year, e.g. "November 2026". */
                                __('Details last checked: %s', 'iarf-network'),
                                formatMonth(record.verified_month),
                            )}
                        </p>
                    )}
                </Section>
            )}
            <WhoCanSeeSection record={record} />
        </article>
    );
}
