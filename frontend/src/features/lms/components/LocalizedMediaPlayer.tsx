import React, {
    useCallback,
    useEffect,
    useLayoutEffect,
    useId,
    useImperativeHandle,
    useMemo,
    useRef,
    useState,
} from 'react';
import ReactPlayer from '@/shared/components/YouTubeReactPlayer';
import ClickToPlayVideo from '@/shared/components/ClickToPlayVideo';
import type { ContentLanguage, CourseMediaSource, CourseMediaTrack } from '@/types';
import {
    useLearningMediaTelemetry,
    type LearningMediaTelemetryContext,
} from '../learning/useLearningMediaTelemetry';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { networkShortName } from '@/shared/utils/networkIdentity';
import { languageName } from '@/shared/i18n/locale';
import {
    defaultSpokenTrackIndex,
    mediaTrackLanguage,
    normalizeMediaLanguage,
} from '../utils/mediaSelection';

type MediaEntity = {
    id?: number | string;
    title?: string;
    source_language?: string;
    media_tracks?: CourseMediaTrack[];
};

/** A small handle for other parts of the page, such as a recording time in a course text. */
export interface RecordingControl {
    /** Seeks to the time and plays. A YouTube recording not yet started keeps the time for its press. False when this player has nothing to play. */
    seekTo: (seconds: number) => boolean;
    /** Starts the recording, from the time if one is given. A YouTube recording loads here. */
    play: (seconds?: number) => boolean;
}

interface LocalizedMediaPlayerProps {
    entity: MediaEntity;
    pageLanguage?: string;
    languageRegistry?: ContentLanguage[];
    className?: string;
    telemetry?: Pick<LearningMediaTelemetryContext, 'enabled' | 'courseId' | 'syllabusId'>;
    controlRef?: React.Ref<RecordingControl>;
    /** Playback time as it moves, for remembering where the learner stopped (P10). */
    onProgress?: (seconds: number, duration: number, playing: boolean) => void;
}

const meaningful = (value: unknown): value is string => {
    const normalized = String(value ?? '').trim();
    return (
        normalized !== '' && !['0', 'null', 'undefined', 'false'].includes(normalized.toLowerCase())
    );
};

const trackRole = (track: CourseMediaTrack) => track.role || '';
const trackDubMode = (track: CourseMediaTrack) =>
    trackRole(track) === 'dub' ? track.dub_mode || '' : '';
const trackLanguage = mediaTrackLanguage;
const timeline = (track: CourseMediaTrack) => track.timeline_group || 'original';
const trackIdentity = (track: CourseMediaTrack) =>
    String(
        track.id ||
            `${trackRole(track)}:${trackLanguage(track)}:${timeline(track)}:${track.label || ''}`,
    );
const isReady = (value?: string) => value === 'ready';

const sourceUrl = (source?: CourseMediaSource) => {
    const provider = source?.provider || '';
    if (provider === 'youtube') return '';
    const explicit = source?.source_url;
    if (['gdrive', 'google_drive'].includes(provider)) {
        if (!meaningful(explicit)) return '';
        try {
            const resolved = new URL(explicit, window.location.origin);
            return resolved.origin === window.location.origin ? explicit : '';
        } catch {
            return '';
        }
    }
    if (meaningful(explicit)) return explicit;
    return '';
};

const sourceYouTubeId = (source?: CourseMediaSource) =>
    source?.provider === 'youtube' && /^[A-Za-z0-9_-]{11}$/.test(source.provider_ref || '')
        ? source.provider_ref || ''
        : '';

const playableSources = (track: CourseMediaTrack) => {
    const sources = (track.sources || []).filter(
        (source) =>
            isReady(source.readiness_status) &&
            Boolean(sourceYouTubeId(source) || sourceUrl(source)),
    );
    return sources;
};

const chooseSource = (track: CourseMediaTrack) => {
    const sources = playableSources(track);
    return (
        sources.find((source) => Boolean(source.is_default)) ||
        sources.find((source) => sourceYouTubeId(source)) ||
        sources.find((source) => meaningful(sourceUrl(source)))
    );
};

// Provider defaults are for video playback, not for selecting canonical VTT.
const chooseCaptionSource = (track: CourseMediaTrack) => {
    const sources = playableSources(track).filter(
        (source) => !sourceYouTubeId(source) && Boolean(sourceUrl(source)),
    );
    return sources.find((source) => Boolean(source.is_default)) || sources[0];
};

const sourceIdentity = (source: CourseMediaSource) =>
    String(
        source.id || `${source.provider || 'url'}:${sourceYouTubeId(source) || sourceUrl(source)}`,
    );

const playbackSourceLabel = (source: CourseMediaSource) => {
    if (sourceYouTubeId(source)) return 'YouTube';
    const provider = source.provider || '';
    if (['gdrive', 'google_drive'].includes(provider))
        return sprintf(
            /* translators: %s: short name of the organisation. */
            __('%s player (Google Drive)', 'iarf-network'),
            networkShortName(),
        );
    return sprintf(
        /* translators: %s: short name of the organisation. */
        __('%s player', 'iarf-network'),
        networkShortName(),
    );
};

const labelForLanguage = (code: string) => {
    if (code === 'und') return __('Original', 'iarf-network');
    return languageName(code);
};

const audioLabel = (track: CourseMediaTrack) => {
    const language = labelForLanguage(trackLanguage(track));
    if (trackRole(track) === 'main')
        return sprintf(
            /* translators: %s: the language of the audio track. */
            __('%s — original', 'iarf-network'),
            language,
        );
    return sprintf(
        /* translators: %s: the language of the audio track. */
        __('%s — dubbed', 'iarf-network'),
        language,
    );
};

