import { useEffect, useId, useMemo, useRef, useState } from 'react';
import type { MouseEvent, PointerEvent as ReactPointerEvent } from 'react';
import {
    addMonths,
    eachDayOfInterval,
    endOfMonth,
    endOfWeek,
    format,
    isSameMonth,
    isToday,
    startOfMonth,
    startOfWeek,
    subMonths,
} from 'date-fns';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale, firstDayOfWeek } from '@/shared/i18n/locale';
import Icon from '@/shared/components/Icon';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import {
    buildSchedulingPollOptions,
    schedulingDateFromKey,
    setSchedulingDateSelected,
    type SchedulingPollDraft,
    type SchedulingPollTimeMode,
} from '@/features/polls/schedulingPollOptions';

interface SchedulingPollOptionsEditorProps {
    draft: SchedulingPollDraft;
    onChange: (draft: SchedulingPollDraft) => void;
    timezone: string;
    onTimezoneChange: (timezone: string) => void;
    requireTimes?: boolean;
    showTimezone?: boolean;
    timezoneDisabled?: boolean;
}

interface PaintGesture {
    pointerId: number;
    select: boolean;
    visited: Set<string>;
}

const weekdayLabelList = () => [
    __('Sun', 'iarf-network'),
    __('Mon', 'iarf-network'),
    __('Tue', 'iarf-network'),
    __('Wed', 'iarf-network'),
    __('Thu', 'iarf-network'),
    __('Fri', 'iarf-network'),
    __('Sat', 'iarf-network'),
];

