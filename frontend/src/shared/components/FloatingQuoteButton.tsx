import React from 'react';
import { __, _x } from '@/shared/i18n/wordpress';
import ScopedPortal from './ScopedPortal';
import Icon from './Icon';

interface FloatingQuoteButtonProps {
    visible: boolean;
    position?: { top: number; left: number };
    onClick: () => void;
}

export default function FloatingQuoteButton({
    visible,
    position,
    onClick,
}: FloatingQuoteButtonProps) {
    if (!visible || !position) return null;

    // We add a small offset so it doesn't cover the text exactly
    const style = {
        top: position.top - 10,
        left: position.left,
    };

    return (
        <ScopedPortal>
            <button
                type="button"
                aria-label={__('Quote selected text', 'iarf-network')}
                onPointerDown={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    onClick();
                }}
                style={style}
                className="iarf-quote-tooltip fixed z-[10056] transform -translate-x-1/2 -translate-y-full
                       bg-gray-900 text-white text-xs font-bold px-3 py-1.5 rounded-md shadow-xl
                       flex items-center gap-2 hover:bg-black transition-all animate-fade-in-up
                       border border-gray-700 cursor-pointer pointer-events-auto"
            >
                <Icon name="quote-right" />
                {_x('Quote', 'verb: quote the selected text', 'iarf-network')}
                {/* Little triangle arrow at bottom */}
                <div className="absolute -bottom-1 left-1/2 -translate-x-1/2 w-2 h-2 bg-gray-900 rotate-45 border-r border-b border-gray-700"></div>
            </button>
        </ScopedPortal>
    );
}
