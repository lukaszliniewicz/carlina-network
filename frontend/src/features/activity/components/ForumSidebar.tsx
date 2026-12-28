import { __, sprintf } from '@/shared/i18n/wordpress';
import React from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import api, { getThemeSubscriptions, toggleThemeSubscription } from '@/api';
import Icon from '../../../shared/components/Icon';
import { toast } from '@/shared/feedback';
import { getApiErrorMessage } from '@/shared/utils/errors';
import type { Group, Theme } from '@/types';

interface ThemeItemProps {
    slug: string;
    label: string;
    color?: string;
    isActive: boolean;
    onSelect: (slug: string) => void;
    contextKey: string;
}

interface GroupForumSettings {
    iarf_settings?: {
        forum_themes?: Theme[];
    };
}

interface ForumSidebarProps {
    group?: Group | null;
    activeTheme: string | null;
    onSelect: (theme: string) => void;
    isOpen: boolean;
    onClose: () => void;
    contextType?: 'group' | 'global';
    globalThemes?: Theme[];
}

const ThemeItem = ({ slug, label, color, isActive, onSelect, contextKey }: ThemeItemProps) => {
    const queryClient = useQueryClient();

    const { data: subscriptions } = useQuery({
        queryKey: ['theme-subscriptions'],
        queryFn: getThemeSubscriptions,
        staleTime: 300000,
    });

    const isSubscribed = subscriptions?.includes(`${contextKey}:${slug}`);

    const subMutation = useMutation({
        mutationFn: () => toggleThemeSubscription(slug, contextKey),
        onSuccess: ({ is_subscribed: follows }) => {
            // In a group this passes a digest and a silenced group; in the main feed the usual settings decide.
            if (follows && contextKey !== 'global')
                toast.success(
                    sprintf(
                        /* translators: %s: the name of a discussion theme. */
                        __('You will hear of every new post in %s at once.', 'iarf-network'),
                        label,
                    ),
                );
            return queryClient.invalidateQueries({ queryKey: ['theme-subscriptions'] });
        },
        onError: (error) =>
            toast.error(
                getApiErrorMessage(error, __('Could not save. Please try again.', 'iarf-network')),
            ),
    });

    return (
        <div
            onClick={() => onSelect(slug)}
            className={`
                forum-theme-item group flex items-center justify-between px-3 py-2 rounded-lg cursor-pointer transition-all mb-0.5
                ${
                    isActive
                        ? 'is-active bg-blue-50/80 border-l-[3px] border-primary shadow-sm'
                        : 'bg-transparent border-l-[3px] border-transparent hover:bg-gray-100'
                }
            `}
        >
            <div className="flex items-center gap-2.5 min-w-0">
                <div
                    className={`w-2 h-2 rounded-full flex-shrink-0 transition-transform ${isActive ? 'scale-125' : 'opacity-70'}`}
                    style={{ backgroundColor: color || '#9ca3af' }}
                ></div>
                <div className="flex flex-col min-w-0">
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            onSelect(slug);
                        }}
                        className="flex min-w-0 cursor-pointer text-left"
                    >
                        <span
                            className={`forum-theme-label text-[13px] font-bold truncate ${isActive ? 'text-primary' : 'text-gray-700'}`}
                        >
                            {label}
                        </span>
                    </button>
                </div>
            </div>

            <button
                type="button"
                aria-pressed={Boolean(isSubscribed)}
                aria-label={sprintf(
                    /* translators: %s: the name of a discussion theme. */
                    __('Subscribe to %s', 'iarf-network'),
                    label,
                )}
                onClick={(e) => {
                    e.stopPropagation();
                    if (!subMutation.isPending) subMutation.mutate();
                }}
                className={`
                    w-6 h-6 flex items-center justify-center rounded-full transition-all border-none bg-transparent
                    ${
                        isSubscribed
                            ? 'text-primary bg-white shadow-sm opacity-100'
                            : 'text-gray-500 hover:text-primary reveal-on-hover group-hover:opacity-100'
                    }
                `}
                title={
                    isSubscribed
                        ? __('Unsubscribe', 'iarf-network')
                        : __('Subscribe', 'iarf-network')
                }
            >
                <Icon name="bell" className={`text-xs ${isSubscribed ? 'fill-current' : ''}`} />
            </button>
        </div>
    );
};

