import type React from 'react';
import Icon from '@/shared/components/Icon';

export function InfoPanel({
    title,
    icon,
    children,
}: {
    title: string;
    icon: string;
    children: React.ReactNode;
}) {
    return (
        <div className="border border-meeting-line rounded-xl p-4">
            <h4 className="text-sm font-bold text-meeting-heading mb-2">
                <Icon name={icon} className="text-meeting-faint mr-2" />
                {title}
            </h4>
            <div className="text-sm">{children}</div>
        </div>
    );
}
