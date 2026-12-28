import { useCallback, useEffect, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { getCalCategories } from '@/api/events';
import { getGroupSettings } from '@/api/groups';
import type { MeetingStorageProvider, MeetingType } from '@/api/meetings';
import { focusDraftField } from './focusDraftField';
import type { Group } from '@/types';
import ScopedPortal from '@/shared/components/ScopedPortal';
import { toast } from '@/shared/feedback';
import { usePicturesPending } from '@/shared/editor/picturesPending';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { confirmLeaving } from '@/shared/unsaved/unsavedWork';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { MeetingParticipantsField } from '../MeetingParticipantsField';
import { emptyMeetingEditor, isValidDuration } from './meetingDraftValues';
import { nextMeetingValues, type NextMeetingSource } from './nextMeetingValues';
import { NextMeetingNotice } from './NextMeetingDays';
import { useMeetingDraft } from './useMeetingDraft';
import { MeetingDraftFields } from './MeetingDraftFields';
import { readMeetingsAgain } from './repeatValues';
import { MeetingDraftDocuments } from './MeetingDraftDocuments';
import { MeetingDraftOptions } from './MeetingDraftOptions';
import { MeetingPublicationSteps } from './MeetingPublicationSteps';
import { MeetingPublishReview } from './MeetingPublishReview';
import { meetingPostIsValid } from '../meetingPostContent';
import useModalDialog from '@/shared/components/ui/useModalDialog';

export interface MeetingDraftWorkspaceProps {
    group: Group;
    types: MeetingType[];
    draftId?: number;
    /** Where a new draft keeps its files; the modal works it out once the group and the connections are known. */
    newDraftStorage?: MeetingStorageProvider;
    /** An earlier meeting whose settings fill in a new draft. */
    source?: NextMeetingSource;
    onClose: () => void;
    onPublished?: (meetingId: number) => void;
}
export function MeetingDraftWorkspace({
    group,
    types,
    draftId,
    newDraftStorage,
    source,
    onClose,
    onPublished,
}: MeetingDraftWorkspaceProps) {
    const [empty] = useState(() =>
        emptyMeetingEditor(types.length === 1 ? types[0] : undefined, newDraftStorage),
    );
    const [initial] = useState(() =>
        source ? nextMeetingValues(source, types, newDraftStorage) : empty,
    );
    const draft = useMeetingDraft(group.id, draftId, initial, empty);
    const [closePrompt, setClosePrompt] = useState(false);
    const picturesPending = usePicturesPending();
    const leaveAnswerRef = useRef<((leave: boolean) => void) | null>(null);
    const queryClient = useQueryClient();
    const { data: settings } = useQuery({
        queryKey: ['group-settings', group.id],
        staleTime: 0,
        queryFn: () => getGroupSettings(group.id),
    });
    const { data: categories = [] } = useQuery({
        queryKey: ['cal-categories'],
        staleTime: 0,
        queryFn: getCalCategories,
    });
    const notifiedRef = useRef(false);
    useEffect(() => {
        if (draft.receipt?.state === 'completed' && !notifiedRef.current) {
            notifiedRef.current = true;
            void queryClient.invalidateQueries({ queryKey: ['group-meetings', group.id] });
            if (draft.receipt.repeats) readMeetingsAgain(queryClient, group.id);
            toast.success(__('Meeting published.', 'iarf-network'));
        }
    }, [draft.receipt, queryClient, group.id]);
    // The shared question also answers a Back, a link or a reload: this dialog's prompt is its answer.
    const confirmLeave = () =>
        new Promise<boolean>((resolve) => {
            leaveAnswerRef.current = resolve;
            setClosePrompt(true);
        });
    const answerLeave = (leave: boolean) => {
        const resolve = leaveAnswerRef.current;
        leaveAnswerRef.current = null;
        setClosePrompt(false);
        resolve?.(leave);
    };
    // A question still open when the dialog goes is answered no, so the shared question is never left waiting.
    const cancelPendingLeave = useCallback(() => {
        const resolve = leaveAnswerRef.current;
        leaveAnswerRef.current = null;
        resolve?.(false);
    }, []);
    useEffect(() => () => cancelPendingLeave(), [cancelPendingLeave]);
    useUnsavedWork(!draft.accessLost && (draft.dirty || draft.documentPending), { confirmLeave });
    const releaseHistory = useDialogHistory(draft.busy, () => onClose());
    const closeDialog = () => {
        releaseHistory();
        onClose();
    };
    const requestClose = () => {
        if (draft.busy) return;
        void confirmLeaving().then((leave) => {
            if (leave) closeDialog();
        });
    };
    const dialog = useModalDialog(requestClose, { closeOnBackdrop: false });
    const question = useModalDialog(() => answerLeave(false), {
        role: 'alertdialog',
        closeOnBackdrop: false,
    });
    const meetingId =
        draft.receipt?.state === 'completed'
            ? draft.receipt.meeting_id
            : draft.resource?.published_meeting_id;
    const publishing = draft.locked;
    // A problem found when the draft was checked goes back to the editor, to the field it is in.
    const goToField = (field: string) => {
        draft.back();
        requestAnimationFrame(() => focusDraftField(field));
    };
    return (
        <ScopedPortal className="network-meeting">
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10040] bg-black/50 backdrop-blur-sm flex items-center justify-center sm:p-4"
            >
                <div
                    {...dialog.frame}
                    aria-label={
                        draftId
                            ? __('Edit meeting draft', 'iarf-network')
                            : __('New meeting draft', 'iarf-network')
                    }
                    className="relative w-full max-w-4xl h-[100dvh] sm:h-[min(94dvh,960px)] sm:rounded-2xl shadow-2xl bg-meeting-inset flex flex-col overflow-hidden"
                >
                    <header className="px-4 sm:px-6 py-4 border-b border-meeting-line bg-meeting-surface flex justify-between gap-4">
                        <div className="min-w-0">
                            <p className="text-xs font-bold uppercase tracking-wide text-meeting-muted">
                                {group.name}
                                {' · '}
                                {__('Meeting draft', 'iarf-network')}
                            </p>
                            <h3 className="text-xl font-bold text-meeting-heading mt-1">
                                {draft.values.title || __('New meeting', 'iarf-network')}
                            </h3>
                            <p className="text-xs text-meeting-muted mt-1" role="status">
                                {draft.busy
                                    ? __('Working…', 'iarf-network')
                                    : draft.accessLost
                                      ? __('Access changed', 'iarf-network')
                                      : draft.resource
                                        ? draft.dirty
                                            ? __('Unsaved changes', 'iarf-network')
                                            : sprintf(
                                                  __('Saved · Revision %d', 'iarf-network'),
                                                  draft.resource.revision,
                                              )
                                        : draft.awaitingDraft
                                          ? ''
                                          : __('Not saved yet', 'iarf-network')}{' '}
                                {'· '}
                                {__(
                                    'Drafts are shared with group admins and moderators.',
                                    'iarf-network',
                                )}
                            </p>
                        </div>
                        <button
                            type="button"
                            aria-label={__('Close meeting draft', 'iarf-network')}
                            disabled={draft.busy}
                            onClick={requestClose}
                            className="w-10 h-10 shrink-0 rounded-lg text-xl text-meeting-muted hover:bg-meeting-raised"
                        >
                            ×
                        </button>
                    </header>
                    <div className="flex-1 overflow-y-auto min-h-0 p-4 sm:p-6 space-y-5">
                        {draft.documentPending && !draft.busy && (
                            <section
                                className="rounded-xl border border-meeting-outline bg-meeting-surface p-4 space-y-3 text-sm text-meeting-body"
                                role="status"
                            >
                                <p>
                                    {__(
                                        'The document request needs to be checked before you continue. Retrying checks the same request.',
                                        'iarf-network',
                                    )}
                                </p>
                                {draft.createdDocument && (
                                    <a
                                        href={draft.createdDocument.webViewLink}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="block font-bold underline"
                                    >
                                        {sprintf(
                                            __('Open %s in Google Docs', 'iarf-network'),
                                            draft.createdDocument.name,
                                        )}
                                    </a>
                                )}
                                <button
                                    type="button"
                                    onClick={() => void draft.createDocument('', 'other')}
                                    className="rounded-lg border border-meeting-outline px-3 py-2 font-bold"
                                >
                                    {__('Retry document request', 'iarf-network')}
                                </button>
                            </section>
                        )}
                        {draft.error && (
                            <div
                                role="alert"
                                className="rounded-xl border border-red-300 bg-meeting-surface p-4 text-sm text-meeting-body"
                            >
                                <p>{draft.error}</p>
                                {draft.retryAction && !draft.conflict && (
                                    <button
                                        type="button"
                                        disabled={draft.busy}
                                        onClick={() => void draft.tryAgain()}
                                        className="block font-bold underline mt-2"
                                    >
                                        {__('Try again', 'iarf-network')}
                                    </button>
                                )}
                                {draft.awaitingDraft && !draft.busy && (
                                    <button
                                        type="button"
                                        onClick={requestClose}
                                        className="block font-bold underline mt-2"
                                    >
                                        {__('Close', 'iarf-network')}
                                    </button>
                                )}
                                {draft.conflict && (
                                    <>
                                        <p className="mt-2">
                                            {__(
                                                'Your edits are still here. Copy any changes you want to keep before reloading the latest saved draft.',
                                                'iarf-network',
                                            )}
                                        </p>
                                        <button
                                            type="button"
                                            disabled={draft.busy}
                                            onClick={() => void draft.reload()}
                                            className="font-bold underline mt-2"
                                        >
                                            {__('Reload saved draft', 'iarf-network')}
                                        </button>
                                    </>
                                )}
                                {draft.resource && (
                                    <button
                                        type="button"
                                        disabled={draft.busy}
                                        onClick={() => void draft.checkPublication()}
                                        className="block underline mt-2"
                                    >
                                        {__('Check publication status', 'iarf-network')}
                                    </button>
                                )}
                            </div>
                        )}
                        {(['draft', 'abandoned'] as string[]).includes(
                            draft.receipt?.state ?? '',
                        ) &&
                            !draft.locked && (
                                <section
                                    className="rounded-xl border border-meeting-outline bg-meeting-surface p-4 space-y-2 text-sm text-meeting-body"
                                    role="status"
                                >
                                    <p>{__('Not published yet.', 'iarf-network')}</p>
                                    {draft.receipt?.warnings?.map((w) => (
                                        <p key={typeof w === 'string' ? w : w.message}>
                                            {typeof w === 'string' ? w : w.message}
                                        </p>
                                    ))}
                                </section>
                            )}
                        {draft.accessLost ? (
                            <p className="text-meeting-body">
                                {__(
                                    'You no longer have access to this draft. Close the editor and refresh the group.',
                                    'iarf-network',
                                )}
                            </p>
                        ) : meetingId ? (
                            <section className="rounded-xl border border-meeting-line bg-meeting-surface p-5 space-y-3">
                                <h4 className="text-xl font-bold text-meeting-heading">
                                    {__('Meeting published', 'iarf-network')}
                                </h4>
                                <p className="text-meeting-muted">
                                    {__(
                                        'The saved draft now points to its published meeting.',
                                        'iarf-network',
                                    )}
                                </p>
                                {!!draft.receipt?.repeats && (
                                    <p className="text-meeting-body">
                                        {sprintf(
                                            /* translators: %d: number of meetings. */
                                            _n(
                                                '%d further meeting is being created and will appear in the list shortly.',
                                                '%d further meetings are being created and will appear in the list shortly.',
                                                draft.receipt.repeats,
                                                'iarf-network',
                                            ),
                                            draft.receipt.repeats,
                                        )}{' '}
                                        {__(
                                            'Any that cannot be created stays among the draft meetings.',
                                            'iarf-network',
                                        )}
                                    </p>
                                )}
                                {draft.receipt?.warnings?.length ? (
                                    <ul className="list-disc pl-5 text-sm text-meeting-body">
                                        {draft.receipt.warnings.map((warning) => {
                                            const text =
                                                typeof warning === 'string'
                                                    ? warning
                                                    : warning.message;
                                            return <li key={text}>{text}</li>;
                                        })}
                                    </ul>
                                ) : null}
                                <button
                                    type="button"
                                    className="px-4 py-2 rounded-lg bg-primary text-white font-bold"
                                    onClick={() => {
                                        onClose();
                                        onPublished?.(meetingId);
                                    }}
                                >
                                    {__('Open meeting', 'iarf-network')}
                                </button>
                            </section>
                        ) : publishing ? (
                            <section
                                className="rounded-xl border border-meeting-line bg-meeting-surface p-5 space-y-3"
                                aria-live="polite"
                            >
                                <h4 className="text-xl font-bold text-meeting-heading">
                                    {draft.receipt?.state === 'needs_attention'
                                        ? __('Publication needs attention', 'iarf-network')
                                        : __('Publishing meeting…', 'iarf-network')}
                                </h4>
                                <p className="text-sm text-meeting-muted">
                                    {draft.receipt?.state === 'needs_attention'
                                        ? draft.receipt.can_resolve
                                            ? __(
                                                  'The publication has stopped part way. Read what was done, then choose how to go on.',
                                                  'iarf-network',
                                              )
                                            : draft.receipt.recommended_action === 'retry'
                                              ? __(
                                                    'The operation has paused safely. Retry resumes the same publication.',
                                                    'iarf-network',
                                                )
                                              : __(
                                                    'Publication is paused because a resource result needs reconciliation. Ask a site administrator to review the operation before continuing.',
                                                    'iarf-network',
                                                )
                                        : __(
                                              'You can close this window and return to the draft to check progress.',
                                              'iarf-network',
                                          )}
                                </p>
                                {[
                                    ...new Set(
                                        draft.receipt?.errors?.map((e) =>
                                            typeof e === 'string' ? e : e.message,
                                        ),
                                    ),
                                ].map((e) => (
                                    <p key={e} className="text-sm text-meeting-body">
                                        {e}
                                    </p>
                                ))}
                                {draft.receipt?.state === 'needs_attention' && (
                                    <MeetingPublicationSteps
                                        receipt={draft.receipt}
                                        busy={draft.busy}
                                        onResume={() => void draft.resolve('resume')}
                                        onAbandon={() => void draft.resolve('abandon')}
                                    />
                                )}
                                {draft.receipt?.state === 'needs_attention' &&
                                    !draft.receipt.can_resolve &&
                                    draft.receipt.recommended_action === 'retry' && (
                                        <button
                                            type="button"
                                            disabled={draft.busy}
                                            onClick={() => void draft.retry()}
                                            className="px-3 py-2 rounded-lg border border-meeting-outline text-meeting-body font-bold"
                                        >
                                            {__('Retry publication', 'iarf-network')}
                                        </button>
                                    )}
                            </section>
                        ) : draft.awaitingDraft ? (
                            draft.busy && (
                                <p className="text-sm text-meeting-muted" role="status">
                                    {__('Loading meeting editor…', 'iarf-network')}
                                </p>
                            )
                        ) : draft.preview ? (
                            <MeetingPublishReview
                                onGoToField={goToField}
                                preview={draft.preview}
                                receipt={draft.receipt}
                                busy={draft.busy}
                                onBack={draft.back}
                                onPublish={() => void draft.publish()}
                            />
                        ) : (
                            <fieldset
                                disabled={draft.busy || draft.documentPending}
                                className="space-y-5 min-w-0"
                            >
                                {source && <NextMeetingNotice meeting={source.meeting} />}
                                <MeetingDraftFields
                                    values={draft.values}
                                    types={types}
                                    after={source?.meeting}
                                    loadKey={draft.loadKey}
                                    onChange={draft.change}
                                />
                                <div data-draft-field="participant_user_ids notification_audience">
                                    <MeetingParticipantsField
                                        audience={draft.values.notification_audience}
                                        ids={draft.values.participant_user_ids}
                                        disabled={draft.busy}
                                        onChange={(notification_audience, participant_user_ids) =>
                                            draft.change({
                                                notification_audience,
                                                participant_user_ids,
                                            })
                                        }
                                    />
                                </div>
                                <div data-draft-field="gdrive_parent_id storage_provider create_agenda artifacts">
                                    <MeetingDraftDocuments
                                        groupId={group.id}
                                        values={draft.values}
                                        folders={settings?.gdrive_folders || []}
                                        defaultFolder={settings?.meeting_gdrive_parent}
                                        onChange={draft.change}
                                        onCreateDocument={draft.createDocument}
                                        createdDocument={draft.createdDocument}
                                    />
                                </div>
                                <MeetingDraftOptions
                                    values={draft.values}
                                    categories={categories}
                                    onChange={draft.change}
                                    disabled={draft.busy}
                                />
                            </fieldset>
                        )}
                    </div>
                    {!draft.preview && !publishing && !draft.accessLost && !draft.awaitingDraft && (
                        <footer className="border-t border-meeting-line bg-meeting-surface p-4 flex flex-wrap justify-end gap-3">
                            <button
                                type="button"
                                disabled={
                                    draft.busy ||
                                    draft.documentPending ||
                                    picturesPending ||
                                    !meetingPostIsValid(draft.values.announcement || '') ||
                                    !isValidDuration(draft.values.duration_minutes)
                                }
                                onClick={() => void draft.save()}
                                className="px-4 py-2 rounded-lg border border-meeting-outline font-bold text-sm text-meeting-body"
                            >
                                {__('Save draft', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                disabled={
                                    draft.busy ||
                                    draft.documentPending ||
                                    picturesPending ||
                                    !meetingPostIsValid(draft.values.announcement || '') ||
                                    !isValidDuration(draft.values.duration_minutes)
                                }
                                onClick={() => void draft.review()}
                                className="px-4 py-2 rounded-lg bg-primary text-white font-bold text-sm"
                            >
                                {__('Review and publish', 'iarf-network')}
                            </button>
                        </footer>
                    )}
                    {closePrompt && (
                        <div
                            {...question.backdrop}
                            className="absolute inset-0 bg-black/50 flex items-center justify-center p-4"
                        >
                            <section
                                {...question.frame}
                                aria-labelledby="close-draft-heading"
                                className="max-w-sm w-full rounded-xl bg-meeting-surface p-5 space-y-4 shadow-xl"
                            >
                                <h4
                                    id="close-draft-heading"
                                    className="font-bold text-meeting-heading"
                                >
                                    {__('Save your changes?', 'iarf-network')}
                                </h4>
                                <p className="text-sm text-meeting-muted">
                                    {draft.documentPending
                                        ? __(
                                              'A document request is unresolved and may have created a file in Drive. You can close this draft or keep editing to retry the same request.',
                                              'iarf-network',
                                          )
                                        : __(
                                              'Save this draft so the organisers can pick it up later. Discarding changes keeps the last saved version.',
                                              'iarf-network',
                                          )}
                                </p>
                                <div className="flex flex-col gap-2">
                                    <button
                                        type="button"
                                        data-autofocus
                                        disabled={draft.busy || draft.documentPending}
                                        className="px-4 py-2 rounded-lg bg-primary text-white font-bold"
                                        onClick={async () => {
                                            const saved = await draft.save();
                                            answerLeave(Boolean(saved));
                                        }}
                                    >
                                        {__('Save and close', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        disabled={draft.busy}
                                        className="px-4 py-2 rounded-lg border border-meeting-outline text-meeting-body"
                                        onClick={() => answerLeave(true)}
                                    >
                                        {__('Discard changes', 'iarf-network')}
                                    </button>
                                    <button
                                        type="button"
                                        className="px-4 py-2 text-meeting-body"
                                        onClick={() => answerLeave(false)}
                                    >
                                        {__('Keep editing', 'iarf-network')}
                                    </button>
                                </div>
                            </section>
                        </div>
                    )}
                </div>
            </div>
        </ScopedPortal>
    );
}

const DIALOG_MARK = 'iarfMeetingDraftDialog';

/**
 * Phone Back closes the dialog first, after the same question as its close button. While the dialog
 * is open it holds one history entry of its own, so Back takes that entry and not the page behind it.
 * The returned function takes the entry away again when the dialog closes by its own means.
 */
function useDialogHistory(busy: boolean, leave: () => void): () => void {
    const [mark] = useState(() => Math.random().toString(36).slice(2));
    const latestRef = useRef({ busy, leave });
    const releasingRef = useRef(false);
    useEffect(() => {
        latestRef.current = { busy, leave };
    });
    useEffect(() => {
        const marked = () =>
            (window.history.state as Record<string, unknown> | null)?.[DIALOG_MARK] === mark;
        const keep = () =>
            window.history.pushState({ ...window.history.state, [DIALOG_MARK]: mark }, '');
        if (!marked()) keep();
        const onPopState = () => {
            if (releasingRef.current) {
                releasingRef.current = false;
                return;
            }
            if (marked()) return;
            if (latestRef.current.busy) keep();
            else void confirmLeaving().then((ok) => (ok ? latestRef.current.leave() : keep()));
        };
        window.addEventListener('popstate', onPopState);
        return () => window.removeEventListener('popstate', onPopState);
    }, [mark]);
    return () => {
        if ((window.history.state as Record<string, unknown> | null)?.[DIALOG_MARK] !== mark)
            return;
        releasingRef.current = true;
        window.history.back();
    };
}
