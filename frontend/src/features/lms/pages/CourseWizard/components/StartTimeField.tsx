import { useId } from 'react';
import type { UseFormRegisterReturn } from 'react-hook-form';
import { formatDisplayDate, formatForInput, inputToUTC } from '@/shared/utils/timezone';
import { __, sprintf } from '@/shared/i18n/wordpress';

/**
 * When a session begins. It is typed in the course's time zone, so the label names that zone, and a
 * teacher whose own clock differs sees their own time beneath.
 */
export default function StartTimeField({
    registration,
    value,
    zone,
    onChangeZone,
    onClear,
}: {
    registration: UseFormRegisterReturn;
    value: string | null | undefined;
    zone: string;
    onChangeZone: () => void;
    onClear?: () => void;
}) {
    const id = useId();
    const moment = inputToUTC(value, zone);
    const ownTime =
        moment && formatForInput(moment) !== formatForInput(moment, zone)
            ? formatDisplayDate(moment)?.full
            : '';

    return (
        <div>
            <label htmlFor={id} className="mb-1 block text-xs font-bold text-gray-600">
                {sprintf(__('Start time (%s)', 'iarf-network'), zone.replace(/_/g, ' '))}
            </label>
            <input
                id={id}
                type="datetime-local"
                {...registration}
                className="w-full rounded border border-gray-300 p-2 text-sm"
            />
            {ownTime && (
                <p className="mb-0 mt-1 text-xs text-gray-600">
                    {sprintf(__('Your time: %s', 'iarf-network'), ownTime)}
                </p>
            )}
            <p className="mb-0 mt-1 flex flex-wrap gap-x-3 text-xs text-gray-600">
                {onClear &&
                    (value ? (
                        <button
                            type="button"
                            onClick={onClear}
                            className="font-bold text-red-700 hover:underline"
                        >
                            {__('Clear the date', 'iarf-network')}
                        </button>
                    ) : (
                        <span>{__('No date yet', 'iarf-network')}</span>
                    ))}
                <button
                    type="button"
                    onClick={onChangeZone}
                    className="font-bold text-primary hover:underline"
                >
                    {__('Change the time zone', 'iarf-network')}
                </button>
            </p>
        </div>
    );
}
