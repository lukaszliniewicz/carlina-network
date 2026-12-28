import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router';
import { acceptFriend, dropFriendRequest, type FriendRequest } from '@/api';
import Avatar from '@/shared/components/Avatar';
import SafeHtml from '@/shared/components/SafeHtml';
import { Button, LoadFailed } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { displayLocale } from '@/shared/i18n/locale';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { FRIEND_REQUESTS_KEY, refreshFriendships, useFriendRequests } from './friendships';

const ROOT = window.IARF_Settings?.app_root || '/network';
/** A longer list would push the friends themselves off the screen. */
const SHOWN_AT_FIRST = 5;

interface Answer {
    request: FriendRequest;
    accept: boolean;
}

/** The people who would like to be friends, each with the two answers. Nothing is shown when nobody waits. */
export default function FriendRequests({ onAnswered }: { onAnswered: () => void }) {
    const queryClient = useQueryClient();
    const [showAll, setShowAll] = useState(false);
    const query = useFriendRequests(true);
    const answer = useMutation({
        mutationFn: ({ request, accept }: Answer) =>
            (accept ? acceptFriend : dropFriendRequest)(request.user_id),
        onSuccess: (_saved, { request, accept }) => {
            queryClient.setQueryData<FriendRequest[]>(FRIEND_REQUESTS_KEY, (waiting) =>
                waiting?.filter((item) => item.id !== request.id),
            );
            void refreshFriendships(queryClient);
            toast.success(
                sprintf(
                    accept
                        ? /* translators: %s: the name of the new friend. */
                          __('You and %s are now friends.', 'iarf-network')
                        : /* translators: %s: the name of the person who asked. */
                          __('Request declined. %s is not told.', 'iarf-network'),
                    request.name,
                ),
            );
            // The buttons that were pressed are gone with the row.
            onAnswered();
        },
        onError: (error: unknown) => {
            // Perhaps the request was withdrawn, or answered in another window.
            void refreshFriendships(queryClient);
            toast.error(
                getApiErrorMessage(
                    error,
                    __('This friendship could not be changed. Please try again.', 'iarf-network'),
                ),
            );
        },
    });

    if (query.isLoadingError) return <LoadFailed query={query} />;
    const requests = query.data ?? [];
    if (!requests.length) return null;

    return (
        <section className="mb-10" aria-labelledby="friend-requests-title">
            <h2 id="friend-requests-title" className="mb-3 font-heading text-xl text-primary">
                {__('Friend requests', 'iarf-network')}
            </h2>
            <ul className="m-0 list-none divide-y divide-border rounded-xl border border-border bg-white p-0">
                {(showAll ? requests : requests.slice(0, SHOWN_AT_FIRST)).map((request) => (
                    <li
                        key={request.id}
                        className="m-0 flex flex-wrap items-center gap-x-4 gap-y-3 p-4 sm:flex-nowrap"
                    >
                        <Avatar userId={request.user_id} url={request.avatar} alt="" size="lg" />
                        <div className="min-w-0 flex-1">
                            <Link
                                to={`${ROOT}/members/${request.slug}`}
                                className="font-heading text-base font-bold text-primary hover:underline"
                            >
                                {request.name}
                            </Link>
                            <p className="m-0 text-sm text-gray-600">
                                {request.card.map((line) => (
                                    <SafeHtml key={line.label} html={line.label} policy="inline" />
                                ))}
                            </p>
                            {request.date && (
                                <p className="m-0 mt-0.5 text-sm text-gray-500">
                                    {sprintf(
                                        /* translators: %s: the date on which the friend request was sent. */
                                        __('Sent on %s', 'iarf-network'),
                                        new Date(request.date).toLocaleDateString(displayLocale(), {
                                            dateStyle: 'long',
                                        }),
                                    )}
                                </p>
                            )}
                        </div>
                        <div className="flex w-full gap-2 sm:w-auto">
                            <Button
                                className="flex-1"
                                label={__('Decline', 'iarf-network')}
                                aria-label={sprintf(
                                    /* translators: %s: the name of the person who asked. */
                                    __('Decline the request from %s', 'iarf-network'),
                                    request.name,
                                )}
                                disabled={answer.isPending}
                                onClick={() => answer.mutate({ request, accept: false })}
                            />
                            <Button
                                className="flex-1"
                                variant="primary"
                                label={__('Accept', 'iarf-network')}
                                aria-label={sprintf(
                                    /* translators: %s: the name of the person who asked. */
                                    __('Accept the request from %s', 'iarf-network'),
                                    request.name,
                                )}
                                disabled={answer.isPending}
                                onClick={() => answer.mutate({ request, accept: true })}
                            />
                        </div>
                    </li>
                ))}
            </ul>
            {!showAll && requests.length > SHOWN_AT_FIRST && (
                <Button
                    className="mt-3"
                    variant="ghost"
                    label={sprintf(
                        /* translators: %d: how many friend requests wait for an answer. */
                        __('Show all %d requests', 'iarf-network'),
                        requests.length,
                    )}
                    onClick={() => setShowAll(true)}
                />
            )}
        </section>
    );
}
