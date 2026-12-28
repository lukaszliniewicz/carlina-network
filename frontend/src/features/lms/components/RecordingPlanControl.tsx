import { useId } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import type { RecordingPlan, SessionRecordingPlan } from '@/types';
import './recordingPlan.css';

/**
 * Whole sentences per scope: the article and any agreement depend on the noun,
 * so the scope word is never interpolated.
 */
const inheritedLabel = (plan: RecordingPlan, scope: 'item' | 'session'): string => {
    if (scope === 'session')
        return plan === 'planned'
            ? __('Use session setting — recordings planned', 'iarf-network')
            : plan === 'not_planned'
              ? __('Use session setting — no recordings planned', 'iarf-network')
              : __('Use session setting — not specified', 'iarf-network');
    return plan === 'planned'
        ? __('Use item setting — recordings planned', 'iarf-network')
        : plan === 'not_planned'
          ? __('Use item setting — no recordings planned', 'iarf-network')
          : __('Use item setting — not specified', 'iarf-network');
};

export default function RecordingPlanControl({
    value,
    parentPlan,
    parentLabel = 'item',
    onChange,
}: {
    value: RecordingPlan | SessionRecordingPlan;
    parentPlan?: RecordingPlan;
    parentLabel?: 'item' | 'session';
    onChange: (value: RecordingPlan | SessionRecordingPlan) => void;
}) {
    const id = useId();
    return (
        <div className="recording-plan-control space-y-2 rounded-lg border p-4">
            <label htmlFor={id} className="block text-sm font-bold">
                {__('Recording plan', 'iarf-network')}
            </label>
            <select
                id={id}
                value={value}
                aria-describedby={`${id}-help`}
                onChange={(event) =>
                    onChange(event.target.value as RecordingPlan | SessionRecordingPlan)
                }
                className="w-full rounded-lg border p-2 text-sm"
            >
                {parentPlan !== undefined ? (
                    <option value="inherit">{inheritedLabel(parentPlan, parentLabel)}</option>
                ) : (
                    <option value="unspecified">{__('Not specified', 'iarf-network')}</option>
                )}
                <option value="planned">{__('Recordings planned', 'iarf-network')}</option>
                <option value="not_planned">{__('No recordings planned', 'iarf-network')}</option>
            </select>
            <p id={`${id}-help`} className="recording-plan-help text-xs leading-5">
                {parentPlan === undefined
                    ? __(
                          'The default for this item. Sessions and time slots can override it. This tells participants what to expect; the host’s recording setup is separate.',
                          'iarf-network',
                      )
                    : value === 'inherit'
                      ? parentLabel === 'session'
                          ? __('Follows the session setting when it changes.', 'iarf-network')
                          : __('Follows the item setting when it changes.', 'iarf-network')
                      : __('Overrides the inherited recording plan.', 'iarf-network')}
            </p>
        </div>
    );
}
