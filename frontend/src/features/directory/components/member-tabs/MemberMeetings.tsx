import { useEffect, useId, useMemo, useRef, useState, type FormEvent } from 'react';
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useOutletContext } from 'react-router';
import {
    createPersonalMeeting,
    deletePersonalMeeting,
    replacePersonalMeetingParticipants,
    type UpdatePersonalMeetingInput,
    updatePersonalMeeting,
    getMemberPlannedMeetings,
    getPersonalCalendarPreferences,
    getPersonalMeeting,
    type MemberPlannedMeeting,
    type MemberPlannedMeetingsResponse,
    type PersonalMeeting,
} from '@/api';
import type { SelectableMember } from '@/shared/members/UserSearchModal';
import UserSearchModal from '@/shared/members/UserSearchModal';
import AttendanceReplies from '@/shared/attendance/AttendanceReplies';
import Icon from '@/shared/components/Icon';
import ProductState from '@/shared/components/ProductState';
import ScopedPortal from '@/shared/components/ScopedPortal';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import { Button, HeaderRow, Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import {
    formatDisplayDate,
    formatForInput,
    getUserTimezone,
    inputToUTC,
} from '@/shared/utils/timezone';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { MemberOutletContext } from './memberModels';
import { personalMeetingPayload } from './personalMeetingPayload';
import useModalDialog from '@/shared/components/ui/useModalDialog';

const settings = window.IARF_Settings || {};
const ROOT = settings.app_root || '/network';
const currentUserId = Number(settings.user_id || 0);

type PrivateMeetingDraft = {
    title: string;
    start: string;
    /** Empty until another one is chosen: the zone this member's times are shown in. */
    timezone: string;
    duration: string;
    description: string;
    agenda: string;
    joinUrl: string;
    generateZoom: boolean;
};

/** The zone member times are shown in: the one chosen under Preferences, else this device's. */
function useMemberDisplayZone(): string {
    const calendar = useQuery({
        queryKey: ['personal-calendar', 'preferences'],
        queryFn: getPersonalCalendarPreferences,
        staleTime: NETWORK_QUERY_STALE_TIME.routeMetadata,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    return calendar.data?.timezone || getUserTimezone();
}

/** The form's values for a private meeting that already exists, in the zone it was made in. */
function draftOfMeeting(meeting: PersonalMeeting): PrivateMeetingDraft {
    return {
        title: meeting.title,
        start: formatForInput(meeting.start_at, meeting.timezone),
        timezone: meeting.timezone,
        duration: String(meeting.duration_minutes),
        description: meeting.description,
        agenda: meeting.agenda,
        joinUrl: meeting.zoom_created ? '' : (meeting.zoom_join_url ?? ''),
        generateZoom: false,
    };
}

const initialPrivateMeetingDraft = (): PrivateMeetingDraft => ({
    title: '',
    start: '',
    timezone: '',
    duration: '60',
    description: '',
    agenda: '',
    joinUrl: '',
    generateZoom: false,
});

const formatMeetingTime = (startAt: string | null, zone: string) => {
    const display = formatDisplayDate(startAt, zone);
    return display ? `${display.full} (${display.zone})` : __('Date not available', 'iarf-network');
};

const accessLabel = (meeting: MemberPlannedMeeting) => {
    if (meeting.kind === 'personal')
        return meeting.access === 'private_owner'
            ? __('Private meeting · You own this', 'iarf-network')
            : __('Private meeting · Shared with you', 'iarf-network');
    return meeting.access === 'meeting_guest'
        ? __('Group meeting · Invitation', 'iarf-network')
        : sprintf(
              /* translators: %s: the name of the group the meeting belongs to. */
              __('Group meeting · %s', 'iarf-network'),
              meeting.group?.name || __('Your group', 'iarf-network'),
          );
};

function ModalShell({
    children,
    labelledBy,
    describedBy,
    onClose,
    closeDisabled = false,
}: {
    children: React.ReactNode;
    labelledBy: string;
    describedBy?: string;
    onClose: () => void;
    closeDisabled?: boolean;
}) {
    const dialog = useModalDialog(() => {
        if (!closeDisabled) onClose();
    });

    return (
        <ScopedPortal className="network-meeting">
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10050] flex items-end bg-black/50 p-0 backdrop-blur-sm sm:items-center sm:justify-center sm:p-5"
            >
                <article
                    {...dialog.frame}
                    aria-labelledby={labelledBy}
                    aria-describedby={describedBy}
                    className="flex max-h-[min(52rem,100dvh)] w-full max-w-2xl flex-col overflow-hidden rounded-t-2xl bg-meeting-surface shadow-2xl sm:max-h-[calc(100dvh-2.5rem)] sm:rounded-2xl"
                >
                    {children}
                </article>
            </div>
        </ScopedPortal>
    );
}

export function CreatePrivateMeetingModal({
    onClose,
    meeting,
}: {
    onClose: () => void;
    meeting?: PersonalMeeting;
}) {
    const queryClient = useQueryClient();
    const titleId = useId();
    const descriptionId = useId();
    const titleRef = useRef<HTMLInputElement | null>(null);
    const memberZone = useMemberDisplayZone();
    const [draft, setDraft] = useState(() =>
        meeting ? draftOfMeeting(meeting) : initialPrivateMeetingDraft(),
    );
    const timezone = draft.timezone || memberZone;
    const [participants, setParticipants] = useState<SelectableMember[]>(() =>
        (meeting?.participants ?? []).map((person) => ({ id: person.user_id, name: person.name })),
    );
    const [showPicker, setShowPicker] = useState(false);
    const [idempotencyKey, setIdempotencyKey] = useState('');
    // What the meeting was like when it was read: an edit sends only what differs from it.
    const original = meeting ? draftOfMeeting(meeting) : null;
    const scheduleChanged =
        !!original && (draft.start !== original.start || timezone !== original.timezone);
    const invitedBefore = (meeting?.participants ?? [])
        .map((person) => Number(person.user_id))
        .sort((a, b) => a - b);
    const invitedNow = participants.map((person) => Number(person.id)).sort((a, b) => a - b);
    const invitedChanged = invitedBefore.join(',') !== invitedNow.join(',');
    const createIsDirty = Boolean(
        draft.title ||
        draft.start ||
        timezone !== memberZone ||
        draft.duration !== '60' ||
        draft.description ||
        draft.agenda ||
        draft.joinUrl ||
        draft.generateZoom ||
        participants.length,
    );
    const isDirty = original
        ? draft.title.trim() !== original.title ||
          draft.description !== original.description ||
          draft.agenda !== original.agenda ||
          scheduleChanged ||
          draft.duration !== original.duration ||
          draft.joinUrl !== original.joinUrl ||
          invitedChanged
        : createIsDirty;

    useEffect(() => {
        queueMicrotask(() => titleRef.current?.focus());
    }, []);

    const updateDraft = <K extends keyof PrivateMeetingDraft>(
        key: K,
        value: PrivateMeetingDraft[K],
    ) => {
        setIdempotencyKey('');
        setDraft((current) => ({ ...current, [key]: value }));
    };

    const mutation = useMutation({
        mutationFn: (requestKey: string) =>
            createPersonalMeeting(
                personalMeetingPayload(
                    { ...draft, timezone },
                    inputToUTC(draft.start, timezone),
                    participants,
                    currentUserId,
                    requestKey,
                ),
            ),
        onSuccess: () => {
            setIdempotencyKey('');
            void queryClient.invalidateQueries({ queryKey: ['member-planned-meetings'] });
            void queryClient.invalidateQueries({ queryKey: ['personal-meetings'] });
            toast.success(__('Private meeting created.', 'iarf-network'));
            onClose();
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The private meeting could not be created.', 'iarf-network'),
                ),
            ),
    });

    // A meeting with a generated video call keeps its title, agenda, schedule and length: the server refuses to change them.
    const generatedLocked = !!meeting?.zoom_created;
    const updateMutation = useMutation({
        mutationFn: async (): Promise<boolean> => {
            if (!meeting || !original) return false;
            // Only the fields that changed are sent: a field left out keeps its stored value.
            const changes: UpdatePersonalMeetingInput = {};
            if (draft.title.trim() !== original.title) changes.title = draft.title.trim();
            if (draft.description !== original.description) changes.description = draft.description;
            if (draft.agenda !== original.agenda) changes.agenda = draft.agenda;
            if (scheduleChanged) {
                const startAt = inputToUTC(draft.start, timezone);
                if (startAt) changes.start_at = startAt;
                changes.timezone = timezone;
            }
            if (draft.duration !== original.duration)
                changes.duration_minutes = Number(draft.duration);
            // A generated Zoom link changes only by replacing the meeting, which this form does not do.
            if (!meeting.zoom_created && draft.joinUrl !== original.joinUrl)
                changes.zoom_join_url = draft.joinUrl.trim();
            const hasChanges = Object.keys(changes).length > 0;
            if (hasChanges) await updatePersonalMeeting(meeting.id, changes);
            if (invitedChanged) await replacePersonalMeetingParticipants(meeting.id, invitedNow);
            return hasChanges || invitedChanged;
        },
        onSuccess: (changed: boolean) => {
            if (meeting)
                void queryClient.invalidateQueries({ queryKey: ['personal-meeting', meeting.id] });
            void queryClient.invalidateQueries({ queryKey: ['member-planned-meetings'] });
            void queryClient.invalidateQueries({ queryKey: ['personal-meetings'] });
            if (changed) toast.success(__('Private meeting updated.', 'iarf-network'));
            onClose();
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The private meeting could not be updated.', 'iarf-network'),
                ),
            ),
    });

    // The save in progress is the one this form made: an update when editing, a new meeting otherwise.
    const isSaving = meeting ? updateMutation.isPending : mutation.isPending;

    const requestClose = async () => {
        if (isSaving) return;
        if (
            isDirty &&
            !(await confirmDialog({
                title: __('Discard private meeting draft?', 'iarf-network'),
                message: __('Your meeting details have not been saved.', 'iarf-network'),
                confirmLabel: __('Discard draft', 'iarf-network'),
                tone: 'danger',
            }))
        )
            return;
        onClose();
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!draft.title.trim()) {
            toast.error(__('Enter a meeting title.', 'iarf-network'));
            return;
        }
        // An edit that leaves the time alone may save a meeting whose time has already passed.
        const startAt = inputToUTC(draft.start, timezone);
        if (
            (!meeting || scheduleChanged) &&
            (!startAt || new Date(startAt).getTime() <= Date.now())
        ) {
            toast.error(__('Choose a future date and time.', 'iarf-network'));
            return;
        }
        if (meeting) {
            updateMutation.mutate();
            return;
        }
        const requestKey = idempotencyKey || crypto.randomUUID();
        setIdempotencyKey(requestKey);
        mutation.mutate(requestKey);
    };

    const selectParticipants = (users: SelectableMember[]) => {
        setIdempotencyKey('');
        const unique = new Map(
            users
                .filter((person) => Number(person.id) !== currentUserId)
                .map((person) => [String(person.id), person]),
        );
        setParticipants(Array.from(unique.values()));
    };

    return (
        <>
            <ModalShell
                labelledBy={titleId}
                describedBy={descriptionId}
                onClose={() => void requestClose()}
                closeDisabled={isSaving}
            >
                <HeaderRow
                    size="sm"
                    className="border-b border-meeting-line bg-meeting-inset px-5 py-4 sm:px-6"
                    actions={
                        <Button
                            variant="ghost"
                            size="sm"
                            icon="xmark"
                            iconOnly
                            aria-label={__('Close private meeting dialog', 'iarf-network')}
                            onClick={() => void requestClose()}
                            disabled={isSaving}
                        />
                    }
                >
                    <div>
                        <Heading
                            as="h2"
                            size="section"
                            weight="bold"
                            id={titleId}
                            className="text-meeting-heading"
                        >
                            {meeting
                                ? __('Edit private meeting', 'iarf-network')
                                : __('Add private meeting', 'iarf-network')}
                        </Heading>
                        <p id={descriptionId} className="mt-1 text-sm text-meeting-secondary">
                            {__(
                                'Invite selected people without adding this meeting to a group.',
                                'iarf-network',
                            )}
                        </p>
                    </div>
                </HeaderRow>
                <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col">
                    {generatedLocked && (
                        <p className="px-4 sm:px-7 pt-4 text-sm text-meeting-muted">
                            {__(
                                'This meeting has a generated video call, so its title, agenda, schedule and length cannot change here. Cancel it and add it again to change them.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                    <div className="min-h-0 flex-1 space-y-5 overflow-y-auto p-5 sm:p-6">
                        <div>
                            <label
                                htmlFor="private-meeting-title"
                                className="mb-1 block text-sm font-bold text-meeting-body"
                            >
                                {__('Title', 'iarf-network')} <span aria-hidden="true">*</span>
                            </label>
                            <input
                                ref={titleRef}
                                id="private-meeting-title"
                                disabled={generatedLocked}
                                value={draft.title}
                                onChange={(event) => updateDraft('title', event.target.value)}
                                maxLength={200}
                                required
                                autoComplete="off"
                                className="min-h-10 w-full rounded-lg border border-meeting-outline px-3 py-2 text-sm text-meeting-heading focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                            />
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label
                                    htmlFor="private-meeting-start"
                                    className="mb-1 block text-sm font-bold text-meeting-body"
                                >
                                    {__('Date and time', 'iarf-network')}{' '}
                                    <span aria-hidden="true">*</span>
                                </label>
                                <input
                                    id="private-meeting-start"
                                    type="datetime-local"
                                    disabled={generatedLocked}
                                    value={draft.start}
                                    onChange={(event) => updateDraft('start', event.target.value)}
                                    required
                                    className="min-h-10 w-full rounded-lg border border-meeting-outline bg-meeting-surface px-3 py-2 text-sm"
                                />
                            </div>
                            <div>
                                <label
                                    htmlFor="private-meeting-duration"
                                    className="mb-1 block text-sm font-bold text-meeting-body"
                                >
                                    {__('Duration (minutes)', 'iarf-network')}{' '}
                                    <span aria-hidden="true">*</span>
                                </label>
                                <input
                                    id="private-meeting-duration"
                                    type="number"
                                    min="1"
                                    max="1440"
                                    disabled={generatedLocked}
                                    value={draft.duration}
                                    onChange={(event) =>
                                        updateDraft('duration', event.target.value)
                                    }
                                    required
                                    className="min-h-10 w-full rounded-lg border border-meeting-outline bg-meeting-surface px-3 py-2 text-sm"
                                />
                            </div>
                        </div>
                        <TimezoneCombobox
                            id="private-meeting-timezone"
                            disabled={generatedLocked}
                            value={timezone}
                            onChange={(value) => updateDraft('timezone', value)}
                            label={__('Timezone', 'iarf-network')}
                            description={__(
                                'The date and time above are interpreted in this timezone.',
                                'iarf-network',
                            )}
                            required
                        />
                        <div className="rounded-xl border border-meeting-line bg-meeting-inset p-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h3 className="text-sm font-bold text-meeting-strong">
                                        {__('Participants', 'iarf-network')}
                                    </h3>
                                    <p className="mt-1 text-xs text-meeting-secondary">
                                        {__(
                                            'Optional. You are automatically the meeting owner.',
                                            'iarf-network',
                                        )}
                                    </p>
                                </div>
                                <Button
                                    size="sm"
                                    variant="default"
                                    icon="users"
                                    label={__('Select people', 'iarf-network')}
                                    onClick={() => setShowPicker(true)}
                                />
                            </div>
                            {participants.length > 0 && (
                                <ul
                                    className="mt-4 flex flex-wrap gap-2"
                                    aria-label={__('Selected participants', 'iarf-network')}
                                >
                                    {participants.map((person) => (
                                        <li
                                            key={person.id}
                                            className="flex max-w-full items-center gap-2 rounded-full border border-meeting-outline bg-meeting-surface py-1 pl-1 pr-2 text-sm text-meeting-body"
                                        >
                                            {person.avatar_urls?.thumb ||
                                            person.avatar_urls?.full ? (
                                                <img
                                                    loading="lazy"
                                                    decoding="async"
                                                    src={
                                                        person.avatar_urls.thumb ||
                                                        person.avatar_urls.full
                                                    }
                                                    alt=""
                                                    className="h-6 w-6 rounded-full object-cover"
                                                />
                                            ) : (
                                                <span className="flex h-6 w-6 items-center justify-center rounded-full bg-meeting-raised">
                                                    <Icon name="user" />
                                                </span>
                                            )}
                                            <span className="max-w-36 truncate">{person.name}</span>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setIdempotencyKey('');
                                                    setParticipants((current) =>
                                                        current.filter(
                                                            (candidate) =>
                                                                candidate.id !== person.id,
                                                        ),
                                                    );
                                                }}
                                                className="rounded-full p-1 text-meeting-muted hover:bg-meeting-raised hover:text-meeting-strong"
                                                aria-label={sprintf(
                                                    /* translators: %s: the name of the participant being removed. */
                                                    __('Remove %s', 'iarf-network'),
                                                    person.name,
                                                )}
                                            >
                                                <Icon name="xmark" />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                        <div>
                            <label
                                htmlFor="private-meeting-description"
                                className="mb-1 block text-sm font-bold text-meeting-body"
                            >
                                {__('Description', 'iarf-network')}{' '}
                                <span className="font-normal text-meeting-muted">
                                    {__('(optional)', 'iarf-network')}
                                </span>
                            </label>
                            <textarea
                                id="private-meeting-description"
                                value={draft.description}
                                onChange={(event) => updateDraft('description', event.target.value)}
                                maxLength={5000}
                                rows={3}
                                className="w-full rounded-lg border border-meeting-outline px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label
                                htmlFor="private-meeting-agenda"
                                className="mb-1 block text-sm font-bold text-meeting-body"
                            >
                                {__('Agenda', 'iarf-network')}{' '}
                                <span className="font-normal text-meeting-muted">
                                    {__('(optional)', 'iarf-network')}
                                </span>
                            </label>
                            <textarea
                                id="private-meeting-agenda"
                                disabled={generatedLocked}
                                value={draft.agenda}
                                onChange={(event) => updateDraft('agenda', event.target.value)}
                                maxLength={1922}
                                rows={3}
                                className="w-full rounded-lg border border-meeting-outline px-3 py-2 text-sm"
                            />
                        </div>
                        {!generatedLocked && (
                            <div className="rounded-xl border border-meeting-line p-4">
                                {!meeting && (
                                    <label className="flex items-start gap-3 text-sm font-bold text-meeting-strong">
                                        <input
                                            type="checkbox"
                                            checked={draft.generateZoom}
                                            onChange={(event) =>
                                                updateDraft('generateZoom', event.target.checked)
                                            }
                                            className="mt-0.5 rounded border-meeting-outline text-primary focus:ring-primary"
                                        />
                                        <span>
                                            {__('Generate Zoom', 'iarf-network')}
                                            <span className="mt-1 block text-xs font-normal leading-5 text-meeting-secondary">
                                                {__(
                                                    'We will create the meeting link for you.',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        </span>
                                    </label>
                                )}
                                {!draft.generateZoom && (
                                    <div className={meeting ? undefined : 'mt-4'}>
                                        <label
                                            htmlFor="private-meeting-join-url"
                                            className="mb-1 block text-sm font-bold text-meeting-body"
                                        >
                                            {__('Manual join URL', 'iarf-network')}{' '}
                                            <span className="font-normal text-meeting-muted">
                                                {__('(optional)', 'iarf-network')}
                                            </span>
                                        </label>
                                        <input
                                            id="private-meeting-join-url"
                                            type="url"
                                            pattern="https://.*"
                                            title={__(
                                                'Use a secure https:// meeting URL.',
                                                'iarf-network',
                                            )}
                                            value={draft.joinUrl}
                                            onChange={(event) =>
                                                updateDraft('joinUrl', event.target.value)
                                            }
                                            placeholder="https://…"
                                            className="min-h-10 w-full rounded-lg border border-meeting-outline px-3 py-2 text-sm"
                                        />
                                    </div>
                                )}
                            </div>
                        )}
                        {mutation.isError && (
                            <p
                                className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800"
                                role="alert"
                            >
                                {getApiErrorMessage(
                                    mutation.error,
                                    __(
                                        'The private meeting could not be created. You can retry without losing this draft.',
                                        'iarf-network',
                                    ),
                                )}
                            </p>
                        )}
                    </div>
                    <footer className="sticky bottom-0 flex flex-col-reverse gap-3 border-t border-meeting-line bg-meeting-surface px-5 py-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:flex-row sm:justify-end sm:px-6">
                        <Button
                            label={__('Cancel', 'iarf-network')}
                            onClick={() => void requestClose()}
                            disabled={isSaving}
                            className="iarf-meetings-responsive-action"
                        />
                        <Button
                            type="submit"
                            variant="primary"
                            icon={isSaving ? 'spinner' : 'plus'}
                            iconClassName={isSaving ? 'animate-spin' : undefined}
                            label={
                                isSaving
                                    ? meeting
                                        ? __('Saving…', 'iarf-network')
                                        : __('Creating…', 'iarf-network')
                                    : meeting
                                      ? __('Save changes', 'iarf-network')
                                      : __('Add private meeting', 'iarf-network')
                            }
                            disabled={isSaving}
                            className="iarf-meetings-responsive-action"
                        />
                    </footer>
                </form>
            </ModalShell>
            {showPicker && (
                <UserSearchModal
                    title={__('Select meeting participants', 'iarf-network')}
                    initialSelectedUsers={participants}
                    onUsersSelected={selectParticipants}
                    onClose={() => setShowPicker(false)}
                />
            )}
        </>
    );
}

export function PrivateMeetingDetailModal({
    meetingId,
    onClose,
}: {
    meetingId: number;
    onClose: () => void;
}) {
    const titleId = useId();
    const descriptionId = useId();
    const [editing, setEditing] = useState(false);
    const detail = useQuery({
        queryKey: ['personal-meeting', meetingId],
        queryFn: () => getPersonalMeeting(meetingId),
        enabled: meetingId > 0,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const meeting = detail.data;
    if (editing && detail.data)
        return (
            <CreatePrivateMeetingModal meeting={detail.data} onClose={() => setEditing(false)} />
        );

    return (
        <ModalShell labelledBy={titleId} describedBy={descriptionId} onClose={onClose}>
            <HeaderRow
                size="sm"
                className="border-b border-meeting-line bg-meeting-inset px-5 py-4 sm:px-6"
                actions={
                    <Button
                        variant="ghost"
                        size="sm"
                        icon="xmark"
                        iconOnly
                        aria-label={__('Close private meeting details', 'iarf-network')}
                        onClick={onClose}
                    />
                }
            >
                <div>
                    <Heading
                        as="h2"
                        size="section"
                        weight="bold"
                        id={titleId}
                        className="text-meeting-heading"
                    >
                        {meeting?.title || __('Private meeting', 'iarf-network')}
                    </Heading>
                    <p id={descriptionId} className="mt-1 text-sm text-meeting-secondary">
                        {__(
                            'Private meeting details available to authorized participants.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </HeaderRow>
            <div className="min-h-0 flex-1 overflow-y-auto p-5 sm:p-6">
                {detail.isLoading ? (
                    <div
                        className="space-y-3"
                        role="status"
                        aria-label={__('Loading private meeting details', 'iarf-network')}
                    >
                        <div className="h-5 w-1/2 animate-pulse rounded bg-gray-200" />
                        <div className="h-20 animate-pulse rounded bg-meeting-raised" />
                    </div>
                ) : detail.isError ? (
                    <ProductState
                        kind="error"
                        title={__('Meeting details could not be loaded', 'iarf-network')}
                        message={__(
                            'Please try again. No meeting information has been changed.',
                            'iarf-network',
                        )}
                        actions={
                            <Button
                                variant="primary"
                                label={__('Try again', 'iarf-network')}
                                onClick={() => void detail.refetch()}
                            />
                        }
                    />
                ) : meeting ? (
                    <PrivateMeetingDetail
                        meeting={meeting}
                        onEdit={() => setEditing(true)}
                        onCancelled={onClose}
                    />
                ) : null}
            </div>
            <footer className="sticky bottom-0 flex flex-col-reverse gap-3 border-t border-meeting-line bg-meeting-surface px-5 py-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:flex-row sm:justify-end sm:px-6">
                <Button
                    label={__('Close', 'iarf-network')}
                    onClick={onClose}
                    className="iarf-meetings-responsive-action"
                />
                {meeting?.zoom_join_url && (
                    <a
                        href={meeting.zoom_join_url}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex min-h-10 w-full items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90 sm:w-auto"
                    >
                        <Icon name="video" className="mr-2" />
                        {__('Join meeting', 'iarf-network')}
                    </a>
                )}
            </footer>
        </ModalShell>
    );
}

function PrivateMeetingDetail({
    meeting,
    onEdit,
    onCancelled,
}: {
    meeting: PersonalMeeting;
    onEdit: () => void;
    onCancelled: () => void;
}) {
    const zone = useMemberDisplayZone();
    const queryClient = useQueryClient();
    const cancelMeeting = useMutation({
        mutationFn: () => deletePersonalMeeting(meeting.id),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['member-planned-meetings'] });
            void queryClient.invalidateQueries({ queryKey: ['personal-meetings'] });
            toast.success(__('Private meeting cancelled.', 'iarf-network'));
            onCancelled();
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(
                    error,
                    __('The private meeting could not be cancelled.', 'iarf-network'),
                ),
            ),
    });
    const askToCancel = async () => {
        const confirmed = await confirmDialog({
            title: __('Cancel this meeting?', 'iarf-network'),
            message: __(
                'The meeting, its invitations and any video call the Network made for it are deleted, and this cannot be undone. The people invited are told in their notifications.',
                'iarf-network',
            ),
            confirmLabel: __('Cancel meeting', 'iarf-network'),
            tone: 'danger',
        });
        if (confirmed) cancelMeeting.mutate();
    };
    return (
        <div className="space-y-5 text-sm text-meeting-body">
            <div className="flex items-center gap-2 text-meeting-secondary">
                <Icon name="lock" />
                <span>
                    {meeting.can_manage
                        ? __('Private meeting · You own this', 'iarf-network')
                        : __('Private meeting · Shared with you', 'iarf-network')}
                </span>
            </div>
            <dl className="grid gap-4 rounded-xl border border-meeting-line bg-meeting-inset p-4 sm:grid-cols-2">
                <div>
                    <dt className="text-xs font-bold uppercase tracking-wide text-meeting-muted">
                        {__('When', 'iarf-network')}
                    </dt>
                    <dd className="mt-1 font-medium text-meeting-heading">
                        {formatMeetingTime(meeting.start_at, zone)}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs font-bold uppercase tracking-wide text-meeting-muted">
                        {__('Duration', 'iarf-network')}
                    </dt>
                    <dd className="mt-1 font-medium text-meeting-heading">
                        {sprintf(
                            /* translators: %d: the length of the meeting in minutes. */
                            _n('%d minute', '%d minutes', meeting.duration_minutes, 'iarf-network'),
                            meeting.duration_minutes,
                        )}
                    </dd>
                </div>
                <div className="sm:col-span-2">
                    <dt className="text-xs font-bold uppercase tracking-wide text-meeting-muted">
                        {__('Meeting timezone', 'iarf-network')}
                    </dt>
                    <dd className="mt-1 font-medium text-meeting-heading">{meeting.timezone}</dd>
                </div>
            </dl>
            <AttendanceReplies
                kind="private_meeting"
                id={meeting.id}
                shownTime={formatMeetingTime(meeting.start_at, zone)}
                timeText={(startAt) => formatMeetingTime(startAt, zone)}
                className="rounded-xl border border-meeting-line p-4"
            />
            {meeting.can_manage && (
                <section className="space-y-3">
                    {meeting.participants && (
                        <>
                            <h4 className="text-xs font-bold uppercase tracking-wide text-meeting-muted">
                                {__('Invited', 'iarf-network')}
                            </h4>
                            {meeting.participants.length ? (
                                <ul className="divide-y divide-meeting-line-soft rounded-xl border border-meeting-line">
                                    {meeting.participants.map((person) => (
                                        <li
                                            key={person.user_id}
                                            className="px-4 py-2 font-bold text-meeting-heading"
                                        >
                                            {person.name}
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="text-meeting-muted">
                                    {__('No one has been invited yet.', 'iarf-network')}
                                </p>
                            )}
                        </>
                    )}
                    <div className="flex flex-wrap gap-2">
                        <Button
                            variant="default"
                            label={__('Edit', 'iarf-network')}
                            onClick={onEdit}
                        />
                        <Button
                            variant="ghost"
                            label={__('Cancel meeting', 'iarf-network')}
                            disabled={cancelMeeting.isPending}
                            onClick={() => void askToCancel()}
                        />
                    </div>
                </section>
            )}
            {meeting.description && (
                <section>
                    <h3 className="font-bold text-meeting-heading">
                        {__('Description', 'iarf-network')}
                    </h3>
                    <p className="mt-2 whitespace-pre-wrap leading-6 text-meeting-body">
                        {meeting.description}
                    </p>
                </section>
            )}
            {meeting.agenda && (
                <section>
                    <h3 className="font-bold text-meeting-heading">
                        {__('Agenda', 'iarf-network')}
                    </h3>
                    <p className="mt-2 whitespace-pre-wrap leading-6 text-meeting-body">
                        {meeting.agenda}
                    </p>
                </section>
            )}
        </div>
    );
}

export function MemberMeetings() {
    const { isOwnProfile } = useOutletContext<MemberOutletContext>();
    const [showCreate, setShowCreate] = useState(false);
    const [detailMeetingId, setDetailMeetingId] = useState<number | null>(null);
    const canCreatePersonal = Boolean(
        settings.capabilities?.actions?.create_personal_meetings?.allowed,
    );
    const planned = useInfiniteQuery({
        queryKey: ['member-planned-meetings', 'planned', 100],
        queryFn: async ({ pageParam }) => {
            const page: Partial<MemberPlannedMeetingsResponse> | null =
                await getMemberPlannedMeetings({ view: 'planned', page: pageParam, per_page: 100 });
            // A reply without items (a proxy page, an empty body) must land on the inline
            // error below, not throw during render and take the whole profile down.
            if (!page || !Array.isArray(page.items))
                throw new Error('Planned meetings reply has no items.');
            return { items: page.items, meta: page.meta ?? {} };
        },
        initialPageParam: 1,
        getNextPageParam: (lastPage) =>
            lastPage.meta.has_more ? Number(lastPage.meta.page || 1) + 1 : undefined,
        enabled: isOwnProfile,
        staleTime: NETWORK_QUERY_STALE_TIME.feed,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const meetings = useMemo(
        () =>
            (planned.data?.pages.flatMap((page) => page.items) || [])
                .map((meeting, index) => ({ meeting, index }))
                .sort((left, right) => {
                    const leftPolling = left.meeting.status === 'polling' || !left.meeting.start_at;
                    const rightPolling =
                        right.meeting.status === 'polling' || !right.meeting.start_at;
                    if (leftPolling !== rightPolling) return leftPolling ? -1 : 1;
                    return left.index - right.index;
                })
                .map(({ meeting }) => meeting),
        [planned.data],
    );

    if (!isOwnProfile)
        return (
            <ProductState
                kind="permission"
                title={__('Your meetings are private', 'iarf-network')}
                message={__('Meetings are available from your own profile.', 'iarf-network')}
            />
        );

    return (
        <section
            className="network-meeting mx-auto max-w-5xl px-4 pb-12"
            aria-labelledby="member-meetings-title"
        >
            <HeaderRow
                size="lg"
                className="mb-6 flex-col gap-4 border-b border-meeting-line pb-5 sm:flex-row"
                titleClassName="w-full"
                actions={
                    canCreatePersonal ? (
                        <Button
                            variant="primary"
                            icon="plus"
                            label={__('Add private meeting', 'iarf-network')}
                            onClick={() => setShowCreate(true)}
                            className="iarf-meetings-responsive-action"
                        />
                    ) : undefined
                }
                actionsClassName="w-full sm:w-auto"
            >
                <div>
                    <Heading
                        as="h1"
                        size="page"
                        weight="bold"
                        id="member-meetings-title"
                        className="text-meeting-heading"
                    >
                        {__('Meetings', 'iarf-network')}
                    </Heading>
                    <p className="mt-2 max-w-3xl text-sm text-meeting-secondary">
                        {__(
                            'Planned across your groups, invitations, and private meetings.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </HeaderRow>
            {planned.isLoading ? (
                <div
                    className="space-y-3"
                    role="status"
                    aria-label={__('Loading planned meetings', 'iarf-network')}
                >
                    <div className="h-28 animate-pulse rounded-xl border border-meeting-line bg-meeting-raised" />
                    <div className="h-28 animate-pulse rounded-xl border border-meeting-line bg-meeting-raised" />
                </div>
            ) : planned.isError ? (
                <ProductState
                    kind="error"
                    title={__('Meetings could not be loaded', 'iarf-network')}
                    message={__(
                        'Please try again. No meeting information has been changed.',
                        'iarf-network',
                    )}
                    actions={
                        <Button
                            variant="primary"
                            label={__('Try again', 'iarf-network')}
                            onClick={() => void planned.refetch()}
                        />
                    }
                />
            ) : meetings.length === 0 ? (
                <ProductState
                    kind="empty"
                    title={__('No planned meetings', 'iarf-network')}
                    message={
                        canCreatePersonal
                            ? __(
                                  'Group invitations and private meetings will appear here. You can also add a private meeting now.',
                                  'iarf-network',
                              )
                            : __(
                                  'Group invitations and private meetings will appear here.',
                                  'iarf-network',
                              )
                    }
                    actions={
                        canCreatePersonal ? (
                            <Button
                                variant="primary"
                                icon="plus"
                                label={__('Add private meeting', 'iarf-network')}
                                onClick={() => setShowCreate(true)}
                            />
                        ) : undefined
                    }
                />
            ) : (
                <div className="space-y-3">
                    {meetings.map((meeting) => (
                        <MeetingRow
                            key={meeting.key}
                            meeting={meeting}
                            onOpenPrivate={() => setDetailMeetingId(meeting.meeting_id)}
                        />
                    ))}
                    {planned.hasNextPage && (
                        <div className="flex justify-center pt-2">
                            <Button
                                label={
                                    planned.isFetchingNextPage
                                        ? __('Loading…', 'iarf-network')
                                        : __('Load more meetings', 'iarf-network')
                                }
                                onClick={() => void planned.fetchNextPage()}
                                disabled={planned.isFetchingNextPage}
                                icon={planned.isFetchingNextPage ? 'spinner' : 'chevron-down'}
                                iconClassName={
                                    planned.isFetchingNextPage ? 'animate-spin' : undefined
                                }
                            />
                        </div>
                    )}
                </div>
            )}
            {showCreate && <CreatePrivateMeetingModal onClose={() => setShowCreate(false)} />}
            {detailMeetingId !== null && (
                <PrivateMeetingDetailModal
                    meetingId={detailMeetingId}
                    onClose={() => setDetailMeetingId(null)}
                />
            )}
        </section>
    );
}

function MeetingRow({
    meeting,
    onOpenPrivate,
}: {
    meeting: MemberPlannedMeeting;
    onOpenPrivate: () => void;
}) {
    const zone = useMemberDisplayZone();
    const polling = meeting.status === 'polling' || !meeting.start_at;
    const groupMeetingUrl = `${ROOT}/groups/${meeting.group?.slug}/meetings/${meeting.meeting_id}${polling ? '/scheduling' : ''}`;
    const action =
        meeting.kind === 'personal' ? (
            <Button
                variant="default"
                size="sm"
                label={__('View details', 'iarf-network')}
                icon="lock"
                onClick={onOpenPrivate}
                className="iarf-meetings-responsive-action"
            />
        ) : (
            <Link
                to={groupMeetingUrl}
                className="inline-flex min-h-10 w-full items-center justify-center rounded-lg bg-primary px-4 py-2 text-sm font-bold text-white hover:opacity-90 sm:w-auto"
            >
                <Icon name={polling ? 'calendar-days' : 'arrow-right'} className="mr-2" />
                {polling ? __('Choose time', 'iarf-network') : __('Open meeting', 'iarf-network')}
            </Link>
        );
    return (
        <article className="flex min-w-0 flex-col gap-4 rounded-xl border border-meeting-line bg-meeting-surface p-4 shadow-sm sm:flex-row sm:items-center sm:p-5">
            <div className="flex min-w-0 flex-1 items-start gap-3">
                <span className="flex h-10 w-10 flex-none items-center justify-center rounded-lg bg-meeting-raised text-meeting-secondary">
                    <Icon name={meeting.kind === 'personal' ? 'lock' : 'calendar-check'} />
                </span>
                <div className="min-w-0">
                    <Heading
                        as="h2"
                        size="card"
                        weight="bold"
                        className="break-words text-meeting-heading"
                    >
                        {meeting.title}
                    </Heading>
                    <p className="mt-1 text-sm text-meeting-secondary">{accessLabel(meeting)}</p>
                    <div className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-meeting-muted">
                        <span>
                            <Icon name="clock" className="mr-1" />
                            {polling
                                ? __('Choosing a time', 'iarf-network')
                                : formatMeetingTime(meeting.start_at, zone)}
                        </span>
                        <span>
                            {sprintf(
                                /* translators: %d: the length of the meeting in minutes. */
                                __('%d min', 'iarf-network'),
                                meeting.duration_minutes,
                            )}
                        </span>
                    </div>
                </div>
            </div>
            <div className="w-full flex-none sm:w-auto">{action}</div>
        </article>
    );
}

export default MemberMeetings;
