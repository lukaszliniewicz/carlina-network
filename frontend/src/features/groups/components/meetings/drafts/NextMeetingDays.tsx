import { useId, useState } from 'react';
import type { GroupMeeting } from '@/api/meetings';
import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { dayInEventZone, formatForInput, inputToUTC } from '@/shared/utils/timezone';
import { suggestedDays } from './nextMeetingDates';
import { dayText, rhythmLabels } from './rhythmText';

/** Says where the text of a filled-in form comes from, and what a person has to look at in it. */
export function NextMeetingNotice({ meeting }: { meeting: GroupMeeting }) {
    const day = dayInEventZone(meeting.start_at, meeting.timezone);
    return (
        <p className="flex gap-3 rounded-xl border border-meeting-outline bg-meeting-surface p-4 text-sm text-meeting-body">
            <Icon name="calendar-plus" className="mt-0.5 shrink-0 text-primary" />
            <span>
                {sprintf(
                    /* translators: %s: the date of an earlier meeting. */
                    __(
                        'Filled in from the meeting of %s, with the same people and settings. Please look for old dates in the title and the texts.',
                        'iarf-network',
                    ),
                    dayText(day, { dateStyle: 'long' }),
                )}
            </span>
        </p>
    );
}

interface DaysProps {
    after: GroupMeeting;
    startAt: string | null;
    timezone: string;
    onPick: (startAt: string) => void;
}
/** The next days in the usual rhythms, counted from the earlier meeting. Picking one keeps the hour in the field. */
export function NextMeetingDays({ after, startAt, timezone, onPick }: DaysProps) {
    const [days] = useState(() => suggestedDays(after.start_at, after.timezone));
    const labelId = useId();
    const [chosen, clock] = formatForInput(startAt, timezone).split('T');
    const usualClock = formatForInput(after.start_at, after.timezone).slice(11);
    const labels = rhythmLabels();
    if (days.length === 0) return null;
    return (
        <div>
            <p id={labelId} className="text-sm font-bold text-meeting-heading">
                {__('Suggested days', 'iarf-network')}
            </p>
            <div role="group" aria-labelledby={labelId} className="mt-2 flex flex-wrap gap-2">
                {days.map(({ rhythm, day }) => (
                    <button
                        key={rhythm}
                        type="button"
                        aria-pressed={day === chosen}
                        onClick={() =>
                            onPick(inputToUTC(`${day}T${clock || usualClock}`, timezone))
                        }
                        className={`rounded-lg border px-3 py-2 text-start text-sm ${day === chosen ? 'border-primary bg-meeting-raised text-meeting-heading' : 'border-meeting-outline bg-meeting-surface text-meeting-body hover:bg-meeting-raised'}`}
                    >
                        <span className="block font-bold">
                            {dayText(day, { weekday: 'short', day: 'numeric', month: 'long' })}
                        </span>
                        <span className="block text-xs text-meeting-muted">{labels[rhythm]}</span>
                    </button>
                ))}
            </div>
        </div>
    );
}