const buildTracks = (entity: MediaEntity): CourseMediaTrack[] =>
    (entity.media_tracks || []).filter((track) => isReady(track.readiness_status));

const youtubeCodeFor = (language: string, registry: ContentLanguage[]) => {
    const normalized = String(language || '').toLowerCase();
    const base = normalized.split('-')[0];
    const match =
        registry.find(
            (entry) => String(entry.code || entry.language_code || '').toLowerCase() === normalized,
        ) ||
        registry.find(
            (entry) => String(entry.code || entry.language_code || '').toLowerCase() === base,
        );
    return match?.youtube_code || base || undefined;
};

export default function LocalizedMediaPlayer(props: LocalizedMediaPlayerProps) {
    // A different recording/page locale is a fresh selection and resume scope.
    return (
        <LocalizedMediaPlayerSession
            key={`${props.entity.id ?? 'media'}:${props.pageLanguage || 'und'}`}
            {...props}
        />
    );
}

function LocalizedMediaPlayerSession({
    entity,
    pageLanguage = 'und',
    languageRegistry = [],
    className = '',
    telemetry,
    controlRef,
    onProgress,
}: LocalizedMediaPlayerProps) {
    const controlId = useId();
    const selectionScope = `${String(entity.id ?? 'media')}:${pageLanguage}`;
    const allTracks = useMemo(() => buildTracks(entity), [entity]);
    const alternateAudioTracks = useMemo(
        () =>
            allTracks.filter(
                (track) =>
                    trackRole(track) === 'dub' &&
                    trackDubMode(track) === 'alternate_audio' &&
                    chooseSource(track),
            ),
        [allTracks],
    );
    const audioTracks = useMemo(
        () =>
            allTracks.filter(
                (track) =>
                    (trackRole(track) === 'main' ||
                        (trackRole(track) === 'dub' && trackDubMode(track) === 'separate_video')) &&
                    chooseSource(track),
            ),
        [allTracks],
    );
    const defaultAudioIndex = useMemo(
        () => defaultSpokenTrackIndex(audioTracks, pageLanguage, entity.source_language),
        [audioTracks, pageLanguage, entity.source_language],
    );
    const [selectedAudioChoice, setSelectedAudioChoice] = useState<{
        scope: string;
        key: string;
    } | null>(null);
    const selectedAudioIndex =
        selectedAudioChoice?.scope === selectionScope
            ? audioTracks.findIndex((track) => trackIdentity(track) === selectedAudioChoice.key)
            : -1;
    const audioIndex = selectedAudioIndex >= 0 ? selectedAudioIndex : defaultAudioIndex;
    const selectedAudio = audioTracks[audioIndex] || audioTracks[defaultAudioIndex];
    const captions = useMemo(
        () =>
            allTracks.filter(
                (track) =>
                    trackRole(track) === 'subtitle' &&
                    timeline(track) === timeline(selectedAudio || {}),
            ),
        [allTracks, selectedAudio],
    );
    const playbackSources = useMemo(
        () => (selectedAudio ? playableSources(selectedAudio) : []),
        [selectedAudio],
    );
    const playbackSourceScope = `${selectionScope}:${selectedAudio ? trackIdentity(selectedAudio) : 'none'}`;
    const defaultPlaybackSourceIndex = useMemo(() => {
        const drive = playbackSources.findIndex(
            (source) =>
                ['gdrive', 'google_drive'].includes(source.provider || '') &&
                Boolean(sourceUrl(source)),
        );
        if (drive >= 0) return drive;
        const native = playbackSources.findIndex(
            (source) => !sourceYouTubeId(source) && Boolean(sourceUrl(source)),
        );
        if (native >= 0) return native;
        const marked = playbackSources.findIndex((source) => Boolean(source.is_default));
        if (marked >= 0) return marked;
        const youtube = playbackSources.findIndex((source) => Boolean(sourceYouTubeId(source)));
        return youtube >= 0 ? youtube : 0;
    }, [playbackSources]);
    const [selectedSourceChoice, setSelectedSourceChoice] = useState<{
        scope: string;
        key: string;
    } | null>(null);
    const selectedSourceIndex =
        selectedSourceChoice?.scope === playbackSourceScope && selectedAudio
            ? playbackSources.findIndex(
                  (source) => sourceIdentity(source) === selectedSourceChoice.key,
              )
            : -1;
    const youtubeAlternateAudioLanguages = useMemo(
        () =>
            Array.from(
                new Set(
                    alternateAudioTracks
                        .filter((track) => Boolean(sourceYouTubeId(chooseSource(track))))
                        .map((track) => trackLanguage(track)),
                ),
            ),
        [alternateAudioTracks],
    );
    const defaultCaption = captions.some(
        (track) => trackLanguage(track) === normalizeMediaLanguage(pageLanguage),
    )
        ? normalizeMediaLanguage(pageLanguage)
        : 'off';
    const [captionChoice, setCaptionChoice] = useState<{ scope: string; language: string } | null>(
        null,
    );
    const chosenCaptionIsAvailable =
        captionChoice?.language === 'off' ||
        captions.some((track) => trackLanguage(track) === captionChoice?.language);
    const captionLanguage =
        captionChoice?.scope === selectionScope && chosenCaptionIsAvailable
            ? captionChoice.language
            : defaultCaption;
    const [resumeTimeSeconds, setResumeTimeSeconds] = useState(0);
    const resumePlaybackRef = useRef(false);
    // The YouTube recording whose play button was pressed; nothing loads from YouTube before that.
    const [youtubeStartedId, setYoutubeStartedId] = useState('');
    const youtubeStartedRef = useRef('');
    const [mediaTransition, setMediaTransition] = useState<string | null>(null);
    const [failedPlayerKey, setFailedPlayerKey] = useState<string | null>(null);
    const [retryAttempt, setRetryAttempt] = useState(0);
    const reactPlayerRef = useRef<HTMLVideoElement | null>(null);
    const localPlayerRef = useRef<HTMLVideoElement>(null);
    const attachNativePlayer = useCallback((player: HTMLVideoElement | null) => {
        const previous = localPlayerRef.current;
        localPlayerRef.current = player;
        if (previous && previous !== player) {
            // Removing a video node alone can leave its range request alive.
            // Drop the old resource before admitting another stream.
            previous.pause();
            previous.removeAttribute('src');
            previous.load();
        }
    }, []);
    const nativePlaybackSourceIndex =
        playbackSources[defaultPlaybackSourceIndex] &&
        !sourceYouTubeId(playbackSources[defaultPlaybackSourceIndex])
            ? defaultPlaybackSourceIndex
            : playbackSources.findIndex(
                  (source) => !sourceYouTubeId(source) && Boolean(sourceUrl(source)),
              );
    const selectedCaptionTrack =
        captionLanguage === 'off'
            ? undefined
            : captions.find((track) => trackLanguage(track) === captionLanguage);
    const selectedCaptionSource = selectedCaptionTrack
        ? chooseCaptionSource(selectedCaptionTrack)
        : undefined;
    const selectedCaptionHasDirectSource = Boolean(
        selectedCaptionTrack && selectedCaptionSource && sourceUrl(selectedCaptionSource),
    );
    // Resolve the whole combination, including first load and an audio change.
    // An explicitly selected provider remains available as an escape hatch.
    const combinationDefaultSourceIndex =
        selectedCaptionHasDirectSource && nativePlaybackSourceIndex >= 0
            ? nativePlaybackSourceIndex
            : defaultPlaybackSourceIndex;
    const playbackSourceIndex =
        selectedSourceIndex >= 0 ? selectedSourceIndex : combinationDefaultSourceIndex;
    const selectedSource =
        playbackSources[playbackSourceIndex] || playbackSources[defaultPlaybackSourceIndex];
    const youtubeId = sourceYouTubeId(selectedSource);
    // Nothing is loading while the play button waits, so nothing is announced as loading or late.
    const waitsForPress = Boolean(youtubeId) && youtubeStartedId !== youtubeId;
    const mediaUrl = youtubeId ? '' : sourceUrl(selectedSource);
    const youtubeNeedsNativeCaptions = Boolean(
        youtubeId &&
        selectedCaptionTrack &&
        selectedCaptionHasDirectSource &&
        nativePlaybackSourceIndex >= 0,
    );
    const telemetryHandlers = useLearningMediaTelemetry({
        enabled: Boolean(telemetry?.enabled && selectedAudio),
        courseId: Number(telemetry?.courseId || 0),
        syllabusId: telemetry?.syllabusId,
        mediaTrackId: selectedAudio?.id,
        timelineGroup: selectedAudio ? timeline(selectedAudio) : 'default',
        language: selectedAudio ? trackLanguage(selectedAudio) : pageLanguage,
        provider:
            selectedSource?.provider || (sourceYouTubeId(selectedSource) ? 'youtube' : 'local'),
        mediaKey: selectedAudio ? trackIdentity(selectedAudio) : undefined,
    });

    const captionResourceKey = captions
        .map(
            (track) =>
                `${trackIdentity(track)}:${(track.sources || []).map((source) => `${source.library_version_id || ''}:${source.provider_ref || ''}:${sourceUrl(source)}`).join('|')}:${track.label || ''}`,
        )
        .join(';');

    useEffect(() => {
        const video = localPlayerRef.current;
        if (!video) return;
        Array.from(video.textTracks).forEach((textTrack) => {
            textTrack.mode =
                captionLanguage !== 'off' && textTrack.language === captionLanguage
                    ? 'showing'
                    : 'disabled';
        });
    }, [captionLanguage, selectedAudio, captionResourceKey]);

    // Video failure/readiness follows the physical video, not the subtitle menu.
    const sourceKey = `${playbackSourceScope}:${selectedAudio && selectedSource ? sourceIdentity(selectedSource) : ''}:${selectedSource?.library_version_id || ''}:${youtubeId ? `${youtubeId}:${captionLanguage}` : mediaUrl}`;
    // Returning A -> unready B -> A creates a new player, not the old ready A.
    // Give each mounted resource generation its own readiness/error identity.
    const [playbackInstance, setPlaybackInstance] = useState({ sourceKey, generation: 0 });
    if (playbackInstance.sourceKey !== sourceKey) {
        setPlaybackInstance({ sourceKey, generation: playbackInstance.generation + 1 });
    }
    const playerKey = `${sourceKey}:${playbackInstance.generation}:${retryAttempt}`;
    const playbackFailed = failedPlayerKey === playerKey;
    const [readyPlayerKey, setReadyPlayerKey] = useState<string | null>(null);
    const [bufferingPlayerKey, setBufferingPlayerKey] = useState<string | null>(null);
    const playbackWatchRef = useRef<{ key: string; timer: number } | null>(null);
    const progressRef = useRef({ key: playerKey, position: 0 });
    const activePlayerKeyRef = useRef(playerKey);
    useLayoutEffect(() => {
        activePlayerKeyRef.current = playerKey;
    }, [playerKey]);
    const clearPlaybackWatch = useCallback(() => {
        if (playbackWatchRef.current) window.clearTimeout(playbackWatchRef.current.timer);
        playbackWatchRef.current = null;
    }, []);
    const watchPlayback = useCallback(() => {
        if (activePlayerKeyRef.current !== playerKey) return;
        if (playbackWatchRef.current?.key === playerKey) return;
        clearPlaybackWatch();
        const timer = window.setTimeout(() => {
            if (activePlayerKeyRef.current !== playerKey) return;
            playbackWatchRef.current = null;
            setFailedPlayerKey(playerKey);
            setMediaTransition(null);
        }, 30_000);
        playbackWatchRef.current = { key: playerKey, timer };
    }, [clearPlaybackWatch, playerKey]);
    const hasSelectedAudio = Boolean(selectedAudio);
    useEffect(() => {
        if (hasSelectedAudio && !waitsForPress) watchPlayback();
        return clearPlaybackWatch;
    }, [hasSelectedAudio, waitsForPress, playerKey, watchPlayback, clearPlaybackWatch]);
    const reportPlaybackFailure = () => {
        if (activePlayerKeyRef.current !== playerKey) return;
        clearPlaybackWatch();
        setMediaTransition(null);
        setFailedPlayerKey(playerKey);
    };
    const playbackRecovered = () => {
        if (activePlayerKeyRef.current !== playerKey) return;
        clearPlaybackWatch();
        setReadyPlayerKey(playerKey);
        setFailedPlayerKey(null);
        setBufferingPlayerKey(null);
        setMediaTransition(null);
    };
    const nativeIsCurrent = (player: HTMLVideoElement) =>
        player === localPlayerRef.current && activePlayerKeyRef.current === playerKey;
    const nativeWaiting = (player: HTMLVideoElement) => {
        if (!nativeIsCurrent(player)) return;
        telemetryHandlers.bufferStart();
        if (!player.paused || player.seeking || resumePlaybackRef.current) {
            setBufferingPlayerKey(playerKey);
            watchPlayback();
        }
    };
    const nativeReady = (player: HTMLVideoElement, metadataIsEnough = false) => {
        if (!nativeIsCurrent(player) || player.seeking) return;
        // Safari stops at metadata (readyState 1) until someone presses play, so
        // waiting for a frame before showing the controls never ends there. A
        // resume seek still counts as loading, and play starts its own deadline.
        if (player.readyState < (metadataIsEnough ? 1 : 2)) return;
        playbackRecovered();
        if (resumePlaybackRef.current) {
            resumePlaybackRef.current = false;
            void player.play().catch(() => undefined);
        }
        setResumeTimeSeconds(0);
    };
    const captionKeyFor = (track: CourseMediaTrack) => {
        const source = chooseCaptionSource(track);
        return `${trackIdentity(track)}:${source?.library_version_id || ''}:${sourceUrl(source)}`;
    };
    const selectedCaptionKey = selectedCaptionTrack ? captionKeyFor(selectedCaptionTrack) : '';
    const [failedCaptionKey, setFailedCaptionKey] = useState<string | null>(null);
    const [captionRetries, setCaptionRetries] = useState<Record<string, number>>({});
    const captionFailed =
        !youtubeId && Boolean(selectedCaptionKey) && failedCaptionKey === selectedCaptionKey;
    useEffect(() => {
        const video = localPlayerRef.current;
        if (!video || youtubeId) return;
        // Track load/error events do not bubble. Listen on the actual elements
        // and inspect cached failures when the selected language changes.
        const controller = new AbortController();
        const syncCaptionModes = () => {
            Array.from(video.textTracks).forEach((textTrack) => {
                const mode = captionLanguage === textTrack.language ? 'showing' : 'disabled';
                if (textTrack.mode !== mode) textTrack.mode = mode;
            });
        };
        // Browsers may auto-select a different track when a failed one is
        // removed/replaced. Keep the LMS choice authoritative, including Off.
        video.textTracks.addEventListener('change', syncCaptionModes, {
            signal: controller.signal,
        });
        video.textTracks.addEventListener('addtrack', syncCaptionModes, {
            signal: controller.signal,
        });
        video.textTracks.addEventListener('removetrack', syncCaptionModes, {
            signal: controller.signal,
        });
        const cleanups = Array.from(video.querySelectorAll('track')).map((element) => {
            const resource = element.dataset.captionResource || '';
            const loaded = () => {
                syncCaptionModes();
                setFailedCaptionKey((previous) => (previous === resource ? null : previous));
            };
            const failed = () => {
                // A late failure for a no-longer-selected track must not hide
                // the error for the currently selected caption resource.
                if (element.srclang === captionLanguage) setFailedCaptionKey(resource);
            };
            element.addEventListener('load', loaded, { signal: controller.signal });
            element.addEventListener('error', failed, { signal: controller.signal });
            // A replacement <track> may start disabled (notably in Firefox).
            // Enable it before waiting for load; disabled tracks never fetch.
            element.track.mode = captionLanguage === element.srclang ? 'showing' : 'disabled';
            if (element.readyState === 2) loaded();
            else if (element.readyState === 3 && element.srclang === captionLanguage) failed();
            const timeout =
                element.srclang === captionLanguage
                    ? window.setTimeout(() => {
                          if (element.readyState !== 2) failed();
                      }, 30_000)
                    : undefined;
            return () => {
                if (timeout !== undefined) window.clearTimeout(timeout);
            };
        });
        return () => {
            controller.abort();
            cleanups.forEach((cleanup) => cleanup());
        };
    }, [
        playerKey,
        youtubeId,
        captionLanguage,
        captionResourceKey,
        selectedCaptionKey,
        captionRetries,
    ]);

    // A YouTube recording loads when its play button is pressed. The press starts it, from a time if one is given.
    const startYoutube = useCallback(
        (seconds?: number) => {
            if (seconds !== undefined) setResumeTimeSeconds(Math.max(0, seconds));
            youtubeStartedRef.current = youtubeId;
            setYoutubeStartedId(youtubeId);
            setMediaTransition(null);
            resumePlaybackRef.current = true;
        },
        [youtubeId],
    );

    useImperativeHandle(controlRef, () => {
        const seekTo = (seconds: number) => {
            const target = Math.max(0, seconds);
            if (youtubeId && youtubeStartedRef.current !== youtubeId) {
                // Nothing has loaded for this recording yet, so the time waits for the press.
                setResumeTimeSeconds(target);
                return Boolean(selectedAudio);
            }
            const player = youtubeId ? reactPlayerRef.current : localPlayerRef.current;
            if (player && player.readyState >= 1 && activePlayerKeyRef.current === playerKey) {
                // A time past the end lands at the end, as the resume path does.
                const duration = Number(player.duration);
                player.currentTime =
                    Number.isFinite(duration) && duration > 0
                        ? Math.min(target, Math.max(0, duration - 0.05))
                        : target;
                void player.play()?.catch(() => undefined);
                return true;
            }
            // Not loaded yet: the resume path seeks once metadata arrives, then plays.
            setResumeTimeSeconds(target);
            resumePlaybackRef.current = true;
            return Boolean(selectedAudio && (youtubeId || mediaUrl));
        };
        return {
            seekTo,
            play: (seconds?: number) => {
                if (youtubeId && youtubeStartedRef.current !== youtubeId) {
                    startYoutube(seconds);
                    return Boolean(selectedAudio);
                }
                const player = youtubeId ? reactPlayerRef.current : localPlayerRef.current;
                return seekTo(seconds ?? player?.currentTime ?? 0);
            },
        };
    }, [mediaUrl, playerKey, selectedAudio, startYoutube, youtubeId]);

    if (!selectedAudio) return null;

    if (!youtubeId && !mediaUrl) return null;

    const rememberPlayback = () => {
        // Rapid changes must retain the pending handoff rather than sample an
        // unready replacement's initial zero position.
        if (readyPlayerKey !== playerKey) return;
        if (localPlayerRef.current) {
            if (localPlayerRef.current.readyState === 0) return;
            setResumeTimeSeconds(localPlayerRef.current.currentTime || 0);
            resumePlaybackRef.current =
                !localPlayerRef.current.paused && !localPlayerRef.current.ended;
            return;
        }
        setResumeTimeSeconds(reactPlayerRef.current?.currentTime || 0);
        const player = reactPlayerRef.current;
        resumePlaybackRef.current = Boolean(player && !player.paused && !player.ended);
    };

    const changeAudio = (nextIndex: number) => {
        const nextAudio = audioTracks[nextIndex];
        if (nextAudio && timeline(nextAudio) === timeline(selectedAudio)) {
            rememberPlayback();
        } else {
            setResumeTimeSeconds(0);
            resumePlaybackRef.current = false;
        }
        if (nextAudio) {
            setMediaTransition(__('Switching spoken language…', 'iarf-network'));
            setSelectedAudioChoice({ scope: selectionScope, key: trackIdentity(nextAudio) });
        }
    };

    const changePlaybackSource = (
        nextIndex: number,
        message = __('Switching player…', 'iarf-network'),
    ) => {
        const nextSource = playbackSources[nextIndex];
        if (!nextSource || nextIndex === playbackSourceIndex) return;
        rememberPlayback();
        setMediaTransition(message);
        setSelectedSourceChoice({ scope: playbackSourceScope, key: sourceIdentity(nextSource) });
    };

    const changeCaption = (language: string) => {
        const nextCaption = captions.find((track) => trackLanguage(track) === language);
        const directCaption = nextCaption ? chooseCaptionSource(nextCaption) : undefined;
        const nativeSource = playbackSources[nativePlaybackSourceIndex];
        if (youtubeId) rememberPlayback();
        if (youtubeId && language !== 'off' && directCaption && nativeSource) {
            setMediaTransition(
                sprintf(
                    /* translators: 1: the language of the subtitles, 2: short name of the organisation. */
                    __('Loading %1$s subtitles in the %2$s player…', 'iarf-network'),
                    labelForLanguage(language),
                    networkShortName(),
                ),
            );
            setSelectedSourceChoice({
                scope: playbackSourceScope,
                key: sourceIdentity(nativeSource),
            });
        } else if (selectedSource) {
            // Off and native caption changes must not remount or switch video.
            setSelectedSourceChoice({
                scope: playbackSourceScope,
                key: sourceIdentity(selectedSource),
            });
            if (youtubeId) setMediaTransition(__('Switching subtitles…', 'iarf-network'));
        }
        setCaptionChoice({ scope: selectionScope, language });
    };

    const restorePosition = () => {
        if (activePlayerKeyRef.current !== playerKey) return;
        playbackRecovered();
        const player = reactPlayerRef.current;
        if (player && resumeTimeSeconds > 0) player.currentTime = resumeTimeSeconds;
        if (player && resumePlaybackRef.current) void player.play().catch(() => undefined);
        setResumeTimeSeconds(0);
        resumePlaybackRef.current = false;
        setMediaTransition(null);
        telemetryHandlers.ready(player?.currentTime || 0, player?.duration || 0);
    };

    const reactSample = () => ({
        position: reactPlayerRef.current?.currentTime || 0,
        duration: reactPlayerRef.current?.duration || 0,
    });

    // YouTube preferences apply on iframe creation; canonical VTT uses native video.
    const youtubeCaptionCode =
        captionLanguage === 'off' ? undefined : youtubeCodeFor(captionLanguage, languageRegistry);
    const youtubeInterfaceCode = youtubeCodeFor(pageLanguage, languageRegistry);

    return (
        <section className={className} aria-label={__('Recording player', 'iarf-network')}>
            {(playbackSources.length > 1 ||
                audioTracks.length > 1 ||
                captions.length > 0 ||
                youtubeAlternateAudioLanguages.length > 0) && (
                <div className="mb-3 flex flex-col gap-3 rounded-xl border border-gray-200 bg-gray-50 p-3 sm:flex-row sm:flex-wrap sm:items-end">
                    {playbackSources.length > 1 && (
                        <div className="min-w-0 flex-1 sm:min-w-52 sm:flex-none">
                            <label
                                htmlFor={`${controlId}-source`}
                                className="block text-xs font-bold text-gray-600"
                            >
                                {__('Playback source', 'iarf-network')}
                            </label>
                            <select
                                id={`${controlId}-source`}
                                value={playbackSourceIndex}
                                onChange={(event) =>
                                    changePlaybackSource(Number(event.target.value))
                                }
                                className="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800"
                            >
                                {playbackSources.map((source, index) => (
                                    <option key={sourceIdentity(source)} value={index}>
                                        {playbackSourceLabel(source)}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                    {audioTracks.length > 1 && (
                        <div className="min-w-0 flex-1 sm:min-w-52 sm:flex-none">
                            <label
                                htmlFor={`${controlId}-audio`}
                                className="block text-xs font-bold text-gray-600"
                            >
                                {__('Spoken language', 'iarf-network')}
                            </label>
                            <select
                                id={`${controlId}-audio`}
                                value={audioIndex}
                                onChange={(event) => changeAudio(Number(event.target.value))}
                                className="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800"
                            >
                                {audioTracks.map((track, index) => (
                                    <option
                                        key={track.id || `${trackLanguage(track)}:${track.label}`}
                                        value={index}
                                    >
                                        {audioLabel(track)}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                    {captions.length > 0 && (
                        <div className="min-w-0 flex-1 sm:min-w-44 sm:flex-none">
                            <label
                                htmlFor={`${controlId}-subtitles`}
                                className="block text-xs font-bold text-gray-600"
                            >
                                {__('Subtitles', 'iarf-network')}
                            </label>
                            <select
                                id={`${controlId}-subtitles`}
                                value={captionLanguage}
                                onChange={(event) => changeCaption(event.target.value)}
                                className="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-800"
                            >
                                <option value="off">
                                    {_x('Off', 'subtitles menu', 'iarf-network')}
                                </option>
                                {captions.map((track) => {
                                    const language = trackLanguage(track);
                                    return (
                                        <option key={track.id || language} value={language}>
                                            {labelForLanguage(language)}
                                        </option>
                                    );
                                })}
                            </select>
                        </div>
                    )}
                    <div className="w-full basis-full text-xs leading-5 text-gray-500">
                        {youtubeNeedsNativeCaptions ? (
                            <button
                                type="button"
                                onClick={() =>
                                    changePlaybackSource(
                                        nativePlaybackSourceIndex,
                                        sprintf(
                                            /* translators: 1: the language of the subtitles, 2: short name of the organisation. */
                                            __(
                                                'Loading %1$s subtitles in the %2$s player…',
                                                'iarf-network',
                                            ),
                                            labelForLanguage(captionLanguage),
                                            networkShortName(),
                                        ),
                                    )
                                }
                                className="font-semibold text-blue-700 underline decoration-blue-300 underline-offset-2 hover:text-blue-900"
                            >
                                {sprintf(
                                    /* translators: 1: short name of the organisation, 2: the language of the subtitles. */
                                    __(
                                        'Use %1$s player for exact %2$s subtitles (YouTube controls its own captions)',
                                        'iarf-network',
                                    ),
                                    networkShortName(),
                                    labelForLanguage(captionLanguage),
                                )}
                            </button>
                        ) : playbackSources.length > 1 ? (
                            <span>
                                {sprintf(
                                    /* translators: %s: short name of the organisation. */
                                    __(
                                        'Only the selected player loads. Try the %s player if YouTube is unavailable.',
                                        'iarf-network',
                                    ),
                                    networkShortName(),
                                )}
                            </span>
                        ) : youtubeAlternateAudioLanguages.length > 0 ? (
                            <span>
                                {sprintf(
                                    /* translators: %s: comma-separated list of languages. */
                                    __(
                                        'Additional spoken languages are available in %s. Choose one in the YouTube player under Settings → Audio track.',
                                        'iarf-network',
                                    ),
                                    youtubeAlternateAudioLanguages
                                        .map((language) => labelForLanguage(language))
                                        .join(', '),
                                )}
                            </span>
                        ) : (
                            <span>
                                {__(
                                    'Spoken language and subtitles can be selected independently.',
                                    'iarf-network',
                                )}
                            </span>
                        )}
                        {youtubeId && !youtubeNeedsNativeCaptions && (
                            <p>
                                {__(
                                    'YouTube controls its own captions. Use its CC or Settings controls to turn subtitles off.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                    </div>
                </div>
            )}
            {playbackFailed && (
                <div
                    role="alert"
                    className="mb-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950"
                >
                    <p className="m-0 font-semibold">
                        {readyPlayerKey === playerKey
                            ? __('Playback has stalled.', 'iarf-network')
                            : __('The recording couldn’t be loaded.', 'iarf-network')}
                    </p>
                    <p className="mb-3 mt-1">
                        {playbackSources.length > 1
                            ? __(
                                  'Try again, or choose another playback source above. If neither works, please let the course team know.',
                                  'iarf-network',
                              )
                            : __(
                                  'Please try again. If it still won’t play, let the course team know which session you’re trying to watch.',
                                  'iarf-network',
                              )}
                    </p>
                    <button
                        type="button"
                        onClick={() => {
                            rememberPlayback();
                            setRetryAttempt((attempt) => attempt + 1);
                            setMediaTransition(__('Loading recording…', 'iarf-network'));
                        }}
                        className="rounded-lg border border-amber-300 bg-white px-4 py-2 font-semibold text-amber-950 hover:bg-amber-100"
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                </div>
            )}
            {captionFailed && (
                <div
                    role="alert"
                    className="mb-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950"
                >
                    <p>
                        {sprintf(
                            /* translators: %s: the language of the subtitles. */
                            __(
                                'The %s subtitles couldn’t be loaded. The recording can still play.',
                                'iarf-network',
                            ),
                            labelForLanguage(captionLanguage),
                        )}
                    </p>
                    <button
                        type="button"
                        className="font-semibold underline"
                        onClick={() => {
                            setFailedCaptionKey(null);
                            setCaptionRetries((previous) => ({
                                ...previous,
                                [selectedCaptionKey]: (previous[selectedCaptionKey] || 0) + 1,
                            }));
                        }}
                    >
                        {__('Retry subtitles', 'iarf-network')}
                    </button>
                </div>
            )}
            <div className="relative aspect-video w-full overflow-hidden rounded-xl bg-black shadow-lg">
                {!playbackFailed &&
                    readyPlayerKey === playerKey &&
                    bufferingPlayerKey === playerKey && (
                        <div
                            className="pointer-events-none absolute right-3 top-3 z-10 rounded-lg bg-slate-950/85 px-3 py-2 text-sm font-semibold text-white"
                            role="status"
                            aria-live="polite"
                        >
                            {__('Buffering recording…', 'iarf-network')}
                        </div>
                    )}
                {!waitsForPress && !playbackFailed && readyPlayerKey !== playerKey && (
                    <div
                        className="absolute inset-0 z-10 flex items-center justify-center bg-slate-950/85 text-sm font-semibold text-white"
                        role="status"
                        aria-live="polite"
                    >
                        <span className="flex items-center gap-3 rounded-full bg-white/10 px-4 py-2.5 backdrop-blur-sm">
                            <span
                                className="h-4 w-4 animate-spin rounded-full border-2 border-white/35 border-t-white"
                                aria-hidden="true"
                            />
                            {mediaTransition || __('Loading recording…', 'iarf-network')}
                        </span>
                    </div>
                )}
                {waitsForPress ? (
                    <ClickToPlayVideo
                        embedUrl={`https://www.youtube-nocookie.com/embed/${youtubeId}`}
                        title={entity.title || __('YouTube video', 'iarf-network')}
                        playLabel={sprintf(
                            /* translators: %s: the title of the recording. */
                            __('Play video %s', 'iarf-network'),
                            entity.title || __('YouTube video', 'iarf-network'),
                        )}
                        onPress={() => startYoutube()}
                    />
                ) : youtubeId ? (
                    <ReactPlayer
                        key={playerKey}
                        ref={(player) => {
                            reactPlayerRef.current = player;
                            // A suspended custom element can load metadata before React
                            // attaches its handlers. Recover that already-ready state.
                            if (player && player.readyState >= 1 && readyPlayerKey !== playerKey) {
                                queueMicrotask(() => {
                                    if (reactPlayerRef.current === player) restorePosition();
                                });
                            }
                        }}
                        src={`https://www.youtube-nocookie.com/watch?v=${youtubeId}`}
                        width="100%"
                        height="100%"
                        style={{ minWidth: 0, minHeight: 0 }}
                        controls
                        playsInline
                        onLoadedMetadata={restorePosition}
                        onPlay={() => {
                            const sample = reactSample();
                            telemetryHandlers.play(sample.position, sample.duration);
                        }}
                        onPause={() => {
                            if (activePlayerKeyRef.current !== playerKey) return;
                            if (readyPlayerKey === playerKey) {
                                clearPlaybackWatch();
                                setBufferingPlayerKey(null);
                            }
                            const sample = reactSample();
                            telemetryHandlers.pause(sample.position, sample.duration);
                        }}
                        onWaiting={() => {
                            if (activePlayerKeyRef.current !== playerKey) return;
                            telemetryHandlers.bufferStart();
                            setBufferingPlayerKey(playerKey);
                            watchPlayback();
                        }}
                        onPlaying={() => {
                            if (activePlayerKeyRef.current !== playerKey) return;
                            playbackRecovered();
                            telemetryHandlers.bufferEnd();
                        }}
                        onTimeUpdate={(event) => {
                            if (activePlayerKeyRef.current !== playerKey) return;
                            const player = event.currentTarget;
                            if (
                                !player.seeking &&
                                (progressRef.current.key !== playerKey ||
                                    Math.abs(player.currentTime - progressRef.current.position) >
                                        0.05)
                            ) {
                                progressRef.current = {
                                    key: playerKey,
                                    position: player.currentTime,
                                };
                                playbackRecovered();
                            }
                            telemetryHandlers.progress(player.currentTime, player.duration);
                            onProgress?.(
                                player.currentTime,
                                player.duration,
                                !player.paused && !player.seeking,
                            );
                        }}
                        onSeeked={(event) =>
                            telemetryHandlers.seek(
                                event.currentTarget.currentTime,
                                event.currentTarget.duration,
                            )
                        }
                        onEnded={() => {
                            if (activePlayerKeyRef.current !== playerKey) return;
                            playbackRecovered();
                            const sample = reactSample();
                            telemetryHandlers.ended(sample.position, sample.duration);
                        }}
                        onError={reportPlaybackFailure}
                        onRateChange={(event) =>
                            telemetryHandlers.playbackRate(event.currentTarget.playbackRate)
                        }
                        config={{
                            youtube: {
                                origin: typeof window !== 'undefined' ? window.location.origin : '',
                                widget_referrer:
                                    typeof window !== 'undefined' ? window.location.href : '',
                                referrerpolicy: 'strict-origin-when-cross-origin',
                                rel: 0,
                                iv_load_policy: 3,
                                hl: youtubeInterfaceCode,
                                ...(resumeTimeSeconds > 0
                                    ? { start: Math.floor(resumeTimeSeconds) }
                                    : {}),
                                cc_load_policy: youtubeCaptionCode ? 1 : 0,
                                ...(youtubeCaptionCode ? { cc_lang_pref: youtubeCaptionCode } : {}),
                            },
                        }}
                    />
                ) : (
                    <video
                        key={playerKey}
                        ref={attachNativePlayer}
                        controls
                        preload="metadata"
                        playsInline
                        className="h-full w-full"
                        src={mediaUrl}
                        onLoadedMetadata={(event) => {
                            if (
                                event.currentTarget !== localPlayerRef.current ||
                                activePlayerKeyRef.current !== playerKey
                            )
                                return;
                            if (resumeTimeSeconds > 0)
                                event.currentTarget.currentTime = Math.min(
                                    resumeTimeSeconds,
                                    Number.isFinite(event.currentTarget.duration)
                                        ? Math.max(0, event.currentTarget.duration - 0.05)
                                        : resumeTimeSeconds,
                                );
                            Array.from(event.currentTarget.textTracks).forEach((textTrack) => {
                                textTrack.mode =
                                    captionLanguage !== 'off' &&
                                    textTrack.language === captionLanguage
                                        ? 'showing'
                                        : 'disabled';
                            });
                            telemetryHandlers.ready(
                                event.currentTarget.currentTime,
                                event.currentTarget.duration,
                            );
                            nativeReady(event.currentTarget, true);
                        }}
                        onLoadedData={(event) => nativeReady(event.currentTarget)}
                        onCanPlay={(event) => nativeReady(event.currentTarget)}
                        onPlay={(event) => {
                            if (!nativeIsCurrent(event.currentTarget)) return;
                            watchPlayback();
                            telemetryHandlers.play(
                                event.currentTarget.currentTime,
                                event.currentTarget.duration,
                            );
                        }}
                        onPause={(event) => {
                            if (!nativeIsCurrent(event.currentTarget)) return;
                            if (readyPlayerKey === playerKey && !event.currentTarget.seeking) {
                                clearPlaybackWatch();
                                setBufferingPlayerKey(null);
                            }
                            telemetryHandlers.pause(
                                event.currentTarget.currentTime,
                                event.currentTarget.duration,
                            );
                        }}
                        onWaiting={(event) => nativeWaiting(event.currentTarget)}
                        onStalled={(event) => nativeWaiting(event.currentTarget)}
                        onSeeking={(event) => nativeWaiting(event.currentTarget)}
                        onPlaying={(event) => {
                            if (!nativeIsCurrent(event.currentTarget)) return;
                            nativeReady(event.currentTarget);
                            telemetryHandlers.bufferEnd();
                        }}
                        onError={reportPlaybackFailure}
                        onTimeUpdate={(event) => {
                            const player = event.currentTarget;
                            if (!nativeIsCurrent(player)) return;
                            if (
                                progressRef.current.key !== playerKey ||
                                Math.abs(player.currentTime - progressRef.current.position) > 0.05
                            ) {
                                progressRef.current = {
                                    key: playerKey,
                                    position: player.currentTime,
                                };
                                nativeReady(player);
                            }
                            telemetryHandlers.progress(player.currentTime, player.duration);
                            onProgress?.(
                                player.currentTime,
                                player.duration,
                                !player.paused && !player.seeking,
                            );
                        }}
                        onSeeked={(event) => {
                            if (!nativeIsCurrent(event.currentTarget)) return;
                            nativeReady(event.currentTarget);
                            telemetryHandlers.seek(
                                event.currentTarget.currentTime,
                                event.currentTarget.duration,
                            );
                        }}
                        onEnded={(event) => {
                            if (!nativeIsCurrent(event.currentTarget)) return;
                            playbackRecovered();
                            telemetryHandlers.ended(
                                event.currentTarget.currentTime,
                                event.currentTarget.duration,
                            );
                        }}
                        onRateChange={(event) =>
                            telemetryHandlers.playbackRate(event.currentTarget.playbackRate)
                        }
                    >
                        {captions.map((track) => {
                            const captionSource = chooseCaptionSource(track);
                            const url = sourceUrl(captionSource);
                            if (!url) return null;
                            const language = trackLanguage(track);
                            return (
                                <track
                                    key={`${captionKeyFor(track)}:${captionRetries[captionKeyFor(track)] || 0}`}
                                    data-caption-resource={captionKeyFor(track)}
                                    kind="captions"
                                    src={url}
                                    srcLang={language}
                                    label={labelForLanguage(language)}
                                    default={captionLanguage === language}
                                />
                            );
                        })}
                        {__('Your browser does not support HTML video.', 'iarf-network')}
                    </video>
                )}
            </div>
        </section>
    );
}
