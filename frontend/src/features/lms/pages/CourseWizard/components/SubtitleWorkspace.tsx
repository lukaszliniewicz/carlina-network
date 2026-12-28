import Heading from '@/shared/components/ui/Heading';
import SiteLink from '@/shared/components/SiteLink';
import { useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import {
    getSubtitleWorkspace,
    saveSubtitleWorkspace,
    applySubtitleWorkspace,
    type SubtitleCue,
    type SubtitleWorkspaceIdentity,
    type SubtitleWorkspaceResponse,
} from '@/api/lms';
import type { Course } from '@/types';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import { confirmDialog, toast } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { getApiErrorCode, getApiErrorMessage, getApiErrorStatus } from '@/shared/utils/errors';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { languageDirection } from '@/shared/i18n/locale';
import { recordingLabel } from './recordingLabel';
import useModalDialog from '@/shared/components/ui/useModalDialog';

interface Props {
    course: Course;
    entities: Array<{
        key: string;
        type: SubtitleWorkspaceIdentity['entity_type'];
        id: number;
        title: string;
    }>;
    initialEntityKey: string;
    targetLanguage: string;
    onClose: () => void;
    onRevision: (revision: number) => void;
    onManageMedia: () => void;
}

const timestamp = (seconds: number) => {
    const total = Math.round(seconds * 1000);
    return `${String(Math.floor(total / 3600000)).padStart(2, '0')}:${String(Math.floor(total / 60000) % 60).padStart(2, '0')}:${String(Math.floor(total / 1000) % 60).padStart(2, '0')}.${String(total % 1000).padStart(3, '0')}`;
};
const toVtt = (cues: SubtitleCue[]) =>
    `WEBVTT\n\n${cues.map((cue) => `${cue.identifier ? `${cue.identifier}\n` : ''}${timestamp(cue.start)} --> ${timestamp(cue.end)}${cue.settings ? ` ${cue.settings}` : ''}\n${cue.text}`).join('\n\n')}\n`;

function downloadCues(cues: SubtitleCue[], language: string) {
    const url = URL.createObjectURL(new Blob([toVtt(cues)], { type: 'text/vtt;charset=utf-8' }));
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = `subtitles-${language}.vtt`;
    anchor.click();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

// Imports replace text only. Reject a changed timeline rather than pairing unrelated cues.
// Matching always runs against the editable draft cues (the server timing basis),
// never against the source array: target translations may use independent timing.
// The English reference for each target cue is mapped separately by timestamp overlap.
function importCueText(value: string, basis: SubtitleCue[]): SubtitleCue[] {
    const blocks = value
        .replace(/^\uFEFF/, '')
        .replace(/\r\n?/g, '\n')
        .trim()
        .split(/\n[ \t]*\n/);
    const cues: SubtitleCue[] = [];
    const seconds = (value: string) => {
        if (!/^(?:\d{2,}:)?\d{2}:\d{2}[.,]\d{3}$/.test(value))
            throw new Error(__('The file contains an invalid timestamp.', 'iarf-network'));
        const parts = value.replace(',', '.').split(':').map(Number);
        const end = parts.pop()!;
        const minutes = parts.pop()!;
        if (minutes >= 60 || end >= 60)
            throw new Error(__('The file contains an invalid timestamp.', 'iarf-network'));
        return (parts.pop() || 0) * 3600 + minutes * 60 + end;
    };
    for (const block of blocks) {
        if (/^(WEBVTT(?:\s|$)|NOTE(?:\s|$))/.test(block)) continue;
        const lines = block.split('\n');
        const index = lines.findIndex((line) => line.includes('-->'));
        if (index < 0 || index > 1)
            throw new Error(__('Import requires valid VTT or SRT cues.', 'iarf-network'));
        const match = lines[index].match(/^(\S+)\s+-->\s+(\S+)(?:\s+.*)?$/);
        if (!match)
            throw new Error(__('The file contains an invalid timing line.', 'iarf-network'));
        cues.push({
            start: seconds(match[1]),
            end: seconds(match[2]),
            text: lines.slice(index + 1).join('\n'),
        });
    }
    if (
        cues.length !== basis.length ||
        cues.some(
            (cue, index) =>
                Math.abs(cue.start - basis[index].start) > 0.0005 ||
                Math.abs(cue.end - basis[index].end) > 0.0005,
        )
    ) {
        throw new Error(
            __(
                'This wording-only import must preserve cue count and timing. To change timing or segmentation, replace the subtitle file for this track through the media upload workflow.',
                'iarf-network',
            ),
        );
    }
    return basis.map((cue, index) => ({ ...cue, text: cues[index].text }));
}

// English reference for one editable cue: every source cue overlapping its
// timestamp window, joined in order. Independent target segmentations must not
// use the same array index.
function referenceFor(start: number, end: number, source: SubtitleCue[]): string {
    return source
        .filter((cue) => start < cue.end && cue.start < end)
        .map((cue) => cue.text.trim())
        .filter((text) => text !== '')
        .join('\n');
}

export default function SubtitleWorkspace(props: Props) {
    const { course, entities, initialEntityKey, targetLanguage, onClose } = props;
    const [entityKey, setEntityKey] = useState(initialEntityKey);
    const [sourceMode, setSourceMode] = useState(!targetLanguage);
    const [requestedTimeline, setRequestedTimeline] = useState('original');
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState(false);
    const [reload, setReload] = useState(0);
    const entity = entities.find((entry) => entry.key === entityKey) || entities[0];
    const canManage = Boolean(course.capabilities?.can_manage_course);
    const canCorrectSource = canManage || Boolean(course.capabilities?.can_edit_source_subtitles);
    const sourceLanguage = course.source_language || 'en';
    const entityTracks = (course.media_tracks || []).filter(
        (track) => track.entity_type === entity.type && Number(track.entity_id) === entity.id,
    );
    const availableTimelines = Array.from(
        new Set(entityTracks.map((track) => track.timeline_group || 'original')),
    );
    const timelines = availableTimelines.length ? availableTimelines : ['original'];
    const canonicalTrack =
        entityTracks.find(
            (track) => track.role === 'subtitle' && track.language_code === sourceLanguage,
        ) || entityTracks.find((track) => track.role === 'main');
    const timeline = timelines.includes(requestedTimeline)
        ? requestedTimeline
        : canonicalTrack?.timeline_group || timelines[0];
    const identity: SubtitleWorkspaceIdentity = {
        entity_type: entity.type,
        entity_id: entity.id,
        language: sourceMode ? sourceLanguage : targetLanguage,
        timeline_group: timeline,
        target_language: targetLanguage || sourceLanguage,
    };
    const query = useQuery({
        queryKey: ['lms-subtitle-workspace', course.id, identity, reload],
        queryFn: () => getSubtitleWorkspace(course.id, identity),
        retry: false,
        staleTime: Infinity,
        gcTime: 0,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
    });
    const mayLeave = async () =>
        !busy &&
        (!dirty ||
            (await confirmDialog({
                title: __('Leave unsaved subtitle edits?', 'iarf-network'),
                message: __(
                    'Save the shared draft or download your edits before leaving. Only your unsaved changes will be discarded.',
                    'iarf-network',
                ),
                confirmLabel: __('Discard unsaved edits', 'iarf-network'),
                cancelLabel: __('Keep editing', 'iarf-network'),
                tone: 'danger',
            })));
    const close = async () => {
        if (await mayLeave()) onClose();
    };
    const dialog = useModalDialog(() => void close());

    useUnsavedWork(dirty || busy, { confirmLeave: mayLeave });

    return (
        <ScopedPortal className="iarf-app iarf-app--network">
            <div
                {...dialog.frame}
                aria-labelledby="subtitle-workspace-title"
                className="fixed inset-0 z-[10058] flex h-[100dvh] flex-col bg-slate-50 text-gray-900"
            >
                <header className="flex flex-wrap items-center gap-3 border-b border-gray-200 bg-white px-4 py-3 sm:px-6">
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => void close()}
                        className="rounded-lg border border-gray-200 px-3 py-2 text-sm font-bold disabled:opacity-50"
                        aria-label={__('Close subtitle workspace', 'iarf-network')}
                    >
                        <Icon name="arrow-left" /> {__('Back', 'iarf-network')}
                    </button>
                    <div className="min-w-0 flex-1">
                        <Heading
                            as="h2"
                            size="card"
                            weight="bold"
                            id="subtitle-workspace-title"
                            className="text-lg font-bold"
                        >
                            {__('Subtitle correction & translation', 'iarf-network')}
                        </Heading>
                        <p className="m-0 text-xs text-gray-500">{course.title}</p>
                    </div>
                    <span className="rounded-full bg-indigo-50 px-3 py-1 text-xs font-bold text-indigo-700">
                        {__('Shared draft', 'iarf-network')}
                    </span>
                </header>
                <div className="flex flex-wrap items-end gap-3 border-b border-gray-200 bg-white px-4 py-3 sm:px-6">
                    <label className="min-w-0 flex-1 text-xs font-bold sm:max-w-md">
                        {__('Course item', 'iarf-network')}
                        <select
                            aria-label={__('Subtitle course item', 'iarf-network')}
                            disabled={busy}
                            value={entity.key}
                            onChange={async (event) => {
                                const value = event.target.value;
                                if (await mayLeave()) {
                                    setDirty(false);
                                    setEntityKey(value);
                                    setRequestedTimeline('original');
                                }
                            }}
                            className="mt-1 block w-full rounded-lg border border-gray-300 bg-white p-2 text-sm font-normal"
                        >
                            {entities.map((entry) => (
                                <option key={entry.key} value={entry.key}>
                                    {entry.title}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="text-xs font-bold">
                        {__('Editing', 'iarf-network')}
                        <select
                            aria-label={__('Subtitle editing language', 'iarf-network')}
                            disabled={busy}
                            value={sourceMode ? 'source' : 'target'}
                            onChange={async (event) => {
                                const value = event.target.value;
                                if (await mayLeave()) {
                                    setDirty(false);
                                    setSourceMode(value === 'source');
                                }
                            }}
                            className="mt-1 block rounded-lg border border-gray-300 bg-white p-2 text-sm font-normal"
                        >
                            {targetLanguage && (
                                <option value="target">
                                    {sprintf(
                                        /* translators: 1: target language code, upper case. */
                                        __('%1$s translation', 'iarf-network'),
                                        targetLanguage.toUpperCase(),
                                    )}
                                </option>
                            )}
                            {canCorrectSource && (
                                <option value="source">
                                    {sprintf(
                                        /* translators: 1: source language code, upper case. */
                                        __('%1$s source correction', 'iarf-network'),
                                        sourceLanguage.toUpperCase(),
                                    )}
                                </option>
                            )}
                        </select>
                    </label>
                    <label className="text-xs font-bold">
                        {__('Timeline', 'iarf-network')}
                        <select
                            aria-label={__('Subtitle timeline', 'iarf-network')}
                            value={timeline}
                            disabled={busy}
                            onChange={async (event) => {
                                const value = event.target.value;
                                if (await mayLeave()) {
                                    setDirty(false);
                                    setRequestedTimeline(value);
                                }
                            }}
                            className="mt-1 block rounded-lg border border-gray-300 bg-white p-2 text-sm font-normal"
                        >
                            {timelines.map((value) => (
                                <option key={value} value={value}>
                                    {recordingLabel(value, {
                                        canonical: canonicalTrack?.timeline_group || 'original',
                                        timelines,
                                    })}
                                </option>
                            ))}
                        </select>
                    </label>
                </div>
                {query.isPending ? (
                    <p role="status" className="p-6">
                        {__('Loading subtitle cues…', 'iarf-network')}
                    </p>
                ) : query.isError ? (
                    <div
                        role="alert"
                        className="m-6 rounded-xl border border-amber-200 bg-amber-50 p-5"
                    >
                        <Heading as="h3" size="body" weight="bold" className="font-bold">
                            {__('Subtitles could not be opened', 'iarf-network')}
                        </Heading>
                        <p className="mt-2 text-sm">
                            {getApiErrorMessage(
                                query.error,
                                __(
                                    'Add canonical source subtitles to this item before opening its cue workspace.',
                                    'iarf-network',
                                ),
                            )}
                        </p>
                        <button
                            type="button"
                            onClick={() => setReload((value) => value + 1)}
                            className="mt-3 rounded-lg border border-amber-300 px-3 py-2 text-sm font-bold"
                        >
                            {__('Try again', 'iarf-network')}
                        </button>
                        {canManage && (
                            <button
                                type="button"
                                onClick={props.onManageMedia}
                                className="ml-3 rounded-lg bg-[var(--iarf-ui-primary)] px-3 py-2 text-sm font-bold text-white"
                            >
                                {__('Open media manager', 'iarf-network')}
                            </button>
                        )}
                    </div>
                ) : (
                    <SubtitleDraftEditor
                        key={`${entity.key}:${identity.language}:${timeline}:${reload}`}
                        initial={query.data}
                        identity={identity}
                        course={course}
                        onRevision={props.onRevision}
                        onDirty={setDirty}
                        onBusy={setBusy}
                        onReload={() => setReload((value) => value + 1)}
                    />
                )}
            </div>
        </ScopedPortal>
    );
}

function SubtitleDraftEditor({
    initial,
    identity,
    course,
    onRevision,
    onDirty,
    onBusy,
    onReload,
}: {
    initial: SubtitleWorkspaceResponse;
    identity: SubtitleWorkspaceIdentity;
    course: Course;
    onRevision: (revision: number) => void;
    onDirty: (dirty: boolean) => void;
    onBusy: (busy: boolean) => void;
    onReload: () => void;
}) {
    const queryClient = useQueryClient();
    const [snapshot, setSnapshot] = useState(initial);
    const [cues, setCues] = useState(initial.draft_cues);
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [applied, setApplied] = useState(false);
    const [filter, setFilter] = useState('');
    const [page, setPage] = useState(0);
    const retryRef = useRef<{ content: string; key: string } | null>(null);
    const sourceMode = identity.language === snapshot.source_language;
    const targetBasis = !sourceMode && snapshot.target_cues !== null;
    const editable = snapshot.can_save && !snapshot.is_stale && !busy;
    const missing = cues.filter((cue) => !cue.text.trim()).length;
    const references = cues.map((cue) => referenceFor(cue.start, cue.end, snapshot.source_cues));
    const visible = cues
        .map((cue, index) => ({ cue, index }))
        .filter(
            ({ cue, index }) =>
                !filter ||
                `${cue.text} ${references[index] || ''}`
                    .toLowerCase()
                    .includes(filter.toLowerCase()),
        );
    const pages = Math.max(1, Math.ceil(visible.length / 30));
    const currentPage = Math.min(page, pages - 1);
    const changeDirty = (value: boolean) => {
        setDirty(value);
        onDirty(value);
    };
    const changeBusy = (value: boolean) => {
        setBusy(value);
        onBusy(value);
    };
    const edit = (index: number, text: string) => {
        setCues((rows) => rows.map((cue, i) => (i === index ? { ...cue, text } : cue)));
        changeDirty(true);
        setApplied(false);
    };
    const save = async () => {
        if (cues.some((cue) => /\n[ \t]*\n|-->|\u0000/.test(cue.text)))
            throw new Error(
                __(
                    'A cue cannot contain blank lines or a timing arrow. Keep each caption in its own cue.',
                    'iarf-network',
                ),
            );
        const result = await saveSubtitleWorkspace(course.id, identity, {
            expected_draft_revision: snapshot.draft_revision,
            expected_source_hash: snapshot.source_hash,
            cues,
            expected_timing_hash: targetBasis ? snapshot.target_timing_hash : snapshot.timing_hash,
            ...(!sourceMode && snapshot.target_hash
                ? { expected_target_hash: snapshot.target_hash }
                : {}),
        });
        setSnapshot(result);
        setCues(result.draft_cues);
        changeDirty(false);
        return result;
    };
    const saveDraft = async () => {
        changeBusy(true);
        setError('');
        try {
            await save();
            toast.success(__('Shared subtitle draft saved.', 'iarf-network'));
        } catch (failure) {
            setError(
                getApiErrorMessage(
                    failure,
                    __(
                        'The subtitle draft could not be saved. Your edits are still here.',
                        'iarf-network',
                    ),
                ),
            );
        } finally {
            changeBusy(false);
        }
    };
    const apply = async () => {
        if (
            !(await confirmDialog({
                title: sourceMode
                    ? __('Apply source correction?', 'iarf-network')
                    : __('Apply translated subtitles?', 'iarf-network'),
                message: sourceMode
                    ? __(
                          'This creates a new source subtitle revision and marks translations based on the previous cues for review. Publish the course revision to update managed YouTube captions.',
                          'iarf-network',
                      )
                    : __(
                          'This adds the saved subtitles to the working course revision. Publish the course revision to update managed YouTube captions.',
                          'iarf-network',
                      ),
                confirmLabel: __('Apply to course', 'iarf-network'),
            }))
        )
            return;
        changeBusy(true);
        setError('');
        try {
            const saved = dirty || snapshot.draft_revision === 0 ? await save() : snapshot;
            // A retry of the same saved draft carries the same key, so the server answers it once.
            const content = toVtt(saved.draft_cues);
            const key =
                retryRef.current?.content === content ? retryRef.current.key : crypto.randomUUID();
            retryRef.current = { content, key };
            const result = await applySubtitleWorkspace(course.id, identity, {
                expected_draft_revision: saved.draft_revision,
                expected_revision: saved.content_revision,
                expected_source_hash: saved.source_hash,
                expected_timing_hash: saved.draft_timing_hash,
                ...(!sourceMode && saved.target_hash
                    ? { expected_target_hash: saved.target_hash }
                    : {}),
                idempotency_key: key,
            });
            retryRef.current = null;
            onRevision(result.content_revision);
            queryClient.invalidateQueries({ queryKey: ['lms-course'] });
            queryClient.invalidateQueries({ queryKey: ['lms-course-media-tracks', course.id] });
            changeDirty(false);
            setApplied(true);
            toast.success(
                __(
                    'Subtitles applied to the course. Publish the revision to update managed YouTube captions.',
                    'iarf-network',
                ),
            );
            // The window then shows what the server holds: the saved draft has moved onto the applied file.
            // If that read fails, the parent reloads the workspace instead of reporting a failed apply.
            const fresh = await getSubtitleWorkspace(course.id, identity).catch(() => null);
            if (fresh) {
                setSnapshot(fresh);
                setCues(fresh.draft_cues);
            } else {
                onReload();
            }
        } catch (failure) {
            // A refusal forgets the key, so the next attempt is sent as new. A lost answer keeps it for the retry.
            const status = getApiErrorStatus(failure);
            if (status !== undefined && status >= 400 && status < 500) retryRef.current = null;
            setError(
                getApiErrorCode(failure) === 'subtitle_draft_rebind_failed'
                    ? __(
                          'The subtitles were applied, but the saved draft could not be moved to them. Reload the subtitle workspace before saving.',
                          'iarf-network',
                      )
                    : getApiErrorMessage(
                          failure,
                          __(
                              'Could not apply subtitles. The shared draft is retained; reload after a revision conflict.',
                              'iarf-network',
                          ),
                      ),
            );
        } finally {
            changeBusy(false);
        }
    };
    return (
        <>
            <div className="flex flex-wrap items-center gap-2 border-b border-gray-200 bg-white px-4 py-3 sm:px-6">
                <p role="status" className="m-0 mr-auto text-xs text-gray-600">
                    {busy
                        ? __('Saving…', 'iarf-network')
                        : dirty
                          ? __('Unsaved edits', 'iarf-network')
                          : snapshot.draft_revision === 0
                            ? __('No saved subtitle draft yet', 'iarf-network')
                            : sprintf(
                                  /* translators: 1: shared draft revision number. */
                                  __('Shared draft %1$d saved', 'iarf-network'),
                                  snapshot.draft_revision,
                              )}{' '}
                    {sprintf(
                        /* translators: 1: total cue count, 2: cues still without text. */
                        _n(
                            '%1$d cue · %2$d unfinished',
                            '%1$d cues · %2$d unfinished',
                            cues.length,
                            'iarf-network',
                        ),
                        cues.length,
                        missing,
                    )}
                </p>
                <button
                    type="button"
                    onClick={() => downloadCues(cues, identity.language)}
                    className="rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold"
                >
                    {__('Download VTT', 'iarf-network')}
                </button>
                <label
                    className={`cursor-pointer rounded-lg border border-gray-300 px-3 py-2 text-xs font-bold ${!editable ? 'opacity-50' : ''}`}
                >
                    {__('Import wording (VTT / SRT)', 'iarf-network')}
                    <input
                        aria-label={__('Import subtitle text', 'iarf-network')}
                        type="file"
                        accept=".vtt,.srt,text/vtt,application/x-subrip"
                        disabled={!editable}
                        className="sr-only"
                        onChange={async (event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';
                            if (!file) return;
                            changeBusy(true);
                            try {
                                if (file.size > 2 * 1024 * 1024)
                                    throw new Error(
                                        __('Subtitle files must be at most 2 MB.', 'iarf-network'),
                                    );
                                setCues(importCueText(await file.text(), cues));
                                changeDirty(true);
                                setApplied(false);
                                setError('');
                            } catch (failure) {
                                setError(
                                    getApiErrorMessage(
                                        failure,
                                        __('Could not import subtitle text.', 'iarf-network'),
                                    ),
                                );
                            } finally {
                                changeBusy(false);
                            }
                        }}
                    />
                </label>
                <button
                    type="button"
                    disabled={!editable || (!dirty && snapshot.draft_revision > 0)}
                    onClick={() => void saveDraft()}
                    className="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-bold text-white disabled:opacity-50"
                >
                    {__('Save subtitle draft', 'iarf-network')}
                </button>
                {snapshot.can_apply && (
                    <button
                        type="button"
                        disabled={
                            busy || snapshot.is_stale || missing > 0 || cues.length === 0 || applied
                        }
                        onClick={() => void apply()}
                        className="rounded-lg bg-[var(--iarf-ui-primary)] px-3 py-2 text-sm font-bold text-white disabled:opacity-50"
                    >
                        {applied
                            ? __('Applied to course', 'iarf-network')
                            : __('Apply to course', 'iarf-network')}
                    </button>
                )}
            </div>
            {snapshot.pandrator_bound && !sourceMode && (
                <div className="border-b border-blue-100 bg-blue-50 px-4 py-2 text-xs leading-5 text-blue-950 sm:px-6">
                    {__(
                        'These subtitles are reviewed in Pandrator, so this copy is read-only here.',
                        'iarf-network',
                    )}{' '}
                    <SiteLink
                        className="font-bold underline"
                        href={snapshot.pandrator_bound.review_url ?? ''}
                    >
                        {__('Open the review item', 'iarf-network')}
                    </SiteLink>
                </div>
            )}
            <div className="border-b border-blue-100 bg-blue-50 px-4 py-2 text-xs leading-5 text-blue-950 sm:px-6">
                {sourceMode
                    ? __(
                          'Correct the source wording here; cue timings are preserved.',
                          'iarf-network',
                      )
                    : targetBasis && snapshot.timing_mode === 'independent'
                      ? sprintf(
                            /* translators: 1: target cue count, 2: source cue count. */
                            __(
                                'Correct wording on the existing target timeline (%1$d target cues, mapped against %2$d source cues by timestamp overlap); timing and segmentation are preserved.',
                                'iarf-network',
                            ),
                            cues.length,
                            snapshot.source_cues.length,
                        )
                      : __(
                            'Translate alongside the source; cue timings are preserved.',
                            'iarf-network',
                        )}{' '}
                {snapshot.can_apply
                    ? __(
                          'Apply the result, then publish the course revision. Managed YouTube captions update automatically during publication.',
                          'iarf-network',
                      )
                    : __(
                          'Save the shared draft for the course manager to apply and publish.',
                          'iarf-network',
                      )}
            </div>
            {error && (
                <div
                    role="alert"
                    className="mx-4 mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-900"
                >
                    {error}{' '}
                    <button
                        type="button"
                        disabled={busy}
                        onClick={async () => {
                            if (
                                !dirty ||
                                (await confirmDialog({
                                    title: __('Reload saved subtitles?', 'iarf-network'),
                                    message: __(
                                        'Download your unsaved edits first if you want to keep them. Reloading replaces them with the latest shared draft.',
                                        'iarf-network',
                                    ),
                                    confirmLabel: __('Reload saved draft', 'iarf-network'),
                                }))
                            ) {
                                changeDirty(false);
                                onReload();
                            }
                        }}
                        className="ml-2 font-bold underline"
                    >
                        {__('Reload saved draft', 'iarf-network')}
                    </button>
                </div>
            )}
            {snapshot.is_stale && (
                <div
                    role="alert"
                    className="mx-4 mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950"
                >
                    {snapshot.target_binding === 'stale'
                        ? __(
                              'The source subtitles changed since this translation was bound to them. The existing translation is preserved below: review it against the new source before saving.',
                              'iarf-network',
                          )
                        : snapshot.draft_target_hash &&
                            snapshot.target_hash &&
                            snapshot.draft_target_hash !== snapshot.target_hash
                          ? __(
                                'The target subtitles have changed. Download this older draft before starting again with the current subtitles.',
                                'iarf-network',
                            )
                          : __(
                                'The source subtitles have changed. Download this older draft before starting again with the current subtitles.',
                                'iarf-network',
                            )}{' '}
                    <button
                        type="button"
                        disabled={busy}
                        className="ml-2 font-bold underline"
                        onClick={async () => {
                            if (
                                !(await confirmDialog({
                                    title: __('Start from current subtitles?', 'iarf-network'),
                                    message: __(
                                        'The old draft remains on the server until you save the replacement. Download it first if you need to keep its wording.',
                                        'iarf-network',
                                    ),
                                    confirmLabel: __('Start new draft', 'iarf-network'),
                                }))
                            )
                                return;
                            setCues(
                                sourceMode
                                    ? snapshot.source_cues.map((cue) => ({ ...cue }))
                                    : snapshot.target_cues
                                      ? snapshot.target_cues.map((cue) => ({ ...cue }))
                                      : snapshot.source_cues.map((cue) => ({ ...cue, text: '' })),
                            );
                            setSnapshot((current) => ({ ...current, is_stale: false }));
                            changeDirty(true);
                        }}
                    >
                        {__('Start from current subtitles', 'iarf-network')}
                    </button>
                </div>
            )}
            <div className="flex items-center gap-3 px-4 py-3 sm:px-6">
                <input
                    aria-label={__('Search subtitle cues', 'iarf-network')}
                    placeholder={__('Search source or edited text…', 'iarf-network')}
                    value={filter}
                    onChange={(event) => {
                        setFilter(event.target.value);
                        setPage(0);
                    }}
                    className="min-w-0 flex-1 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm"
                />
                <span className="text-xs text-gray-500">
                    {sprintf(
                        /* translators: 1: number of cues shown. */
                        _n('%1$d cue', '%1$d cues', visible.length, 'iarf-network'),
                        visible.length,
                    )}
                </span>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto px-4 pb-4 sm:px-6">
                <div className="mx-auto max-w-7xl space-y-3">
                    {visible
                        .slice(currentPage * 30, (currentPage + 1) * 30)
                        .map(({ cue, index }) => (
                            <article
                                key={index}
                                className="rounded-xl border border-gray-200 bg-white p-3 sm:p-4"
                            >
                                <div className="mb-2 font-mono text-xs text-gray-500">
                                    #{index + 1} · {timestamp(cue.start)} → {timestamp(cue.end)}
                                </div>
                                <div className="grid gap-3 md:grid-cols-2">
                                    <div>
                                        <p className="mb-1 text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                            {sprintf(
                                                /* translators: 1: source language code. */
                                                __('Source · %1$s', 'iarf-network'),
                                                snapshot.source_language,
                                            )}
                                            {!sourceMode && snapshot.timing_mode === 'independent'
                                                ? __(' (overlapping reference)', 'iarf-network')
                                                : ''}
                                        </p>
                                        <p
                                            lang={snapshot.source_language}
                                            dir={languageDirection(snapshot.source_language)}
                                            className="m-0 whitespace-pre-wrap text-sm leading-6"
                                        >
                                            {references[index] ||
                                                __('No overlapping source cue', 'iarf-network')}
                                        </p>
                                    </div>
                                    <label className="text-[11px] font-bold uppercase tracking-wide text-indigo-700">
                                        {sourceMode
                                            ? __('Corrected source', 'iarf-network')
                                            : sprintf(
                                                  /* translators: 1: target language code. */
                                                  __('Translation · %1$s', 'iarf-network'),
                                                  identity.language,
                                              )}
                                        <textarea
                                            lang={identity.language}
                                            dir={languageDirection(identity.language)}
                                            aria-label={sprintf(
                                                /* translators: 1: cue number. */
                                                __('Subtitle cue %1$d', 'iarf-network'),
                                                index + 1,
                                            )}
                                            value={cue.text}
                                            disabled={!editable}
                                            onChange={(event) => edit(index, event.target.value)}
                                            rows={Math.max(
                                                2,
                                                Math.min(6, cue.text.split('\n').length),
                                            )}
                                            className="mt-1 block w-full resize-y rounded-lg border border-gray-300 bg-white p-2 text-sm font-normal normal-case leading-6 tracking-normal text-gray-900 focus:border-indigo-500 disabled:bg-gray-50"
                                        />
                                    </label>
                                </div>
                            </article>
                        ))}
                </div>
            </div>
            <footer className="flex items-center justify-center gap-4 border-t border-gray-200 bg-white p-3">
                <button
                    type="button"
                    disabled={currentPage === 0}
                    onClick={() => setPage((value) => Math.max(0, value - 1))}
                    className="rounded border border-gray-300 px-3 py-1 text-sm disabled:opacity-40"
                >
                    {__('Previous cues', 'iarf-network')}
                </button>
                <span className="text-xs text-gray-600">
                    {sprintf(
                        /* translators: 1: current page, 2: total pages. */
                        __('Page %1$d of %2$d', 'iarf-network'),
                        currentPage + 1,
                        pages,
                    )}
                </span>
                <button
                    type="button"
                    disabled={currentPage + 1 >= pages}
                    onClick={() => setPage((value) => value + 1)}
                    className="rounded border border-gray-300 px-3 py-1 text-sm disabled:opacity-40"
                >
                    {__('Next cues', 'iarf-network')}
                </button>
            </footer>
        </>
    );
}
