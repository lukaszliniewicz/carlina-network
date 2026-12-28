import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
    addLmsInstructor,
    getLmsInstructors,
    getLmsInstructorCandidates,
    removeLmsInstructor,
} from '@/api/lms';
import UserSearchModal from '@/shared/members/UserSearchModal';
import Icon from '@/shared/components/Icon';
import { Heading } from '@/shared/components/ui';
import { promptDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { NETWORK_QUERY_STALE_TIME, NETWORK_QUERY_GC_TIME } from '@/shared/query/networkQueryPolicy';

interface CatalogueInstructorsPanelProps {
    showUserSearch: boolean;
    setShowUserSearch: (open: boolean) => void;
    instructorSearch: string;
    setInstructorSearch: (value: string) => void;
    instructorGrantReason: string;
    setInstructorGrantReason: (value: string) => void;
}

export default function CatalogueInstructorsPanel({
    showUserSearch,
    setShowUserSearch,
    instructorSearch,
    setInstructorSearch,
    instructorGrantReason,
    setInstructorGrantReason,
}: CatalogueInstructorsPanelProps) {
    const queryClient = useQueryClient();
    const { data: instructors } = useQuery({
        queryKey: ['lms-instructors'],
        queryFn: () => getLmsInstructors(),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: instructorCandidates = [], isLoading: instructorCandidatesLoading } = useQuery({
        queryKey: ['lms-instructor-candidates', instructorSearch],
        queryFn: () => getLmsInstructorCandidates(instructorSearch),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const addInstructorMutation = useMutation({
        mutationFn: (userId: number) =>
            addLmsInstructor(userId, instructorGrantReason.trim() || undefined),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['lms-instructors'] });
            queryClient.invalidateQueries({ queryKey: ['lms-instructor-candidates'] });
            setShowUserSearch(false);
            setInstructorGrantReason('');
        },
        onError: (error: unknown) =>
            toast.error(
                sprintf(
                    /* translators: %s: the reason the instructor could not be added. */
                    __('Failed to add instructor: %s', 'iarf-network'),
                    getApiErrorMessage(error, __('Unknown error', 'iarf-network')),
                ),
            ),
    });

    const removeInstructorMutation = useMutation({
        mutationFn: ({ id, reason }: { id: number; reason: string }) =>
            removeLmsInstructor(id, reason.trim() || undefined),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['lms-instructors'] });
            queryClient.invalidateQueries({ queryKey: ['lms-instructor-candidates'] });
            setInstructorGrantReason('');
        },
        onError: (error: unknown) =>
            toast.error(
                sprintf(
                    /* translators: %s: the reason the instructor could not be removed. */
                    __('Failed to remove instructor: %s', 'iarf-network'),
                    getApiErrorMessage(error, __('Unknown error', 'iarf-network')),
                ),
            ),
    });

    return (
        <>
            <div className="bg-white p-6 rounded-xl border border-gray-200 shadow-sm animate-fade-in mb-8">
                <div className="flex justify-between items-center mb-6">
                    <Heading
                        as="h3"
                        size="subsection"
                        weight="bold"
                        className="text-lg text-gray-800"
                    >
                        {__('Global LMS Course Authors', 'iarf-network')}
                    </Heading>
                    <button
                        type="button"
                        onClick={() => setShowUserSearch(true)}
                        className="bg-primary text-white px-4 py-2 rounded-lg font-bold text-sm hover:opacity-90 shadow-sm flex items-center gap-2"
                    >
                        <Icon name="user-plus" /> {__('Add Instructor', 'iarf-network')}
                    </button>
                </div>
                <p className="mb-5 rounded-lg border border-blue-100 bg-blue-50 p-3 text-sm text-blue-900">
                    {__(
                        'This permission lets a user create courses and edit courses they own. It does not grant access to other course workspaces; those remain controlled by course managers and staff assignments. Site administrators always have this capability.',
                        'iarf-network',
                    )}
                </p>
                <label className="mb-5 block text-xs font-bold uppercase tracking-wide text-gray-500">
                    {__('Audit reason (optional)', 'iarf-network')}
                    <input
                        type="text"
                        value={instructorGrantReason}
                        onChange={(event) => setInstructorGrantReason(event.target.value)}
                        maxLength={500}
                        placeholder={__(
                            'Why is this user receiving author access?',
                            'iarf-network',
                        )}
                        className="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-normal normal-case tracking-normal"
                    />
                </label>
                <div className="space-y-3">
                    {instructors?.map((user) => (
                        <div
                            key={user.id}
                            className="flex justify-between items-center p-4 border border-gray-100 rounded-lg hover:bg-gray-50"
                        >
                            <div className="flex items-center gap-4 min-w-0">
                                <img
                                    src={user.avatar}
                                    className="w-10 h-10 rounded-full border border-gray-200 object-cover"
                                    alt=""
                                />
                                <div className="min-w-0">
                                    <div className="font-bold text-gray-900 truncate">
                                        {user.name}
                                    </div>
                                    <div className="text-xs text-gray-500 truncate">
                                        {user.email}
                                    </div>
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={async () => {
                                    const reason = await promptDialog({
                                        title: __('Revoke instructor access?', 'iarf-network'),
                                        message: sprintf(
                                            /* translators: %s: the member's name. */
                                            __('Remove instructor access for %s?', 'iarf-network'),
                                            user.name,
                                        ),
                                        inputLabel: __(
                                            'Reason for removing access (optional)',
                                            'iarf-network',
                                        ),
                                        confirmLabel: __('Revoke access', 'iarf-network'),
                                        tone: 'danger',
                                    });
                                    if (reason !== null) {
                                        removeInstructorMutation.mutate({
                                            id: user.id,
                                            reason,
                                        });
                                    }
                                }}
                                className="text-red-500 hover:text-red-700 bg-red-50 hover:bg-red-100 px-3 py-1.5 rounded text-sm font-bold transition-colors"
                            >
                                {__('Revoke Access', 'iarf-network')}
                            </button>
                        </div>
                    ))}
                    {instructors?.length === 0 && (
                        <div className="text-center text-gray-500 py-8">
                            {__(
                                'No additional instructors assigned. Site Admins always have access.',
                                'iarf-network',
                            )}
                        </div>
                    )}
                </div>
                <div className="mt-8 border-t border-gray-100 pt-6">
                    <div className="mb-3 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                        <div>
                            <Heading as="h4" size="card" weight="bold" className="text-gray-800">
                                {__('Eligible users', 'iarf-network')}
                            </Heading>
                            <p className="text-xs text-gray-500">
                                {__(
                                    'Search users who do not already have global course-author access.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <input
                            type="search"
                            value={instructorSearch}
                            onChange={(event) => setInstructorSearch(event.target.value)}
                            placeholder={__('Search by name or email', 'iarf-network')}
                            className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm sm:w-64"
                            aria-label={__('Search eligible LMS course authors', 'iarf-network')}
                        />
                    </div>
                    {instructorCandidatesLoading ? (
                        <div className="py-5 text-center text-sm text-gray-500">
                            {__('Loading eligible users…', 'iarf-network')}
                        </div>
                    ) : instructorCandidates.length === 0 ? (
                        <div className="rounded-lg border border-dashed border-gray-200 py-5 text-center text-sm text-gray-500">
                            {__('No eligible users found.', 'iarf-network')}
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 gap-2 md:grid-cols-2">
                            {instructorCandidates.map((user) => (
                                <div
                                    key={user.id}
                                    className="flex items-center justify-between gap-3 rounded-lg border border-gray-100 p-3"
                                >
                                    <div className="flex min-w-0 items-center gap-3">
                                        <img
                                            src={user.avatar}
                                            className="h-8 w-8 rounded-full border border-gray-200 object-cover"
                                            alt=""
                                        />
                                        <div className="min-w-0">
                                            <div className="truncate text-sm font-bold text-gray-900">
                                                {user.name}
                                            </div>
                                            <div className="truncate text-xs text-gray-500">
                                                {user.email}
                                            </div>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => addInstructorMutation.mutate(user.id)}
                                        disabled={addInstructorMutation.isPending}
                                        className="flex-none rounded-lg border border-primary px-3 py-1.5 text-xs font-bold text-primary hover:bg-blue-50 disabled:opacity-50"
                                    >
                                        {__('Grant access', 'iarf-network')}
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>
            {showUserSearch && (
                <UserSearchModal
                    onClose={() => setShowUserSearch(false)}
                    onUserSelected={(uid) => addInstructorMutation.mutate(Number(uid))}
                    maxSelections={1}
                />
            )}
        </>
    );
}
