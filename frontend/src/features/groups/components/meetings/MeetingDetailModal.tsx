import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getCalCategories, getGroupSettings, getMeetingParticipants } from '@/api';
import type { GroupMeeting, MeetingParticipant, MeetingType } from '@/api';
import type { AttendanceAnswer } from '@/api/attendance';
import type { Group } from '@/types';
import AttendanceReplies from '@/shared/attendance/AttendanceReplies';
import PollVote from '@/features/polls/components/PollVote';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import { Heading } from '@/shared/components/ui';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { formatEventDate } from '@/shared/utils/timezone';
import { videoServiceName } from '@/shared/utils/videoService';
import { meetingPhase } from './meetingModels';
import { ArtifactRow } from './MeetingArtifacts';
import { MeetingCalendarCopy } from './MeetingCalendarCopy';
import { MeetingDocumentsPanel } from './MeetingDocumentsPanel';
import { MeetingParticipantsEditor } from './MeetingParticipantsEditor';

import {
    MeetingOverviewEditor,
    MeetingSchedulingEditor,
    MeetingSettingsEditor,
} from './MeetingEditors';
import { saveMeetingFile } from './saveMeetingFile';
import { useMeetingWorkspaceCommands } from './useMeetingWorkspaceCommands';
import { InfoPanel } from './MeetingInfoPanel';
import { MeetingSettingsPanel } from './MeetingSettingsPanel';
import { useMeetingSettingsIntent } from './useMeetingSettingsIntent';
import useModalDialog from '@/shared/components/ui/useModalDialog';
import LoadFailed from '@/shared/components/ui/LoadFailed';

type MeetingWorkspaceTab = 'overview' | 'participants' | 'documents' | 'scheduling' | 'settings';

type MeetingDetailModalProps = {
    group: Group;
    meeting?: GroupMeeting;
    displayTimezone: string;
    isLoading: boolean;
    /** The request for the meeting, when it came back without one. */
    failed?: { error: unknown; isFetching: boolean; refetch: () => unknown } | null;
    canManage: boolean;
    canViewParticipants?: boolean;
    types: MeetingType[];
    initialTab?: MeetingWorkspaceTab;
    /** The answer a mail link carried. */
    suggestedAnswer?: AttendanceAnswer;
    onClose: () => void;
    /** Leaves this meeting for the form of the next one. */
    onScheduleNext: (meeting: GroupMeeting) => void;
    onDelete: (meetingId: number) => void;
};
// The join button names the service of the link; a link to a service without a name is an online meeting.
const joinLinkText = (url: string) => {
    const service = videoServiceName(url);
    return service
        ? sprintf(
              /* translators: %s: the video service of the meeting link, such as Zoom or Teams. */
              __('Join %s', 'iarf-network'),
              service,
          )
        : __('Join online meeting', 'iarf-network');
};

