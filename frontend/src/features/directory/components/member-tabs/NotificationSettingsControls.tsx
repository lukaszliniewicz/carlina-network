import type { ReactNode } from 'react';
import type { ChoiceOption } from './notificationSettingsText';
import './settingSwitch.css';

interface NamedControl {
    /** Element ids that name the control, such as a column and a row heading. */
    labelledBy?: string;
    label?: string;
    describedBy?: string;
    disabled?: boolean;
}

export function SettingSwitch({
    checked,
    onChange,
    labelledBy,
    label,
    describedBy,
    disabled,
}: NamedControl & { checked: boolean; onChange: (checked: boolean) => void }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-labelledby={labelledBy}
            aria-label={labelledBy ? undefined : label}
            aria-describedby={describedBy}
            disabled={disabled}
            onClick={() => onChange(!checked)}
            className="iarf-notify-switch"
        >
            <span className="iarf-notify-switch__thumb" aria-hidden="true" />
        </button>
    );
}

/** A titled switch with a description, laid out like the notification rows. */
export function SwitchRow({
    id,
    title,
    description,
    checked,
    disabled,
    onChange,
}: {
    id: string;
    title: string;
    description: string;
    checked: boolean;
    disabled?: boolean;
    onChange: (checked: boolean) => void;
}) {
    return (
        <div className="iarf-notify-row">
            <div className="iarf-notify-row__text">
                <span id={`${id}-title`} className="iarf-notify-topic__title">
                    {title}
                </span>
                <span id={`${id}-description`} className="iarf-notify-topic__desc">
                    {description}
                </span>
            </div>
            <div className="iarf-notify-row__control">
                <SettingSwitch
                    checked={checked}
                    labelledBy={`${id}-title`}
                    describedBy={`${id}-description`}
                    disabled={disabled}
                    onChange={onChange}
                />
            </div>
        </div>
    );
}

export function SettingSelect<T extends string>({
    value,
    options,
    onChange,
    labelledBy,
    label,
    describedBy,
    disabled,
}: NamedControl & { value: T; options: ChoiceOption<T>[]; onChange: (value: T) => void }) {
    return (
        <select
            value={value}
            onChange={(event) => onChange(event.target.value as T)}
            aria-labelledby={labelledBy}
            aria-label={labelledBy ? undefined : label}
            aria-describedby={describedBy}
            disabled={disabled}
            className="iarf-notify-select"
        >
            {options.map((option) => (
                <option key={option.value} value={option.value}>
                    {option.label}
                </option>
            ))}
        </select>
    );
}

/** One channel cell of the topic matrix; on phones it shows its channel name. */
export function ChannelCell({
    channel,
    email = false,
    children,
}: {
    channel: string;
    email?: boolean;
    children?: ReactNode;
}) {
    return (
        <div className={email ? 'iarf-notify-cell iarf-notify-cell--email' : 'iarf-notify-cell'}>
            {children !== undefined && (
                <span className="iarf-notify-cell__label" aria-hidden="true">
                    {channel}
                </span>
            )}
            {children}
        </div>
    );
}

export function ChannelUnavailable({ reason }: { reason: string }) {
    return (
        <span className="iarf-notify-cell__none" title={reason}>
            <span aria-hidden="true">–</span>
            <span className="sr-only">{reason}</span>
        </span>
    );
}
