import { __, _x, sprintf } from '@/shared/i18n/wordpress';
import React from 'react';
import Icon from '../../../shared/components/Icon';
import type { Activity } from '@/types';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';

const ActivityReplyForm = React.lazy(() =>
    loadChunkWithRecovery(() => import('./ActivityReplyForm')),
);

const ReplyFormFallback = () => (
    <div className="rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-500">
        {__('Loading reply editor...', 'iarf-network')}
    </div>
);

export type ActivityCommentViewMode = 'flat' | 'threaded';

interface ActivityThreadProps {
    item: Activity;
    commentsToRender: Activity[];
    localViewMode: ActivityCommentViewMode;
    viewMode: 'feed' | 'forum';
    handleViewModeChange: (mode: ActivityCommentViewMode) => void;
    isReplying: boolean;
    replyContextItem: Activity | null;
    setIsFocusMode: React.Dispatch<React.SetStateAction<boolean>>;
    /** Focus view holds the reply while it is open, so the forms here step aside. */
    isFocusMode: boolean;
    handleReplySuccess: () => void;
    setIsReplying: React.Dispatch<React.SetStateAction<boolean>>;
    isBottomReplyOpen: boolean;
    setIsBottomReplyOpen: React.Dispatch<React.SetStateAction<boolean>>;
    settings?: {
        user_avatar?: string;
    };
    renderComment: (comment: Activity) => React.ReactNode;
    /** No reply form for a course reader who may not take part. */
    readOnly?: boolean;
}

