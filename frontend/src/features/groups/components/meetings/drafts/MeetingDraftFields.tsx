import { useId, useRef, useState } from 'react';
import { MeetingDraftPollOptions } from './MeetingDraftPollOptions';
import type { GroupMeeting, MeetingType } from '@/api/meetings';
import TimezoneCombobox from '@/shared/components/TimezoneCombobox';
import { __ } from '@/shared/i18n/wordpress';
import { formatForInput, inputToUTC } from '@/shared/utils/timezone';
import { isValidDuration, parseDurationText, type MeetingEditorValues } from './meetingDraftValues';
import { NextMeetingDays } from './NextMeetingDays';
import { RepeatMeeting } from './RepeatMeeting';
import { movedStart } from './repeatValues';

export const draftInput =
    'w-full rounded-lg border border-meeting-outline bg-meeting-surface px-3 py-2 text-sm text-meeting-body';
interface Props {
    values: MeetingEditorValues;
    types: MeetingType[];
    /** Changes when the saved draft is read again, so the fields that keep their own text start over. */
    loadKey: number;
    /** The earlier meeting this one follows; its rhythm gives the suggested days. */
    after?: GroupMeeting;
    onChange: (patch: Partial<MeetingEditorValues>) => void;
}
/** The same clock time in another zone: the time the person typed stays, and the moment moves with the zone. */
const atClockTime = (startAt: string | null, from: string, to: string): string | null =>
    startAt ? inputToUTC(formatForInput(startAt, from), to) || null : startAt;
