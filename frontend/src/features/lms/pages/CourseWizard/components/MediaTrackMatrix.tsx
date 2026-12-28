import { networkShortName } from '@/shared/utils/networkIdentity';
import { useLmsConnections } from '@/features/lms/useLmsConnections';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    createCourseMediaTrack,
    updateCourseMediaTrack,
    deleteCourseMediaTrack,
    getCourseMediaTracks,
    linkCourseMediaYoutube,
    replaceCourseSourceSubtitleRevision,
} from '@/api';
import {
    forgetStartedUploads,
    hasStartedUpload,
    sendCourseMediaToYoutube,
    storeCourseMedia,
} from '../courseMediaTransfer';
import { assertSessionUploadReady } from '../sessionUploadPreflight';
import {
    saveYoutubeReceipt,
    youtubeReceiptKey,
    type PendingYoutubeUpload,
} from './youtubeUploadReceipt';
import {
    claimPendingYoutube,
    youtubeRefusedMessage,
    type YoutubeClaimOutcome,
} from './youtubeUploadClaim';
import YoutubeUploadNotice from './youtubeUploadNotice';
import { useYoutubeReceipt } from './useYoutubeReceipt';
import type {
    ContentLanguage,
    Course,
    CourseMediaSource,
    CourseMediaTrack,
    CourseMediaUploadContext,
    CourseMediaUploadResponse,
    CourseSourceSubtitleRevisionContext,
} from '@/types';
import { confirmDialog, toast } from '@/shared/feedback';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import Icon from '@/shared/components/Icon';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import { getApiErrorCode, getApiErrorMessage } from '@/shared/utils/errors';
import YouTubeMetadataFields from './YouTubeMetadataFields';
import { recordingLabel } from './recordingLabel';
import {
    normalizeYouTubeDescription,
    normalizeYouTubeTitle,
    youtubeDescriptionDefault,
} from './youtubeMetadata';
import { __, sprintf, _n } from '@/shared/i18n/wordpress';

type MediaRole = CourseMediaUploadContext['role'];
type ReadMediaRole = NonNullable<CourseMediaTrack['role']>;
const authoringRoles: MediaRole[] = ['main', 'dub', 'subtitle', 'transcript'];
type SourceMode = 'youtube' | 'file' | 'library';
type LanguageEntry = ContentLanguage | string;

type SubtitleCue = {
    start: number;
    end: number;
    text: string;
};

type SubtitlePairReview = {
    source: SubtitleCue[];
    target: SubtitleCue[];
    timingDifferences: number;
};

interface CourseRevisionResult {
    content_revision?: number;
    revision?: number;
}

const roleOf = (track: CourseMediaTrack): ReadMediaRole | undefined => track.role;
const languageOf = (track: CourseMediaTrack) => track.language_code || 'und';
const codeOf = (entry: LanguageEntry) =>
    typeof entry === 'string' ? entry : entry.language_code || entry.language || entry.code || '';
const nameOf = (entry: LanguageEntry) =>
    typeof entry === 'string'
        ? entry
        : entry.native_name || entry.english_name || entry.label || codeOf(entry);

/** Labels for each kind of media. A function, so the text follows the page language when shown. */
const roleMeta = (): Record<
    ReadMediaRole,
    {
        label: string;
        shortLabel: string;
        icon: string;
        help: string;
        savedMessage: string;
        addLabel: string;
        removeLabel: string;
        removeTitle: string;
    }
> => ({
    main: {
        label: __('Original recording', 'iarf-network'),
        shortLabel: __('Original', 'iarf-network'),
        icon: 'video',
        help: __(
            'The source-language recording. YouTube is recommended for normal playback.',
            'iarf-network',
        ),
        savedMessage: __('Original recording saved to draft.', 'iarf-network'),
        addLabel: __('Add original', 'iarf-network'),
        removeLabel: __('Remove original recording', 'iarf-network'),
        removeTitle: __('Remove original recording?', 'iarf-network'),
    },
    dub: {
        label: __('Dubbed recording', 'iarf-network'),
        shortLabel: __('Dub', 'iarf-network'),
        icon: 'audio-description',
        help: __(
            'Translated audio for the source recording. Use alternate audio for the same video/timing, or a separate video when the edit differs.',
            'iarf-network',
        ),
        savedMessage: __('Dubbed recording saved to draft.', 'iarf-network'),
        addLabel: __('Add dub', 'iarf-network'),
        removeLabel: __('Remove dubbed recording', 'iarf-network'),
        removeTitle: __('Remove dubbed recording?', 'iarf-network'),
    },
    subtitle: {
        label: __('Subtitles', 'iarf-network'),
        shortLabel: __('Subtitles', 'iarf-network'),
        icon: 'closed-captioning',
        help: __(
            'Upload UTF-8 WebVTT or SRT. SRT is converted to canonical WebVTT automatically.',
            'iarf-network',
        ),
        savedMessage: __('Subtitles saved to draft.', 'iarf-network'),
        addLabel: __('Add subtitles', 'iarf-network'),
        removeLabel: __('Remove subtitles', 'iarf-network'),
        removeTitle: __('Remove subtitles?', 'iarf-network'),
    },
    transcript: {
        label: __('Transcript', 'iarf-network'),
        shortLabel: __('Transcript', 'iarf-network'),
        icon: 'file-text',
        help: __('A readable transcript for this recording and timeline.', 'iarf-network'),
        savedMessage: __('Transcript saved to draft.', 'iarf-network'),
        addLabel: __('Add transcript', 'iarf-network'),
        removeLabel: __('Remove transcript', 'iarf-network'),
        removeTitle: __('Remove transcript?', 'iarf-network'),
    },
    translated_document: {
        label: __('Translated material', 'iarf-network'),
        shortLabel: __('Document', 'iarf-network'),
        icon: 'file',
        help: __(
            'Add new document translations as separate Library items, then select them as document alternatives. This existing document is retained for review.',
            'iarf-network',
        ),
        savedMessage: __('Translated material saved to draft.', 'iarf-network'),
        addLabel: __('Add document', 'iarf-network'),
        removeLabel: __('Remove translated material', 'iarf-network'),
        removeTitle: __('Remove translated material?', 'iarf-network'),
    },
});

const providerLabel = (source: CourseMediaSource) => {
    const provider = source.provider || '';
    if (provider === 'youtube') return 'YouTube';
    if (provider === 'google_drive') return __('Google Drive', 'iarf-network');
    if (['local', 'media_library_id', 'file'].includes(provider))
        return __('Library file', 'iarf-network');
    return provider || __('Library source', 'iarf-network');
};

const youtubeIdFrom = (value: string) => {
    const trimmed = value.trim();
    if (/^[A-Za-z0-9_-]{11}$/.test(trimmed)) return trimmed;
    try {
        const url = new URL(trimmed);
        const candidate = url.hostname.includes('youtu.be')
            ? url.pathname.split('/').filter(Boolean)[0]
            : url.searchParams.get('v') ||
              url.pathname.match(/\/(?:embed|shorts|live)\/([A-Za-z0-9_-]{11})/)?.[1];
        return candidate && /^[A-Za-z0-9_-]{11}$/.test(candidate) ? candidate : '';
    } catch {
        return '';
    }
};

const subtitleTimeInSeconds = (value: string) => {
    const parts = value.trim().replace(',', '.').split(':').map(Number);
    if (parts.some(Number.isNaN)) return Number.NaN;
    if (parts.length === 3) return parts[0] * 3600 + parts[1] * 60 + parts[2];
    if (parts.length === 2) return parts[0] * 60 + parts[1];
    return parts[0];
};

const parseSubtitleCues = (value: string): SubtitleCue[] =>
    value
        .replace(/^\uFEFF/, '')
        .replace(/\r\n?/g, '\n')
        .split(/\n{2,}/)
        .flatMap((block) => {
            const lines = block
                .split('\n')
                .map((line) => line.trim())
                .filter(Boolean);
            const timingIndex = lines.findIndex((line) => line.includes('-->'));
            if (timingIndex < 0) return [];
            const [startValue = '', endValueWithSettings = ''] = lines[timingIndex].split('-->');
            const endValue = endValueWithSettings.trim().split(/\s+/)[0];
            const start = subtitleTimeInSeconds(startValue);
            const end = subtitleTimeInSeconds(endValue);
            if (!Number.isFinite(start) || !Number.isFinite(end)) return [];
            return [
                {
                    start,
                    end,
                    text: lines
                        .slice(timingIndex + 1)
                        .join(' ')
                        .replace(/<[^>]+>/g, '')
                        .trim(),
                },
            ];
        });

