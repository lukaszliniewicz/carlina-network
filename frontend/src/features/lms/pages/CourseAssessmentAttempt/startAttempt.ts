import { confirmDialog } from '@/shared/feedback';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';

/** A timed activity says how long it runs before it begins. Resolves true when the learner goes on. */
export function confirmTimedStart(minutes: number, again: boolean): Promise<boolean> {
    return confirmDialog({
        title: again
            ? __('Start another timed attempt?', 'iarf-network')
            : __('Start the timed activity?', 'iarf-network'),
        message: sprintf(
            /* translators: %d: the time limit of the attempt, in minutes. */
            _n(
                'Once you begin, you have %d minute. The time keeps running if you leave the page.',
                'Once you begin, you have %d minutes. The time keeps running if you leave the page.',
                minutes,
                'iarf-network',
            ),
            minutes,
        ),
        confirmLabel: again
            ? __('Try another attempt', 'iarf-network')
            : __('Begin activity', 'iarf-network'),
        cancelLabel: __('Cancel', 'iarf-network'),
    });
}
