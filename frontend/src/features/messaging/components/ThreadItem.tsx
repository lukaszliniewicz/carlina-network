import React from 'react';
import Avatar from '@/shared/components/Avatar';
import { Thread, User } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import { htmlToPlainText } from '@/shared/utils/plainText';

type ThreadRecipient = User & {
    user_id?: number | string;
    avatar?: string | { thumb?: string };
    user_avatars?: { thumb?: string };
};

const settings = window.IARF_Settings || { user_id: 0 };
const CURRENT_USER_ID = parseInt(String(settings.user_id ?? 0), 10);

function getThreadPreview(thread: Thread) {
    const html =
        thread.last_message_preview ||
        (typeof thread.excerpt === 'string' ? thread.excerpt : thread.excerpt?.rendered) ||
        '';
    if (!html) return __('No content', 'iarf-network');

    return htmlToPlainText(html) || __('No content', 'iarf-network');
}

interface ThreadItemProps {
    thread: Thread;
    isActive: boolean;
    onClick: () => void;
}

const ThreadItem: React.FC<ThreadItemProps> = ({ thread, isActive, onClick }) => {
    const recipientsList: ThreadRecipient[] = Array.isArray(thread.recipients)
        ? (thread.recipients as ThreadRecipient[])
        : (Object.values(thread.recipients || {}) as ThreadRecipient[]);
    const others = recipientsList.filter(
        (r) => parseInt(String(r.user_id ?? r.id ?? 0), 10) !== CURRENT_USER_ID,
    );
    const displayUser = others.length > 0 ? others[0] : recipientsList[0];

    if (!displayUser) return null;

    let displayName = thread.subject;
    if (!displayName) {
        displayName =
            others.length > 1 ? `${displayUser.name} (+${others.length - 1})` : displayUser.name;
    }

    return (
        <button
            type="button"
            onClick={onClick}
            aria-current={isActive ? 'true' : undefined}
            className={`quick-message-thread group block w-full appearance-none px-4 py-3 text-left cursor-pointer border-x-0 border-t-0 border-b border-gray-50 hover:bg-gray-50 transition-all duration-200 ${
                isActive
                    ? 'is-active bg-blue-50/50 border-l-4 border-l-primary'
                    : 'bg-white border-l-4 border-l-transparent hover:border-l-gray-200'
            }`}
        >
            <span className="flex gap-3 items-center">
                <Avatar
                    userId={displayUser.user_id ?? displayUser.id}
                    url={
                        typeof displayUser.avatar === 'string'
                            ? displayUser.avatar
                            : displayUser.avatar?.thumb || displayUser.user_avatars?.thumb
                    }
                    alt={displayName}
                    size="md"
                    asSpan={true}
                />
                <span className="block flex-1 min-w-0">
                    <span className="flex justify-between items-baseline mb-0.5">
                        <span
                            className={`text-sm truncate pr-2 ${Number(thread.unread_count || 0) > 0 ? 'font-bold text-gray-900' : 'font-medium text-gray-700 group-hover:text-primary'}`}
                        >
                            {displayName}
                        </span>
                        {Number(thread.unread_count || 0) > 0 && (
                            <span className="bg-red-500 text-white text-xs font-bold px-1.5 rounded-full min-w-[1.25rem] text-center">
                                {thread.unread_count}
                            </span>
                        )}
                    </span>
                    <span
                        className={`block text-xs truncate ${Number(thread.unread_count || 0) > 0 ? 'text-gray-800 font-medium' : 'text-gray-500'}`}
                    >
                        {getThreadPreview(thread)}
                    </span>
                </span>
            </span>
        </button>
    );
};

export default ThreadItem;
