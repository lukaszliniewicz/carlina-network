import type { SchedulerPoll } from '@/api';
import Icon from '@/shared/components/Icon';
import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import { getUserTimezone } from '@/shared/utils/userTimezone';
import { optionLabel, optionValue } from '../pollOption';
import { pollState, type PollState } from '../pollState';

const looks: Record<PollState, string> = {
    waiting: 'bg-amber-50 text-amber-800 border-amber-200',
    open: 'bg-green-50 text-green-700 border-green-200',
    decided: 'bg-blue-50 text-blue-700 border-blue-200',
    closed: 'bg-gray-100 text-gray-600 border-gray-200',
};

function wording(poll: SchedulerPoll) {
    switch (pollState(poll)) {
        case 'waiting':
            return __('Waiting for your answer', 'iarf-network');
        case 'closed':
            return _x('Closed', 'poll status', 'iarf-network');
        case 'decided': {
            const chosen = poll.poll_options?.find(
                (option) => optionValue(option) === poll.selected_option,
            );
            const zone = getUserTimezone();
            return chosen
                ? sprintf(
                      /* translators: %s: the date and time chosen in a scheduling poll. */
                      __('Decided: %s', 'iarf-network'),
                      optionLabel(chosen, zone, poll.timezone || poll.settings?.timezone || zone),
                  )
                : _x('Decided', 'poll status', 'iarf-network');
        }
        default:
            return poll.has_answered
                ? __('Open, you have answered', 'iarf-network')
                : _x('Open', 'poll status', 'iarf-network');
    }
}

/** Whether a scheduling poll asks something of the reader, is open, or which date was chosen. */
export default function PollStatus({ poll }: { poll: SchedulerPoll }) {
    const state = pollState(poll);
    return (
        <span
            className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs font-semibold ${looks[state]}`}
        >
            {state === 'decided' && <Icon name="calendar-check" />}
            {wording(poll)}
        </span>
    );
}
