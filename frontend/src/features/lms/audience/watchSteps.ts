import type { AudienceMetric } from '@/api/lms/audience';

export type WatchStep = Exclude<AudienceMetric, 'open'>;

/** How far a recording must have been played for each step, as a share of its length. */
const STEPS: ReadonlyArray<readonly [WatchStep, number]> = [
    ['start', 0],
    ['reached_25', 0.25],
    ['reached_50', 0.5],
    ['reached_75', 0.75],
    ['finished', 0.9],
];

/** Seconds played on end before a play counts, so that a slip of the finger does not. */
const SETTLED_SECONDS = 5;

/** The player reports its place several times a second; a larger move is somebody seeking. */
const SEEK_SECONDS = 3;

/**
 * Turns a player's progress reports into the steps of one play: once each, in order, and only
 * for a place the recording was played from. Skipping to the end and stopping there counts
 * nothing; skipping ahead and watching on counts the steps passed over too.
 */
export function createWatchSteps(onStep: (step: WatchStep) => void) {
    let last: number | null = null;
    let playedOnEnd = 0;
    let next = 0;

    return (position: number, duration: number, playing: boolean) => {
        if (!Number.isFinite(position) || !Number.isFinite(duration) || duration <= 0) return;
        const moved = last === null ? 0 : position - last;
        last = position;
        if (moved < 0 || moved > SEEK_SECONDS) {
            playedOnEnd = 0;
            return;
        }
        // Drawing the marker along a paused recording is not playing it.
        if (!playing || moved === 0) return;
        playedOnEnd += moved;
        // A recording of a few seconds would never settle.
        if (playedOnEnd < Math.min(SETTLED_SECONDS, duration / 10)) return;
        while (next < STEPS.length && position >= STEPS[next][1] * duration) {
            onStep(STEPS[next][0]);
            next += 1;
        }
    };
}
