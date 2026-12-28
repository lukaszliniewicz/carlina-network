import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';

export default function CourseActionsMenu({ children }: { children: ReactNode }) {
    const [open, setOpen] = useState(false);
    const rootRef = useRef<HTMLDivElement>(null);
    const triggerRef = useRef<HTMLButtonElement>(null);
    const panelId = useId();

    useEffect(() => {
        if (!open) return;
        const onPointerDown = (event: PointerEvent) => {
            // Editors opened from this panel restore focus to their own trigger.
            // Keep the panel available while a portalled dialog owns focus.
            if (
                document.activeElement?.closest('dialog, [role="dialog"]') ||
                (event.target as Element).closest('dialog, [role="dialog"]')
            )
                return;
            if (!rootRef.current?.contains(event.target as Node)) setOpen(false);
        };
        document.addEventListener('pointerdown', onPointerDown);
        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, [open]);

    return (
        <div
            ref={rootRef}
            className="course-manager-menu"
            onBlur={(event) => {
                const next = event.relatedTarget as Element | null;
                if (next?.closest('dialog, [role="dialog"]')) return;
                if (next && !event.currentTarget.contains(next)) setOpen(false);
            }}
            onKeyDown={(event) => {
                if ((event.target as Element).closest('dialog, [role="dialog"]')) return;
                if (event.key !== 'Escape' || !open) return;
                event.preventDefault();
                event.stopPropagation();
                setOpen(false);
                triggerRef.current?.focus();
            }}
        >
            <button
                ref={triggerRef}
                type="button"
                className="course-utility-button course-utility-button--icon"
                aria-label={__('Item actions', 'iarf-network')}
                title={__('Item actions', 'iarf-network')}
                aria-expanded={open}
                aria-controls={panelId}
                onClick={() => setOpen((value) => !value)}
            >
                <Icon name="ellipsis-vertical" />
            </button>
            <div
                id={panelId}
                hidden={!open}
                className="course-manager-panel"
                role="region"
                aria-label={__('Manage this item', 'iarf-network')}
            >
                <p className="course-manager-heading">{__('Manage this item', 'iarf-network')}</p>
                {children}
            </div>
        </div>
    );
}
