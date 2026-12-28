import { useEffect, useRef, useState } from 'react';
import { __ } from '@/shared/i18n/wordpress';
import ScopedPortal from './ScopedPortal';
import Icon from './Icon';
import { useMenuList } from './ui/useMenuButton';

export type ContextMenuAction =
    | {
          id?: string;
          label: string;
          icon: string;
          onClick: () => void;
          danger?: boolean;
          divider?: false;
      }
    | {
          id?: string;
          divider: true;
          label?: string;
          icon?: string;
          onClick?: () => void;
          danger?: boolean;
      };

interface ContextMenuProps {
    x: number;
    y: number;
    visible: boolean;
    onClose: () => void;
    actions: ContextMenuAction[];
}

export default function ContextMenu({ visible, ...props }: ContextMenuProps) {
    return visible ? <OpenContextMenu {...props} /> : null;
}

function OpenContextMenu({ x, y, onClose, actions }: Omit<ContextMenuProps, 'visible'>) {
    const menuRef = useRef<HTMLDivElement | null>(null);
    // The menu opens from the element that has focus, and gives it back.
    const [opener] = useState(() => document.activeElement);
    const close = () => {
        onClose();
        if (opener instanceof HTMLElement) opener.focus({ preventScroll: true });
    };
    const { ref: setList, ...list } = useMenuList(close, onClose);

    useEffect(() => {
        const handleScroll = () => onClose();

        window.addEventListener('scroll', handleScroll, { passive: true });
        return () => window.removeEventListener('scroll', handleScroll);
    }, [onClose]);

    useEffect(() => {
        if (menuRef.current) {
            const rect = menuRef.current.getBoundingClientRect();
            let newX = x;
            let newY = y;
            if (x + rect.width > window.innerWidth) newX = window.innerWidth - rect.width - 10;
            if (y + rect.height > window.innerHeight) newY = window.innerHeight - rect.height - 10;
            if (newX !== x || newY !== y) {
                // If we need to adjust position, we should ideally use state, but since we receive x,y as props,
                // modifying the ref's style directly is the easiest way to avoid cascading renders.
                menuRef.current.style.left = `${newX}px`;
                menuRef.current.style.top = `${newY}px`;
            }
        }
    }, [x, y]);

    const style = { top: y, left: x };

    return (
        <ScopedPortal>
            <div
                {...list}
                ref={(element) => {
                    menuRef.current = element;
                    setList(element);
                }}
                aria-label={__('File actions', 'iarf-network')}
                className="fixed z-[100000] bg-white border border-gray-200 rounded-lg shadow-xl py-1 min-w-[160px] animate-fade-in"
                style={{ top: style.top, left: style.left }}
                onContextMenu={(e) => e.preventDefault()}
            >
                {actions.map((action, index) => {
                    if (action.divider) {
                        const nextLabel = actions
                            .slice(index + 1)
                            .find((candidate) => !candidate.divider)?.label;
                        return (
                            <div
                                key={`divider-before:${nextLabel || 'end'}`}
                                role="separator"
                                className="h-px bg-gray-100 my-1"
                            />
                        );
                    }
                    return (
                        <button
                            key={action.id || action.label}
                            type="button"
                            role="menuitem"
                            onClick={(e) => {
                                e.stopPropagation();
                                close();
                                action.onClick();
                            }}
                            className={`w-full text-left px-4 py-2 text-sm flex items-center gap-3 transition-colors ${action.danger ? 'text-red-600 hover:bg-red-50' : 'text-gray-700 hover:bg-gray-50 hover:text-primary'}`}
                        >
                            <Icon name={action.icon} className="w-4 text-center" /> {action.label}
                        </button>
                    );
                })}
            </div>
        </ScopedPortal>
    );
}
