import type {
    SchedulerPollCompletion,
    SchedulerPollCompletionEffect,
    SchedulerPollCompletionEffectStatus,
} from '@/api';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import Icon from '@/shared/components/Icon';

const effectLabels = (): Record<SchedulerPollCompletionEffect, string> => ({
    zoom: __('Zoom link', 'iarf-network'),
    activity: __('Meeting post', 'iarf-network'),
    calendar: __('Calendar event', 'iarf-network'),
    notification: __('Member update', 'iarf-network'),
});

const effectStates = (): Record<
    SchedulerPollCompletionEffectStatus,
    { label: string; dot: string }
> => ({
    queued: { label: __('Queued', 'iarf-network'), dot: 'bg-blue-600' },
    running: { label: __('In progress', 'iarf-network'), dot: 'bg-blue-600' },
    succeeded: { label: __('Complete', 'iarf-network'), dot: 'bg-green-600' },
    retryable: { label: __('Retry scheduled', 'iarf-network'), dot: 'bg-amber-600' },
    dead_letter: { label: __('Needs retry', 'iarf-network'), dot: 'bg-red-600' },
    cancelled: { label: __('Cancelled', 'iarf-network'), dot: 'bg-gray-500' },
});

const summaryDots: Record<SchedulerPollCompletion['status'], string> = {
    not_requested: 'bg-gray-500',
    processing: 'bg-blue-600',
    completed: 'bg-green-600',
    needs_attention: 'bg-amber-600',
};

interface SchedulingPollFollowUpProps {
    completion: SchedulerPollCompletion;
    canRetry: boolean;
    retrying: boolean;
    onRetry: (effects: SchedulerPollCompletionEffect[]) => void;
}

export default function SchedulingPollFollowUp({
    completion,
    canRetry,
    retrying,
    onRetry,
}: SchedulingPollFollowUpProps) {
    const labels = effectLabels();
    const states = effectStates();
    const requested = completion.effects.filter((effect) => effect.requested);
    const complete = requested.filter((effect) => effect.status === 'succeeded').length;
    const skipped = completion.effects.filter(
        (effect) => !effect.requested || effect.status === 'cancelled',
    ).length;
    const retryable = completion.effects.filter((effect) => effect.retry_eligible);
    const summary = (() => {
        if (completion.status === 'needs_attention') return __('Needs attention', 'iarf-network');
        if (completion.status === 'processing')
            return sprintf(
                /* translators: 1: number of follow-up actions that finished, 2: number requested. */
                __('In progress · %1$d of %2$d complete', 'iarf-network'),
                complete,
                requested.length,
            );
        if (completion.status === 'not_requested')
            return __('No follow-up requested', 'iarf-network');
        /* translators: 1: number of follow-up actions that finished, 2: number skipped. */
        if (complete > 0 && skipped > 0)
            return sprintf(__('%1$d complete · %2$d skipped', 'iarf-network'), complete, skipped);
        /* translators: %d: number of follow-up actions that finished. */
        if (complete > 0)
            return sprintf(_n('%d complete', '%d complete', complete, 'iarf-network'), complete);
        /* translators: %d: number of follow-up actions that were skipped. */
        if (skipped > 0)
            return sprintf(_n('%d skipped', '%d skipped', skipped, 'iarf-network'), skipped);
        return __('No follow-up requested', 'iarf-network');
    })();

    return (
        <section className="mb-4" aria-label={__('Meeting follow-up status', 'iarf-network')}>
            <details className="group rounded-lg border border-gray-200 bg-gray-50">
                <summary className="flex min-h-11 cursor-pointer list-none items-center gap-3 rounded-lg px-3 py-2 text-sm hover:bg-gray-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary [&::-webkit-details-marker]:hidden">
                    <span
                        aria-hidden="true"
                        className={`h-2.5 w-2.5 shrink-0 rounded-full ${summaryDots[completion.status]}`}
                    />
                    <span className="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-0.5">
                        <span className="font-semibold text-gray-900">
                            {__('Meeting follow-up', 'iarf-network')}
                        </span>
                        <span
                            className={`text-xs ${completion.status === 'needs_attention' ? 'font-semibold text-amber-800' : 'text-gray-600'}`}
                        >
                            {summary}
                        </span>
                    </span>
                    <Icon
                        name="chevron-down"
                        className="shrink-0 text-xs text-gray-500 transition-transform group-open:rotate-180 motion-reduce:transition-none"
                    />
                </summary>
                <div className="border-t border-gray-200 px-3 py-2">
                    {completion.effects.length > 0 ? (
                        <ul className="m-0 grid list-none gap-x-5 gap-y-1 p-0 sm:grid-cols-2">
                            {completion.effects.map((effect) => {
                                const state = effect.requested
                                    ? states[effect.status]
                                    : {
                                          label: __('Not requested', 'iarf-network'),
                                          dot: 'bg-gray-500',
                                      };
                                return (
                                    <li
                                        key={effect.effect}
                                        className="flex items-center gap-2 py-1.5 text-sm text-gray-700"
                                    >
                                        <span
                                            aria-hidden="true"
                                            className={`h-2.5 w-2.5 shrink-0 rounded-full ${state.dot}`}
                                        />
                                        <span>{labels[effect.effect]}</span>
                                        <span className="ml-auto text-xs text-gray-600">
                                            {state.label}
                                        </span>
                                        {effect.error && (
                                            <span className="sr-only">{effect.error}</span>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    ) : (
                        <p className="m-0 py-1 text-sm text-gray-600">
                            {__('No follow-up actions were requested.', 'iarf-network')}
                        </p>
                    )}
                    {canRetry && retryable.length > 0 && (
                        <button
                            type="button"
                            onClick={() => onRetry(retryable.map((effect) => effect.effect))}
                            disabled={retrying}
                            className="mt-2 min-h-11 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-bold text-primary hover:bg-blue-50 disabled:opacity-50"
                        >
                            {retrying
                                ? __('Queuing retry…', 'iarf-network')
                                : __('Retry follow-up actions', 'iarf-network')}
                        </button>
                    )}
                </div>
            </details>
        </section>
    );
}
