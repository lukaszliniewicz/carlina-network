import type { ComponentPropsWithRef, ReactNode } from 'react';
import Icon, { type IconName } from '../Icon';
import { joinClasses } from './classNames';

export type IarfButtonVariant =
    | 'default'
    | 'primary'
    | 'outline'
    | 'soft'
    | 'ghost'
    | 'header'
    | 'selected'
    | 'liked'
    | 'warning'
    | 'danger';

export type IarfButtonSize = 'xs' | 'sm' | 'md' | 'compact';

export interface IarfButtonProps extends ComponentPropsWithRef<'button'> {
    icon?: IconName;
    iconAfter?: IconName;
    label?: ReactNode;
    count?: ReactNode;
    variant?: IarfButtonVariant;
    size?: IarfButtonSize;
    iconOnly?: boolean;
    hideLabelOnMobile?: boolean;
    iconClassName?: string;
    labelClassName?: string;
    countClassName?: string;
}

function hasCount(count: ReactNode) {
    return count !== undefined && count !== null && count !== false && count !== '';
}

export default function Button({
    icon,
    iconAfter,
    label,
    count,
    variant = 'default',
    size = 'md',
    iconOnly = false,
    hideLabelOnMobile = false,
    iconClassName,
    labelClassName,
    countClassName,
    className,
    children,
    type = 'button',
    ...buttonProps
}: IarfButtonProps) {
    const content = children ?? (
        <>
            {icon && (
                <Icon name={icon} className={joinClasses('iarf-ui-button__icon', iconClassName)} />
            )}
            {label && (
                <span
                    className={joinClasses(
                        'iarf-ui-button__label',
                        hideLabelOnMobile && 'sr-only sm:not-sr-only',
                        labelClassName,
                    )}
                >
                    {label}
                </span>
            )}
            {hasCount(count) && (
                <span className={joinClasses('iarf-ui-button__count', countClassName)}>
                    {count}
                </span>
            )}
            {iconAfter && (
                <Icon
                    name={iconAfter}
                    className={joinClasses('iarf-ui-button__icon', iconClassName)}
                />
            )}
        </>
    );

    return (
        <button
            type={type}
            className={joinClasses(
                'iarf-ui-button',
                `iarf-ui-button--${variant}`,
                `iarf-ui-button--${size}`,
                iconOnly && 'iarf-ui-button--icon-only',
                className,
            )}
            {...buttonProps}
        >
            {content}
        </button>
    );
}
