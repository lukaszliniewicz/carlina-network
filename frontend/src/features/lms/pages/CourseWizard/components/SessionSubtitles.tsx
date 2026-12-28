import { useEffect, useId, useRef, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { deleteCourseMediaTrack, getCourseMediaTracks, uploadCourseMediaFile } from '@/api';
import type { CourseMediaTrack } from '@/types';
import { readyEditorSource } from '../courseEditorMedia';
import { confirmDialog } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import Icon from '@/shared/components/Icon';
import Heading from '@/shared/components/ui/Heading';
import { NETWORK_QUERY_STALE_TIME, NETWORK_QUERY_GC_TIME } from '@/shared/query/networkQueryPolicy';
import { interfaceLocale } from '@/shared/i18n';
import { recordingLabel } from './recordingLabel';
import { __, sprintf } from '@/shared/i18n/wordpress';

type Props = {
    courseId: number;
    entityId: number;
    sourceLanguage: string;
    languages: Array<{ code: string; name: string }>;
    expectedRevision: number;
    onRevision: (revision: number) => void;
    onBusyChange: (busy: boolean) => void;
    disabled?: boolean;
};
const roleOf = (track: CourseMediaTrack) => track.role;
const languageOf = (track: CourseMediaTrack) => track.language_code || 'und';
const timelineOf = (track: CourseMediaTrack) => track.timeline_group || 'original';
const languageLabel = (language: string) => {
    try {
        return (
            new Intl.DisplayNames([interfaceLocale, document.documentElement.lang || 'en'], {
                type: 'language',
            }).of(language) || language
        );
    } catch {
        return language;
    }
};

/** Uses the full working media graph, including subtitles added in Translations. */
export default function SessionSubtitles({
    courseId,
    entityId,
    sourceLanguage,
    languages,
    expectedRevision,
    onRevision,
    onBusyChange,
    disabled = false,
}: Props) {
    const id = useId();
    const queryClient = useQueryClient();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [adding, setAdding] = useState(false);
    const [language, setLanguage] = useState(sourceLanguage);
    const [selectedTimeline, setSelectedTimeline] = useState('');
    const [progress, setProgress] = useState(0);
    const operationRef = useRef(false);
    const revisionRef = useRef(expectedRevision);
    useEffect(() => {
        revisionRef.current = Math.max(revisionRef.current, expectedRevision);
    }, [expectedRevision]);
    const query = useQuery({
        queryKey: ['lms-course-media-tracks', courseId],
        queryFn: () => getCourseMediaTracks(courseId, { silent: true }),
        enabled: courseId > 0 && entityId > 0,
        retry: false,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
        // Shared cache key: sibling editors invalidate after each mutation, so
        // mounting another session must not force a refetch (and its timeout
        // toast). Failures stay actionable through the inline retry below.
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
    });
    const entityTracks = (query.data?.media_tracks || []).filter(
        (track) => track.entity_type === 'syllabus' && Number(track.entity_id) === entityId,
    );
    const subtitles = entityTracks.filter((track) => roleOf(track) === 'subtitle');
    const recordings = entityTracks.filter((track) =>
        ['main', 'dub'].includes(roleOf(track) || ''),
    );
    const timelines = Array.from(new Set([...recordings, ...subtitles].map(timelineOf)));
    const defaultRecording =
        recordings.find((track) => roleOf(track) === 'main' && track.is_default) ||
        recordings.find((track) => roleOf(track) === 'main') ||
        recordings[0];
    // A stored timeline choice can go stale when its recording is removed or
    // replaced with a recut; fall back to the current default instead of
    // filing new subtitles under a vanished timeline.
    const timeline =
        selectedTimeline && timelines.includes(selectedTimeline)
            ? selectedTimeline
            : defaultRecording
              ? timelineOf(defaultRecording)
              : timelines[0] || 'original';
    const blocked = disabled || busy || query.isFetching || query.isError;
    const acceptRevision = (revision: number) => {
        revisionRef.current = Math.max(revisionRef.current, revision);
        onRevision(revisionRef.current);
    };
    const refresh = async () => {
        await queryClient.invalidateQueries({ queryKey: ['lms-course-media-tracks', courseId] });
        void queryClient.invalidateQueries({ queryKey: ['lms-course'] });
    };
    const run = async (operation: () => Promise<void>) => {
        if (operationRef.current) return;
        operationRef.current = true;
        setBusy(true);
        onBusyChange(true);
        setError('');
        setNotice('');
        setProgress(0);
        try {
            await operation();
        } catch (failure) {
            setError(
                getApiErrorMessage(
                    failure,
                    __(
                        'Could not update subtitles. Reload the saved tracks before retrying.',
                        'iarf-network',
                    ),
                ),
            );
        } finally {
            operationRef.current = false;
            setBusy(false);
            onBusyChange(false);
        }
    };
    const upload = async (file: File, track?: CourseMediaTrack) =>
        run(async () => {
            const targetLanguage = track ? languageOf(track) : language.trim();
            if (!targetLanguage)
                throw new Error(__('Choose the subtitle language first.', 'iarf-network'));
            const targetTimeline = track ? timelineOf(track) : timeline;
            if (
                !track &&
                subtitles.some(
                    (row) =>
                        languageOf(row).toLowerCase() === targetLanguage.toLowerCase() &&
                        timelineOf(row) === targetTimeline,
                )
            ) {
                throw new Error(
                    __(
                        'Subtitles already exist for this language and recording. Use Replace on that row.',
                        'iarf-network',
                    ),
                );
            }
            const result = await uploadCourseMediaFile(
                courseId,
                file,
                {
                    entity_type: 'syllabus',
                    entity_id: entityId,
                    role: 'subtitle',
                    language: targetLanguage,
                    timeline_group: targetTimeline,
                    expected_revision: revisionRef.current,
                    ...(track?.id ? { track_id: Number(track.id) } : {}),
                },
                setProgress,
            );
            acceptRevision(result.content_revision);
            setAdding(false);
            await refresh();
            setNotice(
                track
                    ? sprintf(
                          __(
                              '%s subtitles replaced in the draft. Publish to update the participant view.',
                              'iarf-network',
                          ),
                          languageLabel(targetLanguage),
                      )
                    : sprintf(
                          __(
                              '%s subtitles added in the draft. Publish to update the participant view.',
                              'iarf-network',
                          ),
                          languageLabel(targetLanguage),
                      ),
            );
        });
    const remove = (track: CourseMediaTrack) =>
        run(async () => {
            if (
                !(await confirmDialog({
                    title: sprintf(
                        __('Remove %s subtitles?', 'iarf-network'),
                        languageLabel(languageOf(track)),
                    ),
                    message: __(
                        'Remove these subtitles from the course draft? The current published version stays available until you publish. Original files are retained.',
                        'iarf-network',
                    ),
                    confirmLabel: __('Remove subtitles', 'iarf-network'),
                    tone: 'danger',
                }))
            )
                return;
            const result = await deleteCourseMediaTrack(
                courseId,
                Number(track.id),
                revisionRef.current,
            );
            acceptRevision(Number(result.content_revision));
            await refresh();
            setNotice(
                __(
                    'Subtitles removed from the draft. Publish to update the participant view.',
                    'iarf-network',
                ),
            );
        });

    return (
        <section
            aria-labelledby={`${id}-heading`}
            className="min-w-0 rounded-xl border border-gray-200 bg-white p-4"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Heading
                    as="h5"
                    size="body"
                    weight="bold"
                    id={`${id}-heading`}
                    className="m-0 flex items-center gap-2 text-sm font-bold text-gray-800"
                >
                    <Icon name="closed-captioning" /> {__('Subtitles', 'iarf-network')}
                </Heading>
                {entityId > 0 && (
                    <button
                        type="button"
                        disabled={blocked}
                        aria-expanded={adding}
                        onClick={() => setAdding((open) => !open)}
                        className="rounded-lg border border-gray-200 px-3 py-2 text-xs font-bold text-primary disabled:opacity-50"
                    >
                        {adding ? __('Cancel', 'iarf-network') : __('Add language', 'iarf-network')}
                    </button>
                )}
            </div>
            <p className="mb-3 mt-1 text-xs text-gray-500">
                {__(
                    'Saved to the course draft. Publish when ready for participants to see changes.',
                    'iarf-network',
                )}
            </p>
            {!entityId ? (
                <p className="text-sm text-gray-500">
                    {__('Save this session before adding subtitles.', 'iarf-network')}
                </p>
            ) : query.isPending ? (
                <p role="status" className="text-sm text-gray-500">
                    {__('Loading subtitles…', 'iarf-network')}
                </p>
            ) : query.isError ? (
                <p role="alert" className="text-sm text-red-700">
                    {__('Subtitles could not be loaded.', 'iarf-network')}{' '}
                    <button
                        type="button"
                        onClick={() => void query.refetch()}
                        className="font-bold underline"
                    >
                        {__('Retry', 'iarf-network')}
                    </button>
                </p>
            ) : (
                <>
                    {subtitles.length ? (
                        <ul className="m-0 list-none space-y-2 p-0">
                            {subtitles.map((track) => {
                                const source = readyEditorSource(track);
                                const url = source?.source_url;
                                const name = source?.name || source?.title;
                                const label = languageLabel(languageOf(track));
                                return (
                                    <li
                                        key={track.id}
                                        className="flex min-w-0 flex-col items-stretch gap-3 sm:flex-row sm:items-center rounded-lg border border-gray-100 bg-gray-50 p-3"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <strong className="text-sm text-gray-900">
                                                {label}
                                            </strong>
                                            <span className="ml-2 text-xs text-gray-500">
                                                {languageOf(track)}
                                            </span>
                                            {name && (
                                                <p
                                                    className="m-0 truncate text-xs text-gray-600"
                                                    title={name}
                                                >
                                                    {name}
                                                </p>
                                            )}
                                            {(timelines.length > 1 ||
                                                (defaultRecording &&
                                                    timelineOf(track) !==
                                                        timelineOf(defaultRecording))) && (
                                                <p className="m-0 text-xs text-gray-500">
                                                    {__('Recording:', 'iarf-network')}{' '}
                                                    {recordingLabel(timelineOf(track), {
                                                        timelines,
                                                    })}
                                                </p>
                                            )}
                                            {track.readiness_status &&
                                                track.readiness_status !== 'ready' && (
                                                    <p className="m-0 text-xs text-amber-700">
                                                        {track.readiness_status.replaceAll(
                                                            '_',
                                                            ' ',
                                                        )}
                                                    </p>
                                                )}
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            {url && (
                                                <a
                                                    href={url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="rounded px-2 py-2 text-xs font-bold text-primary"
                                                    aria-label={sprintf(
                                                        __('View %s subtitles', 'iarf-network'),
                                                        label,
                                                    )}
                                                >
                                                    {__('View', 'iarf-network')}
                                                </a>
                                            )}
                                            <label
                                                className={`cursor-pointer rounded-lg border border-gray-200 bg-white focus-within:ring-2 focus-within:ring-primary px-3 py-2 text-xs font-bold text-primary ${blocked ? 'pointer-events-none opacity-50' : ''}`}
                                            >
                                                {__('Replace', 'iarf-network')}
                                                <input
                                                    aria-label={sprintf(
                                                        __('Replace %s subtitles', 'iarf-network'),
                                                        label,
                                                    )}
                                                    type="file"
                                                    accept=".vtt,.srt,text/vtt,application/x-subrip"
                                                    disabled={blocked}
                                                    className="sr-only"
                                                    onChange={(event) => {
                                                        const file = event.currentTarget.files?.[0];
                                                        event.currentTarget.value = '';
                                                        if (file) void upload(file, track);
                                                    }}
                                                />
                                            </label>
                                            <button
                                                type="button"
                                                disabled={blocked}
                                                onClick={() => void remove(track)}
                                                aria-label={sprintf(
                                                    __('Remove %s subtitles', 'iarf-network'),
                                                    label,
                                                )}
                                                className="rounded-lg px-2 py-2 text-xs font-bold text-red-600 disabled:opacity-50"
                                            >
                                                {__('Remove', 'iarf-network')}
                                            </button>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    ) : (
                        <p className="text-sm text-gray-500">
                            {__('No subtitles uploaded for this session yet.', 'iarf-network')}
                        </p>
                    )}
                    {adding && (
                        <fieldset
                            disabled={blocked}
                            className="mt-3 min-w-0 space-y-3 rounded-lg border border-blue-100 bg-blue-50/50 p-3"
                        >
                            <legend className="px-1 text-xs font-bold text-gray-700">
                                {__('Add subtitles', 'iarf-network')}
                            </legend>
                            <label className="block text-xs font-bold text-gray-700">
                                {__('Language', 'iarf-network')}
                                <select
                                    value={language}
                                    onChange={(event) => setLanguage(event.target.value)}
                                    className="mt-1 block w-full rounded-lg border border-gray-300 bg-white p-2 text-sm font-normal"
                                >
                                    {!languages.some((entry) => entry.code === sourceLanguage) && (
                                        <option value={sourceLanguage}>
                                            {languageLabel(sourceLanguage)}
                                        </option>
                                    )}
                                    {languages.map((entry) => (
                                        <option key={entry.code} value={entry.code}>
                                            {entry.name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            {timelines.length > 1 && (
                                <label className="block text-xs font-bold text-gray-700">
                                    {__('Recording', 'iarf-network')}
                                    <select
                                        value={timeline}
                                        onChange={(event) =>
                                            setSelectedTimeline(event.target.value)
                                        }
                                        className="mt-1 block w-full rounded-lg border border-gray-300 bg-white p-2 text-sm"
                                    >
                                        {timelines.map((value) => (
                                            <option key={value} value={value}>
                                                {recordingLabel(value, { timelines })}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            )}
                            <label className="block text-xs font-bold text-gray-700">
                                {__('VTT or SRT file', 'iarf-network')}
                                <input
                                    aria-label={__('Upload subtitles', 'iarf-network')}
                                    type="file"
                                    accept=".vtt,.srt,text/vtt,application/x-subrip"
                                    className="mt-1 block w-full min-w-0 text-xs font-normal"
                                    onChange={(event) => {
                                        const file = event.currentTarget.files?.[0];
                                        event.currentTarget.value = '';
                                        if (file) void upload(file);
                                    }}
                                />
                            </label>
                        </fieldset>
                    )}
                </>
            )}
            {busy && (
                <p role="status" className="mt-3 text-xs text-primary">
                    {progress
                        ? sprintf(__('Uploading subtitles… %s%%', 'iarf-network'), progress)
                        : __('Updating subtitles…', 'iarf-network')}
                </p>
            )}
            {notice && (
                <p role="status" className="mt-3 text-xs text-green-800">
                    {notice}
                </p>
            )}
            {error && (
                <p role="alert" className="mt-3 text-sm text-red-700">
                    {error}
                </p>
            )}
        </section>
    );
}
