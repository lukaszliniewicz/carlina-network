import type { QueryClient } from '@tanstack/react-query';
import type { MeetingEditorValues } from './meetingDraftValues.ts';
import { furtherDates, MOST_FURTHER_DATES } from './nextMeetingDates.ts';

type Start = Pick<MeetingEditorValues, 'start_at' | 'timezone'>;

/**
 * The change of the first date or the time zone, with the further dates counted again from it. The dates were
 * counted from the start given last, which tells which of the rhythm somebody has left out: they stay out.
 */
export function movedStart(
    values: MeetingEditorValues,
    patch: { start_at: string | null; timezone?: string },
    last: Start,
): Partial<MeetingEditorValues> {
    // While the field is being typed there is no date to count from: the old ones wait for it.
    if (!values.repeat || !patch.start_at) return patch;
    const { rhythm, also_at } = values.repeat;
    const count = (start: string | null, zone: string) =>
        furtherDates(start, zone, rhythm, MOST_FURTHER_DATES);
    const chosen = new Set(also_at.map((date) => Date.parse(date)));
    const kept = count(last.start_at, last.timezone).map((date) => chosen.has(Date.parse(date)));
    const known = kept.filter(Boolean).length === also_at.length;
    const moved = count(patch.start_at, patch.timezone ?? values.timezone);
    return {
        ...patch,
        repeat: {
            rhythm,
            also_at: moved.filter((_, step) => (known ? kept[step] : step < also_at.length)),
        },
    };
}

/** Further meetings are created one after another in the background: the list is read again when they should be there. */
export function readMeetingsAgain(queryClient: QueryClient, groupId: number): void {
    for (const wait of [15_000, 60_000])
        setTimeout(
            () => void queryClient.invalidateQueries({ queryKey: ['group-meetings', groupId] }),
            wait,
        );
}
