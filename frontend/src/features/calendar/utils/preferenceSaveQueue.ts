import type { PersonalCalendarPreferences } from '@/api/calendar';

/** The fields a member can change; the server owns the rest. */
export type PreferencePatch = Partial<
    Omit<PersonalCalendarPreferences, 'schema_version' | 'revision' | 'updated_at'>
>;

/** Builds a change from the preferences as they will be once earlier changes are saved. */
export type PreferenceUpdater = (current: PersonalCalendarPreferences) => PreferencePatch;

export type PreferenceSaveStatus = 'idle' | 'saving' | 'saved' | 'error';

type Waiting = {
    updater: PreferenceUpdater;
    onSuccess?: (saved: PersonalCalendarPreferences) => void;
};

type Options = {
    initial: PersonalCalendarPreferences;
    send: (
        patch: PreferencePatch & { expected_revision: number },
    ) => Promise<PersonalCalendarPreferences>;
    onSaved: (saved: PersonalCalendarPreferences) => void;
    onError: (error: unknown, current: PersonalCalendarPreferences) => void;
    onStatus: (status: PreferenceSaveStatus) => void;
};

const applyPatch = (
    current: PersonalCalendarPreferences,
    patch: PreferencePatch,
): PersonalCalendarPreferences => ({
    ...current,
    ...patch,
    reminder_defaults: patch.reminder_defaults
        ? { ...current.reminder_defaults, ...patch.reminder_defaults }
        : current.reminder_defaults,
});

/**
 * Saves calendar preferences as the member changes them, one request at a time.
 *
 * Every request carries the revision returned by the previous one, so quick changes in a row
 * never trip the server's `expected_revision` guard against each other. Changes made while a
 * request is in flight wait and leave together in the next request. A revision the server
 * rejects (a change made in another tab or device) still fails, and the waiting changes are
 * dropped with it, because they were built on preferences that no longer exist.
 */
export function createPreferenceSaveQueue({ initial, send, onSaved, onError, onStatus }: Options) {
    let latest = initial;
    let inFlight = false;
    let waiting: Waiting[] = [];

    const flush = () => {
        if (inFlight || waiting.length === 0) return;
        const batch = waiting;
        waiting = [];
        let working = latest;
        let patch: PreferencePatch = {};
        for (const entry of batch) {
            const change = entry.updater(working);
            working = applyPatch(working, change);
            patch = {
                ...patch,
                ...change,
                ...(change.reminder_defaults
                    ? { reminder_defaults: working.reminder_defaults }
                    : {}),
            };
        }
        inFlight = true;
        onStatus('saving');
        send({ ...patch, expected_revision: latest.revision }).then(
            (saved) => {
                inFlight = false;
                latest = saved;
                onSaved(saved);
                for (const entry of batch) entry.onSuccess?.(saved);
                if (waiting.length > 0) flush();
                else onStatus('saved');
            },
            (error: unknown) => {
                inFlight = false;
                waiting = [];
                onStatus('error');
                onError(error, latest);
            },
        );
    };

    return {
        enqueue(updater: PreferenceUpdater, onSuccess?: Waiting['onSuccess']) {
            waiting.push({ updater, onSuccess });
            flush();
        },
        /** Adopt a newer copy from the server (a refetch), unless a save is under way. */
        observe(preferences: PersonalCalendarPreferences) {
            if (inFlight || waiting.length > 0) return;
            if (preferences.revision > latest.revision) latest = preferences;
        },
        /** The preferences the next request will build on. */
        current: () => latest,
    };
}

export type PreferenceSaveQueue = ReturnType<typeof createPreferenceSaveQueue>;
