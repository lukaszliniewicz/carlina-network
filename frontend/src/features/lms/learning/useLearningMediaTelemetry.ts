import { useCallback, useEffect, useMemo, useRef } from 'react';
import { postLearningEvents, type LearningEventInput } from '@/api/lms/learning';

export interface LearningMediaTelemetryContext {
    enabled: boolean;
    courseId: number;
    syllabusId?: number;
    mediaTrackId?: number;
    timelineGroup?: string;
    language?: string;
    provider?: string;
    mediaKey?: string;
}

type TimeSample = { position: number; duration: number };

const uuid = () => {
    if (typeof globalThis.crypto?.randomUUID === 'function') return globalThis.crypto.randomUUID();
    const bytes = new Uint8Array(16);
    globalThis.crypto?.getRandomValues?.(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const value = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${value.slice(0, 8)}-${value.slice(8, 12)}-${value.slice(12, 16)}-${value.slice(16, 20)}-${value.slice(20)}`;
};

const finite = (value: number) => (Number.isFinite(value) ? Math.max(0, value) : 0);

export function useLearningMediaTelemetry(context: LearningMediaTelemetryContext) {
    const contextRef = useRef(context);
    const sessionRef = useRef(uuid());
    const sequenceRef = useRef(0);
    const queueRef = useRef<LearningEventInput[]>([]);
    const flushingRef = useRef(false);
    const playingRef = useRef(false);
    const bufferingRef = useRef(false);
    const playbackRateRef = useRef(1);
    const sampleRef = useRef<TimeSample>({ position: 0, duration: 0 });
    const lastEvidenceRef = useRef({ at: 0, position: 0 });
    /** The page was left while playing, and the time until then has been reported. */
    const awayRef = useRef(false);
    const previousMediaKeyRef = useRef(context.mediaKey);

    useEffect(() => {
        contextRef.current = context;
    }, [context]);

    const buildEvent = useCallback(
        (
            eventType: LearningEventInput['event_type'],
            sample: TimeSample = sampleRef.current,
            active = false,
            visible = document.visibilityState === 'visible',
        ): LearningEventInput | null => {
            const current = contextRef.current;
            if (!current.enabled || !current.courseId) return null;
            const now = performance.now();
            const last = lastEvidenceRef.current;
            const wallMs = active ? Math.min(20_000, Math.max(0, now - last.at)) : 0;
            const currentPosition = finite(sample.position);
            const previousPosition = finite(last.position);
            const mediaDeltaMs = active
                ? Math.min(80_000, Math.abs(currentPosition - previousPosition) * 1000)
                : 0;
            lastEvidenceRef.current = { at: now, position: currentPosition };
            sequenceRef.current += 1;
            return {
                event_uuid: uuid(),
                event_version: 1,
                event_type: eventType,
                session_uuid: sessionRef.current,
                sequence_no: sequenceRef.current,
                occurred_at: new Date().toISOString(),
                syllabus_id: current.syllabusId || undefined,
                media_track_id: current.mediaTrackId || undefined,
                timeline_group: current.timelineGroup || 'default',
                position_ms: Math.round(currentPosition * 1000),
                duration_ms: Math.round(finite(sample.duration) * 1000),
                range_start_ms: Math.round(Math.min(previousPosition, currentPosition) * 1000),
                range_end_ms: Math.round(Math.max(previousPosition, currentPosition) * 1000),
                wall_active_ms: Math.round(wallMs),
                media_delta_ms: Math.round(mediaDeltaMs),
                playback_rate: playbackRateRef.current,
                document_visible: visible,
                active_playback: active && playingRef.current,
                buffering: bufferingRef.current,
                language: current.language,
                provider: current.provider,
            };
        },
        [],
    );

    // eslint-disable-next-line react-hooks/preserve-manual-memoization -- stable queue flushing is required by pagehide and interval listeners.
    const flush = useCallback(async (keepalive = false) => {
        const current = contextRef.current;
        if (!current.enabled || !current.courseId || !queueRef.current.length) return;
        if (keepalive && typeof fetch === 'function') {
            // There is no later: send all that waits, whatever else is on its way.
            const settings = window.IARF_Settings || {};
            const root = String(settings.root || '/wp-json/').replace(/\/?$/, '/');
            while (queueRef.current.length) {
                void fetch(
                    `${root}iarf-lms/v1/courses/${current.courseId}/learning-events/batch`,
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        keepalive: true,
                        headers: {
                            'Content-Type': 'application/json',
                            'X-WP-Nonce': String(settings.nonce || ''),
                        },
                        body: JSON.stringify({ events: queueRef.current.splice(0, 20) }),
                    },
                    // Page dismissal is best effort; evidence is never used as sole proof.
                ).catch(() => {});
            }
            return;
        }
        if (flushingRef.current) return;
        const batch = queueRef.current.splice(0, 20);
        flushingRef.current = true;
        let delivered = false;
        try {
            await postLearningEvents(current.courseId, batch);
            delivered = true;
        } catch {
            queueRef.current.unshift(...batch);
            queueRef.current = queueRef.current.slice(0, 100);
        } finally {
            flushingRef.current = false;
            // After failure, preserve the batch and wait for a later event or timer.
            // Immediate recursion would hammer an unavailable endpoint indefinitely.
            if (delivered && queueRef.current.length >= 20) void flush(false);
        }
    }, []);

    const emit = useCallback(
        (
            type: LearningEventInput['event_type'],
            sample?: TimeSample,
            active = false,
            visible?: boolean,
        ) => {
            const event = buildEvent(type, sample, active, visible);
            if (!event) return;
            queueRef.current.push(event);
            if (queueRef.current.length >= 20 || ['pause', 'ended', 'page_hidden'].includes(type))
                void flush(type === 'page_hidden');
        },
        [buildEvent, flush],
    );

    /** Playing time counts from here: what came before was a wait, or was reported. */
    const restartEvidence = useCallback(() => {
        lastEvidenceRef.current = {
            at: performance.now(),
            position: sampleRef.current.position,
        };
    }, []);

    const handlers = useMemo(
        () => ({
            ready: (position = 0, duration = 0) => {
                sampleRef.current = { position: finite(position), duration: finite(duration) };
                lastEvidenceRef.current = { at: performance.now(), position: finite(position) };
                emit('player_ready', sampleRef.current);
            },
            play: (position: number, duration: number) => {
                playingRef.current = true;
                bufferingRef.current = false;
                sampleRef.current = { position: finite(position), duration: finite(duration) };
                lastEvidenceRef.current = { at: performance.now(), position: finite(position) };
                emit('play', sampleRef.current);
            },
            pause: (position: number, duration: number) => {
                sampleRef.current = { position: finite(position), duration: finite(duration) };
                emit('pause', sampleRef.current, true);
                playingRef.current = false;
            },
            // Waits are not reported, only kept out of the playing time: dragging the seek bar
            // alone raises dozens of them.
            bufferStart: () => {
                bufferingRef.current = true;
            },
            bufferEnd: () => {
                bufferingRef.current = false;
                restartEvidence();
            },
            progress: (position: number, duration: number) => {
                const previous = sampleRef.current.position;
                sampleRef.current = { position: finite(position), duration: finite(duration) };
                if (Math.abs(position - previous) > 8) {
                    lastEvidenceRef.current = { at: performance.now(), position: finite(position) };
                    emit('seek', sampleRef.current);
                } else if (bufferingRef.current && playingRef.current && position > previous) {
                    // It moves on, so it plays. A stalled download raises a wait without an end
                    // while the player still has enough to go on with.
                    bufferingRef.current = false;
                    restartEvidence();
                }
            },
            seek: (position: number, duration: number) => {
                sampleRef.current = { position: finite(position), duration: finite(duration) };
                lastEvidenceRef.current = { at: performance.now(), position: finite(position) };
                emit('seek', sampleRef.current);
            },
            ended: (position: number, duration: number) => {
                sampleRef.current = { position: finite(position), duration: finite(duration) };
                emit('ended', sampleRef.current, true);
                playingRef.current = false;
            },
            playbackRate: (rate: number) => {
                playbackRateRef.current = Math.max(0.25, Math.min(4, finite(rate) || 1));
            },
        }),
        [emit, restartEvidence],
    );

    useEffect(() => {
        const timer = window.setInterval(() => {
            // Playing counts out of view too: the event records whether the page was in view.
            if (
                playingRef.current &&
                !bufferingRef.current &&
                sampleRef.current.position !== lastEvidenceRef.current.position
            )
                emit('heartbeat', sampleRef.current, true);
            if (queueRef.current.length) void flush(false);
        }, 15_000);
        return () => window.clearInterval(timer);
    }, [emit, flush]);

    useEffect(() => {
        // Until this moment the page was in view, so the time since the last report counts.
        const leave = () => {
            if (playingRef.current && !awayRef.current)
                emit('page_hidden', sampleRef.current, true, true);
            else if (playingRef.current && !bufferingRef.current)
                // Already out of view and still playing: what played since the last report is coverage.
                emit('heartbeat', sampleRef.current, true, false);
            void flush(true);
            awayRef.current = true;
        };
        const comeBack = () => {
            // What played out of view since the last report is coverage, not active time.
            if (awayRef.current && playingRef.current && !bufferingRef.current)
                emit('heartbeat', sampleRef.current, true, false);
            awayRef.current = false;
            restartEvidence();
        };
        const onVisibility = () => {
            if (document.visibilityState === 'hidden') leave();
            else comeBack();
        };
        document.addEventListener('visibilitychange', onVisibility);
        window.addEventListener('pagehide', leave);
        window.addEventListener('pageshow', comeBack);
        return () => {
            document.removeEventListener('visibilitychange', onVisibility);
            window.removeEventListener('pagehide', leave);
            window.removeEventListener('pageshow', comeBack);
        };
    }, [emit, flush, restartEvidence]);

    useEffect(() => {
        if (
            previousMediaKeyRef.current &&
            context.mediaKey &&
            previousMediaKeyRef.current !== context.mediaKey
        ) {
            emit('track_change', sampleRef.current);
            sessionRef.current = uuid();
            sequenceRef.current = 0;
            lastEvidenceRef.current = {
                at: performance.now(),
                position: sampleRef.current.position,
            };
        }
        previousMediaKeyRef.current = context.mediaKey;
    }, [context.mediaKey, emit]);

    useEffect(
        () => () => {
            if (queueRef.current.length) void flush(true);
        },
        [flush],
    );

    return handlers;
}