export function MeetingDraftFields({ values: v, types, loadKey, after, onChange }: Props) {
    const lastStartRef = useRef({ start_at: v.start_at, timezone: v.timezone });
    const moveStart = (patch: Parameters<typeof movedStart>[1]) => {
        if (v.start_at) lastStartRef.current = { start_at: v.start_at, timezone: v.timezone };
        onChange(movedStart(v, patch, lastStartRef.current));
    };
    const options = (v.poll?.poll_options || []).map((option) =>
        typeof option === 'string' ? option : option.value || option.start_at || option.label || '',
    );
    return (
        <div className="space-y-5">
            <label className="block text-sm font-bold text-meeting-heading">
                {__('Meeting title', 'iarf-network')}
                <input
                    className={`${draftInput} mt-1`}
                    data-draft-field="title"
                    value={v.title}
                    maxLength={255}
                    placeholder={__('What are we meeting about?', 'iarf-network')}
                    onChange={(e) => onChange({ title: e.target.value })}
                />
            </label>
            {types.length > 0 && (
                <label className="block text-sm font-bold text-meeting-heading">
                    {__('Meeting type', 'iarf-network')}
                    <select
                        className={`${draftInput} mt-1`}
                        data-draft-field="type_id"
                        value={v.type_id || ''}
                        onChange={(e) => {
                            const type = types.find((t) => t.id === Number(e.target.value));
                            onChange({
                                type_id: type?.id || 0,
                                ...(type
                                    ? {
                                          export_to_calendar: !!type.default_export_to_calendar,
                                          calendar_category_id:
                                              type.default_calendar_category_id || 0,
                                          calendar_audience:
                                              type.default_calendar_audience || 'network_members',
                                          share_zoom_with_calendar: type.default_share_zoom ?? true,
                                      }
                                    : {}),
                            });
                        }}
                    >
                        <option value="">{__('No type', 'iarf-network')}</option>
                        {types.map((t) => (
                            <option key={t.id} value={t.id}>
                                {t.name}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            <label className="block text-sm font-bold text-meeting-heading">
                {__('Description', 'iarf-network')}
                <textarea
                    className={`${draftInput} mt-1 min-h-24`}
                    data-draft-field="description"
                    value={v.description || ''}
                    onChange={(e) => onChange({ description: e.target.value })}
                />
            </label>
            <section className="rounded-xl border border-meeting-line bg-meeting-surface p-4 space-y-4">
                <fieldset className="space-y-2">
                    <legend className="font-bold text-meeting-heading mb-2">
                        {__('When will it happen?', 'iarf-network')}
                    </legend>
                    {(
                        [
                            ['undecided', __('Decide later', 'iarf-network')],
                            ['date', __('Set a date and time', 'iarf-network')],
                            ['poll', __('Find a time with a poll', 'iarf-network')],
                        ] as const
                    ).map(([mode, label]) => (
                        <label
                            key={mode}
                            className="flex items-center gap-2 text-sm text-meeting-body"
                        >
                            <input
                                type="radio"
                                name="meeting-schedule-mode"
                                data-draft-field={mode === 'date' ? 'schedule_mode' : undefined}
                                checked={v.schedule_mode === mode}
                                onChange={() => onChange({ schedule_mode: mode })}
                            />
                            {label}
                        </label>
                    ))}
                </fieldset>
                <p className="text-sm text-meeting-muted">
                    {__(
                        'You can save an incomplete draft. Choose a date or prepare a poll before publishing.',
                        'iarf-network',
                    )}
                </p>
                <div className="grid sm:grid-cols-2 gap-4">
                    <div
                        className="block text-sm font-bold text-meeting-heading"
                        data-draft-field="timezone"
                    >
                        <TimezoneCombobox
                            label={__('Timezone', 'iarf-network')}
                            value={v.timezone}
                            onChange={(timezone) =>
                                moveStart({
                                    timezone,
                                    start_at: atClockTime(v.start_at, v.timezone, timezone),
                                })
                            }
                        />
                    </div>
                    <DurationField
                        key={loadKey}
                        minutes={v.duration_minutes}
                        onChange={(duration_minutes) => onChange({ duration_minutes })}
                    />
                </div>
                {v.schedule_mode === 'date' && (
                    <label className="block text-sm font-bold text-meeting-heading">
                        {__('Meeting date and time', 'iarf-network')}
                        <input
                            className={`${draftInput} mt-1`}
                            data-draft-field="start_at"
                            type="datetime-local"
                            value={formatForInput(v.start_at, v.timezone)}
                            onChange={(e) =>
                                moveStart({
                                    start_at: inputToUTC(e.target.value, v.timezone) || null,
                                })
                            }
                        />
                    </label>
                )}
                {v.schedule_mode === 'date' && after && (
                    <NextMeetingDays
                        after={after}
                        startAt={v.start_at}
                        timezone={v.timezone}
                        onPick={(start_at) => moveStart({ start_at })}
                    />
                )}
                {v.schedule_mode === 'date' && (
                    <RepeatMeeting values={v} inputClass={draftInput} onChange={onChange} />
                )}
                {v.schedule_mode === 'poll' && (
                    <div className="space-y-3" data-draft-field="poll">
                        <MeetingDraftPollOptions
                            key={loadKey}
                            options={options}
                            timezone={v.timezone}
                            onTimezoneChange={(timezone) =>
                                moveStart({ timezone, start_at: v.start_at })
                            }
                            onChange={(poll_options) =>
                                onChange({ poll: { ...v.poll, poll_options } })
                            }
                        />
                        <label className="flex gap-2 text-sm text-meeting-body">
                            <input
                                type="checkbox"
                                checked={!!v.poll?.settings?.require_login}
                                onChange={(e) =>
                                    onChange({
                                        poll: {
                                            ...v.poll,
                                            poll_options: options,
                                            settings: {
                                                ...v.poll?.settings,
                                                require_login: e.target.checked,
                                            },
                                        },
                                    })
                                }
                            />
                            {__('Require sign-in to vote', 'iarf-network')}
                        </label>
                        <label className="flex gap-2 text-sm text-meeting-body">
                            <input
                                type="checkbox"
                                checked={v.poll?.settings?.allow_vote_editing !== false}
                                onChange={(e) =>
                                    onChange({
                                        poll: {
                                            ...v.poll,
                                            poll_options: options,
                                            settings: {
                                                ...v.poll?.settings,
                                                allow_vote_editing: e.target.checked,
                                            },
                                        },
                                    })
                                }
                            />
                            {__('Allow voters to update their choices', 'iarf-network')}
                        </label>
                    </div>
                )}
            </section>
        </div>
    );
}

/** The text stays as typed while the field is used; the minutes are checked when the person leaves it. */
function DurationField({
    minutes,
    onChange,
}: {
    minutes: number | undefined;
    onChange: (minutes: number) => void;
}) {
    const [text, setText] = useState(minutes ? String(minutes) : '');
    const [invalidText, setInvalidText] = useState(false);
    const errorId = useId();
    return (
        <div className="block text-sm font-bold text-meeting-heading">
            <label className="block">
                {__('Duration (minutes)', 'iarf-network')}
                <input
                    className={`${draftInput} mt-1`}
                    type="number"
                    inputMode="numeric"
                    min={1}
                    max={1440}
                    value={text}
                    data-draft-field="duration_minutes"
                    aria-invalid={invalidText || undefined}
                    aria-describedby={invalidText ? errorId : undefined}
                    onChange={(e) => {
                        setText(e.target.value);
                        setInvalidText(false);
                        onChange(parseDurationText(e.target.value) ?? 0);
                    }}
                    onBlur={(e) =>
                        setInvalidText(!isValidDuration(parseDurationText(e.target.value) ?? 0))
                    }
                />
            </label>
            {invalidText && (
                <p id={errorId} className="mt-1 text-sm font-normal text-red-700">
                    {__('Enter a whole number of minutes from 1 to 1440.', 'iarf-network')}
                </p>
            )}
        </div>
    );
}
