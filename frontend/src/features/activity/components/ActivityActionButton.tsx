import type { ComponentPropsWithRef, ReactNode } from 'react';
import { Button, joinClasses, type IarfButtonVariant } from '@/shared/components/ui';
import type { IconName } from '../../../shared/components/Icon';

type ActivityActionVariant = 'default' | 'liked' | 'selected' | 'warning' | 'danger';

interface ActivityActionButtonProps extends ComponentPropsWithRef<'button'> {
    icon: IconName;
    label?: ReactNode;
    count?: ReactNode;
    variant?: ActivityActionVariant;
    hideLabelOnMobile?: boolean;
    iconClassName?: string;
}

const variantClasses: Record<ActivityActionVariant, string> = {
    default: '',
    liked: 'activity-action-button--liked',
    selected: 'activity-action-button--selected',
    warning: 'activity-action-button--warning',
    danger: 'activity-action-button--danger',
};

const uiVariantClasses: Record<ActivityActionVariant, IarfButtonVariant> = {
    default: 'ghost',
    liked: 'liked',
    selected: 'selected',
    warning: 'warning',
    danger: 'danger',
};

export default function ActivityActionButton({
    icon,
    label,
    count,
    variant = 'default',
    hideLabelOnMobile = true,
    iconClassName,
    className,
    type = 'button',
    ...buttonProps
}: ActivityActionButtonProps) {
    return (
        <Button
            type={type}
            icon={icon}
            label={label}
            count={count}
            variant={uiVariantClasses[variant]}
            size="compact"
            hideLabelOnMobile={hideLabelOnMobile}
            iconClassName={joinClasses('activity-action-icon', iconClassName)}
            labelClassName="activity-action-label"
            countClassName="activity-action-count"
            className={joinClasses('activity-action-button', variantClasses[variant], className)}
            {...buttonProps}
        />
    );
}