export default function ForumSidebar({
    group = null,
    activeTheme,
    onSelect,
    isOpen,
    onClose,
    contextType = 'group',
    globalThemes = [],
}: ForumSidebarProps) {
    const groupId = group?.id;

    // 1. Fetch Group Settings (Themes) - Only if context is group
    const { data: settings } = useQuery({
        queryKey: ['group-settings', groupId],
        queryFn: () => {
            if (!groupId) return Promise.resolve<GroupForumSettings>({});
            return api
                .get<GroupForumSettings>(`iarf/v1/groups/${groupId}/settings`)
                .then((res) => res.data);
        },
        enabled: contextType === 'group' && Boolean(groupId),
        staleTime: 300000,
    });

    const themes =
        contextType === 'group'
            ? settings?.iarf_settings?.forum_themes || group?.iarf_settings?.forum_themes || []
            : globalThemes;

    const contextKey = contextType === 'group' ? `group_${group?.id}` : 'global';

    const sidebarClasses = `
        forum-sidebar fixed top-0 left-0 bottom-0 z-[100] w-80 bg-gray-50 transform transition-transform duration-300 ease-out border-r border-gray-200
        lg:relative lg:transform-none lg:w-full lg:shadow-none lg:bg-transparent lg:border-none lg:z-auto
        ${isOpen ? 'translate-x-0 shadow-2xl' : '-translate-x-full lg:translate-x-0'}
    `;

    return (
        <>
            {isOpen && (
                <div
                    className="fixed inset-0 bg-black/40 z-[90] backdrop-blur-sm lg:hidden"
                    onClick={onClose}
                ></div>
            )}

            <div className={sidebarClasses}>
                {/* Mobile Header */}
                <div className="flex items-center justify-between p-4 border-b border-gray-200 bg-white lg:hidden">
                    <h3 className="font-heading font-bold text-gray-800">
                        {__('Forums', 'iarf-network')}
                    </h3>
                    <button
                        aria-label={__('Close', 'iarf-network')}
                        onClick={onClose}
                        className="text-gray-500 bg-transparent border-none p-2 -mr-2"
                    >
                        <Icon name="times" className="text-xl" />
                    </button>
                </div>

                <div className="p-3 lg:p-0 h-full overflow-y-auto hover-scrollbar">
                    <div className="mb-3 flex flex-col px-2 lg:pt-1">
                        <div className="flex justify-between items-end mb-1">
                            <h4 className="text-xs font-bold text-gray-600 uppercase tracking-wider flex items-center gap-1.5">
                                <Icon name="comments" /> {__('Themes', 'iarf-network')}
                            </h4>
                        </div>
                        <p className="text-xs text-gray-600 leading-snug">
                            {__(
                                'Themes act as discussion forums. Select one to view or post topics within it.',
                                'iarf-network',
                            )}
                        </p>
                    </div>

                    <ThemeItem
                        slug="general"
                        label={__('General', 'iarf-network')}
                        color="#9ca3af"
                        isActive={activeTheme === 'general'}
                        onSelect={(s) => {
                            onSelect(s);
                            if (window.innerWidth < 1024) onClose();
                        }}
                        contextKey={contextKey}
                    />

                    {themes.map((t) => (
                        <ThemeItem
                            key={t.slug}
                            slug={t.slug}
                            label={t.label}
                            color={t.color}
                            isActive={activeTheme === t.slug}
                            onSelect={(s) => {
                                onSelect(s);
                                if (window.innerWidth < 1024) onClose();
                            }}
                            contextKey={contextKey}
                        />
                    ))}
                </div>
            </div>
        </>
    );
}
