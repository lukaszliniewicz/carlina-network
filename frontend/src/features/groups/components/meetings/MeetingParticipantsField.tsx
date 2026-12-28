import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import client from '@/api/client';
import type { MeetingNotificationAudience } from '@/api/meetingDrafts';
import { __, sprintf } from '@/shared/i18n/wordpress';
import UserSearchModal, { type SelectableMember } from '@/shared/members/UserSearchModal';

interface Props {
    audience: MeetingNotificationAudience;
    ids: number[];
    disabled?: boolean;
    onChange: (audience: MeetingNotificationAudience, ids: number[]) => void;
}
export function MeetingParticipantsField({ audience, ids, disabled, onChange }: Props) {
    const [searchOpen, setSearchOpen] = useState(false);
    const { data: members = [] } = useQuery({
        queryKey: ['meeting-participant-labels', window.IARF_Settings?.user_id, ids],
        queryFn: ({ signal }) =>
            client
                .get<SelectableMember[]>('buddypress/v1/members', {
                    // The default list leaves out people who have never been active.
                    params: { include: ids.join(','), per_page: 100, type: 'alphabetical' },
                    signal,
                })
                .then((r) => r.data),
        enabled: ids.length > 0,
        staleTime: 0,
        gcTime: 0,
    });
    const selected = ids.map(
        (id) =>
            members.find((m) => Number(m.id) === id) ||
                /* translators: %s: numeric member ID used until the name is loaded. */
                { id, name: sprintf(__('Member #%s', 'iarf-network'), id) },
    );
    return (
        <section className="rounded-xl border border-meeting-line bg-meeting-surface p-4 space-y-3">
            <fieldset disabled={disabled} className="space-y-2">
                <legend className="font-bold text-meeting-heading mb-2">
                    {__('Who receives meeting notifications?', 'iarf-network')}
                </legend>
                <label className="flex items-start gap-2 text-sm text-meeting-body">
                    <input
                        type="radio"
                        name="meeting-audience"
                        checked={audience === 'group'}
                        onChange={() => onChange('group', ids)}
                    />
                    <span>{__('Whole group, plus invited people', 'iarf-network')}</span>
                </label>
                <label className="flex items-start gap-2 text-sm text-meeting-body">
                    <input
                        type="radio"
                        name="meeting-audience"
                        checked={audience === 'selected'}
                        onChange={() => onChange('selected', ids)}
                    />
                    <span>{__('Selected people only', 'iarf-network')}</span>
                </label>
            </fieldset>
            <p className="text-sm text-meeting-muted">
                {audience === 'selected'
                    ? __(
                          'Choose group members and any other Network members. Only these people receive automatic meeting notifications.',
                          'iarf-network',
                      )
                    : __(
                          'The group receives notifications. You can also invite other Network members to this meeting.',
                          'iarf-network',
                      )}{' '}
                {__(
                    'Include organisers if they should receive updates. Group visibility and individual notification preferences still apply.',
                    'iarf-network',
                )}
            </p>
            <ul
                className="m-0 flex list-none flex-wrap gap-2 p-0"
                aria-label={__('Selected participants', 'iarf-network')}
            >
                {selected.map((member) => (
                    <li
                        key={member.id}
                        className="flex items-center gap-2 rounded-lg border border-meeting-line px-2 py-1 text-sm text-meeting-body"
                    >
                        <span>{member.name}</span>
                        <button
                            type="button"
                            disabled={disabled}
                            aria-label={sprintf(
                                /* translators: %s: name of the member to remove. */
                                __('Remove %s', 'iarf-network'),
                                member.name,
                            )}
                            onClick={() =>
                                onChange(
                                    audience,
                                    ids.filter((id) => id !== Number(member.id)),
                                )
                            }
                        >
                            ×
                        </button>
                    </li>
                ))}
            </ul>
            <button
                type="button"
                disabled={disabled}
                onClick={() => setSearchOpen(true)}
                className="px-3 py-2 border border-meeting-outline rounded-lg text-sm font-bold text-meeting-body"
            >
                {ids.length
                    ? __('Choose participants', 'iarf-network')
                    : __('Add participants', 'iarf-network')}
            </button>
            {audience === 'selected' && !ids.length && (
                <p className="text-sm text-meeting-muted">
                    {__('Select at least one person before publishing.', 'iarf-network')}
                </p>
            )}
            {searchOpen && (
                <UserSearchModal
                    title={__('Choose meeting participants', 'iarf-network')}
                    initialSelectedUsers={selected}
                    onClose={() => setSearchOpen(false)}
                    onUsersSelected={(users) =>
                        onChange(audience, [
                            ...new Set(users.map((u) => Number(u.id)).filter((id) => id > 0)),
                        ])
                    }
                />
            )}
        </section>
    );
}
