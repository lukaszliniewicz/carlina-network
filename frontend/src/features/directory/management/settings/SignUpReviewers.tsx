import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    readSignUpReviewers,
    saveSignUpReviewers,
    SIGN_UP_REVIEWERS_KEY,
} from '@/api/registrationSettings';
import Avatar from '@/shared/components/Avatar';
import { Button, IconButton } from '@/shared/components/ui';
import { __, sprintf } from '@/shared/i18n/wordpress';
import UserSearchModal, { type SelectableMember } from '@/shared/members/UserSearchModal';
import { getApiErrorMessage } from '@/shared/utils/errors';

const MOST = 20;

/** The members who may approve and reject sign-ups without being administrators. */
export default function SignUpReviewers() {
    const queryClient = useQueryClient();
    const [searching, setSearching] = useState(false);
    const { data, error, isError, isPending } = useQuery({
        queryKey: SIGN_UP_REVIEWERS_KEY,
        queryFn: ({ signal }) => readSignUpReviewers(signal),
        retry: false,
        staleTime: Infinity,
        refetchOnWindowFocus: false,
    });
    const save = useMutation({
        // The panel shows the failure itself.
        meta: { showsOwnError: true },
        mutationFn: saveSignUpReviewers,
        onSuccess: (result) => queryClient.setQueryData(SIGN_UP_REVIEWERS_KEY, result),
    });
    const reviewers = data?.reviewers ?? [];
    const ids = reviewers.map((person) => person.id);

    const add = (members: SelectableMember[]) => {
        setSearching(false);
        const next = [...new Set([...ids, ...members.map((member) => Number(member.id))])];
        if (next.length > ids.length) save.mutate(next);
    };

    return (
        <section className="space-y-5 rounded-xl border border-gray-200 bg-white p-5 sm:p-7">
            <h2 className="text-xl font-semibold">
                {__('Members who review sign-ups', 'iarf-network')}
            </h2>
            <p className="text-sm text-gray-600">
                {__(
                    'They get an e-mail for each new sign-up and can approve it or reject it, as administrators can. They see the name, the e-mail address and the answers that every member would see, and nothing else of the administration.',
                    'iarf-network',
                )}
            </p>
            {isPending && <p role="status">{__('Loading reviewers…', 'iarf-network')}</p>}
            {isError && (
                <p role="alert" className="text-sm text-red-700">
                    {getApiErrorMessage(
                        error,
                        __('The reviewers could not be loaded.', 'iarf-network'),
                    )}
                </p>
            )}
            {data && reviewers.length === 0 && (
                <p className="text-sm text-gray-600">
                    {__('Nobody is named: administrators review every sign-up.', 'iarf-network')}
                </p>
            )}
            {reviewers.length > 0 && (
                <ul className="m-0 list-none divide-y divide-gray-200 border-y border-gray-200 p-0">
                    {reviewers.map((person) => (
                        <li key={person.id} className="flex items-center gap-3 py-2 text-sm">
                            <Avatar url={person.avatar} userId={person.id} size="sm" alt="" />
                            <span className="min-w-0 flex-1 break-words">{person.name}</span>
                            <IconButton
                                icon="times"
                                variant="ghost"
                                size="sm"
                                disabled={save.isPending}
                                onClick={() => save.mutate(ids.filter((id) => id !== person.id))}
                                aria-label={sprintf(
                                    /* translators: %s: name of a member. */
                                    __('Take %s off the list', 'iarf-network'),
                                    person.name,
                                )}
                            />
                        </li>
                    ))}
                </ul>
            )}
            {data && (
                <Button
                    icon="plus"
                    label={__('Name a member', 'iarf-network')}
                    disabled={save.isPending || reviewers.length >= MOST}
                    onClick={() => setSearching(true)}
                />
            )}
            {save.isError && (
                <p role="alert" className="text-sm text-red-700">
                    {getApiErrorMessage(
                        save.error,
                        __('The list could not be saved.', 'iarf-network'),
                    )}
                </p>
            )}
            {save.isSuccess && (
                <p role="status" className="text-sm text-green-800">
                    {__('Saved.', 'iarf-network')}
                </p>
            )}
            {searching && (
                <UserSearchModal
                    title={__('Name a member', 'iarf-network')}
                    maxSelections={MOST - reviewers.length}
                    onClose={() => setSearching(false)}
                    onUsersSelected={add}
                />
            )}
        </section>
    );
}
