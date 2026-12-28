import { useId } from 'react';
import Icon from '@/shared/components/Icon';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { dayInEventZone } from '@/shared/utils/timezone';
import type { MeetingEditorValues } from './meetingDraftValues';
import {
    furtherDates,
    MEETING_RHYTHMS,
    MOST_FURTHER_DATES,
    type MeetingRhythm,
} from './nextMeetingDates';
import { dayText, rhythmLabels } from './rhythmText';

const USUAL_MEETINGS = 6;

interface Props {
    values: MeetingEditorValues;
    inputClass: string;
    onChange: (patch: Partial<MeetingEditorValues>) => void;
}
/** Plans the same meeting for several dates at once. Each date can be taken out again. */
export function RepeatMeeting({ values: v, inputClass, onChange }: Props) {
    const listId = useId();
    if (!v.start_at) return null;
    const labels = rhythmLabels();
    const also = v.repeat?.also_at ?? [];
    const plan = (rhythm: MeetingRhythm, meetings: number) =>
        onChange({
            repeat: {
                rhythm,
                also_at: furtherDates(v.start_at, v.timezone, rhythm, meetings - 1),
            },
        });
    return (
        <div className="space-y-3" data-draft-field="repeat">
            <div className="grid sm:grid-cols-2 gap-4">
                <label className="block text-sm font-bold text-meeting-heading">
                    {__('Repeat', 'iarf-network')}
                    <select
                        className={`${inputClass} mt-1`}
                        value={v.repeat?.rhythm ?? ''}
                        onChange={(e) =>
                            e.target.value
                                ? plan(
                                      e.target.value as MeetingRhythm,
                                      also.length ? also.length + 1 : USUAL_MEETINGS,
                                  )
                                : onChange({ repeat: null })
                        }
                    >
                        <option value="">
                            {_x('once only', 'how often a meeting repeats', 'iarf-network')}
                        </option>
                        {MEETING_RHYTHMS.map((rhythm) => (
                            <option key={rhythm} value={rhythm}>
                                {labels[rhythm]}
                            </option>
                        ))}
                    </select>
                </label>
                {v.repeat && (
                    <label className="block text-sm font-bold text-meeting-heading">
                        {__('Number of meetings', 'iarf-network')}
                        <select
                            className={`${inputClass} mt-1`}
                            value={also.length + 1}
                            onChange={(e) =>
                                v.repeat && plan(v.repeat.rhythm, Number(e.target.value))
                            }
                        >
                            {Array.from({ length: MOST_FURTHER_DATES }, (_, i) => i + 2).map(
                                (n) => (
                                    <option key={n} value={n}>
                                        {n}
                                    </option>
                                ),
                            )}
                        </select>
                    </label>
                )}
            </div>
            {also.length > 0 && (
                <div>
                    <p id={listId} className="text-sm font-bold text-meeting-heading">
                        {sprintf(
                            /* translators: %d: number of dates. */
                            _n('%d further date', '%d further dates', also.length, 'iarf-network'),
                            also.length,
                        )}
                    </p>
                    <ul aria-labelledby={listId} className="mt-2 flex flex-wrap gap-2">
                        {also.map((date) => {
                            const day = dayText(dayInEventZone(date, v.timezone), {
                                dateStyle: 'medium',
                            });
                            return (
                                <li
                                    key={date}
                                    className="flex items-center rounded-lg border border-meeting-outline bg-meeting-surface ps-3 text-sm text-meeting-body"
                                >
                                    {day}
                                    <button
                                        type="button"
                                        aria-label={sprintf(
                                            /* translators: %s: a date. */
                                            __('Leave out %s', 'iarf-network'),
                                            day,
                                        )}
                                        onClick={() => {
                                            const left = also.filter((other) => other !== date);
                                            onChange({
                                                repeat:
                                                    v.repeat && left.length
                                                        ? { ...v.repeat, also_at: left }
                                                        : null,
                                            });
                                        }}
                                        className="flex size-9 items-center justify-center text-meeting-muted hover:text-meeting-heading"
                                    >
                                        <Icon name="xmark" />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                    <p className="mt-2 text-sm text-meeting-muted">
                        {__(
                            'Each date becomes a meeting of its own, with the same people and settings. Only the first one is announced, and its post names the other dates. Documents stay with the first.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            )}
        </div>
    );
}
