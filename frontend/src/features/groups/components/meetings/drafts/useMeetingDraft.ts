import { useCallback, useEffect, useRef, useState } from 'react';
import { isAxiosError } from 'axios';
import { getApiFailure } from '@/api/client';
import {
    createMeetingDraft,
    createMeetingDraftDocument,
    getMeetingDraft,
    getMeetingDraftPublication,
    previewMeetingDraft,
    publishMeetingDraft,
    resolveMeetingDraftPublication,
    retryMeetingDraftPublication,
    saveMeetingDraft,
} from '@/api/meetingDrafts';
import type {
    CreateMeetingDraftDocumentInput,
    MeetingDraftDocument,
    MeetingDraftResource,
    MeetingPublicationPreview,
    MeetingPublicationReceipt,
} from '@/api/meetingDrafts';
import type { MeetingArtifactKind } from '@/api/meetings';
import { getApiErrorMessage } from '@/shared/utils/errors';
import { __ } from '@/shared/i18n/wordpress';
import {
    isValidDuration,
    meetingDraftPayload,
    type MeetingEditorValues,
} from './meetingDraftValues';
import { meetingPostIsValid } from '../meetingPostContent';

const memberChangedMessage = () =>
    __(
        'Another member is signed in on this browser, so the text on this page was cleared.',
        'iarf-network',
    );

