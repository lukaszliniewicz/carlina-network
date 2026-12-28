import { useId } from 'react';
import type { ProfileFieldVisibility, ProfileVisibilityLevel } from '@/api';
import Icon from '@/shared/components/Icon';
import useMenuButton from '@/shared/components/ui/useMenuButton';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { levelText } from './visibilityLevels';
import VisibilityStatement from './VisibilityStatement';
import './fieldVisibility.css';

interface FieldVisibilityProps {
    fieldName: string;
    visibility: ProfileFieldVisibility;
    level: ProfileVisibilityLevel;
    onChange: (level: ProfileVisibilityLevel) => void;
    isOwnProfile: boolean;
    disabled?: boolean;
}

/** Who sees one profile field: a small menu, or a plain statement where there is no choice. */
export default function FieldVisibility({
    fieldName,
    visibility,
    level,
    onChange,
    isOwnProfile,
    disabled = false,
}: FieldVisibilityProps) {
    const menu = useMenuButton();
    const id = useId();
    const current = levelText(level);

    if (!visibility.can_change) return <VisibilityStatement level={level} own={isOwnProfile} />;

    return (
        <div className="field-visibility">
            <button
                {...menu.button}
                className="field-visibility__trigger"
                disabled={disabled}
                aria-label={sprintf(
                    /* translators: 1: the name of a profile field, 2: who can see it, such as "All members". */
                    __('Who can see %1$s: %2$s', 'iarf-network'),
                    fieldName,
                    current.label,
                )}
            >
                <Icon name={current.icon} />
                {current.short ?? current.label}
                <Icon name="chevron-down" className="field-visibility__chevron" />
            </button>
            {menu.isOpen && (
                <div
                    {...menu.list}
                    aria-label={sprintf(
                        /* translators: %s: the name of a profile field. */
                        __('Who can see %s', 'iarf-network'),
                        fieldName,
                    )}
                    className="field-visibility__menu"
                >
                    {visibility.choices.map((choice) => {
                        const text = levelText(choice);
                        return (
                            <button
                                key={choice}
                                type="button"
                                role="menuitemradio"
                                tabIndex={-1}
                                aria-checked={choice === level}
                                aria-labelledby={`${id}-${choice}`}
                                aria-describedby={`${id}-${choice}-note`}
                                className="field-visibility__choice"
                                onClick={menu.choose(() => onChange(choice))}
                            >
                                <Icon name={text.icon} />
                                <span>
                                    <span id={`${id}-${choice}`} className="field-visibility__name">
                                        {text.label}
                                    </span>
                                    <span
                                        id={`${id}-${choice}-note`}
                                        className="field-visibility__note"
                                    >
                                        {text.note}
                                    </span>
                                </span>
                                {choice === level && (
                                    <Icon name="check" className="field-visibility__check" />
                                )}
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