const formatSubtitleTime = (seconds: number) => {
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remaining = (seconds % 60).toFixed(1).padStart(4, '0');
    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}:${remaining}`;
};

interface MediaTrackMatrixProps {
    course: Course;
    entityType: 'course' | 'syllabus' | 'attachment';
    entityId?: number;
    expectedRevision: number;
    onRevisionChange: (revision: number) => void;
    defaultLanguage?: string;
    languages?: LanguageEntry[];
    entityTitle?: string;
    entityDescription?: string;
    /** Generic media administration remains manager-only. */
    canManageMedia?: boolean;
    initialRole?: MediaRole;
    onBusyChange?: (busy: boolean) => void;
    sourceSubtitleRevisions?: CourseSourceSubtitleRevisionContext[];
    sourceSubtitleTargetLanguage?: string;
    sourceSubtitleTargetLanguages?: string[];
}

/** One retry key for each source and chosen file, so an unchanged retry is the same request. */
const sourceSubtitleRetryKey = (sourceId: number | string, file: File) =>
    `${sourceId}:${file.name}:${file.size}:${file.lastModified}`;

const createSourceSubtitleIdempotencyKey = () => {
    if (typeof globalThis.crypto?.getRandomValues !== 'function') {
        throw new Error(__('Secure subtitle retry-key generation is unavailable.', 'iarf-network'));
    }
    const bytes = new Uint8Array(32);
    globalThis.crypto.getRandomValues(bytes);
    return btoa(String.fromCharCode(...bytes))
        .replaceAll('+', '-')
        .replaceAll('/', '_')
        .replaceAll('=', '');
};

export default function MediaTrackMatrix({
    course,
    entityType,
    entityId,
    expectedRevision,
    onRevisionChange,
    defaultLanguage,
    languages = [],
    entityTitle,
    entityDescription,
    canManageMedia = true,
    initialRole = 'dub',
    onBusyChange,
    sourceSubtitleRevisions = course.source_subtitle_revisions || [],
    sourceSubtitleTargetLanguage = '',
    sourceSubtitleTargetLanguages = [],
}: MediaTrackMatrixProps) {
    const queryClient = useQueryClient();
    const revisionCourseIdRef = useRef(String(course.id));
    const acceptedRevisionRef = useRef(Number(expectedRevision || 0));
    const fileInputRef = useRef<HTMLInputElement>(null);
    const sourceSubtitleInputRef = useRef<HTMLInputElement>(null);
    const [composerOpen, setComposerOpen] = useState(false);
    const [replacingTrack, setReplacingTrack] = useState<CourseMediaTrack | null>(null);
    const [sameTiming, setSameTiming] = useState(false);
    const [uploadError, setUploadError] = useState('');
    const [mediaNotice, setMediaNotice] = useState('');
    const [sourceMode, setSourceMode] = useState<SourceMode>('youtube');
    const [file, setFile] = useState<File | null>(null);
    const [sourceSubtitleFile, setSourceSubtitleFile] = useState<File | null>(null);
    const [subtitlePairReview, setSubtitlePairReview] = useState<SubtitlePairReview | null>(null);
    const [youtubeValue, setYoutubeValue] = useState('');
    const [youtubeTitle, setYoutubeTitle] = useState('');
    const [youtubeDescription, setYoutubeDescription] = useState('');
    const [uploadProgress, setUploadProgress] = useState(0);
    const [youtubeProcessing, setYoutubeProcessing] = useState(false);
    const pendingKey = youtubeReceiptKey(Number(course.id), entityType, Number(entityId));
    const pendingYoutube = useYoutubeReceipt(pendingKey);
    const rememberYoutube = (receipt: PendingYoutubeUpload | null) => {
        const saved = saveYoutubeReceipt(pendingKey, receipt);
        if (!saved && receipt)
            toast.info(
                __(
                    'Keep this page open until YouTube finishes processing; this browser could not save the upload receipt.',
                    'iarf-network',
                ),
            );
    };
    const [publishFileToYoutube, setPublishFileToYoutube] = useState(false);
    const [sourceSubtitleReplacementFiles, setSourceSubtitleReplacementFiles] = useState<
        Record<number, File | null>
    >({});
    const [sourceSubtitleReplaceProgress, setSourceSubtitleReplaceProgress] = useState(0);
    const sourceSubtitleRetryKeysRef = useRef<Record<string, string>>({});
    const { data: response } = useQuery({
        queryKey: ['lms-course-media-tracks', course.id],
        queryFn: () => getCourseMediaTracks(course.id),
        enabled: canManageMedia,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const allTracks = response?.media_tracks || course.media_tracks || [];
    const tracks = allTracks.filter(
        (track) => track.entity_type === entityType && Number(track.entity_id) === Number(entityId),
    );
    const sourceLanguage = course.source_language || 'en';
    const canonicalTrack =
        tracks.find(
            (track) =>
                roleOf(track) === 'main' &&
                languageOf(track) === sourceLanguage &&
                track.is_default,
        ) ||
        tracks.find((track) => roleOf(track) === 'main' && languageOf(track) === sourceLanguage) ||
        tracks.find(
            (track) => roleOf(track) === 'subtitle' && languageOf(track) === sourceLanguage,
        ) ||
        tracks.find((track) => roleOf(track) === 'subtitle');
    const canonicalTimeline = canonicalTrack?.timeline_group || 'original';
    const [draft, setDraft] = useState({
        role: initialRole as MediaRole,
        dub_mode: 'alternate_audio' as 'alternate_audio' | 'separate_video',
        language: defaultLanguage || '',
        timeline_group: canonicalTimeline,
        different_timing: false,
        library_version_id: '',
    });

    const sourceSubtitleRows = useMemo(
        () =>
            sourceSubtitleRevisions.filter(
                (row) =>
                    row.entity_type === entityType && Number(row.entity_id) === Number(entityId),
            ),
        [entityId, entityType, sourceSubtitleRevisions],
    );
    const canReplaceSourceSubtitles = Boolean(
        sourceSubtitleTargetLanguage &&
        sourceSubtitleTargetLanguages.includes(sourceSubtitleTargetLanguage) &&
        sourceSubtitleRows.length,
    );
    const videoTimelines = useMemo(
        () =>
            Array.from(
                new Set([
                    canonicalTimeline,
                    // Retained subtitles keep a timeline selectable after its video is detached.
                    ...tracks
                        .filter((track) =>
                            ['main', 'dub', 'subtitle'].includes(roleOf(track) || ''),
                        )
                        .map((track) => track.timeline_group || canonicalTimeline),
                ]),
            ),
        [canonicalTimeline, tracks],
    );

    useEffect(() => {
        if (draft.role !== 'subtitle' || sourceMode !== 'file' || !sourceSubtitleFile || !file) {
            return;
        }
        let cancelled = false;
        Promise.all([sourceSubtitleFile.text(), file.text()])
            .then(([sourceText, targetText]) => {
                if (cancelled) return;
                const source = parseSubtitleCues(sourceText);
                const target = parseSubtitleCues(targetText);
                const timingDifferences =
                    Math.max(source.length, target.length) -
                    source.reduce((matching, cue, index) => {
                        const translatedCue = target[index];
                        return (
                            matching +
                            (translatedCue &&
                            Math.abs(cue.start - translatedCue.start) <= 0.5 &&
                            Math.abs(cue.end - translatedCue.end) <= 0.5
                                ? 1
                                : 0)
                        );
                    }, 0);
                setSubtitlePairReview({ source, target, timingDifferences });
            })
            .catch(() => {
                if (!cancelled)
                    setSubtitlePairReview({ source: [], target: [], timingDifferences: 0 });
            });
        return () => {
            cancelled = true;
        };
    }, [draft.role, file, sourceMode, sourceSubtitleFile]);

    const acceptRevision = useCallback(
        (result: number | CourseRevisionResult) => {
            const next = Number(
                typeof result === 'number'
                    ? result
                    : result?.content_revision || result?.revision || 0,
            );
            if (
                !next ||
                revisionCourseIdRef.current !== String(course.id) ||
                next <= acceptedRevisionRef.current
            )
                return;
            acceptedRevisionRef.current = next;
            onRevisionChange(next);
        },
        [course.id, onRevisionChange],
    );

    useEffect(() => {
        const courseKey = String(course.id);
        if (revisionCourseIdRef.current !== courseKey) {
            revisionCourseIdRef.current = courseKey;
            acceptedRevisionRef.current = Number(expectedRevision || 0);
            return;
        }
        if (Number(expectedRevision || 0) > acceptedRevisionRef.current)
            acceptedRevisionRef.current = Number(expectedRevision);
    }, [course.id, expectedRevision]);

    useEffect(() => {
        if (response) acceptRevision(response);
    }, [acceptRevision, response]);

    const recutTimelineFor = (language: string) =>
        `recut-${language.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
    const youtubeTitleFor = (role: MediaRole, language: string) =>
        normalizeYouTubeTitle(
            `${entityTitle || course.title}${role === 'dub' ? ` — ${language.toUpperCase()} dub` : ''}`,
        );
    const youtubeDescriptionFor = () =>
        youtubeDescriptionDefault(entityDescription || course.description || '');

    const changeRole = (role: MediaRole) => {
        clearChosenFiles();
        const isVideo = ['main', 'dub'].includes(role);
        setSourceMode((current) =>
            isVideo
                ? current === 'library'
                    ? current
                    : 'youtube'
                : current === 'youtube'
                  ? 'file'
                  : current,
        );
        setDraft((current) => {
            if (role === 'main') {
                return {
                    ...current,
                    role,
                    language: course.source_language || current.language || 'en',
                    timeline_group: canonicalTimeline,
                    different_timing: false,
                };
            }
            if (role === 'dub') {
                const language =
                    current.language || defaultLanguage || course.source_language || 'en';
                return {
                    ...current,
                    role,
                    dub_mode: 'alternate_audio',
                    language,
                    timeline_group: canonicalTimeline,
                    different_timing: false,
                };
            }
            return {
                ...current,
                role,
                timeline_group: videoTimelines.includes(current.timeline_group)
                    ? current.timeline_group
                    : canonicalTimeline,
            };
        });
        setYoutubeTitle(
            youtubeTitleFor(
                role,
                draft.language || defaultLanguage || course.source_language || 'en',
            ),
        );
    };

    const changeLanguage = (language: string) => {
        setDraft((current) => ({
            ...current,
            language,
            timeline_group:
                current.role === 'dub' && current.different_timing
                    ? recutTimelineFor(language)
                    : current.timeline_group,
        }));
    };

    const invalidate = () => {
        queryClient.invalidateQueries({ queryKey: ['lms-course-media-tracks', course.id] });
        queryClient.invalidateQueries({ queryKey: ['lms-course'] });
    };
    // A file belongs to the source and recording type it was picked for. Changing either
    // clears it, so the field and the Add button never disagree about what will be sent.
    const clearChosenFiles = () => {
        setFile(null);
        setSourceSubtitleFile(null);
        setSubtitlePairReview(null);
        if (fileInputRef.current) fileInputRef.current.value = '';
        if (sourceSubtitleInputRef.current) sourceSubtitleInputRef.current.value = '';
    };
    const resetComposer = () => {
        setUploadError('');
        setReplacingTrack(null);
        setSameTiming(false);
        setFile(null);
        setSourceSubtitleFile(null);
        setSubtitlePairReview(null);
        setYoutubeValue('');
        setYoutubeTitle('');
        setYoutubeDescription('');
        setUploadProgress(0);
        setPublishFileToYoutube(false);
        setDraft((current) => ({ ...current, library_version_id: '' }));
        if (fileInputRef.current) fileInputRef.current.value = '';
        if (sourceSubtitleInputRef.current) sourceSubtitleInputRef.current.value = '';
    };

    // A send still running when this editor goes away is cancelled, so a file does not keep
    // going up unseen. While a send runs, closing the editor asks first.
    const uploadAbortRef = useRef<AbortController | null>(null);
    useEffect(() => () => uploadAbortRef.current?.abort(), []);
    const uploadMutation = useMutation({
        onMutate: () => {
            setUploadError('');
            setMediaNotice('');
            return { scope: pendingKey, sentFile: file };
        },
        mutationFn: async () => {
            const upload = new AbortController();
            uploadAbortRef.current = upload;
            if (!entityId)
                throw new Error(
                    __('Select saved course content before adding media.', 'iarf-network'),
                );
            if (replacingTrack && !sameTiming)
                throw new Error(
                    __(
                        'Confirm that the replacement has the same edit and timing.',
                        'iarf-network',
                    ),
                );
            let revision = Number(acceptedRevisionRef.current || expectedRevision || 0);
            if (!revision)
                throw new Error(
                    __('Reload the course to obtain its current revision.', 'iarf-network'),
                );
            const context = (
                trackId = replacingTrack ? Number(replacingTrack.id) : undefined,
                replaceSources = Boolean(replacingTrack),
            ): CourseMediaUploadContext => ({
                entity_type: entityType,
                entity_id: Number(entityId),
                role: draft.role,
                ...(draft.role === 'dub' ? { dub_mode: draft.dub_mode } : {}),
                language: draft.language,
                timeline_group: draft.timeline_group || canonicalTimeline,
                expected_revision: revision,
                ...(trackId ? { track_id: trackId } : {}),
                ...(replaceSources ? { replace_sources: true, same_timing: true } : {}),
            });
            const accept = (result: CourseMediaUploadResponse) => {
                revision = Math.max(revision, Number(result.content_revision || 0));
                acceptRevision(result);
                return Number(result.media_track?.id || 0) || undefined;
            };

            if (sourceMode === 'library') {
                const payload = {
                    ...context(),
                    label: replacingTrack?.label || '',
                    is_default: replacingTrack ? Boolean(replacingTrack.is_default) : true,
                    sort_order: replacingTrack?.sort_order || 0,
                    source_hash: replacingTrack?.source_hash || '',
                    ...(replacingTrack?.announce_on_publish !== undefined
                        ? { announce_on_publish: replacingTrack.announce_on_publish }
                        : {}),
                    readiness_status: 'ready',
                    sources: [
                        {
                            library_version_id: Number(draft.library_version_id),
                            readiness_status: 'ready',
                            is_default: true,
                        },
                    ],
                };
                const result = replacingTrack
                    ? await updateCourseMediaTrack(course.id, Number(replacingTrack.id), payload)
                    : await createCourseMediaTrack(course.id, payload);
                acceptRevision(result);
                return result;
            }

            if (sourceMode === 'youtube') {
                const providerRef = youtubeIdFrom(youtubeValue);
                if (!providerRef)
                    throw new Error(
                        __('Enter a valid YouTube URL or 11-character video ID.', 'iarf-network'),
                    );
                const result = await linkCourseMediaYoutube(course.id, {
                    ...context(),
                    provider_ref: providerRef,
                    title: normalizeYouTubeTitle(
                        youtubeTitle,
                        youtubeTitleFor(draft.role, draft.language),
                    ),
                });
                accept(result);
                return result;
            }

            if (!file) throw new Error(__('Choose a file to upload.', 'iarf-network'));
            if (pendingYoutube && publishFileToYoutube)
                throw new Error(
                    __(
                        'Check or discard the pending YouTube upload for this session before starting another one.',
                        'iarf-network',
                    ),
                );
            if (entityType === 'syllabus' && ['main', 'dub', 'subtitle'].includes(draft.role)) {
                await assertSessionUploadReady({
                    courseId: Number(course.id),
                    revision,
                    syllabusId: Number(entityId),
                    file,
                    role: draft.role as 'main' | 'dub' | 'subtitle',
                    language: draft.language,
                    timelineGroup: draft.timeline_group || canonicalTimeline,
                    ...(draft.role === 'dub' ? { dubMode: draft.dub_mode } : {}),
                });
            }
            const stored = await storeCourseMedia({
                courseId: course.id,
                file,
                context,
                accept,
                signal: upload.signal,
                onProgress: setUploadProgress,
            });
            let trackId = accept(stored);

            if (
                publishFileToYoutube &&
                (draft.role === 'main' ||
                    (draft.role === 'dub' && draft.dub_mode === 'separate_video'))
            ) {
                const video = await sendCourseMediaToYoutube(
                    {
                        courseId: course.id,
                        file,
                        context: (id = trackId) => context(id, false),
                        accept,
                        signal: upload.signal,
                        onProgress: setUploadProgress,
                    },
                    {
                        title: normalizeYouTubeTitle(
                            youtubeTitle,
                            youtubeTitleFor(draft.role, draft.language),
                        ),
                        description: normalizeYouTubeDescription(youtubeDescription),
                    },
                );
                trackId = video.trackId;
                const receipt: PendingYoutubeUpload = {
                    ...context(trackId, false),
                    course_id: Number(course.id),
                    library_version_id: video.staged.library_version_id,
                    provider_ref: video.videoId,
                };
                rememberYoutube(receipt);
                setYoutubeProcessing(true);
                let outcome: YoutubeClaimOutcome;
                try {
                    outcome = await claimPendingYoutube(receipt);
                } finally {
                    setYoutubeProcessing(false);
                }
                if (outcome.state === 'refused') {
                    rememberYoutube({ ...receipt, refused: true });
                    throw new Error(youtubeRefusedMessage());
                }
                if (outcome.state === 'claimed') {
                    rememberYoutube(null);
                    accept(outcome.response);
                    return outcome.response;
                }
                // Still processing: the recording is in the draft, and the notice checks the video again.
                return video.staged;
            }
            return stored;
        },
        onSuccess: (_result, _variables, mutationContext) => {
            invalidate();
            if (mutationContext?.sentFile)
                forgetStartedUploads(course.id, mutationContext.sentFile);
            if (mutationContext?.scope !== pendingKey) return;
            const replaced = Boolean(replacingTrack);
            resetComposer();
            setComposerOpen(false);
            setMediaNotice(
                replaced
                    ? __(
                          'Recording replaced in the draft. Publish the course changes when ready.',
                          'iarf-network',
                      )
                    : roleMeta()[draft.role].savedMessage,
            );
        },
        onError: (error: unknown, _variables, mutationContext) => {
            invalidate();
            if (mutationContext?.scope !== pendingKey) return;
            const canGoOn =
                mutationContext?.sentFile && hasStartedUpload(course.id, mutationContext.sentFile);
            const goOn = canGoOn
                ? __('Add the same file again to go on from where it stopped.', 'iarf-network')
                : '';
            // Stopped here, or by closing the editor: not a failure to report.
            if (axios.isCancel(error)) {
                setMediaNotice(`${__('Upload stopped.', 'iarf-network')} ${goOn}`.trim());
                return;
            }
            const problem = getApiErrorMessage(
                error,
                __(
                    'Could not save media. Your entries are still here; reload the latest course before retrying a conflict.',
                    'iarf-network',
                ),
            );
            setUploadError(`${problem} ${goOn}`.trim());
        },
    });

    const deleteMutation = useMutation({
        mutationFn: (track: CourseMediaTrack) =>
            deleteCourseMediaTrack(course.id, Number(track.id), acceptedRevisionRef.current),
        onSuccess: (result) => {
            acceptRevision(result);
            forgetStartedUploads(course.id);
            invalidate();
            toast.success(
                __(
                    'Media track detached. The Library and remote provider files were kept.',
                    'iarf-network',
                ),
            );
        },
        onError: (error: unknown) =>
            toast.error(
                getApiErrorMessage(error, __('Could not remove media track.', 'iarf-network')),
            ),
    });

    const replaceSourceSubtitleMutation = useMutation({
        mutationFn: async ({
            row,
            file,
        }: {
            row: CourseSourceSubtitleRevisionContext;
            file: File;
        }) => {
            const revision = Number(acceptedRevisionRef.current || expectedRevision || 0);
            if (!revision)
                throw new Error(
                    __('Reload the course before replacing a source subtitle.', 'iarf-network'),
                );
            if (
                !sourceSubtitleTargetLanguage ||
                !sourceSubtitleTargetLanguages.includes(sourceSubtitleTargetLanguage)
            ) {
                throw new Error(
                    __('Choose a language with source-subtitle access first.', 'iarf-network'),
                );
            }
            const retryKey = sourceSubtitleRetryKey(row.source_id, file);
            const idempotencyKey =
                sourceSubtitleRetryKeysRef.current[retryKey] ||
                (sourceSubtitleRetryKeysRef.current[retryKey] =
                    createSourceSubtitleIdempotencyKey());
            return replaceCourseSourceSubtitleRevision(
                course.id,
                file,
                {
                    target_language: sourceSubtitleTargetLanguage,
                    track_id: row.track_id,
                    source_id: row.source_id,
                    expected_revision: revision,
                    expected_library_version_id: row.expected_library_version_id,
                    expected_source_hash: row.expected_source_hash,
                },
                idempotencyKey,
                setSourceSubtitleReplaceProgress,
            );
        },
        onSuccess: (result, variables) => {
            acceptRevision(result);
            setSourceSubtitleReplacementFiles((current) => ({
                ...current,
                [variables.row.source_id]: null,
            }));
            setSourceSubtitleReplaceProgress(0);
            invalidate();
            toast.success(
                result.idempotent
                    ? __('Source subtitle replacement recovered.', 'iarf-network')
                    : __(
                          'Source subtitle replaced. Bound target subtitle drafts now need review.',
                          'iarf-network',
                      ),
            );
        },
        onError: (error: unknown, { row, file }) => {
            // The earlier try with this key was cancelled, so the next one is a new request.
            if (getApiErrorCode(error) === 'source_subtitle_previously_cancelled')
                delete sourceSubtitleRetryKeysRef.current[
                    sourceSubtitleRetryKey(row.source_id, file)
                ];
            setSourceSubtitleReplaceProgress(0);
            toast.error(
                getApiErrorMessage(
                    error,
                    __(
                        'Could not replace the source subtitle. Reload after a conflict, or retry the same file if reconciliation is pending.',
                        'iarf-network',
                    ),
                ),
            );
        },
    });

    const removeTrack = async (track: CourseMediaTrack) => {
        const pendingForTrack =
            pendingYoutube && String(pendingYoutube.track_id) === String(track.id)
                ? pendingYoutube
                : null;
        if (
            !(await confirmDialog({
                title: track.role
                    ? roleMeta()[track.role].removeTitle
                    : __('Remove media?', 'iarf-network'),
                message: pendingForTrack
                    ? __(
                          'This detaches it from the course. The Library version, YouTube video, and Drive file are not deleted. Its pending YouTube upload is discarded too.',
                          'iarf-network',
                      )
                    : __(
                          'This detaches it from the course. The Library version, YouTube video, and Drive file are not deleted.',
                          'iarf-network',
                      ),
                confirmLabel: __('Detach media', 'iarf-network'),
                tone: 'danger',
            }))
        )
            return;
        // A delete must not leave the replace composer pointing at a detached
        // track; retained same-timeline subtitles stay listed for the corrected dub.
        if (replacingTrack && String(replacingTrack.id) === String(track.id)) {
            resetComposer();
            setComposerOpen(false);
        }
        deleteMutation.mutate(track, {
            onSuccess: () => {
                if (pendingForTrack) rememberYoutube(null);
            },
        });
    };

    const busy =
        uploadMutation.isPending ||
        deleteMutation.isPending ||
        replaceSourceSubtitleMutation.isPending;
    useEffect(() => {
        onBusyChange?.(busy);
    }, [busy, onBusyChange]);
    // Leaving the page would stop a file that is still being sent; the browser's own prompt
    // is not enough to say what is at stake.
    useUnsavedWork(busy, {
        confirmLeave: () =>
            confirmDialog({
                title: __('Leave while the media is being saved?', 'iarf-network'),
                message: __(
                    'The file or change is still being sent. Leaving now may stop it.',
                    'iarf-network',
                ),
                confirmLabel: __('Leave anyway', 'iarf-network'),
                cancelLabel: __('Stay here', 'iarf-network'),
                tone: 'danger',
            }),
    });
    const isAlternateAudioDub = draft.role === 'dub' && draft.dub_mode === 'alternate_audio';
    const isStandaloneVideo =
        draft.role === 'main' || (draft.role === 'dub' && draft.dub_mode === 'separate_video');
    const supportsYouTubeLink = draft.role === 'main' || draft.role === 'dub';
    const connections = useLmsConnections();
    const sourceModes: Array<{ id: SourceMode; label: string; icon: string }> = [
        ...(supportsYouTubeLink
            ? [
                  {
                      id: 'youtube' as const,
                      label: __('YouTube link', 'iarf-network'),
                      icon: 'youtube',
                  },
              ]
            : []),
        ...(connections.library
            ? [
                  {
                      id: 'file' as const,
                      label:
                          draft.role === 'subtitle'
                              ? __('Upload VTT / SRT', 'iarf-network')
                              : __('Upload file', 'iarf-network'),
                      icon: 'cloud-arrow-up',
                  },
                  {
                      id: 'library' as const,
                      label: __('Existing Library version', 'iarf-network'),
                      icon: 'book',
                  },
              ]
            : []),
    ];

    if (!entityId)
        return (
            <p className="text-xs text-gray-500">
                {__('Select saved course content to manage its localized media.', 'iarf-network')}
            </p>
        );

    const sourceSubtitleReplacementPanel = canReplaceSourceSubtitles ? (
        <section
            className="rounded-xl border border-indigo-200 bg-indigo-50/50 p-4"
            aria-label={__('Replace canonical source subtitles', 'iarf-network')}
        >
            <div className="flex items-start gap-3">
                <span className="flex h-9 w-9 flex-none items-center justify-center rounded-lg bg-indigo-600 text-white">
                    <Icon name="closed-captioning" />
                </span>
                <div className="min-w-0">
                    <h3 className="text-sm font-bold text-indigo-950">
                        {__('Source subtitle revision', 'iarf-network')}
                    </h3>
                    <p className="mt-1 text-xs leading-5 text-indigo-900">
                        {__(
                            'Replace only the listed canonical source VTT/SRT files. This cannot alter course text, publication, recordings, providers, or other media settings. Existing translated subtitle drafts bound to the old cues are marked for review.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            </div>
            <div className="mt-4 space-y-3">
                {sourceSubtitleRows.map((row) => {
                    const file = sourceSubtitleReplacementFiles[row.source_id] || null;
                    const isPending =
                        replaceSourceSubtitleMutation.isPending &&
                        replaceSourceSubtitleMutation.variables?.row.source_id === row.source_id;
                    return (
                        <div
                            key={row.source_id}
                            className="rounded-lg border border-indigo-100 bg-white p-3"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                                <span className="font-bold text-gray-900">
                                    {sprintf(
                                        __('%s subtitles', 'iarf-network'),
                                        row.source_language.toUpperCase(),
                                    )}
                                </span>
                                <span className="rounded-full bg-gray-100 px-2 py-0.5 font-semibold text-gray-700">
                                    {recordingLabel(row.timeline_group || canonicalTimeline, {
                                        canonical: canonicalTimeline,
                                        timelines: videoTimelines,
                                    })}
                                </span>
                            </div>
                            <label className="mt-3 block text-[11px] font-bold uppercase tracking-wide text-gray-600">
                                {__('Replacement VTT or SRT', 'iarf-network')}
                                <input
                                    type="file"
                                    accept=".vtt,.srt,text/vtt,application/x-subrip,text/srt"
                                    onChange={(event) => {
                                        setSourceSubtitleReplacementFiles((current) => ({
                                            ...current,
                                            [row.source_id]: event.target.files?.[0] || null,
                                        }));
                                        if (file)
                                            delete sourceSubtitleRetryKeysRef.current[
                                                sourceSubtitleRetryKey(row.source_id, file)
                                            ];
                                    }}
                                    className="mt-1.5 block w-full cursor-pointer rounded-lg border border-indigo-200 bg-white text-xs font-normal normal-case text-gray-700 file:mr-3 file:border-0 file:bg-indigo-600 file:px-3 file:py-2 file:font-bold file:text-white"
                                />
                            </label>
                            <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                                <span className="text-xs text-gray-500">
                                    {file
                                        ? file.name
                                        : __('No replacement file selected.', 'iarf-network')}
                                </span>
                                <button
                                    type="button"
                                    onClick={() =>
                                        file && replaceSourceSubtitleMutation.mutate({ row, file })
                                    }
                                    disabled={!file || isPending || busy}
                                    className="rounded-lg bg-indigo-600 px-3 py-2 text-xs font-bold text-white hover:bg-indigo-700 disabled:opacity-50"
                                >
                                    {isPending
                                        ? sourceSubtitleReplaceProgress
                                            ? sprintf(
                                                  __('Replacing… %s%%', 'iarf-network'),
                                                  sourceSubtitleReplaceProgress,
                                              )
                                            : __('Replacing…', 'iarf-network')
                                        : __('Replace source subtitle', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                    );
                })}
            </div>
        </section>
    ) : null;

    if (!canManageMedia) {
        return (
            sourceSubtitleReplacementPanel || (
                <p className="text-xs text-gray-500">
                    {__(
                        'You do not have permission to manage media for this item.',
                        'iarf-network',
                    )}
                </p>
            )
        );
    }

    return (
        <div className="space-y-3">
            <YoutubeUploadNotice
                courseId={Number(course.id)}
                entityType={entityType}
                entityId={Number(entityId)}
                onLinked={(response) => {
                    acceptRevision(response);
                    invalidate();
                }}
            />
            {mediaNotice && (
                <p role="status" className="rounded-lg bg-green-50 p-3 text-sm text-green-900">
                    {mediaNotice}
                </p>
            )}
            {sourceSubtitleReplacementPanel}
            {tracks.length ? (
                tracks.map((track) => {
                    const role = roleOf(track);
                    if (!role) return null;
                    const meta = roleMeta()[role];
                    const sources = track.sources || [];
                    const ready = track.readiness_status === 'ready';
                    return (
                        <article
                            key={track.id}
                            className="rounded-xl border border-gray-200 bg-white p-3 shadow-sm"
                        >
                            <div className="flex flex-wrap items-start gap-3 sm:flex-nowrap">
                                <span className="flex h-9 w-9 flex-none items-center justify-center rounded-lg bg-blue-50 text-primary">
                                    <Icon name={meta.icon} />
                                </span>
                                <div className="min-w-0 flex-1">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <strong className="text-sm text-gray-900">
                                            {meta.shortLabel}
                                        </strong>
                                        <span className="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-bold uppercase text-gray-700">
                                            {languageOf(track)}
                                        </span>
                                        {role === 'dub' && (
                                            <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-bold text-indigo-700">
                                                {track.dub_mode === 'alternate_audio'
                                                    ? __('alternate audio', 'iarf-network')
                                                    : track.dub_mode === 'separate_video'
                                                      ? __('separate video', 'iarf-network')
                                                      : __('mode missing', 'iarf-network')}
                                            </span>
                                        )}
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-xs font-bold ${ready ? 'bg-green-50 text-green-700' : 'bg-amber-50 text-amber-700'}`}
                                        >
                                            {track.readiness_status ||
                                                __('pending', 'iarf-network')}
                                        </span>
                                    </div>
                                    <div className="mt-1 text-xs text-gray-500">
                                        {__('Timeline:', 'iarf-network')}{' '}
                                        <strong className="font-semibold text-gray-700">
                                            {recordingLabel(
                                                track.timeline_group || canonicalTimeline,
                                                {
                                                    canonical: canonicalTimeline,
                                                    timelines: videoTimelines,
                                                },
                                            )}
                                        </strong>
                                    </div>
                                    {role === 'translated_document' && (
                                        <p className="mb-0 mt-2 text-xs text-amber-800">
                                            {meta.help}
                                        </p>
                                    )}
                                    <div className="mt-2 flex flex-wrap gap-1.5">
                                        {sources.length ? (
                                            sources.map((source) => (
                                                <span
                                                    key={
                                                        source.id ||
                                                        source.library_version_id ||
                                                        source.source_url ||
                                                        source.provider_ref ||
                                                        `${source.provider}:${source.name || source.title}`
                                                    }
                                                    className="inline-flex items-center gap-1 rounded-md border border-gray-200 bg-gray-50 px-2 py-1 text-xs font-medium text-gray-600"
                                                >
                                                    {providerLabel(source)}
                                                    {source.is_default ? (
                                                        <span className="text-green-700">
                                                            {__('· default', 'iarf-network')}
                                                        </span>
                                                    ) : null}
                                                </span>
                                            ))
                                        ) : (
                                            <span className="text-xs text-amber-700">
                                                {__('No source attached', 'iarf-network')}
                                            </span>
                                        )}
                                    </div>
                                </div>
                                <div className="flex shrink-0 items-center gap-1 max-sm:w-full max-sm:justify-end">
                                    {(role === 'main' || role === 'dub') && (
                                        <button
                                            type="button"
                                            disabled={busy}
                                            onClick={() => {
                                                resetComposer();
                                                setReplacingTrack(track);
                                                setDraft({
                                                    role,
                                                    dub_mode: track.dub_mode || 'separate_video',
                                                    language: languageOf(track),
                                                    timeline_group:
                                                        track.timeline_group || canonicalTimeline,
                                                    different_timing: false,
                                                    library_version_id: '',
                                                });
                                                setSourceMode('youtube');
                                                setYoutubeTitle(
                                                    youtubeTitleFor(role, languageOf(track)),
                                                );
                                                setYoutubeDescription(youtubeDescriptionFor());
                                                setComposerOpen(true);
                                            }}
                                            className="rounded-lg border border-gray-200 px-3 py-2 text-xs font-bold text-primary hover:bg-blue-50 disabled:opacity-50"
                                        >
                                            {__('Replace recording', 'iarf-network')}
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => void removeTrack(track)}
                                        disabled={busy}
                                        className="rounded-lg p-2 text-gray-500 hover:bg-red-50 hover:text-red-600 disabled:opacity-50"
                                        aria-label={meta.removeLabel}
                                    >
                                        <Icon name="trash" />
                                    </button>
                                </div>
                            </div>
                        </article>
                    );
                })
            ) : (
                <div className="rounded-xl border border-dashed border-gray-300 bg-white p-5 text-center">
                    <Icon name="film" className="mx-auto mb-2 text-2xl text-gray-300" />
                    <p className="text-xs font-medium text-gray-600">
                        {__('No localized media for this item yet.', 'iarf-network')}
                    </p>
                </div>
            )}

            {!composerOpen ? (
                <button
                    type="button"
                    onClick={() => {
                        setYoutubeTitle(youtubeTitleFor(draft.role, draft.language));
                        setYoutubeDescription(youtubeDescriptionFor());
                        setComposerOpen(true);
                    }}
                    className="flex w-full items-center justify-center gap-2 rounded-xl border border-primary bg-white px-3 py-2.5 text-sm font-bold text-primary hover:bg-blue-50"
                >
                    <Icon name="plus" />{' '}
                    {__('Add recording, subtitles or material', 'iarf-network')}
                </button>
            ) : (
                <div className="overflow-hidden rounded-xl border border-blue-200 bg-white shadow-sm">
                    <div className="flex items-start gap-3 border-b border-blue-100 bg-gradient-to-r from-blue-50 to-white p-4">
                        <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-primary text-white">
                            <Icon name={roleMeta()[draft.role].icon} />
                        </span>
                        <div className="min-w-0 flex-1">
                            <div className="font-bold text-blue-950">
                                {replacingTrack
                                    ? __('Replace recording in draft', 'iarf-network')
                                    : __('Add localized media', 'iarf-network')}
                            </div>
                            <p className="mt-0.5 text-xs leading-4 text-blue-800">
                                {roleMeta()[draft.role].help}
                            </p>
                        </div>
                        <button
                            type="button"
                            onClick={() => {
                                resetComposer();
                                setComposerOpen(false);
                            }}
                            className="rounded p-1 text-gray-500 hover:bg-white hover:text-gray-700"
                            disabled={busy}
                            aria-label={__('Close media composer', 'iarf-network')}
                        >
                            <Icon name="xmark" />
                        </button>
                    </div>

                    <fieldset disabled={busy} className="m-0 min-w-0 space-y-4 border-0 p-4">
                        {replacingTrack && (
                            <div className="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-950">
                                <p className="m-0">
                                    {__(
                                        'The new recording replaces all playback sources on this draft track. Published recordings and original files are retained. Learners see the change after you publish.',
                                        'iarf-network',
                                    )}
                                </p>
                                <label className="mt-3 flex items-start gap-2">
                                    <input
                                        type="checkbox"
                                        checked={sameTiming}
                                        onChange={(event) => setSameTiming(event.target.checked)}
                                        className="mt-1"
                                    />
                                    <span>
                                        {__(
                                            'This is the same edit and timing, so existing subtitles and dubbed audio still match.',
                                            'iarf-network',
                                        )}
                                    </span>
                                </label>
                                <p className="mb-0 mt-2 text-xs">
                                    {__(
                                        'For a different edit, add a recording with its own timeline and matching subtitles.',
                                        'iarf-network',
                                    )}
                                </p>
                            </div>
                        )}
                        <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            {replacingTrack
                                ? __('Recording type', 'iarf-network')
                                : __('What are you adding?', 'iarf-network')}
                            <select
                                disabled={Boolean(replacingTrack)}
                                value={draft.role}
                                onChange={(event) => changeRole(event.target.value as MediaRole)}
                                className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold normal-case text-gray-900"
                            >
                                {authoringRoles.map((role) => (
                                    <option key={role} value={role}>
                                        {roleMeta()[role].label}
                                    </option>
                                ))}
                            </select>
                        </label>

                        <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                            {__('Language', 'iarf-network')}
                            {languages.length ? (
                                <select
                                    value={draft.language}
                                    onChange={(event) => changeLanguage(event.target.value)}
                                    disabled={Boolean(replacingTrack) || draft.role === 'main'}
                                    className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold normal-case text-gray-900 disabled:bg-gray-100"
                                >
                                    {languages.map((language) => (
                                        <option key={codeOf(language)} value={codeOf(language)}>
                                            {nameOf(language)} ({codeOf(language)})
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <input
                                    value={draft.language}
                                    onChange={(event) => changeLanguage(event.target.value)}
                                    disabled={Boolean(replacingTrack) || draft.role === 'main'}
                                    className="mt-1.5 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold normal-case text-gray-900 disabled:bg-gray-100"
                                    placeholder={__('BCP 47, e.g. pl', 'iarf-network')}
                                />
                            )}
                        </label>

                        {!replacingTrack && draft.role === 'main' && (
                            <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                {__('Subtitles and timing', 'iarf-network')}
                                <select
                                    value={draft.timeline_group}
                                    onChange={(event) =>
                                        setDraft((current) => ({
                                            ...current,
                                            timeline_group:
                                                event.target.value === '__new__'
                                                    ? `edit-${Date.now()}`
                                                    : event.target.value,
                                        }))
                                    }
                                    className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold normal-case text-gray-900"
                                >
                                    {Array.from(
                                        new Set([...videoTimelines, draft.timeline_group]),
                                    ).map((timeline) => (
                                        <option key={timeline} value={timeline}>
                                            {timeline === canonicalTimeline
                                                ? __(
                                                      'Same edit as the original recording',
                                                      'iarf-network',
                                                  )
                                                : timeline.startsWith('edit-')
                                                  ? __(
                                                        'Separate edit — needs its own subtitles',
                                                        'iarf-network',
                                                    )
                                                  : sprintf(
                                                        /* translators: %s: the recording the timeline matches. */
                                                        __(
                                                            'Match existing recording: %s',
                                                            'iarf-network',
                                                        ),
                                                        recordingLabel(timeline, {
                                                            canonical: canonicalTimeline,
                                                            timelines: videoTimelines,
                                                        }),
                                                    )}
                                        </option>
                                    ))}
                                    <option value="__new__">
                                        {__(
                                            'Different edit — start with separate subtitles',
                                            'iarf-network',
                                        )}
                                    </option>
                                </select>
                                <span className="mt-1.5 block text-xs font-normal normal-case leading-5 text-gray-500">
                                    {__(
                                        'A different cut gets its own timing so captions from the old recording are not applied to it.',
                                        'iarf-network',
                                    )}
                                </span>
                            </label>
                        )}

                        {!replacingTrack && draft.role === 'dub' ? (
                            <div className="space-y-3">
                                <fieldset className="rounded-lg border border-gray-200 p-3">
                                    <legend className="px-1 text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                        {__('Dub format', 'iarf-network')}
                                    </legend>
                                    <label className="flex cursor-pointer items-start gap-2 text-xs text-gray-700">
                                        <input
                                            type="radio"
                                            checked={draft.dub_mode === 'alternate_audio'}
                                            onChange={() => {
                                                setPublishFileToYoutube(false);
                                                setDraft((current) => ({
                                                    ...current,
                                                    dub_mode: 'alternate_audio',
                                                    different_timing: false,
                                                    timeline_group: canonicalTimeline,
                                                }));
                                            }}
                                            className="mt-0.5"
                                        />
                                        <span>
                                            <strong>
                                                {__(
                                                    'Alternative audio, same video',
                                                    'iarf-network',
                                                )}
                                            </strong>
                                            <span className="mt-0.5 block text-gray-500">
                                                {__(
                                                    'Archive the translated soundtrack separately and use the original video/timeline. A linked YouTube video counts as delivery once that language track exists there.',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        </span>
                                    </label>
                                    <label className="mt-3 flex cursor-pointer items-start gap-2 text-xs text-gray-700">
                                        <input
                                            type="radio"
                                            checked={draft.dub_mode === 'separate_video'}
                                            onChange={() =>
                                                setDraft((current) => ({
                                                    ...current,
                                                    dub_mode: 'separate_video',
                                                    different_timing: false,
                                                    timeline_group: canonicalTimeline,
                                                }))
                                            }
                                            className="mt-0.5"
                                        />
                                        <span>
                                            <strong>
                                                {__('Separate dubbed video', 'iarf-network')}
                                            </strong>
                                            <span className="mt-0.5 block text-gray-500">
                                                {__(
                                                    'Use a complete video rendition when the edit, provider workflow, or archive policy requires one.',
                                                    'iarf-network',
                                                )}
                                            </span>
                                        </span>
                                    </label>
                                </fieldset>
                                {draft.dub_mode === 'separate_video' && (
                                    <fieldset className="rounded-lg border border-gray-200 p-3">
                                        <legend className="px-1 text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                            {__('Timing', 'iarf-network')}
                                        </legend>
                                        <label className="flex cursor-pointer items-start gap-2 text-xs text-gray-700">
                                            <input
                                                type="radio"
                                                checked={!draft.different_timing}
                                                onChange={() =>
                                                    setDraft((current) => ({
                                                        ...current,
                                                        different_timing: false,
                                                        timeline_group: canonicalTimeline,
                                                    }))
                                                }
                                                className="mt-0.5"
                                            />
                                            <span>
                                                <strong>
                                                    {__('Same edit and timing', 'iarf-network')}
                                                </strong>
                                                <span className="mt-0.5 block text-gray-500">
                                                    {__(
                                                        'Can reuse subtitle tracks from the original timeline.',
                                                        'iarf-network',
                                                    )}
                                                </span>
                                            </span>
                                        </label>
                                        <label className="mt-3 flex cursor-pointer items-start gap-2 text-xs text-gray-700">
                                            <input
                                                type="radio"
                                                checked={draft.different_timing}
                                                onChange={() =>
                                                    setDraft((current) => ({
                                                        ...current,
                                                        different_timing: true,
                                                        timeline_group: recutTimelineFor(
                                                            current.language,
                                                        ),
                                                    }))
                                                }
                                                className="mt-0.5"
                                            />
                                            <span>
                                                <strong>
                                                    {__('Different edit or timing', 'iarf-network')}
                                                </strong>
                                                <span className="mt-0.5 block text-gray-500">
                                                    {__(
                                                        'Creates a separate timeline and requires separate subtitles.',
                                                        'iarf-network',
                                                    )}
                                                </span>
                                            </span>
                                        </label>
                                    </fieldset>
                                )}
                            </div>
                        ) : !supportsYouTubeLink ? (
                            <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                {__('Recording timeline', 'iarf-network')}
                                <select
                                    value={draft.timeline_group}
                                    onChange={(event) =>
                                        setDraft((current) => ({
                                            ...current,
                                            timeline_group: event.target.value,
                                        }))
                                    }
                                    className="mt-1.5 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold normal-case text-gray-900"
                                >
                                    {videoTimelines.map((timeline) => (
                                        <option key={timeline} value={timeline}>
                                            {timeline === canonicalTimeline
                                                ? __('Original timing', 'iarf-network')
                                                : recordingLabel(timeline, {
                                                      canonical: canonicalTimeline,
                                                      timelines: videoTimelines,
                                                  })}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        ) : null}

                        {sourceModes.length > 0 && (
                            <div>
                                <div className="mb-2 text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                    {__('Source', 'iarf-network')}
                                </div>
                                <div className="grid grid-cols-1 gap-1 rounded-lg bg-gray-100 p-1 sm:grid-cols-3">
                                    {sourceModes.map((mode) => (
                                        <button
                                            key={mode.id}
                                            type="button"
                                            onClick={() => {
                                                if (mode.id !== sourceMode) clearChosenFiles();
                                                setSourceMode(mode.id);
                                            }}
                                            aria-pressed={sourceMode === mode.id}
                                            className={`flex items-center justify-center gap-1.5 rounded-md px-2 py-2 text-xs font-bold ${sourceMode === mode.id ? 'bg-white text-primary shadow-sm' : 'text-gray-500 hover:text-gray-800'}`}
                                        >
                                            <Icon name={mode.icon} /> {mode.label}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {sourceMode === 'youtube' && supportsYouTubeLink && (
                            <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                {__('YouTube URL or video ID', 'iarf-network')}
                                <input
                                    value={youtubeValue}
                                    onChange={(event) => setYoutubeValue(event.target.value)}
                                    className="mt-1.5 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm font-normal normal-case text-gray-900"
                                    placeholder={__('https://youtu.be/…', 'iarf-network')}
                                />
                                <span className="mt-1.5 block text-xs font-normal normal-case leading-4 text-gray-500">
                                    {isAlternateAudioDub
                                        ? sprintf(
                                              /* translators: %s: the name of this Network. */
                                              __(
                                                  'Link the source YouTube video after this language has been added as an alternative audio track in YouTube Studio. %s records the realization but does not upload that audio track through the public API.',
                                                  'iarf-network',
                                              ),
                                              networkShortName(),
                                          )
                                        : __(
                                              'Link the complete video rendition. The provider asset is retained if the LMS track is later detached.',
                                              'iarf-network',
                                          )}
                                </span>
                            </label>
                        )}

                        {sourceMode === 'file' && connections.library && (
                            <div className="space-y-3">
                                <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                    {draft.role === 'subtitle'
                                        ? __('Translated subtitle file', 'iarf-network')
                                        : __('File', 'iarf-network')}
                                    <input
                                        ref={fileInputRef}
                                        type="file"
                                        accept={
                                            draft.role === 'subtitle'
                                                ? '.vtt,.srt,text/vtt,application/x-subrip'
                                                : isAlternateAudioDub
                                                  ? 'audio/*,.wav,.mp3,.m4a,.aac,.flac,.ogg'
                                                  : isStandaloneVideo
                                                    ? 'video/mp4'
                                                    : undefined
                                        }
                                        onChange={(event) => {
                                            setFile(event.target.files?.[0] || null);
                                            setSubtitlePairReview(null);
                                        }}
                                        className="mt-1.5 block w-full cursor-pointer rounded-lg border border-gray-300 bg-gray-50 text-xs font-normal normal-case text-gray-700 file:mr-3 file:border-0 file:bg-primary file:px-3 file:py-2.5 file:font-bold file:text-white"
                                    />
                                </label>
                                <p className="mt-1.5 text-xs leading-4 text-gray-500">
                                    {draft.role === 'subtitle'
                                        ? __(
                                              'VTT and SRT are accepted. The Library stores a validated UTF-8 WebVTT copy.',
                                              'iarf-network',
                                          )
                                        : isAlternateAudioDub
                                          ? __(
                                                'Upload the complete translated soundtrack as an audio master. Large masters are streamed to Google Drive for archival; YouTube alternative-audio delivery is linked separately.',
                                                'iarf-network',
                                            )
                                          : isStandaloneVideo
                                            ? __(
                                                  'Guaranteed browser playback requires fast-start H.264/AAC MP4. Large files are streamed to Google Drive.',
                                                  'iarf-network',
                                              )
                                            : __(
                                                  'This becomes a language-specific canonical Library version.',
                                                  'iarf-network',
                                              )}
                                </p>
                                {draft.role === 'subtitle' && (
                                    <div className="rounded-xl border border-indigo-200 bg-indigo-50/50 p-3">
                                        <label className="block text-[11px] font-bold uppercase tracking-wide text-indigo-700">
                                            {__(
                                                'Source subtitle for review (optional)',
                                                'iarf-network',
                                            )}
                                            <input
                                                ref={sourceSubtitleInputRef}
                                                type="file"
                                                accept=".vtt,.srt,text/vtt,application/x-subrip"
                                                onChange={(event) => {
                                                    setSourceSubtitleFile(
                                                        event.target.files?.[0] || null,
                                                    );
                                                    setSubtitlePairReview(null);
                                                }}
                                                className="mt-1.5 block w-full cursor-pointer rounded-lg border border-indigo-200 bg-white text-xs font-normal normal-case text-gray-700 file:mr-3 file:border-0 file:bg-indigo-600 file:px-3 file:py-2.5 file:font-bold file:text-white"
                                            />
                                        </label>
                                        <p className="mt-1.5 text-xs leading-4 text-indigo-900/70">
                                            {__(
                                                'Upload the original and translated files together to compare every cue before the translated file is saved.',
                                                'iarf-network',
                                            )}
                                        </p>
                                        {sourceSubtitleFile && !file && (
                                            <p className="mt-2 rounded-md bg-white px-2 py-1.5 text-xs font-medium text-amber-700">
                                                {__(
                                                    'Choose the translated subtitle file above to start the review.',
                                                    'iarf-network',
                                                )}
                                            </p>
                                        )}
                                        {subtitlePairReview && (
                                            <div className="mt-3 overflow-hidden rounded-lg border border-indigo-100 bg-white">
                                                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-100 px-3 py-2 text-xs">
                                                    <strong className="text-indigo-950">
                                                        {__('Pair review', 'iarf-network')}
                                                    </strong>
                                                    <span
                                                        className={
                                                            subtitlePairReview.timingDifferences
                                                                ? 'font-bold text-amber-700'
                                                                : 'font-bold text-green-700'
                                                        }
                                                    >
                                                        {sprintf(
                                                            /* translators: 1: number of source subtitle cues, 2: number of translated subtitle cues, 3: number of timing differences. */
                                                            _n(
                                                                '%1$d source · %2$d translated · %3$d timing issue',
                                                                '%1$d source · %2$d translated · %3$d timing issues',
                                                                subtitlePairReview.timingDifferences,
                                                                'iarf-network',
                                                            ),
                                                            subtitlePairReview.source.length,
                                                            subtitlePairReview.target.length,
                                                            subtitlePairReview.timingDifferences,
                                                        )}
                                                    </span>
                                                </div>
                                                {!subtitlePairReview.source.length ||
                                                !subtitlePairReview.target.length ? (
                                                    <div
                                                        role="alert"
                                                        className="p-3 text-xs text-red-700"
                                                    >
                                                        {__(
                                                            'One of these files has no readable subtitle cues. Check that it is valid VTT or SRT.',
                                                            'iarf-network',
                                                        )}
                                                    </div>
                                                ) : (
                                                    <div className="hover-scrollbar max-h-72 overflow-auto">
                                                        <table className="w-full table-fixed border-collapse text-left text-xs">
                                                            <thead className="sticky top-0 bg-slate-50 text-gray-500">
                                                                <tr>
                                                                    <th className="w-9 px-2 py-2">
                                                                        #
                                                                    </th>
                                                                    <th className="w-24 px-2 py-2">
                                                                        {__('Time', 'iarf-network')}
                                                                    </th>
                                                                    <th className="px-2 py-2">
                                                                        {__(
                                                                            'Source',
                                                                            'iarf-network',
                                                                        )}
                                                                    </th>
                                                                    <th className="px-2 py-2">
                                                                        {__(
                                                                            'Translation',
                                                                            'iarf-network',
                                                                        )}
                                                                    </th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                {Array.from(
                                                                    {
                                                                        length: Math.min(
                                                                            50,
                                                                            Math.max(
                                                                                subtitlePairReview
                                                                                    .source.length,
                                                                                subtitlePairReview
                                                                                    .target.length,
                                                                            ),
                                                                        ),
                                                                    },
                                                                    (_, index) => {
                                                                        const sourceCue =
                                                                            subtitlePairReview
                                                                                .source[index];
                                                                        const targetCue =
                                                                            subtitlePairReview
                                                                                .target[index];
                                                                        const timingMatches =
                                                                            Boolean(
                                                                                sourceCue &&
                                                                                targetCue &&
                                                                                Math.abs(
                                                                                    sourceCue.start -
                                                                                        targetCue.start,
                                                                                ) <= 0.5 &&
                                                                                Math.abs(
                                                                                    sourceCue.end -
                                                                                        targetCue.end,
                                                                                ) <= 0.5,
                                                                            );
                                                                        return (
                                                                            <tr
                                                                                key={index}
                                                                                className={`border-t border-gray-100 align-top ${timingMatches ? '' : 'bg-amber-50'}`}
                                                                            >
                                                                                <td className="px-2 py-2 font-bold text-gray-500">
                                                                                    {index + 1}
                                                                                </td>
                                                                                <td className="px-2 py-2 font-mono text-xs text-gray-500">
                                                                                    {sourceCue
                                                                                        ? formatSubtitleTime(
                                                                                              sourceCue.start,
                                                                                          )
                                                                                        : __(
                                                                                              'Missing',
                                                                                              'iarf-network',
                                                                                          )}
                                                                                    {!timingMatches &&
                                                                                    targetCue ? (
                                                                                        <span className="mt-1 block text-amber-700">
                                                                                            →{' '}
                                                                                            {formatSubtitleTime(
                                                                                                targetCue.start,
                                                                                            )}
                                                                                        </span>
                                                                                    ) : null}
                                                                                </td>
                                                                                <td className="break-words px-2 py-2 text-gray-700">
                                                                                    {sourceCue?.text || (
                                                                                        <em className="text-red-600">
                                                                                            {__(
                                                                                                'Missing cue',
                                                                                                'iarf-network',
                                                                                            )}
                                                                                        </em>
                                                                                    )}
                                                                                </td>
                                                                                <td className="break-words px-2 py-2 text-gray-700">
                                                                                    {targetCue?.text || (
                                                                                        <em className="text-red-600">
                                                                                            {__(
                                                                                                'Missing cue',
                                                                                                'iarf-network',
                                                                                            )}
                                                                                        </em>
                                                                                    )}
                                                                                </td>
                                                                            </tr>
                                                                        );
                                                                    },
                                                                )}
                                                            </tbody>
                                                        </table>
                                                        {Math.max(
                                                            subtitlePairReview.source.length,
                                                            subtitlePairReview.target.length,
                                                        ) > 50 && (
                                                            <div className="border-t border-gray-100 px-3 py-2 text-center text-xs text-gray-500">
                                                                {__(
                                                                    'Showing the first 50 cues.',
                                                                    'iarf-network',
                                                                )}
                                                            </div>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                )}
                                {isStandaloneVideo && connections.youtube_upload && (
                                    <>
                                        <label className="mt-3 flex items-start gap-2 rounded-lg border border-red-100 bg-red-50 p-3 text-xs text-gray-700">
                                            <input
                                                type="checkbox"
                                                checked={publishFileToYoutube}
                                                onChange={(event) => {
                                                    setPublishFileToYoutube(event.target.checked);
                                                    if (
                                                        event.target.checked &&
                                                        !youtubeTitle.trim()
                                                    )
                                                        setYoutubeTitle(
                                                            youtubeTitleFor(
                                                                draft.role,
                                                                draft.language,
                                                            ),
                                                        );
                                                    if (event.target.checked && !youtubeDescription)
                                                        setYoutubeDescription(
                                                            youtubeDescriptionFor(),
                                                        );
                                                }}
                                                className="mt-0.5"
                                            />
                                            <span>
                                                <strong className="text-red-800">
                                                    {__(
                                                        'Also upload to YouTube as unlisted',
                                                        'iarf-network',
                                                    )}
                                                </strong>
                                                <span className="mt-0.5 block text-gray-600">
                                                    {__(
                                                        'Keeps the Library file as a provider fallback and makes YouTube the additional delivery source.',
                                                        'iarf-network',
                                                    )}
                                                </span>
                                            </span>
                                        </label>
                                        {publishFileToYoutube && (
                                            <div className="mt-3">
                                                <YouTubeMetadataFields
                                                    title={youtubeTitle}
                                                    description={youtubeDescription}
                                                    onTitleChange={setYoutubeTitle}
                                                    onDescriptionChange={setYoutubeDescription}
                                                    disabled={busy}
                                                />
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        )}

                        {sourceMode === 'library' && connections.library && (
                            <label className="block text-[11px] font-bold uppercase tracking-wide text-gray-500">
                                {__('Library version ID', 'iarf-network')}
                                <input
                                    inputMode="numeric"
                                    value={draft.library_version_id}
                                    onChange={(event) =>
                                        setDraft((current) => ({
                                            ...current,
                                            library_version_id: event.target.value.replace(
                                                /\D/g,
                                                '',
                                            ),
                                        }))
                                    }
                                    className="mt-1.5 w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm font-normal normal-case text-gray-900"
                                    placeholder={__('e.g. 1248', 'iarf-network')}
                                />
                                <span className="mt-1.5 block text-xs font-normal normal-case leading-4 text-gray-500">
                                    {__(
                                        'Advanced: attach a version that already has the same role, language, and timeline in the Library. Provider and timeline metadata are verified server-side.',
                                        'iarf-network',
                                    )}
                                </span>
                            </label>
                        )}

                        {uploadError && (
                            <p
                                role="alert"
                                className="rounded-lg bg-red-50 p-3 text-sm text-red-800"
                            >
                                {uploadError}
                            </p>
                        )}

                        <div className="flex gap-2 border-t border-gray-100 pt-3">
                            <button
                                type="button"
                                onClick={() => uploadMutation.mutate()}
                                disabled={
                                    busy ||
                                    (Boolean(replacingTrack) && !sameTiming) ||
                                    !draft.language ||
                                    (sourceMode === 'youtube' && !youtubeIdFrom(youtubeValue)) ||
                                    (sourceMode === 'file' && !file) ||
                                    (sourceMode === 'file' &&
                                        publishFileToYoutube &&
                                        !youtubeTitle.trim()) ||
                                    (sourceMode === 'library' &&
                                        Number(draft.library_version_id) <= 0)
                                }
                                className="flex-1 rounded-lg bg-primary px-3 py-2.5 text-sm font-bold text-white shadow-sm hover:opacity-90 disabled:opacity-40"
                            >
                                {uploadMutation.isPending
                                    ? __('Saving…', 'iarf-network')
                                    : replacingTrack
                                      ? __('Replace in draft', 'iarf-network')
                                      : roleMeta()[draft.role].addLabel}
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    resetComposer();
                                    setComposerOpen(false);
                                }}
                                disabled={busy}
                                className="rounded-lg border border-gray-300 px-3 py-2.5 text-sm font-bold text-gray-600 hover:bg-gray-50 disabled:opacity-40"
                            >
                                {__('Cancel', 'iarf-network')}
                            </button>
                        </div>
                    </fieldset>
                    {/* Outside the fieldset, which is locked while the file is sent. */}
                    {uploadMutation.isPending && (
                        <div className="px-4 pb-4">
                            <div className="rounded-lg border border-blue-100 bg-blue-50 p-3">
                                <div>
                                    <div className="mb-1 flex justify-between text-xs font-bold text-blue-900">
                                        <span role="status">
                                            {youtubeProcessing
                                                ? __(
                                                      'YouTube is processing the video…',
                                                      'iarf-network',
                                                  )
                                                : __('Adding media…', 'iarf-network')}
                                        </span>
                                        <span>
                                            {uploadProgress
                                                ? `${uploadProgress}%`
                                                : __('Preparing', 'iarf-network')}
                                        </span>
                                    </div>
                                </div>
                                <div className="h-1.5 overflow-hidden rounded-full bg-blue-100">
                                    <div
                                        className="h-full rounded-full bg-primary transition-all"
                                        style={{ width: `${Math.max(uploadProgress, 8)}%` }}
                                    />
                                </div>
                                {sourceMode === 'file' && !youtubeProcessing && (
                                    <button
                                        type="button"
                                        onClick={() => uploadAbortRef.current?.abort()}
                                        className="mt-3 rounded-lg border border-blue-300 bg-white px-3 py-1.5 text-sm font-bold text-blue-900 hover:bg-blue-100"
                                    >
                                        {__('Stop upload', 'iarf-network')}
                                    </button>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
