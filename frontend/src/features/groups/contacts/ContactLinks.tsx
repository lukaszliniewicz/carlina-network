import { useId, useState } from 'react';
import { useInfiniteQuery, useMutation, useQuery } from '@tanstack/react-query';
import { createContactLink, deleteContactLink, getGroupMeetingsPage } from '@/api';
import type { ContactLinkInput, ContactRecord, GroupMeeting } from '@/api';
import Icon from '@/shared/components/Icon';
import { Button } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { formatCalendarDate } from './contactDates';
import { readContactFailure } from './contactErrors';
import { useContacts } from './contactsContext';
import {
    ContactLinkAnchor,
    Field,
    InlineNotice,
    Section,
    inputClass,
    quietLinkClass,
} from './contactUi';
import { useRefreshContacts } from './useContactsData';

/** The most the server gives at once: enough for years of a group's meetings. */
const MEETINGS_AT_ONCE = 100;

function MeetingOptions({ label, meetings }: { label: string; meetings: GroupMeeting[] }) {
    if (!meetings.length) return null;
    return (
        <optgroup label={label}>
            {meetings.map((item) => (
                <option key={item.id} value={String(item.id)}>
                    {item.start_at
                        ? sprintf(
                              /* translators: 1: meeting title, 2: its date. */
                              __('%1$s, %2$s', 'iarf-network'),
                              item.title,
                              formatCalendarDate(item.start_at),
                          )
                        : item.title}
                </option>
            ))}
        </optgroup>
    );
}

function AddLinkForm({ record, onDone }: { record: ContactRecord; onDone: () => void }) {
    const { groupId } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const formId = useId();
    const ids = {
        type: `${formId}-type`,
        url: `${formId}-url`,
        label: `${formId}-label`,
        meeting: `${formId}-meeting`,
    };
    const [type, setType] = useState<'url' | 'meeting'>('url');
    const [url, setUrl] = useState('');
    const [label, setLabel] = useState('');
    const [meeting, setMeeting] = useState('');
    const [failure, setFailure] = useState('');
    // The Meetings tab's own list route, read only when someone asks to link a meeting.
    const reading = type === 'meeting';
    const upcoming = useQuery({
        enabled: reading,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.short,
        queryKey: ['group-meetings', groupId, 'contacts-link-upcoming'],
        queryFn: () =>
            getGroupMeetingsPage(groupId, { scope: 'upcoming', per_page: MEETINGS_AT_ONCE }),
    });
    const past = useInfiniteQuery({
        enabled: reading,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.short,
        queryKey: ['group-meetings', groupId, 'contacts-link-past'],
        queryFn: ({ pageParam }) =>
            getGroupMeetingsPage(groupId, {
                scope: 'past',
                per_page: MEETINGS_AT_ONCE,
                page: pageParam,
            }),
        initialPageParam: 1,
        getNextPageParam: (page) => (page.has_more ? page.page + 1 : undefined),
    });
    const mutation = useMutation({
        mutationFn: (input: ContactLinkInput) => createContactLink(groupId, record.id, input),
        onSuccess: () => {
            void refresh();
            onDone();
        },
        onError: (error) =>
            setFailure(
                readContactFailure(error, __('The link could not be added.', 'iarf-network'))
                    .message,
            ),
    });
    const submit = () => {
        setFailure('');
        if (type === 'url') {
            if (!url.trim()) {
                setFailure(__('Add a web address.', 'iarf-network'));
                return;
            }
            mutation.mutate({
                target_type: 'url',
                target_ref: url.trim(),
                label: label.trim() || undefined,
            });
        } else {
            if (!meeting) {
                setFailure(__('Choose a meeting.', 'iarf-network'));
                return;
            }
            mutation.mutate({
                target_type: 'meeting',
                target_ref: meeting,
                label: label.trim() || undefined,
            });
        }
    };
    return (
        <form
            className="mt-3 space-y-3 rounded-lg border border-gray-200 p-4"
            noValidate
            onSubmit={(event) => {
                event.preventDefault();
                submit();
            }}
        >
            <Field label={__('Link to', 'iarf-network')} htmlFor={ids.type}>
                <select
                    id={ids.type}
                    value={type}
                    onChange={(event) => setType(event.target.value as 'url' | 'meeting')}
                    className={inputClass}
                >
                    <option value="url">{__('A web address', 'iarf-network')}</option>
                    <option value="meeting">{__('A meeting of this group', 'iarf-network')}</option>
                </select>
            </Field>
            {type === 'url' ? (
                <Field label={__('Web address', 'iarf-network')} htmlFor={ids.url}>
                    <input
                        id={ids.url}
                        type="url"
                        inputMode="url"
                        value={url}
                        onChange={(event) => setUrl(event.target.value)}
                        className={inputClass}
                    />
                </Field>
            ) : (
                <Field label={__('Meeting', 'iarf-network')} htmlFor={ids.meeting}>
                    <select
                        id={ids.meeting}
                        value={meeting}
                        onChange={(event) => setMeeting(event.target.value)}
                        className={inputClass}
                    >
                        <option value="">
                            {upcoming.isLoading || past.isLoading
                                ? __('Loading...', 'iarf-network')
                                : __('Choose a meeting', 'iarf-network')}
                        </option>
                        <MeetingOptions
                            label={__('Upcoming meetings', 'iarf-network')}
                            meetings={upcoming.data?.items ?? []}
                        />
                        <MeetingOptions
                            label={__('Past meetings', 'iarf-network')}
                            meetings={past.data?.pages.flatMap((page) => page.items) ?? []}
                        />
                    </select>
                    {past.hasNextPage && (
                        <button
                            type="button"
                            disabled={past.isFetching}
                            onClick={() => void past.fetchNextPage()}
                            className={`mt-1 text-sm ${quietLinkClass}`}
                        >
                            {past.isFetching
                                ? __('Loading...', 'iarf-network')
                                : __('Load older meetings', 'iarf-network')}
                        </button>
                    )}
                </Field>
            )}
            <Field label={__('Label (optional)', 'iarf-network')} htmlFor={ids.label}>
                <input
                    type="text"
                    id={ids.label}
                    value={label}
                    onChange={(event) => setLabel(event.target.value)}
                    className={inputClass}
                />
            </Field>
            {failure && <InlineNotice tone="error">{failure}</InlineNotice>}
            <div className="flex gap-2">
                <Button
                    type="submit"
                    variant="primary"
                    disabled={mutation.isPending}
                    label={__('Add link', 'iarf-network')}
                />
                <Button variant="ghost" label={__('Cancel', 'iarf-network')} onClick={onDone} />
            </div>
        </form>
    );
}

