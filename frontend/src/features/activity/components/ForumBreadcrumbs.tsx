import { __ } from '@/shared/i18n/wordpress';
import React from 'react';
import Icon from '../../../shared/components/Icon';
import type { Theme } from '@/types';

interface ForumBreadcrumbsProps {
    activeTheme: string | null;
    activeTopic: string | null;
    themes: Theme[];
    onNavigate: (theme: string | null, topic: string | null) => void;
    rootLabel?: string;
}

export default function ForumBreadcrumbs({
    activeTheme,
    activeTopic,
    themes,
    onNavigate,
    rootLabel = __('All Activity', 'iarf-network'),
}: ForumBreadcrumbsProps) {
    // Nothing to go back to: the page's own heading or tab names it already.
    if (!activeTheme && !activeTopic) return null;

    const themeLabel =
        activeTheme === 'general'
            ? __('General', 'iarf-network')
            : themes.find((t) => t.slug === activeTheme)?.label || activeTheme;

    return (
        <nav
            aria-label={__('Breadcrumb', 'iarf-network')}
            className="mb-3 px-0 lg:mb-6 animate-fade-in"
        >
            <ol className="flex items-center flex-wrap gap-2 text-sm text-gray-500 leading-none">
                {/* Root Item */}
                <li className="flex items-center">
                    <button
                        type="button"
                        onClick={() => onNavigate(null, null)}
                        className="!m-0 flex items-center gap-1.5 !border-0 !bg-transparent !p-0 !shadow-none hover:text-primary transition-colors focus:outline-none focus:text-primary"
                    >
                        <Icon name="house" className="text-xs opacity-80" />
                        <span>{rootLabel}</span>
                    </button>
                </li>

                {/* Theme Level */}
                {activeTheme && (
                    <li className="flex items-center gap-2">
                        <Icon name="chevron-right" className="text-[10px] text-gray-300" />
                        {activeTopic ? (
                            <button
                                type="button"
                                onClick={() => onNavigate(activeTheme, null)}
                                className="!m-0 !border-0 !bg-transparent !p-0 !shadow-none hover:text-primary transition-colors focus:outline-none focus:text-primary"
                            >
                                {themeLabel}
                            </button>
                        ) : (
                            <span className="font-bold text-gray-900" aria-current="page">
                                {themeLabel}
                            </span>
                        )}
                    </li>
                )}

                {/* Topic Level */}
                {activeTopic && (
                    <li className="flex items-center gap-2 min-w-0">
                        <Icon
                            name="chevron-right"
                            className="text-[10px] text-gray-300 flex-shrink-0"
                        />
                        <span
                            className="font-bold text-gray-900 truncate max-w-[200px] sm:max-w-md block"
                            aria-current="page"
                            title={activeTopic}
                        >
                            {activeTopic}
                        </span>
                    </li>
                )}
            </ol>
        </nav>
    );
}
