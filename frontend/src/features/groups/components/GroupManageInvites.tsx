import { confirmDialog, toast } from '@/shared/feedback';
import React, { useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { addUsersToGroup, inviteUsersToGroup } from '@/api';
import type { PersonAnswer } from '@/api/people';
import { answerInBatches } from '@/shared/members/answerInBatches';
import UserSearchModal from '@/shared/members/UserSearchModal';
import Icon from '../../../shared/components/Icon';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';

interface GroupManageInvitesProps {
    groupId: number;
}

type MemberActionType = 'invite' | 'add';

interface RunOutcome {
    action: MemberActionType;
    sent: number;
    refused: PersonAnswer[];
    notAnswered: number;
    failure: string | null;
}

const parseSelectedUserIds = (selectedIds: string): number[] =>
    selectedIds
        .split(',')
        .map((value) => Number(value))
        .filter((userId) => Number.isInteger(userId) && userId > 0);

/** The sentence for one refused person. The reason is read from the server's code, never from its words. */
const refusalSentence = (answer: PersonAnswer, action: MemberActionType): string => {
    const name = answer.name || sprintf(__('Member %d', 'iarf-network'), answer.user_id);
    switch (answer.code) {
        case 'already_member':
            return sprintf(__('%s is already a member.', 'iarf-network'), name);
        case 'already_invited':
            return sprintf(__('%s has already been invited.', 'iarf-network'), name);
        case 'pending_request':
            return sprintf(
                __('%s has asked to join. Approve the request instead.', 'iarf-network'),
                name,
            );
        default:
            return action === 'invite'
                ? sprintf(__('No invitation was sent to %s.', 'iarf-network'), name)
                : sprintf(__('%s could not be added.', 'iarf-network'), name);
    }
};

export default function GroupManageInvites({ groupId }: GroupManageInvitesProps) {
    const queryClient = useQueryClient();
    const [isSearchOpen, setIsSearchOpen] = useState(false);
    const [actionType, setActionType] = useState<MemberActionType>('invite');
    // People answered so far, out of the whole selection, while the requests are on their way.
    const [progress, setProgress] = useState<{ done: number; total: number } | null>(null);
    const [outcome, setOutcome] = useState<RunOutcome | null>(null);

    const sendInBatches = async (userIds: number[], action: MemberActionType) => {
        const send = action === 'invite' ? inviteUsersToGroup : addUsersToGroup;
        setProgress({ done: 0, total: userIds.length });
        const {
            accepted: sent,
            refused,
            notAnswered,
            failure: error,
        } = await answerInBatches(
            userIds,
            (batch) => send(groupId, batch),
            (done) => setProgress({ done, total: userIds.length }),
        );
        const failure = error
            ? getApiErrorMessage(
                  error,
                  action === 'invite'
                      ? __('The invitations could not be sent.', 'iarf-network')
                      : __('The members could not be added.', 'iarf-network'),
              )
            : null;
        setProgress(null);
        queryClient.invalidateQueries({ queryKey: ['group-members', groupId] });
        setOutcome({ action, sent, refused, notAnswered, failure });

        if (failure) {
            toast.error(failure);
        } else if (sent > 0 && action === 'invite') {
            toast.success(
                sprintf(
                    _n(
                        'Invitation sent to %d person.',
                        'Invitations sent to %d people.',
                        sent,
                        'iarf-network',
                    ),
                    sent,
                ),
            );
        } else if (sent > 0) {
            toast.success(
                sprintf(_n('%d member added.', '%d members added.', sent, 'iarf-network'), sent),
            );
        }
    };

    const handleUserSelected = async (selectedIds: string) => {
        // One person named twice is handled once, so one invitation is never sent twice.
        const userIds = [...new Set(parseSelectedUserIds(selectedIds))];
        if (userIds.length === 0) {
            toast.error(__('No valid members were selected.', 'iarf-network'));
            return;
        }
        if (actionType === 'add') {
            if (
                await confirmDialog({
                    title: __('Add member?', 'iarf-network'),
                    message: sprintf(
                        _n(
                            'Add this user directly to the group?',
                            'Add these %d users directly to the group?',
                            userIds.length,
                            'iarf-network',
                        ),
                        userIds.length,
                    ),
                    confirmLabel: __('Add member', 'iarf-network'),
                })
            ) {
                setIsSearchOpen(false);
                setOutcome(null);
                await sendInBatches(userIds, 'add');
            }
        } else {
            setIsSearchOpen(false);
            setOutcome(null);
            await sendInBatches(userIds, 'invite');
        }
    };

    const isRunning = progress !== null;

    return (
        <div className="bg-white p-6 rounded-xl border border-border">
            <div className="flex justify-between items-center mb-4">
                <div>
                    <h3 className="text-lg font-bold text-primary">
                        {__('Add / Invite Members', 'iarf-network')}
                    </h3>
                    <p className="text-sm text-muted">
                        {__('Search for members to add or invite.', 'iarf-network')}
                    </p>
                </div>
                <div className="flex gap-2">
                    <button
                        onClick={() => {
                            setActionType('invite');
                            setIsSearchOpen(true);
                        }}
                        disabled={isRunning}
                        className="text-sm bg-white border border-gray-300 text-gray-700 px-4 py-2 rounded-lg font-bold hover:bg-gray-50 shadow-sm disabled:opacity-50"
                    >
                        <Icon name="envelope" /> {__('Invite', 'iarf-network')}
                    </button>
                    <button
                        onClick={() => {
                            setActionType('add');
                            setIsSearchOpen(true);
                        }}
                        disabled={isRunning}
                        className="text-sm bg-primary text-white px-4 py-2 rounded-lg font-bold hover:opacity-90 shadow-sm disabled:opacity-50"
                    >
                        <Icon name="user-plus" /> {__('Add Directly', 'iarf-network')}
                    </button>
                </div>
            </div>

            {progress && (
                <p role="status" className="text-sm text-muted">
                    {sprintf(
                        /* translators: 1: people answered so far, 2: people chosen in all. */
                        __('Working through the list: %1$d of %2$d.', 'iarf-network'),
                        progress.done,
                        progress.total,
                    )}
                </p>
            )}

            {outcome &&
                !progress &&
                (outcome.refused.length > 0 || outcome.notAnswered > 0 || outcome.failure) && (
                    <div
                        role="status"
                        className="mt-4 p-4 rounded-lg bg-gray-50 border border-gray-200 text-sm"
                    >
                        {outcome.refused.length > 0 && (
                            <>
                                <p className="font-bold text-gray-800">
                                    {outcome.action === 'invite'
                                        ? sprintf(
                                              _n(
                                                  '%d person was not invited.',
                                                  '%d people were not invited.',
                                                  outcome.refused.length,
                                                  'iarf-network',
                                              ),
                                              outcome.refused.length,
                                          )
                                        : sprintf(
                                              _n(
                                                  '%d person was not added.',
                                                  '%d people were not added.',
                                                  outcome.refused.length,
                                                  'iarf-network',
                                              ),
                                              outcome.refused.length,
                                          )}
                                </p>
                                <ul className="mt-1 list-disc pl-5 text-gray-700">
                                    {outcome.refused.map((person) => (
                                        <li key={person.user_id}>
                                            {refusalSentence(person, outcome.action)}
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                        {outcome.notAnswered > 0 && (
                            <p className="mt-2 text-gray-700">
                                {__(
                                    'The request stopped before it reached the others.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                        {outcome.failure && <p className="mt-2 text-red-600">{outcome.failure}</p>}
                        <button
                            type="button"
                            onClick={() => setOutcome(null)}
                            className="mt-3 text-sm font-bold text-primary hover:underline"
                        >
                            {__('Close', 'iarf-network')}
                        </button>
                    </div>
                )}

            {isSearchOpen && (
                <UserSearchModal
                    onClose={() => setIsSearchOpen(false)}
                    onUserSelected={handleUserSelected}
                />
            )}
        </div>
    );
}