export default function ContactLinks({ record }: { record: ContactRecord }) {
    const { groupId } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const [adding, setAdding] = useState(false);
    const remove = useMutation({
        mutationFn: (linkId: number) => deleteContactLink(groupId, linkId),
        onSuccess: () => void refresh(),
        onError: (error) =>
            toast.error(
                readContactFailure(error, __('The link could not be removed.', 'iarf-network'))
                    .message,
            ),
    });
    const links = record.links.filter((link) => link.owner_type === 'contact');
    const canEdit = record.can.edit && !record.deleted_at;
    if (links.length === 0 && !canEdit) return null;
    return (
        <Section
            title={__('Links', 'iarf-network')}
            actions={
                canEdit && !adding ? (
                    <button
                        type="button"
                        onClick={() => setAdding(true)}
                        className="min-h-[2.75rem] text-sm font-medium text-primary hover:underline md:min-h-0"
                    >
                        {__('Add a link', 'iarf-network')}
                    </button>
                ) : undefined
            }
        >
            {links.length === 0 && !adding && (
                <p className="text-sm text-gray-500">{__('No links yet.', 'iarf-network')}</p>
            )}
            {links.length > 0 && (
                <ul className="space-y-1.5 text-sm">
                    {links.map((link) => {
                        const text = link.label || link.title || link.url || '';
                        return (
                            <li key={link.id} className="flex items-center gap-2">
                                {link.available && link.url ? (
                                    <ContactLinkAnchor
                                        url={link.url}
                                        className={`min-w-0 truncate ${quietLinkClass}`}
                                    >
                                        {link.target_type === 'meeting' && (
                                            <Icon
                                                name="calendar-alt"
                                                aria-hidden="true"
                                                className="mr-1.5 inline"
                                            />
                                        )}
                                        {text}
                                    </ContactLinkAnchor>
                                ) : (
                                    <span className="text-gray-500">
                                        {__('A meeting you cannot open', 'iarf-network')}
                                    </span>
                                )}
                                {canEdit && (
                                    <button
                                        type="button"
                                        className="ml-auto inline-flex h-8 w-8 shrink-0 items-center justify-center rounded text-gray-500 hover:text-red-700"
                                        aria-label={
                                            text
                                                ? sprintf(
                                                      /* translators: %s: a link's label or address. */
                                                      __('Remove the link %s', 'iarf-network'),
                                                      text,
                                                  )
                                                : __('Remove the link to a meeting', 'iarf-network')
                                        }
                                        onClick={async () => {
                                            if (
                                                await confirmDialog({
                                                    message: __(
                                                        'Remove this link?',
                                                        'iarf-network',
                                                    ),
                                                    confirmLabel: __('Remove', 'iarf-network'),
                                                    tone: 'danger',
                                                })
                                            )
                                                remove.mutate(link.id);
                                        }}
                                    >
                                        <Icon name="xmark" aria-hidden="true" />
                                    </button>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {adding && <AddLinkForm record={record} onDone={() => setAdding(false)} />}
        </Section>
    );
}
