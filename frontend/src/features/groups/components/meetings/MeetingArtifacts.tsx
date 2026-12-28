import { useLayoutEffect, useRef, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { deleteMeetingArtifact, updateMeetingArtifact } from '@/api';
import type { GroupMeeting, MeetingArtifact, MeetingArtifactUpdateInput } from '@/api';
import type { Group } from '@/types';
import Icon from '@/shared/components/Icon';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, _x } from '@/shared/i18n/wordpress';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { warnCalendarNotUpdated } from './calendarWarning';
import { artifactKinds, getArtifactIcon, kindLabels } from './meetingModels';

type ArtifactRowProps = {
    group: Group;
    meeting: GroupMeeting;
    artifact: MeetingArtifact;
    manageMode: boolean;
};
type EditableDocument = {
    title: string;
    kind: MeetingArtifact['kind'];
    shared_with_calendar: boolean;
};
const sameDocument = (a: EditableDocument, b: EditableDocument) =>
    a.title.trim() === b.title.trim() &&
    a.kind === b.kind &&
    a.shared_with_calendar === b.shared_with_calendar;
export function ArtifactRow(props: ArtifactRowProps) {
    return (
        <ArtifactDraftRow
            key={`${props.group.id}:${props.meeting.id}:${props.artifact.id}`}
            {...props}
        />
    );
}
function ArtifactDraftRow({ group, meeting, artifact, manageMode }: ArtifactRowProps) {
    const queryClient = useQueryClient();
    const targetUrl = artifact.provider === 'local' ? artifact.download_url : artifact.url;
    const previewTargetUrl = artifact.preview_url || targetUrl;
    const incoming: EditableDocument = {
        title: artifact.title || '',
        kind: artifact.kind || 'other',
        shared_with_calendar: !!artifact.shared_with_calendar,
    };
    const [state, setState] = useState({ source: incoming, draft: incoming });
    const clean = sameDocument(state.draft, state.source);
    if (!sameDocument(incoming, state.source) && (clean || sameDocument(incoming, state.draft))) {
        setState({ source: incoming, draft: incoming });
    }
    const draft = state.draft;
    const setDraft = (next: EditableDocument) =>
        setState((current) => ({ ...current, draft: next }));
    const hasChanges = !sameDocument(draft, incoming);
    const conflict =
        !clean && !sameDocument(incoming, state.source) && !sameDocument(incoming, draft);
    const liveRef = useRef(false);
    const pendingRef = useRef(false);
    useLayoutEffect(() => {
        liveRef.current = true;
        return () => {
            liveRef.current = false;
        };
    }, []);
    type Target = { groupId: number; meetingId: number; artifactId: number };
    const target: Target = { groupId: group.id, meetingId: meeting.id, artifactId: artifact.id };
    const refresh = ({ groupId, meetingId }: Target) => {
        void queryClient.invalidateQueries({ queryKey: ['group-meeting', groupId, meetingId] });
        void queryClient.invalidateQueries({ queryKey: ['group-meetings', groupId] });
    };
    const warnAboutCalendar = (warning: string | null | undefined, changed: Target) => {
        if (!warning) return;
        warnCalendarNotUpdated(warning, {
            title: __('The calendar entry was not updated', 'iarf-network'),
            groupId: changed.groupId,
            meetingId: changed.meetingId,
            onSynced: () => refresh(changed),
        });
    };
    const updateMutation = useMutation({
        mutationFn: ({ target, patch }: { target: Target; patch: MeetingArtifactUpdateInput }) =>
            updateMeetingArtifact(target.groupId, target.meetingId, target.artifactId, patch),
        onSuccess: (updated, { target }) => {
            refresh(target);
            warnAboutCalendar(updated.calendar_warning, target);
            if (liveRef.current) toast.success(__('Document updated', 'iarf-network'));
        },
        onError: (error: unknown) => {
            if (liveRef.current)
                toast.error(
                    getApiErrorMessage(error, __('Could not update document', 'iarf-network')),
                );
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });
    const deleteMutation = useMutation({
        mutationFn: (target: Target) =>
            deleteMeetingArtifact(target.groupId, target.meetingId, target.artifactId),
        onSuccess: (answer, target) => {
            refresh(target);
            warnAboutCalendar(answer.calendar_warning, target);
        },
        onError: (error: unknown) => {
            if (liveRef.current)
                toast.error(
                    getApiErrorMessage(error, __('Could not delete artifact', 'iarf-network')),
                );
        },
        onSettled: () => {
            pendingRef.current = false;
        },
    });
    const isPending = updateMutation.isPending || deleteMutation.isPending;

    return (
        <div className="p-4 sm:p-5 space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-center gap-3">
                {artifact.preview_thumbnail_url ? (
                    <a
                        href={previewTargetUrl || '#'}
                        target="_blank"
                        rel="noreferrer"
                        className="w-14 h-14 rounded-xl overflow-hidden bg-meeting-raised border border-meeting-line shrink-0 block"
                    >
                        <img
                            loading="lazy"
                            decoding="async"
                            src={artifact.preview_thumbnail_url}
                            alt=""
                            className="w-full h-full object-cover"
                        />
                    </a>
                ) : (
                    <div className="w-10 h-10 rounded-lg bg-meeting-raised text-meeting-muted flex items-center justify-center shrink-0">
                        <Icon name={getArtifactIcon(artifact.kind)} />
                    </div>
                )}
                <div className="flex-1 min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-bold text-meeting-heading truncate">
                            {artifact.title}
                        </span>
                        <span className="text-xs font-bold text-meeting-muted bg-meeting-raised px-2 py-0.5 rounded-full">
                            {kindLabels()[artifact.kind] || artifact.kind}
                        </span>
                        {artifact.shared_with_calendar && (
                            <span className="text-xs font-bold text-blue-700 bg-meeting-info-surface px-2 py-0.5 rounded-full">
                                {__('Shared to calendar', 'iarf-network')}
                            </span>
                        )}
                    </div>
                    <div className="text-xs text-meeting-muted">
                        {artifact.provider === 'gdrive'
                            ? __('Google Drive', 'iarf-network')
                            : artifact.provider === 'local'
                              ? __('Private upload', 'iarf-network')
                              : __('External link', 'iarf-network')}
                        {artifact.preview_thumbnail_url ? (
                            <>
                                {' • '}
                                {artifact.preview_status === 'ready'
                                    ? __('optimized preview', 'iarf-network')
                                    : __('source preview', 'iarf-network')}
                            </>
                        ) : null}
                    </div>
                </div>
                {targetUrl && (
                    <a
                        href={targetUrl}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-2 px-3 py-2 rounded-lg border border-meeting-outline bg-meeting-surface text-sm font-bold text-meeting-body hover:bg-meeting-inset shrink-0"
                    >
                        {artifact.provider === 'local'
                            ? __('Download', 'iarf-network')
                            : _x('Open', 'action to open a file', 'iarf-network')}{' '}
                        <Icon name="arrow-up-right-from-square" className="text-xs" />
                    </a>
                )}
            </div>
            {manageMode && (
                <fieldset
                    disabled={isPending}
                    className="min-w-0 rounded-xl border border-meeting-line bg-meeting-inset p-4 space-y-3"
                >
                    {conflict && (
                        <div
                            role="status"
                            className="text-sm text-amber-900 bg-meeting-warning-surface p-3 rounded-lg"
                        >
                            {__(
                                'This document changed while you were editing. Your draft is preserved; review the latest version before saving.',
                                'iarf-network',
                            )}
                            <button
                                type="button"
                                className="block mt-2 font-bold underline"
                                onClick={() => setState({ source: incoming, draft: incoming })}
                            >
                                {__('Discard draft and reload', 'iarf-network')}
                            </button>
                        </div>
                    )}
                    <div className="grid grid-cols-1 md:grid-cols-[minmax(0,1fr)_220px] gap-3">
                        <div>
                            <label
                                htmlFor="meeting-artifacts-title"
                                className="block text-xs font-bold text-meeting-secondary mb-1"
                            >
                                {__('Title', 'iarf-network')}
                            </label>
                            <input
                                id="meeting-artifacts-title"
                                aria-label={__('Document title', 'iarf-network')}
                                value={draft.title}
                                onChange={(event) =>
                                    setDraft({ ...draft, title: event.target.value })
                                }
                                className="w-full p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-sm"
                            />
                        </div>
                        <div>
                            <label
                                htmlFor="meeting-artifacts-document-type"
                                className="block text-xs font-bold text-meeting-secondary mb-1"
                            >
                                {__('Document type', 'iarf-network')}
                            </label>
                            <select
                                id="meeting-artifacts-document-type"
                                aria-label={__('Document type', 'iarf-network')}
                                value={draft.kind}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        kind: event.target.value as typeof draft.kind,
                                    })
                                }
                                className="w-full p-2 border border-meeting-outline rounded-lg bg-meeting-surface text-sm"
                            >
                                {artifactKinds.map((kind) => (
                                    <option key={kind} value={kind}>
                                        {kindLabels()[kind] || kind}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <label className="flex items-center gap-2 text-xs font-medium text-meeting-secondary">
                            <input
                                type="checkbox"
                                checked={draft.shared_with_calendar}
                                onChange={(event) =>
                                    setDraft({
                                        ...draft,
                                        shared_with_calendar: event.target.checked,
                                    })
                                }
                            />
                            {__('Share with calendar export', 'iarf-network')}
                        </label>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={async () => {
                                    if (pendingRef.current) return;
                                    if (
                                        await confirmDialog({
                                            title: __('Delete document?', 'iarf-network'),
                                            message:
                                                artifact.provider === 'local'
                                                    ? __(
                                                          'Remove this document from the meeting? Its uploaded file is erased at once and cannot be recovered.',
                                                          'iarf-network',
                                                      )
                                                    : __(
                                                          'Remove this document from the meeting? Its file stays where it is; only the link to it is removed.',
                                                          'iarf-network',
                                                      ),
                                            confirmLabel: __('Delete', 'iarf-network'),
                                            tone: 'danger',
                                        })
                                    ) {
                                        if (!liveRef.current || pendingRef.current) return;
                                        pendingRef.current = true;
                                        deleteMutation.mutate(target);
                                    }
                                }}
                                className="px-3 py-2 rounded-lg text-red-600 text-sm font-bold hover:bg-red-50"
                            >
                                {__('Delete', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    if (
                                        !liveRef.current ||
                                        pendingRef.current ||
                                        conflict ||
                                        !hasChanges ||
                                        !draft.title.trim()
                                    )
                                        return;
                                    pendingRef.current = true;
                                    updateMutation.mutate({
                                        target,
                                        patch: { ...draft, title: draft.title.trim() },
                                    });
                                }}
                                disabled={
                                    !draft.title.trim() || !hasChanges || conflict || isPending
                                }
                                className="px-3 py-2 rounded-lg bg-primary text-white text-sm font-bold hover:opacity-90 disabled:opacity-50"
                            >
                                {updateMutation.isPending
                                    ? __('Saving...', 'iarf-network')
                                    : __('Save document', 'iarf-network')}
                            </button>
                        </div>
                    </div>
                </fieldset>
            )}
        </div>
    );
}

export { ArtifactCreator } from './MeetingArtifactCreator';
