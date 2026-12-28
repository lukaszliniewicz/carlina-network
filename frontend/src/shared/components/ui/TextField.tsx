import type { InputHTMLAttributes, Ref } from 'react';
import Icon, { type IconName } from '../Icon';
import { joinClasses } from './classNames';

export type IarfTextFieldSize = 'sm' | 'md' | 'lg';

interface TextFieldProps extends InputHTMLAttributes<HTMLInputElement> {
    /** React 19 passes ref as a prop; it reaches the input through the spread below. */
    ref?: Ref<HTMLInputElement>;
    icon?: IconName;
    fieldSize?: IarfTextFieldSize;
    shellClassName?: string;
    iconClassName?: string;
    iconSlotClassName?: string;
}

export default function TextField({
    icon,
    fieldSize = 'md',
    shellClassName,
    iconClassName,
    iconSlotClassName,
    className,
    type = 'text',
    ...inputProps
}: TextFieldProps) {
    return (
        <div
            className={joinClasses(
                'iarf-ui-field-shell',
                `iarf-ui-field-shell--${fieldSize}`,
                icon && 'iarf-ui-field-shell--with-icon',
                shellClassName,
            )}
        >
            {icon && (
                <span
                    className={joinClasses('iarf-ui-field-icon-slot', iconSlotClassName)}
                    aria-hidden="true"
                >
                    <Icon
                        name={icon}
                        className={joinClasses('iarf-ui-field-icon', iconClassName)}
                    />
                </span>
            )}
            <input
                type={type}
                className={joinClasses('iarf-ui-field', `iarf-ui-field--${fieldSize}`, className)}
                {...inputProps}
            />
        </div>
    );
}
