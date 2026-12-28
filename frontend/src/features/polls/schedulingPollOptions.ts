export type SchedulingPollTimeMode = 'none' | 'global' | 'per-day';

export interface SchedulingPollDraft {
    selectedDates: string[];
    timeMode: SchedulingPollTimeMode;
    globalTimes: string;
    perDayTimes: Record<string, string>;
}

export interface SchedulingPollBuildResult {
    options: string[];
    invalidTimeTokens: Record<string, string[]>;
    missingTimeDates: string[];
}

type SchedulingPollOptionInput = string | { value?: string };

const DATE_KEY_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;

export function isSchedulingDateKey(value: string): boolean {
    const match = value.match(DATE_KEY_PATTERN);
    if (!match) return false;
    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    const parsed = new Date(year, month - 1, day);
    return (
        parsed.getFullYear() === year && parsed.getMonth() === month - 1 && parsed.getDate() === day
    );
}

export function schedulingDateFromKey(key: string): Date {
    const [year, month, day] = key.split('-').map(Number);
    return new Date(year, month - 1, day);
}

export function parseSchedulingPollTimes(value: string): {
    valid: string[];
    invalid: string[];
} {
    const valid: string[] = [];
    const invalid: string[] = [];
    const seenValid = new Set<string>();
    const seenInvalid = new Set<string>();

    value
        .split(/[\s,]+/)
        .map((token) => token.trim())
        .filter(Boolean)
        .forEach((token) => {
            const match = token.match(/^(\d{1,2}):(\d{2})$/);
            const hour = match ? Number(match[1]) : -1;
            const minute = match ? Number(match[2]) : -1;
            if (!match || hour > 23 || minute > 59) {
                if (!seenInvalid.has(token)) {
                    invalid.push(token);
                    seenInvalid.add(token);
                }
                return;
            }

            const normalized = `${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
            if (!seenValid.has(normalized)) {
                valid.push(normalized);
                seenValid.add(normalized);
            }
        });

    return { valid, invalid };
}

export function createSchedulingPollDraft(
    options: SchedulingPollOptionInput[] = [],
    defaultTimeMode: SchedulingPollTimeMode = 'none',
): SchedulingPollDraft {
    const timesByDate = new Map<string, string[]>();
    let hasTimedOption = false;

    options.forEach((option) => {
        const value = (typeof option === 'string' ? option : option.value || '').trim();
        const match = value.match(/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{1,2}:\d{2}))?$/);
        if (!match || !isSchedulingDateKey(match[1])) return;

        const date = match[1];
        const times = timesByDate.get(date) || [];
        if (match[2]) {
            const parsed = parseSchedulingPollTimes(match[2]);
            const time = parsed.valid[0];
            if (time && !times.includes(time)) {
                times.push(time);
                hasTimedOption = true;
            }
        }
        timesByDate.set(date, times);
    });

    const selectedDates = [...timesByDate.keys()].sort();
    if (selectedDates.length === 0) {
        return {
            selectedDates: [],
            timeMode: defaultTimeMode,
            globalTimes: '',
            perDayTimes: {},
        };
    }

    if (!hasTimedOption) {
        return {
            selectedDates,
            timeMode: 'none',
            globalTimes: '',
            perDayTimes: {},
        };
    }

    const firstTimes = timesByDate.get(selectedDates[0]) || [];
    const hasSameTimesForEveryDate =
        firstTimes.length > 0 &&
        selectedDates.every((date) => {
            const times = timesByDate.get(date) || [];
            return (
                times.length === firstTimes.length &&
                times.every((time, index) => time === firstTimes[index])
            );
        });

    if (hasSameTimesForEveryDate) {
        return {
            selectedDates,
            timeMode: 'global',
            globalTimes: firstTimes.join(', '),
            perDayTimes: {},
        };
    }

    return {
        selectedDates,
        timeMode: 'per-day',
        globalTimes: '',
        perDayTimes: Object.fromEntries(
            selectedDates.map((date) => [date, (timesByDate.get(date) || []).join(', ')]),
        ),
    };
}

export function setSchedulingDateSelected(
    draft: SchedulingPollDraft,
    date: string,
    selected: boolean,
): SchedulingPollDraft {
    if (!isSchedulingDateKey(date)) return draft;
    const dates = new Set(draft.selectedDates);
    const perDayTimes = { ...draft.perDayTimes };

    if (selected) {
        dates.add(date);
    } else {
        dates.delete(date);
        delete perDayTimes[date];
    }

    return {
        ...draft,
        selectedDates: [...dates].sort(),
        perDayTimes,
    };
}

export function buildSchedulingPollOptions(
    draft: SchedulingPollDraft,
    { requireTimes = false }: { requireTimes?: boolean } = {},
): SchedulingPollBuildResult {
    const selectedDates = [...new Set(draft.selectedDates)].filter(isSchedulingDateKey).sort();
    const result: SchedulingPollBuildResult = {
        options: [],
        invalidTimeTokens: {},
        missingTimeDates: [],
    };

    if (draft.timeMode === 'none') {
        if (requireTimes) result.missingTimeDates = selectedDates;
        else result.options = selectedDates;
        return result;
    }

    if (draft.timeMode === 'global') {
        const parsed = parseSchedulingPollTimes(draft.globalTimes);
        if (parsed.invalid.length > 0) result.invalidTimeTokens.global = parsed.invalid;
        if (parsed.valid.length === 0) {
            result.missingTimeDates = selectedDates;
            return result;
        }
        result.options = selectedDates.flatMap((date) =>
            parsed.valid.map((time) => `${date} ${time}`),
        );
        return result;
    }

    selectedDates.forEach((date) => {
        const parsed = parseSchedulingPollTimes(draft.perDayTimes[date] || '');
        if (parsed.invalid.length > 0) result.invalidTimeTokens[date] = parsed.invalid;
        if (parsed.valid.length > 0) {
            parsed.valid.forEach((time) => result.options.push(`${date} ${time}`));
        } else if (requireTimes) {
            result.missingTimeDates.push(date);
        } else {
            result.options.push(date);
        }
    });

    return result;
}
