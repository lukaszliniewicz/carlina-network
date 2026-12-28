import type { HTMLAttributes, ReactNode } from 'react';
import { joinClasses } from './classNames';

export type IarfHeaderRowSize = 'xs' | 'sm' | 'md' | 'lg';

interface HeaderRowProps extends HTMLAttributes<HTMLDivElement> {
    actions?: ReactNode;
    actionsClassName?: string;
    children: ReactNode;
    leading?: ReactNode;
    leadingClassName?: string;
    size?: IarfHeaderRowSize;
    titleClassName?: string;
}

export default function HeaderRow({
    actions,
    actionsClassName,
    children,
    className,
    leading,
    leadingClassName,
    size = 'md',
    titleClassName,
    ...props
}: HeaderRowProps) {
    return (
        <div
            className={joinClasses('iarf-ui-header-row', `iarf-ui-header-row--${size}`, className)}
            {...props}
        >
            {leading && (
                <div className={joinClasses('iarf-ui-header-row__leading', leadingClassName)}>
                    {leading}
                </div>
            )}
            <div className={joinClasses('iarf-ui-header-row__title', titleClassName)}>
                {children}
            </div>
            {actions && (
                <div className={joinClasses('iarf-ui-header-row__actions', actionsClassName)}>
                    {actions}
                </div>
            )}
        </div>
    );
}