export default function ActivityThread({
    item,
    commentsToRender,
    localViewMode,
    viewMode,
    handleViewModeChange,
    isReplying,
    replyContextItem,
    setIsFocusMode,
    isFocusMode,
    handleReplySuccess,
    setIsReplying,
    isBottomReplyOpen,
    setIsBottomReplyOpen,
    settings,
    renderComment,
    readOnly = false,
}: ActivityThreadProps) {
    return (
        <div
            className={localViewMode === 'flat' || viewMode === 'forum' ? 'mt-4' : 'sm:pl-16 mt-4'}
        >
            {commentsToRender.length > 0 && (
                <div className="pt-4 border-t border-gray-100">
                    {viewMode !== 'forum' && (
                        <div className="flex justify-end mb-4">
                            <div className="flex bg-gray-100 p-0.5 rounded-lg">
                                <button
                                    onClick={() => handleViewModeChange('flat')}
                                    className={`px-3 py-1 text-xs font-bold rounded-md transition-all ${localViewMode === 'flat' ? 'bg-white shadow-sm text-primary' : 'text-gray-500 hover:text-gray-700'}`}
                                    title={__('Chronological List', 'iarf-network')}
                                >
                                    <Icon name="list-ul" className="mr-1" />{' '}
                                    {_x('Flat', 'comment list layout', 'iarf-network')}
                                </button>
                                <button
                                    onClick={() => handleViewModeChange('threaded')}
                                    className={`px-3 py-1 text-xs font-bold rounded-md transition-all ${localViewMode === 'threaded' ? 'bg-white shadow-sm text-primary' : 'text-gray-500 hover:text-gray-700'}`}
                                    title={__('Nested Threads', 'iarf-network')}
                                >
                                    <Icon name="code-branch" className="mr-1" />{' '}
                                    {_x('Tree', 'comment list layout', 'iarf-network')}
                                </button>
                            </div>
                        </div>
                    )}

                    <div
                        className={`space-y-0 ${localViewMode === 'threaded' && viewMode !== 'forum' ? 'space-y-4' : ''}`}
                    >
                        {commentsToRender.map((comment) => renderComment(comment))}
                    </div>
                </div>
            )}

            {/* Reply Form */}
            {!readOnly && isReplying && (
                <div
                    className={`mt-4 animate-fade-in ${viewMode === 'forum' ? 'bg-gray-50 p-4 rounded-xl border border-gray-200' : 'pl-4 border-l-2 border-primary-subtle'}`}
                >
                    <div className="flex justify-between items-center mb-2">
                        <span className="text-xs font-bold text-gray-500">
                            {sprintf(
                                /* translators: %s: member name being replied to, or "Post" for the post itself. */
                                __('Replying to %s', 'iarf-network'),
                                replyContextItem
                                    ? replyContextItem.user_name || __('Post', 'iarf-network')
                                    : __('Post', 'iarf-network'),
                            )}
                        </span>
                        <button
                            type="button"
                            onClick={() => setIsFocusMode(true)}
                            className="hidden sm:flex text-xs text-primary font-bold items-center gap-1 hover:underline bg-transparent border-none p-0"
                        >
                            <Icon name="up-right-and-down-left-from-center" />
                            {__('Focus View', 'iarf-network')}
                        </button>
                    </div>
                    {!isFocusMode && (
                        <React.Suspense fallback={<ReplyFormFallback />}>
                            <ActivityReplyForm
                                rootItem={item}
                                replyToItem={replyContextItem || item}
                                onSuccess={handleReplySuccess}
                                onCancel={() => {
                                    setIsReplying(false);
                                }}
                                autoFocus={true}
                            />
                        </React.Suspense>
                    )}
                </div>
            )}

            {/* STATIC BOTTOM REPLY FORM */}
            {!readOnly && !isReplying && (
                <div
                    className={`mt-4 pt-4 border-t border-gray-50 ${viewMode === 'forum' ? 'pb-2' : ''}`}
                >
                    {!isBottomReplyOpen ? (
                        <div
                            className="flex gap-3 items-center cursor-text group/input"
                            onClick={() => setIsBottomReplyOpen(true)}
                        >
                            <div className="hidden sm:flex flex-shrink-0 relative z-10 bg-white rounded-full ring-1 ring-[var(--iarf-appearance-border)]">
                                {settings?.user_avatar ? (
                                    <img
                                        src={settings.user_avatar}
                                        loading="lazy"
                                        decoding="async"
                                        className="w-12 h-12 rounded-full border border-gray-200 shadow-sm object-cover"
                                        alt=""
                                    />
                                ) : (
                                    <div className="w-12 h-12 rounded-full bg-gray-50 flex items-center justify-center text-gray-500 text-xl border border-gray-200 shadow-sm">
                                        <Icon name="user" />
                                    </div>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={(event) => {
                                    event.stopPropagation();
                                    setIsBottomReplyOpen(true);
                                }}
                                className="w-full bg-gray-100 hover:bg-gray-200/70 border border-transparent hover:border-gray-200 transition-all rounded-full px-4 py-3 text-sm text-gray-500 sm:flex-1 cursor-text text-left"
                            >
                                {__('Write a reply...', 'iarf-network')}
                            </button>
                        </div>
                    ) : (
                        <div className="animate-fade-in flex items-start sm:gap-3">
                            <div className="hidden sm:flex flex-shrink-0 relative z-10 bg-white rounded-full ring-1 ring-[var(--iarf-appearance-border)]">
                                {settings?.user_avatar ? (
                                    <img
                                        src={settings.user_avatar}
                                        loading="lazy"
                                        decoding="async"
                                        className="w-12 h-12 rounded-full border border-gray-200 shadow-sm object-cover"
                                        alt=""
                                    />
                                ) : (
                                    <div className="w-12 h-12 rounded-full bg-gray-50 flex items-center justify-center text-gray-500 text-xl border border-gray-200 shadow-sm">
                                        <Icon name="user" />
                                    </div>
                                )}
                            </div>

                            <div className="w-full min-w-0 pt-1 sm:flex-1">
                                <div className="flex justify-between items-center mb-2">
                                    <span className="text-xs font-bold text-gray-500">
                                        {__('Replying to Post', 'iarf-network')}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => setIsFocusMode(true)}
                                        className="text-xs text-primary font-bold flex items-center gap-1 hover:underline bg-transparent border-none p-0"
                                    >
                                        <Icon name="up-right-and-down-left-from-center" />
                                        {__('Focus View', 'iarf-network')}
                                    </button>
                                </div>

                                {!isFocusMode && (
                                    <React.Suspense fallback={<ReplyFormFallback />}>
                                        <ActivityReplyForm
                                            rootItem={item}
                                            replyToItem={item}
                                            onSuccess={handleReplySuccess}
                                            onCancel={() => {
                                                setIsBottomReplyOpen(false);
                                            }}
                                            autoFocus={true}
                                            editorMinHeight="min-h-[60px]"
                                            placeholder={__(
                                                'Add to the discussion...',
                                                'iarf-network',
                                            )}
                                        />
                                    </React.Suspense>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
