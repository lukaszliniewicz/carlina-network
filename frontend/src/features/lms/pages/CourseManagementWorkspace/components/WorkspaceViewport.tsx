import type { ReactNode } from 'react';
import ScopedPortal from '@/shared/components/ScopedPortal';

/** Escape app animations, while leaving shared pickers and feedback above us. */
export default function WorkspaceViewport({
    children,
    className = '',
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <ScopedPortal className="iarf-app iarf-app--network">
            <div className={`fixed inset-0 z-[10055] bg-gray-50 text-gray-900 ${className}`}>
                {children}
            </div>
        </ScopedPortal>
    );
}
