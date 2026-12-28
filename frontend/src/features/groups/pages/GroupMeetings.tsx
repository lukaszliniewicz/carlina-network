import { useMemo, useState } from 'react';
import { isAxiosError } from 'axios';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate, useOutletContext, useParams, useSearchParams } from 'react-router';
import { deleteGroupMeeting, getGroupMeeting, getGroupSettings, getMeetingTypes } from '@/api';
import { answerFromLink } from '@/api/attendance';
import type { GroupMeeting } from '@/api/meetings';
import type { Group } from '@/types';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { HeaderRow } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { getTimezones } from '@/shared/utils/timezone';
import { MeetingCollection } from '@/features/groups/components/meetings/MeetingCollection';
import { MeetingDraftManager } from '@/features/groups/components/meetings/drafts/MeetingDraftManager';
import { MeetingDetailModal } from '@/features/groups/components/meetings/MeetingDetailModal';
import { ROOT, buildMeetingSections } from '@/features/groups/components/meetings/meetingModels';
import { useGroupMeetingPages } from '@/features/groups/components/meetings/useGroupMeetingPages';

export default function GroupMeetings() {
    const { group, accessMode } = useOutletContext<{
        group: Group;
        accessMode?: 'full_group' | 'topic_guest' | 'meeting_guest' | 'none';
    }>();
    const isMeetingGuest = accessMode === 'meeting_guest';
    const params = useParams();
    const [searchParams] = useSearchParams();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const meetingRouteParts = (params['*'] || '').split('/').filter(Boolean);
    const selectedId = Number(meetingRouteParts[0] || 0);
    const selectedWorkspaceTab = meetingRouteParts[1] === 'scheduling' ? 'scheduling' : 'overview';

    const [typeFilter, setTypeFilter] = useState({ groupId: group.id, typeId: '' });
    const typeId = typeFilter.groupId === group.id ? typeFilter.typeId : '';
    const setTypeId = (value: string) => setTypeFilter({ groupId: group.id, typeId: value });
    const [displayTimezone, setDisplayTimezone] = useState('local');
    const [showFilters, setShowFilters] = useState(false);
    // A new meeting starts empty, or with the settings of the one it follows.
    const [newForm, setNewForm] = useState<{ after?: GroupMeeting } | null>(null);
    const newMeeting = () => setNewForm({});
    const canManage = !!(
        group.user_status?.is_admin ||
        group.user_status?.is_mod ||
        window.IARF_Settings?.is_site_admin
    );

    const { data: settings } = useQuery({
        queryKey: ['group-settings', group.id],
        queryFn: () => getGroupSettings(group.id),
        enabled: !isMeetingGuest,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: types = [] } = useQuery({
        queryKey: ['group-meeting-types', group.id],
        queryFn: () => getMeetingTypes(group.id),
        enabled: !isMeetingGuest,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { query: upcomingQuery, meetings: upcomingMeetings } = useGroupMeetingPages(
        group.id,
        'upcoming',
        typeId,
        !isMeetingGuest,
    );
    const { query: pastQuery, meetings: pastMeetings } = useGroupMeetingPages(
        group.id,
        'past',
        typeId,
        !isMeetingGuest,
    );

    const meetingQuery = useQuery({
        queryKey: ['group-meeting', group.id, selectedId],
        queryFn: () => getGroupMeeting(group.id, selectedId),
        enabled: selectedId > 0,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: selectedMeeting, isLoading: detailLoading } = meetingQuery;

    const closeDetail = () => navigate(`${ROOT}/groups/${group.slug}/meetings`);

    const removeMeeting = useMutation({
        mutationFn: (meetingId: number) => deleteGroupMeeting(group.id, meetingId),
        onSuccess: (_result, meetingId) => {
            queryClient.invalidateQueries({ queryKey: ['group-meetings', group.id] });
            if (selectedId === meetingId) closeDetail();
        },
        onError: (error: unknown, meetingId) => {
            if (
                isAxiosError<{
                    data?: { primary_deleted?: boolean; group_id?: number; meeting_id?: number };
                }>(error)
            ) {
                const outcome = error.response?.data?.data;
                if (
                    outcome?.primary_deleted === true &&
                    outcome.group_id === group.id &&
                    outcome.meeting_id === meetingId
                ) {
                    queryClient.invalidateQueries({ queryKey: ['group-meetings', group.id] });
                    if (selectedId === meetingId) closeDetail();
                }
            }
            toast.error(getApiErrorMessage(error, __('Could not delete meeting', 'iarf-network')));
        },
    });

    const upcomingSections = useMemo(
        () => buildMeetingSections(upcomingMeetings, types, typeId),
        [upcomingMeetings, typeId, types],
    );
    const pastSections = useMemo(
        () => buildMeetingSections(pastMeetings, types, typeId),
        [pastMeetings, typeId, types],
    );

    // A meeting invitation is intentionally narrower than group membership. A
    // deep link may load its exact meeting, but it must not turn this page into
    // a group-wide meetings index when the route no longer names that meeting.
    // Keep this after the hooks above: access can change once the exact meeting
    // read completes, and conditional hook order would be a React bug.
    if (isMeetingGuest && selectedId <= 0) {
        return (
            <div className="rounded-xl border border-border bg-white p-6 text-sm text-gray-600">
                {__('This invitation only grants access to its linked meeting.', 'iarf-network')}
            </div>
        );
    }

    return (
        <div className="animate-fade-in pb-10">
            <div className="mb-6">
                <HeaderRow
                    size="lg"
                    actions={
                        <>
                            {canManage && (
                                <button
                                    type="button"
                                    title={__('New meeting', 'iarf-network')}
                                    aria-label={__('New meeting', 'iarf-network')}
                                    onClick={newMeeting}
                                    className="h-10 w-10 rounded-lg bg-primary text-white shadow hover:opacity-90 transition-opacity inline-flex items-center justify-center"
                                >
                                    <Icon name="plus" />
                                </button>
                            )}
                            <button
                                type="button"
                                title={__('Meeting filters', 'iarf-network')}
                                aria-label={__('Meeting filters', 'iarf-network')}
                                onClick={() => setShowFilters((value) => !value)}
                                className={`h-10 w-10 rounded-lg border inline-flex items-center justify-center transition-colors ${showFilters ? 'bg-gray-100 border-gray-300 text-gray-900' : 'bg-white border-border text-gray-600 hover:bg-gray-50'}`}
                            >
                                <Icon name="ellipsis-vertical" />
                            </button>
                        </>
                    }
                >
                    <div>
                        <h2 className="text-2xl font-heading font-bold text-primary">
                            {__('Meetings', 'iarf-network')}
                        </h2>
                        <p className="text-sm text-gray-500 mt-1 max-w-2xl">
                            {__(
                                'Operational records, Zoom details, agendas, minutes, transcripts, and linked calendar publishing.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                </HeaderRow>

                {types.length > 1 && (
                    <div className="flex flex-wrap items-center gap-2 mt-5">
                        <button
                            type="button"
                            onClick={() => setTypeId('')}
                            className={`px-3 py-1.5 rounded-full text-sm font-bold border transition-colors ${typeId === '' ? 'bg-primary text-white border-primary' : 'bg-white text-gray-600 border-border hover:bg-gray-50'}`}
                        >
                            {__('All types', 'iarf-network')}
                        </button>
                        {types.map((type) => (
                            <button
                                key={type.id}
                                type="button"
                                onClick={() => setTypeId(String(type.id))}
                                className={`inline-flex items-center gap-2 px-3 py-1.5 rounded-full text-sm font-bold border transition-colors ${typeId === String(type.id) ? 'bg-primary text-white border-primary' : 'bg-white text-gray-600 border-border hover:bg-gray-50'}`}
                            >
                                <span
                                    className="w-2 h-2 rounded-full"
                                    style={{ backgroundColor: type.color || '#246FBD' }}
                                ></span>
                                {type.name}
                            </button>
                        ))}
                    </div>
                )}

                {showFilters && (
                    <div className="mt-4 max-w-xl rounded-xl border border-border bg-gray-50 p-4">
                        <label className="text-xs font-bold uppercase tracking-wide text-gray-500">
                            {__('Display time', 'iarf-network')}
                            <select
                                value={displayTimezone}
                                onChange={(e) => setDisplayTimezone(e.target.value)}
                                className="mt-1 h-[42px] w-full bg-white border border-border rounded-lg px-3 text-sm font-medium normal-case text-gray-800"
                            >
                                <option value="local">{__('My local time', 'iarf-network')}</option>
                                <option value="event">{__('Meeting time', 'iarf-network')}</option>
                                <option value="UTC">UTC</option>
                                {getTimezones()
                                    .filter((tz) => tz !== 'UTC')
                                    .map((tz) => (
                                        <option key={tz} value={tz}>
                                            {tz.replace(/_/g, ' ')}
                                        </option>
                                    ))}
                            </select>
                        </label>
                    </div>
                )}
            </div>

            {!isMeetingGuest && (
                <div className="mx-auto max-w-4xl space-y-8">
                    {settings?.meetings_intro && (
                        <SafeHtml
                            as="div"
                            className="prose prose-sm max-w-none rounded-xl border border-border bg-white p-5 text-gray-700"
                            html={settings.meetings_intro}
                        />
                    )}
                    {canManage && (
                        <MeetingDraftManager
                            key={`${group.id}:${window.IARF_Settings?.user_id}`}
                            group={group}
                            types={types}
                            // The form and a meeting are both dialogs: it opens once the meeting has left the address.
                            openNew={newForm !== null && selectedId === 0}
                            after={newForm?.after}
                            onCloseNew={() => setNewForm(null)}
                            onPublished={(id) =>
                                navigate(`${ROOT}/groups/${group.slug}/meetings/${id}`)
                            }
                        />
                    )}
                    <MeetingCollection
                        id="upcoming-meetings-heading"
                        title={__('Upcoming meetings', 'iarf-network')}
                        emptyMessage={__('No upcoming meetings are scheduled.', 'iarf-network')}
                        meetings={upcomingMeetings}
                        sections={upcomingSections}
                        types={types}
                        typeId={typeId}
                        displayTimezone={displayTimezone}
                        isLoading={upcomingQuery.isLoading}
                        canManage={canManage}
                        onCreate={newMeeting}
                        onOpen={(meeting) =>
                            navigate(`${ROOT}/groups/${group.slug}/meetings/${meeting.id}`)
                        }
                        hasMore={upcomingQuery.hasNextPage}
                        onLoadMore={() => {
                            if (!upcomingQuery.isFetching) void upcomingQuery.fetchNextPage();
                        }}
                        isLoadingMore={upcomingQuery.isFetching}
                        loadMoreLabel={__('Load 25 more upcoming meetings', 'iarf-network')}
                        errorMessage={
                            upcomingQuery.error
                                ? getApiErrorMessage(
                                      upcomingQuery.error,
                                      __('Could not load upcoming meetings', 'iarf-network'),
                                  )
                                : undefined
                        }
                        onRetry={() => {
                            if (!upcomingQuery.isFetching)
                                void (upcomingQuery.isFetchNextPageError
                                    ? upcomingQuery.fetchNextPage()
                                    : upcomingQuery.refetch());
                        }}
                    />
                    <MeetingCollection
                        id="past-meetings-heading"
                        title={__('Past meetings', 'iarf-network')}
                        emptyMessage={__(
                            'No past meetings have been recorded yet.',
                            'iarf-network',
                        )}
                        meetings={pastMeetings}
                        sections={pastSections}
                        types={types}
                        typeId={typeId}
                        displayTimezone={displayTimezone}
                        isLoading={pastQuery.isLoading}
                        onOpen={(meeting) =>
                            navigate(`${ROOT}/groups/${group.slug}/meetings/${meeting.id}`)
                        }
                        hasMore={pastQuery.hasNextPage}
                        onLoadMore={() => {
                            if (!pastQuery.isFetching) void pastQuery.fetchNextPage();
                        }}
                        isLoadingMore={pastQuery.isFetching}
                        errorMessage={
                            pastQuery.error
                                ? getApiErrorMessage(
                                      pastQuery.error,
                                      __('Could not load past meetings', 'iarf-network'),
                                  )
                                : undefined
                        }
                        onRetry={() => {
                            if (!pastQuery.isFetching)
                                void (pastQuery.isFetchNextPageError
                                    ? pastQuery.fetchNextPage()
                                    : pastQuery.refetch());
                        }}
                    />
                </div>
            )}

            {selectedId > 0 && (
                <MeetingDetailModal
                    key={`${selectedId}:${selectedWorkspaceTab}`}
                    group={group}
                    meeting={selectedMeeting}
                    initialTab={selectedWorkspaceTab}
                    suggestedAnswer={answerFromLink(searchParams.get('reply'))}
                    displayTimezone={displayTimezone}
                    isLoading={detailLoading}
                    failed={meetingQuery.isLoadingError ? meetingQuery : null}
                    canManage={canManage}
                    canViewParticipants={!isMeetingGuest}
                    types={types}
                    onClose={closeDetail}
                    onScheduleNext={(meeting) => {
                        setNewForm({ after: meeting });
                        closeDetail();
                    }}
                    onDelete={async (meetingId) => {
                        if (
                            await confirmDialog({
                                title: __('Delete meeting?', 'iarf-network'),
                                message: __(
                                    'Delete this meeting and its private artifacts? Its Google Drive meeting folder will be moved to Trash, while private local files will be permanently deleted.',
                                    'iarf-network',
                                ),
                                confirmLabel: __('Delete meeting', 'iarf-network'),
                                tone: 'danger',
                            })
                        )
                            removeMeeting.mutate(meetingId);
                    }}
                />
            )}
        </div>
    );
}
