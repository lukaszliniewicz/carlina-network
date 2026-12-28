import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import type { SchedulerPoll, SchedulerPollOption } from '@/api';
import Icon from '@/shared/components/Icon';

interface SchedulingPollBallotProps {
    poll: SchedulerPoll;
    canVote: boolean;
    canManageResponses: boolean;
    isSaving: boolean;
    optionLabel: (option: SchedulerPollOption) => string;
    optionSubLabel: (option: SchedulerPollOption) => string;
    onVote: (options: string[], noneAvailable: boolean) => Promise<unknown>;
    onDeleteResponse: (id: number) => void;
    actions: ReactNode;
}

const valueOf = (option: SchedulerPollOption) =>
    typeof option === 'string' ? option : option.value;

export default function SchedulingPollBallot({
    poll,
    canVote,
    canManageResponses,
    isSaving,
    optionLabel,
    optionSubLabel,
    onVote,
    onDeleteResponse,
    actions,
}: SchedulingPollBallotProps) {
    const options = poll.poll_options || [];
    const responses = poll.responses || [];
    const [draft, setDraft] = useState<{ options: string[]; noneAvailable: boolean } | null>(null);
    const [showComparison, setShowComparison] = useState(false);
    const [validation, setValidation] = useState('');
    const selection = draft?.options ?? poll.current_user_response?.selected_options ?? [];
    const noneAvailable =
        draft?.noneAvailable ??
        Boolean(
            poll.current_user_response &&
            (poll.current_user_response.none_available ??
                poll.current_user_response.selected_options.length === 0),
        );
    const gridRef = useRef<HTMLDivElement>(null);
    const gridId = useId();
    const helpId = useId();
    const errorId = useId();
    const [viewport, setViewport] = useState({ first: 1, last: 0, before: false, after: false });

    useEffect(() => {
        const grid = gridRef.current;
        if (!grid) return;
        const measure = () => {
            if (!grid.clientWidth) return;
            const bounds = grid.getBoundingClientRect();
            const pinnedWidth = grid.querySelector('th')?.getBoundingClientRect().width || 0;
            const visible = Array.from(grid.querySelectorAll<HTMLElement>('[data-poll-date]'))
                .filter((cell) => {
                    const rect = cell.getBoundingClientRect();
                    return (
                        rect.right > bounds.left + pinnedWidth + 2 && rect.left < bounds.right - 2
                    );
                })
                .map((cell) => Number(cell.dataset.pollDate));
            const next = {
                first: visible[0] || 1,
                last: visible[visible.length - 1] || options.length,
                before: grid.scrollLeft > 2,
                after: grid.scrollLeft + grid.clientWidth < grid.scrollWidth - 2,
            };
            setViewport((previous) =>
                Object.keys(next).every(
                    (key) => previous[key as keyof typeof next] === next[key as keyof typeof next],
                )
                    ? previous
                    : next,
            );
        };
        const observer = new ResizeObserver(measure);
        observer.observe(grid);
        if (grid.firstElementChild) observer.observe(grid.firstElementChild);
        grid.addEventListener('scroll', measure, { passive: true });
        measure();
        return () => {
            observer.disconnect();
            grid.removeEventListener('scroll', measure);
        };
    }, [options.length]);

    const moveDates = (direction: number) => {
        const grid = gridRef.current;
        if (!grid) return;
        const pinnedWidth = grid.querySelector('th')?.getBoundingClientRect().width || 0;
        grid.scrollBy({
            left: direction * Math.max(112, grid.clientWidth - pinnedWidth - 112),
            behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches
                ? 'auto'
                : 'smooth',
        });
    };
    const toggle = (value: string) => {
        setDraft({
            options: selection.includes(value)
                ? selection.filter((item) => item !== value)
                : [...selection, value],
            noneAvailable: false,
        });
        setValidation('');
    };
    const totals: Record<string, number> = Object.fromEntries(
        options.map((option) => [valueOf(option), 0]),
    );
    responses.forEach((response) => {
        response.selected_options.forEach((value) => {
            if (value in totals) totals[value] += 1;
        });
    });
    const checkbox = (option: SchedulerPollOption) => (
        <input
            type="checkbox"
            checked={selection.includes(valueOf(option))}
            disabled={isSaving}
            onChange={() => toggle(valueOf(option))}
            aria-label={
                optionSubLabel(option)
                    ? sprintf(
                          /* translators: 1: date, 2: short description of the date, for example its time. */
                          __('Available on %1$s (%2$s)', 'iarf-network'),
                          optionLabel(option),
                          optionSubLabel(option),
                      )
                    : sprintf(
                          /* translators: %s: date. */
                          __('Available on %s', 'iarf-network'),
                          optionLabel(option),
                      )
            }
            className="h-5 w-5 shrink-0 cursor-pointer rounded accent-primary disabled:cursor-wait"
        />
    );
    const hasOverflow = viewport.before || viewport.after;

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                if (!canVote || isSaving) return;
                if (!selection.length && !noneAvailable) {
                    setValidation(
                        __(
                            'Choose at least one date or select “None of these dates work”.',
                            'iarf-network',
                        ),
                    );
                    return;
                }
                void onVote(selection, noneAvailable)
                    .then(() => setDraft(null))
                    .catch(() => {});
            }}
            className="min-w-0"
        >
            {canVote && !poll.description && (
                <p className="mb-3 text-sm text-gray-600">
                    {__('Select all dates you can attend, then submit your vote.', 'iarf-network')}
                </p>
            )}
            {canVote ? (
                <label
                    className={`mb-4 flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border px-3 py-2 text-sm font-bold ${noneAvailable ? 'border-blue-200 bg-blue-50 text-primary' : 'border-gray-200 bg-gray-50 text-gray-700'}`}
                >
                    <input
                        type="checkbox"
                        checked={noneAvailable}
                        disabled={isSaving}
                        onChange={(event) => {
                            setDraft({ options: [], noneAvailable: event.target.checked });
                            setValidation('');
                        }}
                        className="h-5 w-5 shrink-0 cursor-pointer rounded accent-primary disabled:cursor-wait"
                    />
                    {__('None of these dates work', 'iarf-network')}
                </label>
            ) : noneAvailable ? (
                <p className="mb-4 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">
                    {__('Your response: none of these dates work.', 'iarf-network')}
                </p>
            ) : null}
            <div
                className="mb-3 flex rounded-lg border border-gray-200 bg-gray-50 p-1 md:hidden"
                aria-label={__('Poll view', 'iarf-network')}
            >
                <button
                    type="button"
                    aria-pressed={!showComparison}
                    onClick={() => setShowComparison(false)}
                    className={`min-h-11 flex-1 rounded-md px-3 text-sm font-bold ${!showComparison ? 'bg-white text-primary shadow-sm' : 'text-gray-600'}`}
                >
                    {canVote
                        ? __('Your availability', 'iarf-network')
                        : __('Dates and totals', 'iarf-network')}
                </button>
                <button
                    type="button"
                    aria-pressed={showComparison}
                    onClick={() => setShowComparison(true)}
                    className={`min-h-11 flex-1 rounded-md px-3 text-sm font-bold ${showComparison ? 'bg-white text-primary shadow-sm' : 'text-gray-600'}`}
                >
                    {__('All responses', 'iarf-network')}
                </button>
            </div>
            <div className={`${showComparison ? 'hidden' : 'block'} md:hidden`}>
                <ul
                    role="list"
                    aria-label={__('Date choices', 'iarf-network')}
                    className="m-0 list-none p-0 divide-y divide-gray-200 overflow-hidden rounded-lg border border-gray-200"
                >
                    {options.map((option) => {
                        const value = valueOf(option);
                        const chosen = poll.selected_option === value;
                        return (
                            <li
                                key={value}
                                className={
                                    chosen
                                        ? 'bg-green-50'
                                        : selection.includes(value)
                                          ? 'bg-blue-50'
                                          : 'bg-white'
                                }
                            >
                                <label className="flex min-h-20 items-center justify-between gap-4 px-4 py-3">
                                    <span className="min-w-0">
                                        <span className="block text-sm font-bold text-gray-900">
                                            {optionLabel(option)}
                                        </span>
                                        {optionSubLabel(option) && (
                                            <span className="block text-xs text-gray-500">
                                                {optionSubLabel(option)}
                                            </span>
                                        )}
                                        <span className="mt-1 block text-xs text-gray-600">
                                            {sprintf(
                                                /* translators: %d: number of participants available on this date. */
                                                _n(
                                                    '%d available',
                                                    '%d available',
                                                    totals[value],
                                                    'iarf-network',
                                                ),
                                                totals[value],
                                            )}
                                            {chosen ? __(' · Confirmed date', 'iarf-network') : ''}
                                        </span>
                                    </span>
                                    {canVote
                                        ? checkbox(option)
                                        : selection.includes(value) && (
                                              <span className="text-primary text-xs font-bold">
                                                  {__('Your choice', 'iarf-network')}
                                              </span>
                                          )}
                                </label>
                            </li>
                        );
                    })}
                </ul>
            </div>
            <div className={`${showComparison ? 'block' : 'hidden'} min-w-0 md:block`}>
                {hasOverflow && (
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <div className="min-w-0 text-xs text-gray-600">
                            <span aria-live="polite" className="font-bold">
                                {sprintf(
                                    /* translators: 1: first visible date number, 2: last visible date number, 3: total number of dates. */
                                    __('Dates %1$d–%2$d of %3$d', 'iarf-network'),
                                    viewport.first,
                                    viewport.last,
                                    options.length,
                                )}
                            </span>
                            <span id={helpId} className="mt-0.5 block">
                                {__('Swipe or scroll sideways to see all dates.', 'iarf-network')}
                            </span>
                        </div>
                        <div className="flex gap-1">
                            <button
                                type="button"
                                aria-label={__('Show earlier dates', 'iarf-network')}
                                aria-controls={gridId}
                                disabled={!viewport.before}
                                onClick={() => moveDates(-1)}
                                className="min-h-11 min-w-11 rounded-lg border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-35"
                            >
                                <Icon name="chevron-left" />
                            </button>
                            <button
                                type="button"
                                aria-label={__('Show later dates', 'iarf-network')}
                                aria-controls={gridId}
                                disabled={!viewport.after}
                                onClick={() => moveDates(1)}
                                className="min-h-11 min-w-11 rounded-lg border border-gray-300 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-35"
                            >
                                <Icon name="chevron-right" />
                            </button>
                        </div>
                    </div>
                )}
                <div className="relative overflow-hidden rounded-lg border border-gray-200">
                    <div
                        ref={gridRef}
                        id={gridId}
                        role="region"
                        aria-label={__('Availability by participant and date', 'iarf-network')}
                        aria-describedby={hasOverflow ? helpId : undefined}
                        tabIndex={0}
                        className="overflow-x-auto overscroll-x-contain custom-scrollbar focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
                    >
                        <table className="w-full border-collapse text-left text-sm">
                            <caption className="sr-only">
                                {sprintf(
                                    /* translators: %s: title of the poll. */
                                    __(
                                        '%s: participant availability. A check mark means available.',
                                        'iarf-network',
                                    ),
                                    poll.title,
                                )}
                            </caption>
                            <thead className="bg-gray-50 text-xs text-gray-700">
                                <tr>
                                    <th
                                        scope="col"
                                        className="sticky left-0 z-10 min-w-28 max-w-40 border-b border-gray-200 bg-gray-50 p-3 md:min-w-40"
                                    >
                                        {__('Participant', 'iarf-network')}
                                    </th>
                                    {options.map((option, index) => (
                                        <th
                                            key={valueOf(option)}
                                            scope="col"
                                            data-poll-date={index + 1}
                                            className={`min-w-28 border-b border-l border-gray-200 p-3 text-center ${poll.selected_option === valueOf(option) ? 'bg-green-50' : ''}`}
                                        >
                                            {optionLabel(option)}
                                            <span className="mt-1 block text-xs font-normal text-gray-500">
                                                {optionSubLabel(option)}
                                            </span>
                                            {poll.selected_option === valueOf(option) && (
                                                <span className="mt-1 block font-bold text-green-700">
                                                    {__('Confirmed', 'iarf-network')}
                                                </span>
                                            )}
                                        </th>
                                    ))}
                                    {canManageResponses && (
                                        <th scope="col" className="p-3">
                                            <span className="sr-only">
                                                {__('Manage response', 'iarf-network')}
                                            </span>
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {responses.map((response) => (
                                    <tr key={response.response_id}>
                                        <th
                                            scope="row"
                                            className="sticky left-0 z-10 max-w-40 break-words bg-white p-3 font-medium text-gray-900 shadow-[2px_0_5px_-2px_rgba(0,0,0,0.1)]"
                                        >
                                            {response.participant_name ||
                                                __('Participant', 'iarf-network')}
                                            {(response.none_available ??
                                                response.selected_options.length === 0) && (
                                                <span className="mt-1 block text-xs font-normal text-gray-600">
                                                    {__('No dates work', 'iarf-network')}
                                                </span>
                                            )}
                                        </th>
                                        {options.map((option) => (
                                            <td
                                                key={valueOf(option)}
                                                className={`border-l border-gray-100 p-3 text-center ${response.selected_options.includes(valueOf(option)) ? 'bg-green-50 text-green-700' : ''}`}
                                            >
                                                {response.selected_options.includes(
                                                    valueOf(option),
                                                ) ? (
                                                    <>
                                                        <Icon name="check" />
                                                        <span className="sr-only">
                                                            {_x(
                                                                'Available',
                                                                'table cell marked with a check mark',
                                                                'iarf-network',
                                                            )}
                                                        </span>
                                                    </>
                                                ) : (
                                                    <span className="sr-only">
                                                        {__('Not selected', 'iarf-network')}
                                                    </span>
                                                )}
                                            </td>
                                        ))}
                                        {canManageResponses && (
                                            <td className="p-0 text-center">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onDeleteResponse(response.response_id)
                                                    }
                                                    aria-label={sprintf(
                                                        /* translators: %s: name of the participant whose response is deleted. */
                                                        __(
                                                            'Delete response from %s',
                                                            'iarf-network',
                                                        ),
                                                        response.participant_name ||
                                                            __('Participant', 'iarf-network'),
                                                    )}
                                                    className="min-h-11 min-w-11 rounded-lg text-gray-500 hover:bg-red-50 hover:text-red-600"
                                                >
                                                    <Icon name="trash" />
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                                {canVote && (
                                    <tr className="bg-blue-50">
                                        <th
                                            scope="row"
                                            className="sticky left-0 z-10 bg-blue-50 p-3 font-bold text-primary"
                                        >
                                            {__('Your availability', 'iarf-network')}
                                        </th>
                                        {options.map((option) => (
                                            <td
                                                key={valueOf(option)}
                                                className="border-l border-blue-100 text-center"
                                            >
                                                <label className="flex min-h-12 items-center justify-center p-3">
                                                    {checkbox(option)}
                                                </label>
                                            </td>
                                        ))}
                                        {canManageResponses && <td />}
                                    </tr>
                                )}
                            </tbody>
                            <tfoot className="bg-gray-100 font-bold text-gray-700">
                                <tr>
                                    <th scope="row" className="sticky left-0 z-10 bg-gray-100 p-3">
                                        {_x(
                                            'Available',
                                            'total number available for a date',
                                            'iarf-network',
                                        )}
                                    </th>
                                    {options.map((option) => (
                                        <td
                                            key={valueOf(option)}
                                            className="border-l border-gray-200 p-3 text-center"
                                        >
                                            {totals[valueOf(option)]}
                                        </td>
                                    ))}
                                    {canManageResponses && <td />}
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    {viewport.after && (
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-y-0 right-0 w-8"
                            style={{
                                background:
                                    'linear-gradient(to left, var(--iarf-appearance-surface, #fff), transparent)',
                            }}
                        />
                    )}
                    {viewport.after && (
                        <button
                            type="button"
                            aria-label={__('More dates to the right', 'iarf-network')}
                            aria-controls={gridId}
                            onClick={() => moveDates(1)}
                            className="absolute right-0 top-24 flex min-h-14 w-8 items-center justify-center rounded-l-lg border border-gray-300 bg-white text-primary shadow-md hover:bg-blue-50"
                        >
                            <Icon name="chevron-right" />
                        </button>
                    )}
                </div>
            </div>
            <div className="sticky bottom-0 z-20 -mx-4 mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 bg-white p-3 md:static md:mx-0 md:border-0 md:p-0">
                {validation && (
                    <p
                        role="alert"
                        id={errorId}
                        className="m-0 w-full text-sm font-bold text-red-600"
                    >
                        {validation}
                    </p>
                )}
                {canVote && (
                    <div className="flex flex-wrap items-center gap-3">
                        <button
                            type="submit"
                            disabled={isSaving}
                            aria-describedby={validation ? errorId : undefined}
                            className="min-h-11 rounded-lg bg-primary px-5 py-2 font-bold text-white shadow-sm hover:opacity-90 disabled:opacity-50"
                        >
                            {isSaving
                                ? __('Saving…', 'iarf-network')
                                : poll.current_user_response
                                  ? __('Save changes', 'iarf-network')
                                  : __('Submit vote', 'iarf-network')}
                        </button>
                        <span className="text-xs text-gray-600">
                            {noneAvailable
                                ? __('No dates work', 'iarf-network')
                                : sprintf(
                                      /* translators: 1: number of dates selected, 2: total number of dates. */
                                      __('%1$d of %2$d dates selected', 'iarf-network'),
                                      selection.length,
                                      options.length,
                                  )}
                        </span>
                    </div>
                )}
                {actions}
            </div>
        </form>
    );
}
