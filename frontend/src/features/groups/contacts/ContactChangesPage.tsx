import { useState } from 'react';
import { Link, useLocation } from 'react-router';
import type { ContactChange, ContactPeople } from '@/api';
import { Button } from '@/shared/components/ui';
import { __ } from '@/shared/i18n/wordpress';
import { changeAuthor, changeChannel, changeSentence, fieldLabel } from './changeLog';
import { formatCalendarDate } from './contactDates';
import { isRefused, readContactFailure } from './contactErrors';
import { useContacts } from './contactsContext';
import {
    ErrorState,
    LoadingText,
    SegmentedRadios,
    quietLinkClass,
    ReloadFailure,
} from './contactUi';
import { useContactChanges } from './useContactsData';

function ChangeObject({ change }: { change: ContactChange }) {
    const { base } = useContacts();
    if (!change.object_name) return null;
    if (change.object_type === 'contact' && change.object_id)
        return (
            <Link to={`${base}/${change.object_id}`} className={quietLinkClass}>
                {change.object_name}
            </Link>
        );
    if (change.object_type === 'label')
        return (
            <Link to={`${base}/labels`} className={quietLinkClass}>
                {change.object_name}
            </Link>
        );
    return <span>{change.object_name}</span>;
}

type ChangesFilter = 'all' | 'external';

/** The list's "Review them" link opens the log already narrowed to agents and connected apps. */
function readFilter(state: unknown): ChangesFilter {
    const stored = (state as { contactsChanges?: { via?: unknown } } | null)?.contactsChanges;
    return stored?.via === 'external' ? 'external' : 'all';
}

export default function ContactChangesPage() {
    const { groupId } = useContacts();
    const location = useLocation();
    const [filter, setFilter] = useState<ChangesFilter>(() => readFilter(location.state));
    const query = useContactChanges(groupId, filter === 'external' ? 'external' : undefined);
    const people = (query.data?.pages ?? []).reduce<ContactPeople>(
        (all, page) => ({ ...all, ...page.people }),
        {},
    );
    const items = query.data?.pages.flatMap((page) => page.items) ?? [];
    return (
        <div className="space-y-5">
            <div className="max-w-2xl space-y-1">
                <h3 className="text-lg font-semibold text-gray-900">
                    {__('Changes', 'iarf-network')}
                </h3>
                <p className="text-sm leading-relaxed text-gray-600">
                    {__('Who changed what in this group’s contacts, newest first.', 'iarf-network')}
                </p>
            </div>
            <SegmentedRadios
                legend={__('Show', 'iarf-network')}
                hideLegend
                className="max-w-sm"
                options={[
                    { value: 'all', label: __('All changes', 'iarf-network') },
                    { value: 'external', label: __('By agents and apps', 'iarf-network') },
                ]}
                value={filter}
                onChange={setFilter}
            />
            {query.isError && !!query.data && !isRefused(query.error) && (
                <div className="mb-3">
                    <ReloadFailure
                        message={
                            readContactFailure(
                                query.error,
                                __('The changes could not be loaded.', 'iarf-network'),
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
                            __('The changes could not be loaded.', 'iarf-network'),
                        ).message
                    }
                    onRetry={() => void query.refetch()}
                />
            ) : items.length === 0 ? (
                <p className="text-sm text-gray-500">
                    {filter === 'external'
                        ? __('Agents and connected apps have changed nothing yet.', 'iarf-network')
                        : __('Nothing has changed yet.', 'iarf-network')}
                </p>
            ) : (
                <div className="overflow-x-auto rounded-lg border border-gray-200 bg-white">
                    <table className="w-full min-w-[40rem] border-collapse text-left text-sm">
                        <thead>
                            <tr className="border-b border-gray-200 text-xs text-gray-500">
                                <th scope="col" className="px-4 py-2 font-medium">
                                    {__('When', 'iarf-network')}
                                </th>
                                <th scope="col" className="px-4 py-2 font-medium">
                                    {__('Who', 'iarf-network')}
                                </th>
                                <th scope="col" className="px-4 py-2 font-medium">
                                    {__('What happened', 'iarf-network')}
                                </th>
                                <th scope="col" className="px-4 py-2 font-medium">
                                    {__('How', 'iarf-network')}
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100">
                            {items.map((change) => (
                                <tr key={change.id} className="align-top">
                                    <td className="whitespace-nowrap px-4 py-2.5 text-gray-600">
                                        {formatCalendarDate(change.created_at, 'medium')}
                                    </td>
                                    <td className="px-4 py-2.5 text-gray-800">
                                        {changeAuthor(change, people)}
                                    </td>
                                    <td className="px-4 py-2.5 text-gray-800">
                                        <span>{changeSentence(change)}</span>
                                        {change.object_name && (
                                            <>
                                                {': '}
                                                <ChangeObject change={change} />
                                            </>
                                        )}
                                        {change.changed_fields.length > 0 && (
                                            <p className="mt-0.5 text-xs text-gray-500">
                                                {change.changed_fields.map(fieldLabel).join(', ')}
                                            </p>
                                        )}
                                    </td>
                                    <td className="whitespace-nowrap px-4 py-2.5 text-gray-600">
                                        {changeChannel(change.via)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {query.hasNextPage && (
                <Button
                    label={
                        query.isFetchingNextPage
                            ? __('Loading...', 'iarf-network')
                            : __('Load more', 'iarf-network')
                    }
                    disabled={query.isFetchingNextPage}
                    onClick={() => void query.fetchNextPage()}
                />
            )}
        </div>
    );
}
