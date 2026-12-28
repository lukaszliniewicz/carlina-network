import type { ReactNode } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import Icon, { type ShellIconName } from '../ShellIcon';

/** The states every list in a panel can be in. */
export function PanelLoading({ children }: { children: ReactNode }) {
    return (
        <div className="sidebar-preview-loading" role="status">
            <Icon name="spinner" className="sidebar-preview-spinner animate-spin" />
            {children}
        </div>
    );
}

export function PanelEmpty({
    icon,
    title,
    children,
}: {
    icon: ShellIconName;
    title: string;
    children: ReactNode;
}) {
    return (
        <div className="sidebar-preview-empty">
            <Icon name={icon} className="sidebar-preview-empty-icon" />
            <p className="sidebar-preview-empty-title">{title}</p>
            <p className="sidebar-preview-empty-text">{children}</p>
        </div>
    );
}

export function PanelFailed({
    query,
    children,
}: {
    query: { isFetching: boolean; refetch: () => unknown };
    children: ReactNode;
}) {
    return (
        <div className="sidebar-preview-error" role="alert">
            <p className="m-0">{children}</p>
            <button
                type="button"
                className="sidebar-preview-action sidebar-preview-action--neutral sidebar-preview-action--center mt-3"
                disabled={query.isFetching}
                onClick={() => void query.refetch()}
            >
                {__('Try again', 'iarf-network')}
            </button>
        </div>
    );
}
