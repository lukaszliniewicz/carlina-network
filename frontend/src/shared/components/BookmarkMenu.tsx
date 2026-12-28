import type { ComponentProps, ReactNode } from 'react';
import { __, sprintf } from '@/shared/i18n/wordpress';
import Icon from './ShellIcon';
import useMenuButton from './ui/useMenuButton';

interface BookmarkMenuProps {
    title: string;
    isFirst: boolean;
    isLast: boolean;
    isMoving: boolean;
    isDeleting: boolean;
    onRename: () => void;
    onMove: (by: -1 | 1) => void;
    onDelete: () => void;
}

/** What can be done with one saved bookmark. */
export default function BookmarkMenu({
    title,
    isFirst,
    isLast,
    isMoving,
    isDeleting,
    onRename,
    onMove,
    onDelete,
}: BookmarkMenuProps) {
    const menu = useMenuButton();
    const label = sprintf(
        /* translators: %s: bookmark title. */
        __('Actions for %s', 'iarf-network'),
        title,
    );
    const item = (
        icon: ComponentProps<typeof Icon>['name'],
        text: ReactNode,
        action: () => void,
        disabled = false,
        tone = 'text-gray-700 hover:bg-gray-50',
    ) => (
        <button
            type="button"
            role="menuitem"
            disabled={disabled}
            onClick={menu.choose(action)}
            className={`m-0 flex w-full items-center gap-2 rounded-lg border-0 bg-white px-2.5 py-2 text-left text-xs font-semibold shadow-none disabled:opacity-40 ${tone}`}
        >
            <Icon name={icon} /> {text}
        </button>
    );

    return (
        <>
            <button
                {...menu.button}
                aria-label={label}
                className="absolute right-2 top-2 m-0 flex h-8 w-8 items-center justify-center rounded-full border border-gray-100 bg-white/95 p-0 text-gray-500 shadow-sm transition-colors hover:border-amber-200 hover:text-amber-700"
            >
                <Icon name="ellipsis-vertical" className="text-sm" />
            </button>
            {menu.isOpen && (
                <div
                    {...menu.list}
                    aria-label={label}
                    className="absolute right-2 top-11 z-50 min-w-36 rounded-xl border border-gray-200 bg-white p-1 shadow-xl"
                >
                    {item('edit', __('Rename', 'iarf-network'), onRename)}
                    {item(
                        'chevron-up',
                        __('Move up', 'iarf-network'),
                        () => onMove(-1),
                        isFirst || isMoving,
                    )}
                    {item(
                        'chevron-down',
                        __('Move down', 'iarf-network'),
                        () => onMove(1),
                        isLast || isMoving,
                    )}
                    {item(
                        'trash',
                        __('Delete', 'iarf-network'),
                        onDelete,
                        isDeleting,
                        'text-red-600 hover:bg-red-50',
                    )}
                </div>
            )}
        </>
    );
}