export default function SchedulingPollOptionsEditor({
    draft,
    onChange,
    timezone,
    onTimezoneChange,
    requireTimes = false,
    showTimezone = true,
    timezoneDisabled = false,
}: SchedulingPollOptionsEditorProps) {
    const radioNameId = useId();
    const instructionsId = useId();
    const weekStart = firstDayOfWeek() as 0 | 1 | 2 | 3 | 4 | 5 | 6;
    const weekdays = weekdayLabelList();
    const weekdayLabels = [...weekdays.slice(weekStart), ...weekdays.slice(0, weekStart)];
    const dateText = useMemo(() => {
        const locale = displayLocale();
        return {
            month: new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric' }),
            full: new Intl.DateTimeFormat(locale, { dateStyle: 'full' }),
            long: new Intl.DateTimeFormat(locale, { dateStyle: 'long' }),
            medium: new Intl.DateTimeFormat(locale, { dateStyle: 'medium' }),
            dayNumber: new Intl.NumberFormat(locale),
        };
    }, []);
    const [currentMonth, setCurrentMonth] = useState(() =>
        draft.selectedDates[0] ? schedulingDateFromKey(draft.selectedDates[0]) : new Date(),
    );
    const [isPainting, setIsPainting] = useState(false);
    const draftRef = useRef(draft);
    const gridRef = useRef<HTMLDivElement>(null);
    const gestureRef = useRef<PaintGesture | null>(null);

    useEffect(() => {
        draftRef.current = draft;
    }, [draft]);

    const calendarDays = useMemo(
        () =>
            eachDayOfInterval({
                start: startOfWeek(startOfMonth(currentMonth), { weekStartsOn: weekStart }),
                end: endOfWeek(endOfMonth(currentMonth), { weekStartsOn: weekStart }),
            }),
        [currentMonth, weekStart],
    );

    const selected = useMemo(() => new Set(draft.selectedDates), [draft.selectedDates]);
    const buildResult = useMemo(
        () => buildSchedulingPollOptions(draft, { requireTimes }),
        [draft, requireTimes],
    );
    const invalidGlobalTimes = buildResult.invalidTimeTokens.global || [];

    const commitDraft = (nextDraft: SchedulingPollDraft) => {
        draftRef.current = nextDraft;
        onChange(nextDraft);
    };

    const setDateSelection = (date: string, shouldSelect: boolean) => {
        commitDraft(setSchedulingDateSelected(draftRef.current, date, shouldSelect));
    };

    const visitPaintDate = (date: string) => {
        const gesture = gestureRef.current;
        if (!gesture || gesture.visited.has(date)) return;
        gesture.visited.add(date);
        setDateSelection(date, gesture.select);
    };

    useEffect(() => {
        const finishPainting = (event: PointerEvent) => {
            const gesture = gestureRef.current;
            if (!gesture || event.pointerId !== gesture.pointerId) return;
            gestureRef.current = null;
            setIsPainting(false);
        };

        document.addEventListener('pointerup', finishPainting);
        document.addEventListener('pointercancel', finishPainting);
        return () => {
            document.removeEventListener('pointerup', finishPainting);
            document.removeEventListener('pointercancel', finishPainting);
        };
    }, []);

    const beginPainting = (event: ReactPointerEvent<HTMLButtonElement>, date: string) => {
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        event.preventDefault();
        event.currentTarget.focus();
        const select = !draftRef.current.selectedDates.includes(date);
        gestureRef.current = {
            pointerId: event.pointerId,
            select,
            visited: new Set(),
        };
        setIsPainting(true);
        visitPaintDate(date);
    };

    const continuePainting = (event: ReactPointerEvent<HTMLDivElement>) => {
        const gesture = gestureRef.current;
        if (!gesture || gesture.pointerId !== event.pointerId) return;
        const element = document.elementFromPoint(event.clientX, event.clientY);
        const dateButton =
            element instanceof Element
                ? element.closest<HTMLButtonElement>('[data-scheduling-date]')
                : null;
        if (!dateButton || !gridRef.current?.contains(dateButton)) return;
        const date = dateButton.dataset.schedulingDate;
        if (date) visitPaintDate(date);
    };

    const toggleDateFromKeyboard = (event: MouseEvent<HTMLButtonElement>, date: string) => {
        // Pointer clicks are handled on pointerdown so the initial date is not toggled twice.
        if (event.detail !== 0) return;
        setDateSelection(date, !draftRef.current.selectedDates.includes(date));
    };

    const changeTimeMode = (timeMode: SchedulingPollTimeMode) => {
        commitDraft({ ...draftRef.current, timeMode });
    };

    const clearDates = () => {
        commitDraft({ ...draftRef.current, selectedDates: [], perDayTimes: {} });
    };

    return (
        <div className="space-y-4">
            <div>
                <div className="mb-2 flex items-center justify-between gap-3">
                    <p id={`${radioNameId}-dates`} className="m-0 text-sm font-bold text-gray-700">
                        {__('Select dates', 'iarf-network')}
                    </p>
                    <span role="status" className="text-xs text-gray-600">
                        {sprintf(
                            /* translators: %d: number of dates picked so far. */
                            _n(
                                '%d date selected',
                                '%d dates selected',
                                draft.selectedDates.length,
                                'iarf-network',
                            ),
                            draft.selectedDates.length,
                        )}
                    </span>
                </div>
                <div
                    role="group"
                    aria-labelledby={`${radioNameId}-dates`}
                    className="overflow-hidden rounded-lg border border-gray-200 bg-white"
                >
                    <div className="flex items-center justify-between border-b border-gray-200 bg-gray-50 p-2">
                        <button
                            type="button"
                            onClick={() => setCurrentMonth(subMonths(currentMonth, 1))}
                            className="flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-200"
                            aria-label={__('Previous month', 'iarf-network')}
                        >
                            <Icon name="chevron-left" className="text-xs" />
                        </button>
                        <span className="font-bold text-gray-700">
                            {dateText.month.format(currentMonth)}
                        </span>
                        <button
                            type="button"
                            onClick={() => setCurrentMonth(addMonths(currentMonth, 1))}
                            className="flex h-8 w-8 items-center justify-center rounded-lg text-gray-500 hover:bg-gray-200"
                            aria-label={__('Next month', 'iarf-network')}
                        >
                            <Icon name="chevron-right" className="text-xs" />
                        </button>
                    </div>
                    <div className="grid grid-cols-7 border-b border-gray-200 bg-gray-50 text-center text-[11px] font-bold uppercase text-gray-500">
                        {weekdayLabels.map((day) => (
                            <div key={day} className="py-2">
                                {day}
                            </div>
                        ))}
                    </div>
                    <div
                        ref={gridRef}
                        className={`grid touch-none select-none grid-cols-7 ${isPainting ? 'cursor-crosshair' : ''}`}
                        onPointerMove={continuePainting}
                        aria-describedby={instructionsId}
                    >
                        {calendarDays.map((day) => {
                            const date = format(day, 'yyyy-MM-dd');
                            const isSelected = selected.has(date);
                            const isCurrentMonth = isSameMonth(day, currentMonth);
                            return (
                                <button
                                    key={date}
                                    type="button"
                                    data-scheduling-date={date}
                                    onPointerDown={(event) => beginPainting(event, date)}
                                    onClick={(event) => toggleDateFromKeyboard(event, date)}
                                    onDragStart={(event) => event.preventDefault()}
                                    aria-pressed={isSelected}
                                    title={dateText.full.format(day)}
                                    aria-label={dateText.full.format(day)}
                                    className={[
                                        'flex aspect-square items-center justify-center border-b border-r border-gray-100 text-sm font-bold transition-colors',
                                        isCurrentMonth
                                            ? 'text-gray-700'
                                            : 'bg-gray-50/50 text-gray-500',
                                        isSelected
                                            ? 'bg-primary text-white hover:bg-primary'
                                            : 'hover:bg-blue-50',
                                        isToday(day) && !isSelected
                                            ? 'text-primary ring-1 ring-inset ring-primary/40'
                                            : '',
                                    ].join(' ')}
                                >
                                    {dateText.dayNumber.format(day.getDate())}
                                </button>
                            );
                        })}
                    </div>
                </div>
                <div className="mt-2 flex flex-wrap items-start justify-between gap-2">
                    <p id={instructionsId} className="text-xs text-gray-500">
                        {__(
                            'Click a date, or hold and move across dates to paint a selection. Start on a selected date to erase.',
                            'iarf-network',
                        )}
                    </p>
                    {draft.selectedDates.length > 0 && (
                        <button
                            type="button"
                            onClick={clearDates}
                            className="text-xs font-bold text-gray-500 hover:text-red-600"
                        >
                            {__('Clear dates', 'iarf-network')}
                        </button>
                    )}
                </div>
            </div>

            {draft.selectedDates.length > 0 && (
                <div className="space-y-4 rounded-lg border border-gray-200 bg-gray-50 p-4">
                    <fieldset className="m-0 min-w-0 border-0 p-0">
                        <legend className="mb-2 block text-sm font-bold text-gray-700">
                            {__('Time settings', 'iarf-network')}
                        </legend>
                        <div className="flex flex-wrap gap-4">
                            {!requireTimes && (
                                <label className="flex cursor-pointer items-center gap-2 text-sm">
                                    <input
                                        type="radio"
                                        name={radioNameId}
                                        checked={draft.timeMode === 'none'}
                                        onChange={() => changeTimeMode('none')}
                                        className="text-primary"
                                    />
                                    {__('Dates only', 'iarf-network')}
                                </label>
                            )}
                            <label className="flex cursor-pointer items-center gap-2 text-sm">
                                <input
                                    type="radio"
                                    name={radioNameId}
                                    checked={draft.timeMode === 'global'}
                                    onChange={() => changeTimeMode('global')}
                                    className="text-primary"
                                />
                                {__('Same time(s) for all', 'iarf-network')}
                            </label>
                            <label className="flex cursor-pointer items-center gap-2 text-sm">
                                <input
                                    type="radio"
                                    name={radioNameId}
                                    checked={draft.timeMode === 'per-day'}
                                    onChange={() => changeTimeMode('per-day')}
                                    className="text-primary"
                                />
                                {__('Different times per day', 'iarf-network')}
                            </label>
                        </div>
                    </fieldset>

                    {showTimezone && (
                        <TimezoneCombobox
                            label={__('Timezone', 'iarf-network')}
                            value={timezone}
                            onChange={onTimezoneChange}
                            disabled={timezoneDisabled}
                            required
                            labelClassName="mb-1 block text-xs font-bold text-gray-500"
                            inputClassName="rounded p-2"
                            description={
                                timezoneDisabled
                                    ? __(
                                          'Meeting-owned polls keep the meeting timezone.',
                                          'iarf-network',
                                      )
                                    : undefined
                            }
                        />
                    )}

                    {draft.timeMode === 'global' && (
                        <div>
                            <label
                                htmlFor={`${radioNameId}-times`}
                                className="mb-1 block text-xs font-bold text-gray-600"
                            >
                                {__('Times (comma or space separated)', 'iarf-network')}
                            </label>
                            <input
                                id={`${radioNameId}-times`}
                                type="text"
                                value={draft.globalTimes}
                                onChange={(event) =>
                                    commitDraft({
                                        ...draftRef.current,
                                        globalTimes: event.target.value,
                                    })
                                }
                                className="w-full rounded border border-gray-300 bg-white p-2 text-sm"
                                placeholder={__('e.g. 10:00, 14:00, 16:30', 'iarf-network')}
                            />
                            {invalidGlobalTimes.length > 0 && (
                                <p className="mt-1 text-xs text-red-600">
                                    {sprintf(
                                        /* translators: %s: the times that could not be read, separated by commas. */
                                        _n(
                                            'Invalid time: %s. Use 24-hour HH:mm.',
                                            'Invalid times: %s. Use 24-hour HH:mm.',
                                            invalidGlobalTimes.length,
                                            'iarf-network',
                                        ),
                                        invalidGlobalTimes.join(', '),
                                    )}
                                </p>
                            )}
                        </div>
                    )}

                    {draft.timeMode === 'per-day' && (
                        <div className="max-h-56 space-y-2 overflow-y-auto pr-2 custom-scrollbar">
                            {draft.selectedDates.map((date) => {
                                const invalid = buildResult.invalidTimeTokens[date] || [];
                                return (
                                    <div key={date}>
                                        <div className="flex items-center gap-2">
                                            <span
                                                aria-hidden="true"
                                                className="w-28 flex-none text-xs font-bold text-gray-600"
                                            >
                                                {dateText.medium.format(
                                                    schedulingDateFromKey(date),
                                                )}
                                            </span>
                                            <input
                                                type="text"
                                                value={draft.perDayTimes[date] || ''}
                                                onChange={(event) =>
                                                    commitDraft({
                                                        ...draftRef.current,
                                                        perDayTimes: {
                                                            ...draftRef.current.perDayTimes,
                                                            [date]: event.target.value,
                                                        },
                                                    })
                                                }
                                                className="min-w-0 flex-1 rounded border border-gray-300 bg-white p-1.5 text-sm"
                                                placeholder={__('10:00, 14:00', 'iarf-network')}
                                                aria-label={sprintf(
                                                    /* translators: %s: the date the times belong to. */
                                                    __('Times for %s', 'iarf-network'),
                                                    dateText.long.format(
                                                        schedulingDateFromKey(date),
                                                    ),
                                                )}
                                            />
                                        </div>
                                        {invalid.length > 0 && (
                                            <p className="ml-[7.5rem] mt-1 text-xs text-red-600">
                                                {sprintf(
                                                    /* translators: %s: the times that could not be read, separated by commas. */
                                                    __(
                                                        'Invalid: %s. Use 24-hour HH:mm.',
                                                        'iarf-network',
                                                    ),
                                                    invalid.join(', '),
                                                )}
                                            </p>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}

                    {buildResult.missingTimeDates.length > 0 && draft.timeMode !== 'none' && (
                        <p className="text-xs text-amber-700">
                            {draft.timeMode === 'global'
                                ? __(
                                      'Add at least one valid time for the selected dates.',
                                      'iarf-network',
                                  )
                                : __(
                                      'Add at least one valid time for each selected date.',
                                      'iarf-network',
                                  )}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
