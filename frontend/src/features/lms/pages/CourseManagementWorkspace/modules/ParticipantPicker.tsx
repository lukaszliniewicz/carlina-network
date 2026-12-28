import { useId, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { getLearningParticipants } from '@/api';
import LoadFailed from '@/shared/components/ui/LoadFailed';
import { useDebouncedValue } from '@/shared/hooks/useDebouncedValue';
import { __ } from '@/shared/i18n/wordpress';

export type ChosenParticipant = { user_id: number; display_name: string; email: string };

/**
 * Finds a participant by name or email and gives the user ID that an action needs, so that nobody
 * has to know a number the workspace does not show.
 */
export default function ParticipantPicker({
    courseId,
    chosen,
    label,
    onChoose,
}: {
    courseId: number;
    chosen: ChosenParticipant | null;
    label: string;
    onChoose: (participant: ChosenParticipant | null) => void;
}) {
    const [search, setSearch] = useState('');
    const searchId = useId();
    // The search waits for a pause in typing, as the members picker does, so a name makes one request.
    const term = useDebouncedValue(search.trim(), 300);
    const matches = useQuery({
        queryKey: ['lms-participant-picker', courseId, term],
        queryFn: () => getLearningParticipants(courseId, { query: term, per_page: 8 }),
        enabled: term.length >= 2 && !chosen,
        // The previous matches stay on screen until the next ones arrive.
        placeholderData: keepPreviousData,
        staleTime: 15_000,
    });

    if (chosen)
        return (
            <div className="flex flex-wrap items-center gap-2 text-sm">
                <span className="font-bold text-gray-900">{chosen.display_name}</span>
                <span className="text-xs text-gray-500">{chosen.email}</span>
                <button
                    type="button"
                    onClick={() => onChoose(null)}
                    className="text-xs font-bold text-primary hover:underline"
                >
                    {__('Choose someone else', 'iarf-network')}
                </button>
            </div>
        );

    // When the viewer may not see identities, the server gives a participant key and a pseudonym
    // in place of the user ID, so those participants cannot be chosen here.
    const items = matches.data?.items ?? [];
    const found = items.filter((item) => item.user_id);
    const hidden = items.length - found.length;
    return (
        <div className="min-w-0 flex-1 basis-64">
            <label htmlFor={searchId} className="text-xs font-bold text-gray-600">
                {label}
            </label>
            <input
                id={searchId}
                type="search"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
                placeholder={__('Name or email', 'iarf-network')}
                className="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm"
            />
            {term.length < 2 ? (
                <p className="mt-1 text-xs text-gray-500">
                    {__('Type at least two letters of a name or an email address.', 'iarf-network')}
                </p>
            ) : matches.isLoadingError ? (
                <LoadFailed
                    query={matches}
                    message={__('The participants could not be searched.', 'iarf-network')}
                />
            ) : !matches.data ? (
                <p className="mt-1 text-xs text-gray-500">{__('Searching…', 'iarf-network')}</p>
            ) : !found.length ? (
                <p className="mt-1 text-xs text-gray-500">
                    {hidden
                        ? __(
                              'Names are hidden from you for these participants, so none can be chosen here.',
                              'iarf-network',
                          )
                        : __('No participant matches.', 'iarf-network')}
                </p>
            ) : (
                <>
                    <ul className="mt-2 space-y-1">
                        {found.map((item) => (
                            <li key={item.user_id}>
                                <button
                                    type="button"
                                    onClick={() =>
                                        onChoose({
                                            user_id: Number(item.user_id),
                                            display_name: item.display_name,
                                            email: item.email ?? '',
                                        })
                                    }
                                    className="w-full rounded-lg px-3 py-2 text-left text-sm hover:bg-blue-50"
                                >
                                    <span className="font-bold text-gray-900">
                                        {item.display_name}
                                    </span>{' '}
                                    <span className="text-xs text-gray-500">{item.email}</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                    {hidden > 0 && (
                        <p className="mt-1 text-xs text-gray-500">
                            {__(
                                'Names are hidden from you for some of these participants.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </>
            )}
        </div>
    );
}
