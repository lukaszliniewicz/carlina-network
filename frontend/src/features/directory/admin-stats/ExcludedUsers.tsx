import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateAdminStatsPreferences } from '@/api';
import { Button, Heading, IconButton } from '@/shared/components/ui';
import { toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import UserSearchModal, { type SelectableMember } from '@/shared/members/UserSearchModal';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { useExcludedUsers } from './statsQueries';

export default function ExcludedUsers() {
    const queryClient = useQueryClient();
    const [searching, setSearching] = useState(false);
    const { data: excluded, isError } = useExcludedUsers();
    const save = useMutation({
        mutationFn: updateAdminStatsPreferences,
        onSuccess: () => {
            for (const key of ['stats-prefs', 'admin-stats', 'admin-stats-logs'])
                void queryClient.invalidateQueries({ queryKey: [key] });
        },
        onError: (error) =>
            toast.error(getApiErrorMessage(error, __('Could not save the list.', 'iarf-network'))),
    });
    const ids = (excluded ?? []).map((user) => user.id);

    const add = (users: SelectableMember[]) => {
        const chosen = users
            .map((user) => Number(user.id))
            .filter((id) => Number.isInteger(id) && id > 0);
        const next = [...new Set([...ids, ...chosen])];
        if (next.length !== ids.length) save.mutate(next);
        setSearching(false);
    };

    return (
        <section className="analytics-panel">
            <Heading as="h2" size="card">
                {__('Excluded users', 'iarf-network')}
            </Heading>
            <p>
                {__(
                    'Administrators or test accounts to leave out of the figures and the log. Search terms are counted without names, so theirs stay in.',
                    'iarf-network',
                )}
            </p>
            {isError && <p role="alert">{__('Could not load the list.', 'iarf-network')}</p>}
            {ids.length > 0 && (
                <ul className="analytics-excluded">
                    {excluded?.map((user) => (
                        <li key={user.id}>
                            <img loading="lazy" decoding="async" src={user.avatar} alt="" />
                            {user.name}
                            <IconButton
                                icon="times"
                                variant="ghost"
                                size="sm"
                                disabled={save.isPending}
                                onClick={() => save.mutate(ids.filter((id) => id !== user.id))}
                                aria-label={sprintf(
                                    /* translators: %s: name of a user. */
                                    __('Count %s again', 'iarf-network'),
                                    user.name,
                                )}
                            />
                        </li>
                    ))}
                </ul>
            )}
            <Button
                icon="plus"
                label={__('Exclude a user', 'iarf-network')}
                disabled={!excluded || save.isPending}
                onClick={() => setSearching(true)}
            />
            {searching && (
                <UserSearchModal onClose={() => setSearching(false)} onUsersSelected={add} />
            )}
        </section>
    );
}
