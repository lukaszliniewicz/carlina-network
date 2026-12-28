import {
    buildSchedulingPollOptions,
    parseSchedulingPollTimes,
    type SchedulingPollDraft,
} from '../../../../polls/schedulingPollOptions.ts';

export function editorValues(options: string[]): SchedulingPollDraft {
    const byDate = new Map<string, string[]>();
    for (const option of options) {
        const match = option.match(/^(\d{4}-\d{2}-\d{2})(?:[ T](.*))?$/);
        if (match)
            byDate.set(match[1], [
                ...(byDate.get(match[1]) || []),
                ...(match[2] ? [match[2]] : []),
            ]);
    }
    const selectedDates = [...byDate.keys()].sort();
    const perDayTimes = Object.fromEntries(
        [...byDate].map(([date, times]) => [date, times.join(', ')]),
    );
    const first = perDayTimes[selectedDates[0]] || '';
    const global = selectedDates.every((date) => perDayTimes[date] === first);
    return {
        selectedDates,
        timeMode: global ? 'global' : 'per-day',
        globalTimes: first,
        perDayTimes,
    };
}

/** Keep partial dates and invalid time tokens in the saved draft for later correction. */
export function savedOptions(draft: SchedulingPollDraft): string[] {
    const result = buildSchedulingPollOptions(draft, { requireTimes: false }).options;
    for (const date of draft.selectedDates) {
        const raw = draft.timeMode === 'global' ? draft.globalTimes : draft.perDayTimes[date] || '';
        for (const token of parseSchedulingPollTimes(raw).invalid) result.push(`${date} ${token}`);
        if (!result.some((option) => option.startsWith(date))) result.push(date);
    }
    return [...new Set(result)];
}
