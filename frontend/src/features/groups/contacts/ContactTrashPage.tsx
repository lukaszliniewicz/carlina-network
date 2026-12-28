import { Link } from 'react-router';
import { useMutation } from '@tanstack/react-query';
import { restoreContact } from '@/api';
import { Button } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { formatCalendarDate } from './contactDates';
import { isRefused, readContactFailure } from './contactErrors';
import { useContacts } from './contactsContext';
import { ErrorState, LoadingText, quietLinkClass, ReloadFailure } from './contactUi';
import { useContactList, useRefreshContacts } from './useContactsData';

const TRASH = { trash: true, sort: 'updated' } as const;

export default function ContactTrashPage() {
    const { groupId, base, rights } = useContacts();
    const refresh = useRefreshContacts(groupId);
    const query = useContactList(groupId, '', TRASH);
    const restore = useMutation({
        mutationFn: (contactId: number) => restoreContact(groupId, contactId),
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
    if (!query.data || isRefused(query.error))
        return (
            <ErrorState
                message={
                    readContactFailure(
                        query.error,
                        __('The trash could not be loaded.', 'iarf-network'),
                    ).message
                }
                onRetry={() => void query.refetch()}
            />
        );
    const items = query.data.pages.flatMap((page) => page.items);
    return (
        <div className="space-y-5">
            {query.isError && (
                <ReloadFailure
                    message={
                        readContactFailure(
                            query.error,
                            __('The trash could not be loaded.', 'iarf-network'),
                        ).message
                    }
                    onRetry={() => void query.refetch()}
                />
            )}
            <div className="max-w-2xl space-y-1">
                <h3 className="text-lg font-semibold text-gray-900">
                    {__('Trash', 'iarf-network')}
                </h3>
                <p className="text-sm leading-relaxed text-gray-600">
                    {__(
                        'Contacts in the trash are removed for good 30 days after they were put there.',
                        'iarf-network',
                    )}
                </p>
            </div>
            {items.length === 0 ? (
                <p className="text-sm text-gray-500">{__('The trash is empty.', 'iarf-network')}</p>
            ) : (
                <ul className="divide-y divide-gray-200 rounded-lg border border-gray-200 bg-white">
                    {items.map((contact) => (
                        <li
                            key={contact.id}
                            className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3"
                        >
                            <span className="min-w-0 flex-1">
                                <Link
                                    to={`${base}/${contact.id}`}
                                    className={`text-sm font-medium ${quietLinkClass}`}
                                >
                                    {contact.display_name}
                                </Link>
                                <span className="block text-xs text-gray-500">
                                    {sprintf(
                                        /* translators: %s: the date a contact was put in the trash. */
                                        __('In the trash since %s', 'iarf-network'),
                                        formatCalendarDate(contact.deleted_at, 'long'),
                                    )}
                                    {contact.official === 'departed' &&
                                        ` · ${__('no longer shared from the official records', 'iarf-network')}`}
                                </span>
                            </span>
                            {rights.loosen && (
                                <Button
                                    size="sm"
                                    label={__('Restore', 'iarf-network')}
                                    disabled={restore.isPending}
                                    onClick={async () => {
                                        if (
                                            contact.official === 'departed' &&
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
                                        restore.mutate(contact.id);
                                    }}
                                />
                            )}
                        </li>
                    ))}
                </ul>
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
