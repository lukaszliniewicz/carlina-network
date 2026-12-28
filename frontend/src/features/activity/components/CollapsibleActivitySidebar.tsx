import { __ } from '@/shared/i18n/wordpress';
import { useState, type ReactNode } from 'react';
import Icon from '@/shared/components/Icon';

const STORAGE_KEY = 'iarf_activity_sidebar_collapsed';

const readInitialState = () => {
    if (typeof window === 'undefined') return false;

    try {
        return window.localStorage.getItem(STORAGE_KEY) === '1';
    } catch {
        return false;
    }
};

interface CollapsibleActivitySidebarProps {
    children: ReactNode;
    size?: 'standard' | 'wide';
}

export default function CollapsibleActivitySidebar({
    children,
    size = 'standard',
}: CollapsibleActivitySidebarProps) {
    const [isCollapsed, setIsCollapsed] = useState(readInitialState);
    const expandedWidth = size === 'wide' ? 'lg:w-80' : 'lg:w-72';

    const setCollapsed = (collapsed: boolean) => {
        setIsCollapsed(collapsed);
        try {
            window.localStorage.setItem(STORAGE_KEY, collapsed ? '1' : '0');
        } catch {
            // A private browsing policy can make localStorage unavailable.
        }
    };

    return (
        <aside
            className={`relative w-full flex-shrink-0 transition-[width] duration-200 lg:sticky lg:top-24 ${
                isCollapsed ? 'lg:w-11' : expandedWidth
            }`}
            aria-label={__('Activity navigation', 'iarf-network')}
        >
            <div className={isCollapsed ? 'lg:hidden' : ''}>
                <button
                    type="button"
                    onClick={() => setCollapsed(true)}
                    className="activity-sidebar-toggle absolute right-0 top-1 z-20 hidden h-7 w-7 translate-x-1/2 items-center justify-center rounded-full border border-gray-200 bg-white text-gray-500 shadow-sm transition-colors hover:border-primary/30 hover:bg-blue-50 hover:text-primary lg:flex"
                    aria-label={__('Collapse activity sidebar', 'iarf-network')}
                    title={__('Collapse activity sidebar', 'iarf-network')}
                >
                    <Icon name="chevron-left" />
                </button>
                <div className="lg:max-h-[calc(100vh-6rem)] lg:overflow-y-auto lg:pb-4 lg:pr-1 hover-scrollbar">
                    {children}
                </div>
            </div>

            {isCollapsed && (
                <button
                    type="button"
                    onClick={() => setCollapsed(false)}
                    className="activity-sidebar-toggle hidden min-h-36 w-full flex-col items-center justify-start gap-3 rounded-xl border border-gray-200 bg-white px-1 py-3 text-gray-500 shadow-sm transition-colors hover:border-primary/30 hover:bg-blue-50 hover:text-primary lg:flex"
                    aria-label={__('Expand activity sidebar', 'iarf-network')}
                    title={__('Expand activity sidebar', 'iarf-network')}
                >
                    <Icon name="chevron-right" />
                    <span
                        className="text-[11px] font-bold uppercase tracking-[0.18em]"
                        style={{ writingMode: 'vertical-rl' }}
                    >
                        {__('Forums', 'iarf-network')}
                    </span>
                </button>
            )}
        </aside>
    );
}