export function MeetingDetailModal(props: MeetingDetailModalProps) {
    return <MeetingWorkspace key={`${props.group.id}:${props.meeting?.id || 0}`} {...props} />;
}
function MeetingWorkspace({
    group,
    meeting,
    displayTimezone,
    isLoading,
    failed,
    canManage,
    canViewParticipants = true,
    types,
    initialTab = 'overview',
    suggestedAnswer,
    onClose,
    onScheduleNext,
    onDelete,
}: MeetingDetailModalProps) {
    const [activeTab, setActiveTab] = useState<MeetingWorkspaceTab>(initialTab);
    const activeTabRef = useRef<HTMLButtonElement>(null);
    useEffect(() => {
        activeTabRef.current?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [activeTab]);
    const [isEditing, setIsEditing] = useState(false);
    const { republishSubject, setRepublishSubject, publishCategoryId, setPublishCategoryOverride } =
        useMeetingSettingsIntent(meeting?.calendar_category_id);
    const date = meeting?.start_at
        ? formatEventDate(meeting.start_at, displayTimezone, meeting.timezone)
        : null;
    const meetingZone = meeting?.timezone || 'UTC';
    const meetingZoneName = meetingZone.replace(/_/g, ' ');
    const meetingDate =
        meeting?.start_at && meetingZone !== date?.zone
            ? formatEventDate(meeting.start_at, meetingZone, meetingZone)
            : null;
    // The meeting's own time where the reader's differs; its zone alone while no time is set.
    const meetingTime = meetingDate
        ? `${meetingDate.full} (${meetingZoneName})`
        : date
          ? ''
          : meetingZoneName;
    const pollIsOpen =
        !!meeting?.scheduling_poll_id && (meeting.status === 'polling' || !meeting.start_at);
    // Where the meeting stands decides its badge, whether it can be joined, and whether calendar buttons are offered.
    const phase = meeting ? meetingPhase(meeting) : null;
    const isOver = phase === 'past';
    const description = meeting?.description_html ?? meeting?.description;
    const endedRecordings = (meeting?.artifacts || []).filter(
        (artifact) => artifact.kind === 'minutes' || artifact.kind === 'recording',
    );
    const statusBadge = pollIsOpen
        ? {
              label: _x('Scheduling', 'meeting status: a date poll is open', 'iarf-network'),
              tone: 'bg-amber-100 text-amber-800',
          }
        : isOver
          ? { label: __('Ended', 'iarf-network'), tone: 'bg-meeting-raised text-meeting-muted' }
          : {
                label:
                    phase === 'now' ? __('Now', 'iarf-network') : __('Scheduled', 'iarf-network'),
                tone: 'bg-green-100 text-green-800',
            };
    const pollLink = meeting?.scheduling_poll_id
        ? new URL(
              `${(window.IARF_Settings?.app_root || '/network').replace(/\/+$/, '')}/groups/${encodeURIComponent(group.slug)}/meetings/${meeting.id}/scheduling/`,
              window.location.origin,
          ).href
        : undefined;

    const { data: groupSettings } = useQuery({
        queryKey: ['group-settings', group.id],
        queryFn: () => getGroupSettings(group.id),
        enabled: canManage && activeTab === 'settings',
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });

    const { data: calendarCategories = [] } = useQuery({
        queryKey: ['cal-categories'],
        queryFn: () => getCalCategories(),
        enabled: canManage && activeTab === 'settings',
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });

    const participantsQuery = useQuery({
        queryKey: ['meeting-participants', group.id, meeting?.id || 0],
        queryFn: () => getMeetingParticipants(group.id, meeting!.id),
        enabled: Boolean(meeting?.id) && canViewParticipants,
        staleTime: NETWORK_QUERY_STALE_TIME.messages,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    // Until the list has arrived it is neither "nobody is invited" nor a list that may be replaced.
    // A refresh that fails after it has arrived keeps the list it has.
    const participantsLoaded = participantsQuery.data !== undefined;
    const participants = participantsQuery.data ?? [];

    const commands = useMeetingWorkspaceCommands(group.id, meeting?.id || 0, () => {
        setIsEditing(false);
    });
    const { refreshMeeting, participantMutation, updateMutation } = commands;
    // Unsaved edits in the editors below are held by the editors themselves.
    const requestExit = async (action: () => void) => {
        if (!commands.canNavigate()) return;
        if (!(await confirmLeaving())) return;
        if (!commands.canNavigate()) return;
        action();
    };
    const cancelEditor = () => {
        void requestExit(() => setIsEditing(false));
    };
    const tabs: Array<{ id: MeetingWorkspaceTab; label: string; count?: number }> = [
        { id: 'overview', label: __('Overview', 'iarf-network') },
        ...(canViewParticipants
            ? [
                  {
                      id: 'participants' as MeetingWorkspaceTab,
                      label: __('Participants', 'iarf-network'),
                      count: participantsLoaded ? participants.length : undefined,
                  },
              ]
            : []),
        {
            id: 'documents',
            label: __('Documents', 'iarf-network'),
            count: meeting?.artifacts?.length || 0,
        },
        { id: 'scheduling', label: __('Scheduling', 'iarf-network') },
        ...(canManage
            ? [{ id: 'settings' as MeetingWorkspaceTab, label: __('Settings', 'iarf-network') }]
            : []),
    ];

    const tabId = (tab: MeetingWorkspaceTab) => `meeting-tab-${tab}`;
    const panelId = (tab: MeetingWorkspaceTab) => `meeting-panel-${tab}`;
    // Arrow keys, Home and End move focus along the tabs; Enter or Space, the button's own click, opens one.
    const onTabListKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        const buttons = Array.from(
            event.currentTarget.querySelectorAll<HTMLButtonElement>('[role="tab"]'),
        );
        const current = buttons.indexOf(event.target as HTMLButtonElement);
        if (current < 0) return;
        event.preventDefault();
        const last = buttons.length - 1;
        const next =
            event.key === 'Home'
                ? 0
                : event.key === 'End'
                  ? last
                  : event.key === 'ArrowLeft'
                    ? current === 0
                        ? last
                        : current - 1
                    : current === last
                      ? 0
                      : current + 1;
        buttons[next]?.focus();
    };

    const selectTab = (tab: MeetingWorkspaceTab) => {
        void requestExit(() => {
            setActiveTab(tab);
            setIsEditing(false);
        });
    };

    const canEditTab =
        canManage && activeTab !== 'documents' && !(activeTab === 'scheduling' && pollIsOpen);
    const showWidePoll =
        activeTab === 'scheduling' && Boolean(meeting?.scheduling_poll_id) && !isEditing;

    const dialog = useModalDialog(() => void requestExit(onClose), { closeOnBackdrop: false });

    return (
        <ScopedPortal className="network-meeting">
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10040] flex items-center justify-center bg-black/50 backdrop-blur-sm p-0 md:p-4"
            >
                <div
                    {...dialog.frame}
                    aria-label={meeting?.title || __('Meeting details', 'iarf-network')}
                    className={`bg-meeting-surface w-full h-dvh md:h-[min(96dvh,1100px)] md:rounded-2xl shadow-2xl overflow-hidden flex flex-col ${showWidePoll ? 'max-w-[1440px]' : 'max-w-5xl'}`}
                >
                    <div className="px-5 sm:px-7 py-4 border-b border-meeting-line-soft bg-meeting-inset flex items-start justify-between gap-4">
                        <div className="min-w-0">
                            <div className="flex flex-wrap items-center gap-2 mb-1">
                                {meeting?.type_name && (
                                    <span
                                        className="px-2 py-0.5 rounded-full bg-meeting-surface border border-meeting-line text-xs font-bold"
                                        style={{
                                            color:
                                                meeting.type_color ||
                                                'var(--iarf-appearance-link, #246FBD)',
                                        }}
                                    >
                                        {meeting.type_name}
                                    </span>
                                )}
                                {meeting && (
                                    <span
                                        className={`px-2 py-0.5 rounded-full text-xs font-bold ${statusBadge.tone}`}
                                    >
                                        {statusBadge.label}
                                    </span>
                                )}
                            </div>
                            <h2 className="text-lg sm:text-2xl font-heading font-bold text-meeting-heading line-clamp-2">
                                {isLoading
                                    ? __('Loading meeting...', 'iarf-network')
                                    : meeting?.title}
                            </h2>
                            {meeting && (
                                <p className="text-sm text-meeting-muted mt-1 mb-0">
                                    {date?.full || __('Date not selected', 'iarf-network')}
                                    {date ? ` (${date.zone.replace(/_/g, ' ')})` : ''} ·{' '}
                                    {sprintf(
                                        __('%d min', 'iarf-network'),
                                        meeting.duration_minutes,
                                    )}
                                </p>
                            )}
                            {meeting?.start_at && canManage && !pollIsOpen && (
                                <button
                                    type="button"
                                    disabled={commands.isPending}
                                    onClick={() => void requestExit(() => onScheduleNext(meeting))}
                                    className="mt-2 inline-flex min-h-8 items-center gap-2 rounded text-start text-sm font-bold text-primary hover:underline bg-transparent border-none shadow-none p-0"
                                >
                                    <Icon name="calendar-plus" />
                                    {__('Schedule the next one', 'iarf-network')}
                                </button>
                            )}
                        </div>
                        <div className="flex items-center gap-2 shrink-0">
                            {meeting?.zoom_join_url && !isOver && (
                                <a
                                    href={meeting.zoom_join_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="hidden sm:inline-flex px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 items-center gap-2"
                                >
                                    <Icon name="video" /> {__('Join', 'iarf-network')}
                                </a>
                            )}
                            {meeting && canEditTab && !isEditing && (
                                <button
                                    type="button"
                                    onClick={() => setIsEditing(true)}
                                    disabled={commands.isPending}
                                    className="px-3 py-2 rounded-lg bg-meeting-surface border border-meeting-outline text-sm font-bold text-meeting-body hover:bg-meeting-raised"
                                >
                                    {__('Edit', 'iarf-network')}
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => {
                                    void requestExit(onClose);
                                }}
                                disabled={commands.isPending}
                                aria-label={__('Close meeting', 'iarf-network')}
                                className="w-10 h-10 rounded-lg text-meeting-faint hover:text-meeting-body hover:bg-meeting-raised bg-transparent border-none shadow-none"
                            >
                                <Icon name="times" className="text-xl" />
                            </button>
                        </div>
                    </div>

                    <div
                        role="tablist"
                        aria-label={__('Meeting sections', 'iarf-network')}
                        onKeyDown={onTabListKeyDown}
                        className="px-4 sm:px-7 border-b border-meeting-line bg-meeting-surface flex gap-1 overflow-x-auto"
                    >
                        {tabs.map((tab) => (
                            <button
                                key={tab.id}
                                id={tabId(tab.id)}
                                ref={activeTab === tab.id ? activeTabRef : undefined}
                                type="button"
                                role="tab"
                                aria-selected={activeTab === tab.id}
                                aria-controls={activeTab === tab.id ? panelId(tab.id) : undefined}
                                tabIndex={activeTab === tab.id ? 0 : -1}
                                onClick={() => selectTab(tab.id)}
                                className={`px-4 py-3 text-sm font-bold border-b-2 whitespace-nowrap transition-colors ${activeTab === tab.id ? 'border-primary text-primary' : 'border-transparent text-meeting-muted hover:text-meeting-strong'}`}
                            >
                                {tab.label}
                                {typeof tab.count === 'number' ? (
                                    <span className="ml-2 text-xs rounded-full bg-meeting-raised text-meeting-muted px-2 py-0.5">
                                        {tab.count}
                                    </span>
                                ) : null}
                            </button>
                        ))}
                    </div>

                    {failed ? (
                        <div className="flex-1 min-h-0 flex flex-col items-center justify-center">
                            <LoadFailed
                                query={failed}
                                message={__('Meeting details could not be loaded', 'iarf-network')}
                                refused={__(
                                    'This meeting has been removed or is not open to you.',
                                    'iarf-network',
                                )}
                            />
                            <button
                                type="button"
                                onClick={onClose}
                                className="px-4 py-2 rounded-lg bg-meeting-surface border border-meeting-outline text-sm font-bold text-meeting-body hover:bg-meeting-raised"
                            >
                                {__('Back to meetings', 'iarf-network')}
                            </button>
                        </div>
                    ) : !meeting ? (
                        <div className="flex-1 flex items-center justify-center text-meeting-faint">
                            <Icon name="spinner" className="animate-spin text-2xl" />
                        </div>
                    ) : (
                        <div className="flex-1 min-h-0 overflow-y-auto custom-scrollbar bg-meeting-inset/50">
                            {activeTab === 'overview' && (
                                <div
                                    role="tabpanel"
                                    id={panelId('overview')}
                                    aria-labelledby={tabId('overview')}
                                    className="p-5 sm:p-7 max-w-4xl mx-auto space-y-6"
                                >
                                    {isEditing ? (
                                        <MeetingOverviewEditor
                                            key={`overview-${meeting.id}`}
                                            meeting={meeting}
                                            types={types}
                                            isSaving={updateMutation.isPending}
                                            onSave={(data) => updateMutation.mutate(data)}
                                            onCancel={cancelEditor}
                                        />
                                    ) : (
                                        <>
                                            {isOver && (
                                                <section className="bg-meeting-surface border border-meeting-line rounded-xl p-5 sm:p-6">
                                                    <h4 className="text-sm font-bold uppercase tracking-wide text-meeting-muted mb-3">
                                                        {__(
                                                            'Minutes and recordings',
                                                            'iarf-network',
                                                        )}
                                                    </h4>
                                                    {endedRecordings.length > 0 ? (
                                                        <div className="divide-y divide-meeting-line-soft">
                                                            {endedRecordings.map((artifact) => (
                                                                <ArtifactRow
                                                                    key={artifact.id}
                                                                    group={group}
                                                                    meeting={meeting}
                                                                    artifact={artifact}
                                                                    manageMode={false}
                                                                />
                                                            ))}
                                                        </div>
                                                    ) : (
                                                        <p className="text-sm text-meeting-muted">
                                                            {__(
                                                                'No minutes or recordings have been added yet.',
                                                                'iarf-network',
                                                            )}
                                                        </p>
                                                    )}
                                                </section>
                                            )}
                                            {meeting.start_at && (
                                                <AttendanceReplies
                                                    kind="meeting"
                                                    id={meeting.id}
                                                    shownTime={date?.full}
                                                    timeText={(startAt) =>
                                                        formatEventDate(
                                                            startAt,
                                                            displayTimezone,
                                                            meeting.timezone,
                                                        )?.full
                                                    }
                                                    suggestion={suggestedAnswer}
                                                    className="rounded-xl border border-meeting-line bg-meeting-surface p-5 sm:p-6"
                                                />
                                            )}
                                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                                <InfoPanel
                                                    title={__('When', 'iarf-network')}
                                                    icon="calendar"
                                                >
                                                    <div className="font-bold text-meeting-heading">
                                                        {date?.full ||
                                                            __(
                                                                'Scheduling poll open',
                                                                'iarf-network',
                                                            )}
                                                        {date
                                                            ? ` (${date.zone.replace(/_/g, ' ')})`
                                                            : ''}
                                                    </div>
                                                    <div className="text-xs text-meeting-muted mt-1">
                                                        {meetingTime && `${meetingTime} · `}
                                                        {sprintf(
                                                            _n(
                                                                '%d minute',
                                                                '%d minutes',
                                                                meeting.duration_minutes,
                                                                'iarf-network',
                                                            ),
                                                            meeting.duration_minutes,
                                                        )}
                                                    </div>
                                                </InfoPanel>
                                                <InfoPanel
                                                    title={__('Video link', 'iarf-network')}
                                                    icon="video"
                                                >
                                                    {meeting.zoom_join_url && isOver ? (
                                                        <span className="text-meeting-muted">
                                                            {__(
                                                                'The video call is over.',
                                                                'iarf-network',
                                                            )}
                                                        </span>
                                                    ) : meeting.zoom_join_url ? (
                                                        <div className="space-y-1">
                                                            <a
                                                                href={meeting.zoom_join_url}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="text-primary font-bold hover:underline"
                                                            >
                                                                {joinLinkText(
                                                                    meeting.zoom_join_url,
                                                                )}
                                                            </a>
                                                            {meeting.zoom_passcode && (
                                                                <div className="text-xs text-meeting-muted">
                                                                    {sprintf(
                                                                        /* translators: %s: passcode for the video call. */
                                                                        __(
                                                                            'Passcode: %s',
                                                                            'iarf-network',
                                                                        ),
                                                                        meeting.zoom_passcode,
                                                                    )}
                                                                </div>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <span className="text-meeting-muted">
                                                            {__(
                                                                'No video link attached.',
                                                                'iarf-network',
                                                            )}
                                                        </span>
                                                    )}
                                                </InfoPanel>
                                                <InfoPanel
                                                    title={__('Materials', 'iarf-network')}
                                                    icon="folder-open"
                                                >
                                                    <button
                                                        type="button"
                                                        onClick={() => selectTab('documents')}
                                                        className="text-primary font-bold hover:underline"
                                                    >
                                                        {sprintf(
                                                            _n(
                                                                '%d document',
                                                                '%d documents',
                                                                meeting.artifacts?.length || 0,
                                                                'iarf-network',
                                                            ),
                                                            meeting.artifacts?.length || 0,
                                                        )}
                                                    </button>
                                                    <div className="text-xs text-meeting-muted mt-1">
                                                        {meeting.storage_provider === 'gdrive'
                                                            ? __(
                                                                  'Google Drive storage',
                                                                  'iarf-network',
                                                              )
                                                            : __(
                                                                  'Private local storage',
                                                                  'iarf-network',
                                                              )}
                                                    </div>
                                                </InfoPanel>
                                            </div>

                                            <section className="bg-meeting-surface border border-meeting-line rounded-xl p-5 sm:p-6">
                                                <h4 className="text-sm font-bold uppercase tracking-wide text-meeting-muted mb-3">
                                                    {__('About this meeting', 'iarf-network')}
                                                </h4>
                                                {description ? (
                                                    <SafeHtml
                                                        as="div"
                                                        className="prose prose-sm max-w-none text-meeting-strong"
                                                        html={description}
                                                    />
                                                ) : (
                                                    <p className="text-sm text-meeting-muted">
                                                        {__(
                                                            'No description has been added.',
                                                            'iarf-network',
                                                        )}
                                                    </p>
                                                )}
                                            </section>

                                            {meeting.start_at && !isOver && (
                                                <MeetingCalendarCopy
                                                    groupId={group.id}
                                                    meeting={meeting}
                                                />
                                            )}
                                        </>
                                    )}
                                </div>
                            )}

                            {canViewParticipants && activeTab === 'participants' && (
                                <div
                                    role="tabpanel"
                                    id={panelId('participants')}
                                    aria-labelledby={tabId('participants')}
                                    className="p-5 sm:p-7 max-w-4xl mx-auto space-y-5"
                                >
                                    {isEditing && participantsLoaded ? (
                                        <MeetingParticipantsEditor
                                            initialIds={participants.map((p) => p.user_id)}
                                            initialAudience={
                                                meeting.notification_audience || 'group'
                                            }
                                            busy={participantMutation.isPending}
                                            onCancel={cancelEditor}
                                            onSave={(value) => participantMutation.mutate(value)}
                                        />
                                    ) : (
                                        <section className="bg-meeting-surface border border-meeting-line rounded-xl overflow-hidden">
                                            <div className="px-4 sm:px-5 py-4 border-b border-meeting-line flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                                                <div>
                                                    <Heading
                                                        as="h4"
                                                        size="body"
                                                        weight="bold"
                                                        className="text-meeting-heading"
                                                    >
                                                        {__('Meeting participants', 'iarf-network')}
                                                    </Heading>
                                                    <p className="text-sm text-meeting-muted">
                                                        {meeting.notification_audience ===
                                                        'selected'
                                                            ? __(
                                                                  'Only these selected people receive automatic meeting notifications.',
                                                                  'iarf-network',
                                                              )
                                                            : __(
                                                                  'The whole group and these invited people receive meeting notifications.',
                                                                  'iarf-network',
                                                              )}{' '}
                                                        {__(
                                                            'Group membership is not changed.',
                                                            'iarf-network',
                                                        )}
                                                    </p>
                                                </div>
                                                {canManage && participantsLoaded && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setIsEditing(true)}
                                                        className="px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 inline-flex items-center gap-2"
                                                    >
                                                        <Icon name="user-plus" />{' '}
                                                        {__('Manage participants', 'iarf-network')}
                                                    </button>
                                                )}
                                            </div>
                                            <div className="divide-y divide-meeting-line-soft">
                                                {participants.map(
                                                    (participant: MeetingParticipant) => (
                                                        <div
                                                            key={participant.user_id}
                                                            className="flex items-center gap-3 px-4 sm:px-5 py-3"
                                                        >
                                                            {participant.avatar_urls?.thumb ? (
                                                                <img
                                                                    src={
                                                                        participant.avatar_urls
                                                                            .thumb
                                                                    }
                                                                    alt=""
                                                                    className="h-10 w-10 rounded-full object-cover bg-meeting-raised"
                                                                />
                                                            ) : (
                                                                <div className="h-10 w-10 rounded-full bg-meeting-raised text-meeting-faint flex items-center justify-center">
                                                                    <Icon name="user" />
                                                                </div>
                                                            )}
                                                            <div className="min-w-0 flex-1">
                                                                <div className="font-bold text-meeting-heading truncate">
                                                                    {participant.name}
                                                                </div>
                                                                {participant.mention_name && (
                                                                    <div className="text-xs text-meeting-muted truncate">
                                                                        @{participant.mention_name}
                                                                    </div>
                                                                )}
                                                            </div>
                                                            <span className="text-xs font-bold rounded-full bg-meeting-info-surface text-blue-700 px-2.5 py-1">
                                                                {__('Invited', 'iarf-network')}
                                                            </span>
                                                        </div>
                                                    ),
                                                )}
                                                {participantsLoaded &&
                                                    participants.length === 0 && (
                                                        <div className="p-8 text-center text-sm text-meeting-muted">
                                                            {__(
                                                                'No meeting-specific participants have been invited.',
                                                                'iarf-network',
                                                            )}
                                                        </div>
                                                    )}
                                                {!participantsLoaded &&
                                                    (participantsQuery.isError ? (
                                                        <div className="p-8 text-center text-sm text-meeting-muted space-y-3">
                                                            <p>
                                                                {__(
                                                                    'The participants could not be loaded.',
                                                                    'iarf-network',
                                                                )}
                                                            </p>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    void participantsQuery.refetch()
                                                                }
                                                                className="px-3 py-2 rounded-lg border border-meeting-outline text-sm font-bold text-meeting-body"
                                                            >
                                                                {__('Try again', 'iarf-network')}
                                                            </button>
                                                        </div>
                                                    ) : (
                                                        <div className="p-8 text-center text-sm text-meeting-muted">
                                                            {__('Loading…', 'iarf-network')}
                                                        </div>
                                                    ))}
                                            </div>
                                        </section>
                                    )}
                                </div>
                            )}

                            {activeTab === 'documents' && (
                                <MeetingDocumentsPanel
                                    panelId={panelId('documents')}
                                    labelledBy={tabId('documents')}
                                    key={`${group.id}:${meeting.id}`}
                                    group={group}
                                    meeting={meeting}
                                    canManage={canManage}
                                />
                            )}

                            {activeTab === 'scheduling' && (
                                <div
                                    role="tabpanel"
                                    id={panelId('scheduling')}
                                    aria-labelledby={tabId('scheduling')}
                                    className={`mx-auto space-y-5 ${showWidePoll ? 'p-3 md:p-5' : 'p-5 sm:p-7 max-w-4xl'}`}
                                >
                                    {isEditing ? (
                                        <MeetingSchedulingEditor
                                            key={`scheduling-${meeting.id}`}
                                            meeting={meeting}
                                            isSaving={updateMutation.isPending}
                                            onSave={(data) => updateMutation.mutate(data)}
                                            onCancel={cancelEditor}
                                        />
                                    ) : (
                                        <>
                                            {!meeting.scheduling_poll_id && (
                                                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                                    <InfoPanel
                                                        title={__('Date and time', 'iarf-network')}
                                                        icon="calendar"
                                                    >
                                                        <div className="font-bold text-meeting-heading">
                                                            {date?.full ||
                                                                __(
                                                                    'Not selected yet',
                                                                    'iarf-network',
                                                                )}
                                                            {date
                                                                ? ` (${date.zone.replace(/_/g, ' ')})`
                                                                : ''}
                                                        </div>
                                                        <div className="text-xs text-meeting-muted mt-1">
                                                            {meetingTime}
                                                        </div>
                                                    </InfoPanel>
                                                    <InfoPanel
                                                        title={__('Duration', 'iarf-network')}
                                                        icon="hourglass-half"
                                                    >
                                                        <div className="font-bold text-meeting-heading">
                                                            {sprintf(
                                                                _n(
                                                                    '%d minute',
                                                                    '%d minutes',
                                                                    meeting.duration_minutes,
                                                                    'iarf-network',
                                                                ),
                                                                meeting.duration_minutes,
                                                            )}
                                                        </div>
                                                    </InfoPanel>
                                                    <InfoPanel
                                                        title={__('Video call', 'iarf-network')}
                                                        icon="video"
                                                    >
                                                        {meeting.zoom_join_url && isOver ? (
                                                            <span className="text-meeting-muted">
                                                                {__(
                                                                    'The video call is over.',
                                                                    'iarf-network',
                                                                )}
                                                            </span>
                                                        ) : meeting.zoom_join_url ? (
                                                            <a
                                                                href={meeting.zoom_join_url}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="text-primary font-bold hover:underline"
                                                            >
                                                                {joinLinkText(
                                                                    meeting.zoom_join_url,
                                                                )}
                                                            </a>
                                                        ) : (
                                                            <span className="text-meeting-muted">
                                                                {__(
                                                                    'No video link attached.',
                                                                    'iarf-network',
                                                                )}
                                                            </span>
                                                        )}
                                                    </InfoPanel>
                                                </div>
                                            )}

                                            {Boolean(meeting.scheduling_poll_id) && !pollIsOpen && (
                                                <section
                                                    aria-label={__(
                                                        'Confirmed meeting schedule',
                                                        'iarf-network',
                                                    )}
                                                    className="rounded-xl border border-meeting-line bg-meeting-surface p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4"
                                                >
                                                    <div>
                                                        <h4 className="text-sm font-bold text-meeting-muted">
                                                            {__('Confirmed date', 'iarf-network')}
                                                        </h4>
                                                        <p className="mt-1 font-bold text-meeting-heading">
                                                            {date?.full}
                                                        </p>
                                                        <p className="mt-1 text-sm text-meeting-muted">
                                                            {sprintf(
                                                                _n(
                                                                    '%d minute',
                                                                    '%d minutes',
                                                                    meeting.duration_minutes,
                                                                    'iarf-network',
                                                                ),
                                                                meeting.duration_minutes,
                                                            )}{' '}
                                                            · {date?.zone.replace(/_/g, ' ')}
                                                        </p>
                                                    </div>
                                                    <div className="flex flex-wrap gap-2">
                                                        {meeting.zoom_join_url && !isOver && (
                                                            <a
                                                                href={meeting.zoom_join_url}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="min-h-11 inline-flex items-center gap-2 rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white"
                                                            >
                                                                <Icon name="video" />{' '}
                                                                {joinLinkText(
                                                                    meeting.zoom_join_url,
                                                                )}
                                                            </a>
                                                        )}
                                                        {!isOver && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    saveMeetingFile(
                                                                        group.id,
                                                                        meeting,
                                                                    )
                                                                }
                                                                className="min-h-11 rounded-lg border border-meeting-outline px-4 py-2 text-sm font-bold text-meeting-body hover:bg-meeting-raised"
                                                            >
                                                                {__(
                                                                    'Add to calendar',
                                                                    'iarf-network',
                                                                )}
                                                            </button>
                                                        )}
                                                    </div>
                                                </section>
                                            )}

                                            {Boolean(meeting.scheduling_poll_id) && (
                                                <div
                                                    id="meeting-scheduling-poll"
                                                    className="scroll-mt-4"
                                                >
                                                    <PollVote
                                                        pollId={meeting.scheduling_poll_id}
                                                        shareUrl={pollLink}
                                                        embedded
                                                        canAdmin={canManage}
                                                        onDateCalled={refreshMeeting}
                                                    />
                                                </div>
                                            )}
                                        </>
                                    )}
                                </div>
                            )}

                            {activeTab === 'settings' && canManage && (
                                <div
                                    role="tabpanel"
                                    id={panelId('settings')}
                                    aria-labelledby={tabId('settings')}
                                    className="p-5 sm:p-7 max-w-4xl mx-auto space-y-5"
                                >
                                    {isEditing ? (
                                        <MeetingSettingsEditor
                                            key={`settings-${meeting.id}`}
                                            meeting={meeting}
                                            participantCount={participants.length}
                                            settings={groupSettings}
                                            calendarCategories={calendarCategories}
                                            isSaving={updateMutation.isPending}
                                            onSave={(data) => updateMutation.mutate(data)}
                                            onCancel={cancelEditor}
                                        />
                                    ) : (
                                        <MeetingSettingsPanel
                                            meeting={meeting}
                                            calendarCategories={calendarCategories}
                                            commands={commands}
                                            publishCategoryId={publishCategoryId}
                                            setPublishCategoryOverride={setPublishCategoryOverride}
                                            republishSubject={republishSubject}
                                            setRepublishSubject={setRepublishSubject}
                                            onDelete={onDelete}
                                        />
                                    )}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </ScopedPortal>
    );
}