/** No draft payload enters the shared query cache or browser storage. */
export function useMeetingDraft(
    groupId: number,
    draftId: number | undefined,
    initial: MeetingEditorValues,
    /** What is left when the text is taken away: a form that opened filled in must not fall back to that text. */
    cleared: MeetingEditorValues = initial,
) {
    const [values, setValues] = useState(initial);
    const [resource, setResource] = useState<MeetingDraftResource | null>(null);
    const [preview, setPreview] = useState<MeetingPublicationPreview | null>(null);
    const [receipt, setReceipt] = useState<MeetingPublicationReceipt | null>(null);
    // A retry is followed to the end whatever state its answer carries.
    const [following, setFollowing] = useState(false);
    // Counts the times the saved draft was read again, not the saves: the fields that keep their own text start over then.
    const [loadKey, setLoadKey] = useState(0);
    const [busy, setBusy] = useState(Boolean(draftId));
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(false);
    const [accessLost, setAccessLost] = useState(false);
    const [retryAction, setRetryAction] = useState<'save' | 'load' | null>(null);
    const lockRef = useRef(false);
    const aliveRef = useRef(true);
    const principalRef = useRef(true);
    const [initialCreateKey] = useState(() => crypto.randomUUID());
    const createKeyRef = useRef(initialCreateKey);
    const createAttemptRef = useRef<MeetingEditorValues | null>(null);
    const publishKeyRef = useRef('');
    const [saved, setSaved] = useState(() => JSON.stringify(initial));
    const documentAttemptRef = useRef<{
        draftId: number;
        payload: CreateMeetingDraftDocumentInput;
    } | null>(null);
    const [documentPending, setDocumentPending] = useState(false);
    const [createdDocument, setCreatedDocument] = useState<MeetingDraftDocument | null>(null);
    const dirty = JSON.stringify(values) !== saved;
    // A saved draft that has not loaded is never written as a new one.
    const awaitingDraft = Boolean(draftId) && !resource;
    const accept = useCallback((next: MeetingDraftResource) => {
        if (!aliveRef.current || !principalRef.current) return;
        setResource(next);
        setValues(next.payload);
        setSaved(JSON.stringify(next.payload));
        setConflict(false);
        setPreview(null);
    }, []);
    // The member no longer owns this editor's text: it is cleared and nothing more is sent.
    const closeDraftAccess = useCallback(
        (message: string) => {
            if (!aliveRef.current || !principalRef.current) return;
            principalRef.current = false;
            setAccessLost(true);
            createAttemptRef.current = null;
            setSaved(JSON.stringify(cleared));
            setValues(cleared);
            setResource(null);
            setPreview(null);
            setReceipt(null);
            documentAttemptRef.current = null;
            setDocumentPending(false);
            setCreatedDocument(null);
            setRetryAction(null);
            setError(message);
        },
        [cleared],
    );
    const failure = useCallback(
        (cause: unknown) => {
            if (!aliveRef.current || !principalRef.current) return;
            if (isAxiosError(cause) && cause.response?.status === 400) {
                createAttemptRef.current = null;
                createKeyRef.current = crypto.randomUUID();
            }
            // A sign-out, an expired key or a folder refusal keeps the text: the member can sign in and try again.
            if (getApiFailure(cause).memberChanged) {
                closeDraftAccess(memberChangedMessage());
                return;
            }
            if (isAxiosError(cause) && cause.response?.data?.code === 'meeting_draft_forbidden') {
                closeDraftAccess(
                    getApiErrorMessage(
                        cause,
                        __(
                            'You no longer have access to this draft. Close the editor and refresh the group.',
                            'iarf-network',
                        ),
                    ),
                );
                return;
            }
            if (isAxiosError(cause) && cause.response?.data?.code === 'meeting_draft_conflict')
                setConflict(true);
            setError(
                getApiFailure(cause).kind === 'session'
                    ? __(
                          'Sign in again in a new tab, then come back and carry on. What you have written here stays.',
                          'iarf-network',
                      )
                    : getApiErrorMessage(
                          cause,
                          __(
                              'Could not save the meeting draft. Your edits are still here.',
                              'iarf-network',
                          ),
                      ),
            );
        },
        [closeDraftAccess],
    );
    useEffect(() => {
        aliveRef.current = true;
        const abort = new AbortController();
        if (draftId) {
            lockRef.current = true;
            getMeetingDraft(groupId, draftId, abort.signal)
                .then((next) => {
                    if (aliveRef.current && principalRef.current) accept(next);
                })
                .catch((cause) => {
                    if (abort.signal.aborted) return;
                    failure(cause);
                    if (principalRef.current) setRetryAction('load');
                })
                .finally(() => {
                    lockRef.current = false;
                    if (aliveRef.current) setBusy(false);
                });
        }
        return () => {
            aliveRef.current = false;
            abort.abort();
        };
    }, [groupId, draftId, accept, failure]);
    const exclusive = async <T>(
        work: () => Promise<T>,
        retry: 'save' | 'load' | null = null,
    ): Promise<T | undefined> => {
        if (lockRef.current || accessLost || !principalRef.current) return;
        lockRef.current = true;
        setBusy(true);
        setError('');
        setRetryAction(null);
        try {
            const result = await work();
            return aliveRef.current && principalRef.current ? result : undefined;
        } catch (cause) {
            failure(cause);
            if (principalRef.current) setRetryAction(retry);
        } finally {
            lockRef.current = false;
            if (aliveRef.current) setBusy(false);
        }
    };
    const saveCurrent = async () => {
        if (!meetingPostIsValid(values.announcement || '')) {
            throw new Error(
                __(
                    'Post text must be 5,000 characters or fewer, including formatting.',
                    'iarf-network',
                ),
            );
        }
        if (!isValidDuration(values.duration_minutes)) {
            throw new Error(__('Enter a whole number of minutes from 1 to 1440.', 'iarf-network'));
        }
        const payload = meetingDraftPayload(values);
        if (resource) {
            const next = await saveMeetingDraft(groupId, resource.id, resource.revision, payload);
            if (aliveRef.current && principalRef.current) accept(next);
            return next;
        }
        // Recover the same create after a lost response, then apply later edits.
        const submitted = createAttemptRef.current || payload;
        createAttemptRef.current = submitted;
        let next = await createMeetingDraft(groupId, submitted, createKeyRef.current);
        if (!aliveRef.current || !principalRef.current) return next;
        if (aliveRef.current && principalRef.current) {
            setResource(next);
            setSaved(JSON.stringify(next.payload));
        }
        if (JSON.stringify(submitted) !== JSON.stringify(payload))
            next = await saveMeetingDraft(groupId, next.id, next.revision, payload);
        if (aliveRef.current && principalRef.current) accept(next);
        return next;
    };
    const save = () =>
        awaitingDraft ? Promise.resolve(undefined) : exclusive(saveCurrent, 'save');
    const createDocument = (title: string, kind: MeetingArtifactKind) =>
        awaitingDraft
            ? Promise.resolve(undefined)
            : exclusive(async () => {
                  if (!documentAttemptRef.current) {
                      const next = await saveCurrent();
                      if (!aliveRef.current || !principalRef.current) return;
                      documentAttemptRef.current = {
                          draftId: next.id,
                          payload: {
                              expected_revision: next.revision,
                              title,
                              kind,
                              idempotency_key: crypto.randomUUID(),
                          },
                      };
                      setDocumentPending(true);
                      setCreatedDocument(null);
                  }
                  const attempt = documentAttemptRef.current;
                  try {
                      const result = await createMeetingDraftDocument(
                          groupId,
                          attempt.draftId,
                          attempt.payload,
                      );
                      if (!aliveRef.current || !principalRef.current) return;
                      accept(result.draft);
                      setCreatedDocument(result.document);
                      documentAttemptRef.current = null;
                      setDocumentPending(false);
                      return result;
                  } catch (cause) {
                      if (isAxiosError(cause) && aliveRef.current && principalRef.current) {
                          const data = cause.response?.data;
                          if (data?.data?.document) setCreatedDocument(data.data.document);
                          if (
                              cause.response?.status === 400 ||
                              data?.code === 'meeting_draft_conflict'
                          ) {
                              documentAttemptRef.current = null;
                              setDocumentPending(false);
                          }
                      }
                      throw cause;
                  }
              });
    const review = () =>
        awaitingDraft
            ? Promise.resolve(undefined)
            : exclusive(async () => {
                  const next = await saveCurrent();
                  if (!aliveRef.current || !principalRef.current) return;
                  const report = await previewMeetingDraft(groupId, next.id, next.revision);
                  if (aliveRef.current && principalRef.current) {
                      setPreview(report);
                      publishKeyRef.current = crypto.randomUUID();
                  }
                  return report;
              });
    const publish = () =>
        exclusive(async () => {
            if (!resource || !preview?.ready || dirty) return;
            const next = await publishMeetingDraft(
                groupId,
                resource.id,
                resource.revision,
                preview.preview_hash,
                publishKeyRef.current,
            );
            if (aliveRef.current && principalRef.current) setReceipt(next);
            return next;
        });
    const activeId = resource?.id;
    // Once a receipt exists it decides; a draft still marked 'publishing' with an interrupted receipt is not polled.
    const shouldPoll =
        following ||
        (receipt
            ? ['queued', 'running'].includes(receipt.state)
            : resource?.state === 'publishing');
    useEffect(() => {
        if (!activeId || !shouldPoll || accessLost) return;
        const abort = new AbortController();
        let timer: ReturnType<typeof setTimeout>;
        const poll = async () => {
            try {
                const next = await getMeetingDraftPublication(groupId, activeId, abort.signal);
                if (abort.signal.aborted || !principalRef.current) return;
                setReceipt(next);
                setError('');
                if (!['queued', 'running'].includes(next.state)) {
                    setFollowing(false);
                    return;
                }
            } catch (cause) {
                if (!abort.signal.aborted) failure(cause);
            }
            if (!abort.signal.aborted) timer = setTimeout(poll, 2500);
        };
        void poll();
        return () => {
            abort.abort();
            clearTimeout(timer);
        };
    }, [groupId, activeId, shouldPoll, accessLost, failure]);
    useEffect(() => {
        // Another account on this browser: the text was written for the account that has gone.
        const accountChanged = (event: Event) => {
            if ((event as CustomEvent<{ memberChanged?: true }>).detail?.memberChanged)
                closeDraftAccess(memberChangedMessage());
        };
        window.addEventListener('iarf-api-failure', accountChanged);
        return () => window.removeEventListener('iarf-api-failure', accountChanged);
    }, [closeDraftAccess]);
    const reload = () =>
        exclusive(async () => {
            const id = resource?.id ?? draftId;
            if (!id) return;
            accept(await getMeetingDraft(groupId, id));
            setLoadKey((key) => key + 1);
        }, 'load');
    return {
        values,
        loadKey,
        resource,
        preview,
        receipt,
        busy,
        error,
        conflict,
        accessLost,
        retryAction,
        awaitingDraft,
        dirty,
        // A draft that was never published has a receipt in state 'draft'; it keeps the editor open.
        locked:
            (resource?.state !== 'draft' && !!resource) ||
            (!!receipt && !(['draft', 'abandoned'] as string[]).includes(receipt.state)),
        change: (patch: Partial<MeetingEditorValues>) => {
            setValues((v) => ({ ...v, ...patch }));
            setPreview(null);
        },
        save,
        createDocument,
        documentPending,
        createdDocument,
        review,
        publish,
        back: () => setPreview(null),
        reload,
        tryAgain: () => (retryAction === 'load' ? reload() : save()),
        checkPublication: () =>
            exclusive(async () => {
                if (!resource) return;
                const next = await getMeetingDraftPublication(groupId, resource.id);
                if (aliveRef.current && principalRef.current) setReceipt(next);
            }),
        retry: () =>
            exclusive(async () => {
                if (!resource) return;
                const next = await retryMeetingDraftPublication(groupId, resource.id);
                if (aliveRef.current && principalRef.current) {
                    setReceipt(next);
                    setFollowing(true);
                }
            }),
        resolve: (action: 'resume' | 'abandon') =>
            exclusive(async () => {
                if (!resource) return;
                const next = await resolveMeetingDraftPublication(groupId, resource.id, action);
                if (!aliveRef.current || !principalRef.current) return;
                // An abandoned publication returns the draft to editing, with the text as it was saved.
                // An abandoned publication returns the draft to editing, with the text as it was saved.
                if (action === 'abandon' || next.state === 'draft') {
                    accept(await getMeetingDraft(groupId, resource.id));
                    setLoadKey((key) => key + 1);
                }
                if (!aliveRef.current || !principalRef.current) return;
                setReceipt(next);
                if (action === 'resume') setFollowing(true);
            }),
    };
}
