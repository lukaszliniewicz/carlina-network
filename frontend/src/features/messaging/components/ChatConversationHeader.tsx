import { useState, useSyncExternalStore, useId } from 'react';
import type React from 'react';
import type { Thread, User } from '@/types';
import Avatar from '@/shared/components/Avatar';
import ScopedPortal from '@/shared/components/ScopedPortal';
import Icon from '@/shared/components/Icon';
import { Button, HeaderRow, Heading, IconButton } from '@/shared/components/ui';
import UserSearchModal from '@/shared/members/UserSearchModal';
import {
    handleNetworkLinkClick,
    navigateNetworkPath,
} from '@/shared/navigation/navigateNetworkPath';
import { chatDraftRecipients, type ChatDraftStore } from '../chatDraftStore';
import { useChatConversationCommands } from '../useChatConversationCommands';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import useModalDialog from '@/shared/components/ui/useModalDialog';
const settings = window.IARF_Settings || { user_id: 0 };
const ROOT = settings.app_root || '/network';
const CURRENT_USER_ID = Number(settings.user_id);
const getAvatarUrl = (user: User) => {
    const avatar =
        typeof user.avatar === 'string' ? user.avatar : user.avatar?.thumb || user.avatar?.full;
    return user.user_avatars?.thumb || avatar || '';
};

function ParticipantsModal({
    isNewConversation,
    draftRecipients,
    recipients,
    onClose,
    onRemoveDraftRecipient,
}: {
    isNewConversation: boolean;
    draftRecipients: User[];
    recipients: Thread['recipients'];
    onClose: () => void;
    onRemoveDraftRecipient: (id: number) => void;
}) {
    const list = isNewConversation
        ? draftRecipients
        : recipients.filter((recipient) => Number(recipient.user_id) !== CURRENT_USER_ID);

    const titleId = useId();
    const dialog = useModalDialog(onClose);

    return (
        <ScopedPortal>
            <div
                {...dialog.backdrop}
                className="fixed inset-0 z-[10080] bg-black/40 backdrop-blur-sm flex items-center justify-center p-4"
            >
                <div
                    {...dialog.frame}
                    aria-labelledby={titleId}
                    className="bg-white rounded-xl shadow-2xl w-full max-w-sm overflow-hidden flex flex-col max-h-[80vh]"
                >
                    <div className="px-5 py-4 border-b border-gray-100 flex justify-between items-center bg-gray-50 shrink-0">
                        <h3 id={titleId} className="font-bold text-gray-800">
                            {__('Conversation Members', 'iarf-network')}
                        </h3>
                        <button
                            onClick={onClose}
                            aria-label={__('Close conversation members', 'iarf-network')}
                            className="text-gray-500 hover:text-gray-600 !m-0 outline-none border-none bg-transparent p-1"
                        >
                            <Icon name="times" className="text-lg" />
                        </button>
                    </div>
                    <div className="overflow-y-auto custom-scrollbar flex-1 p-2">
                        {list.map((user) => {
                            const avatarUrl = isNewConversation
                                ? user.avatar_urls?.thumb || user.avatar_urls?.full
                                : getAvatarUrl(user);
                            const profilePath = `${ROOT}/members/${user.slug || user.user_nicename}`;
                            return (
                                <div
                                    key={user.id || user.user_id}
                                    className="flex items-center justify-between p-3 hover:bg-gray-50 rounded-lg group transition-colors"
                                >
                                    <div className="flex items-center gap-3 min-w-0 pr-2">
                                        {avatarUrl ? (
                                            <img
                                                loading="lazy"
                                                decoding="async"
                                                src={avatarUrl}
                                                className="w-10 h-10 rounded-full object-cover border border-gray-100 flex-shrink-0"
                                                alt=""
                                            />
                                        ) : (
                                            <div className="w-10 h-10 rounded-full bg-gray-200 flex items-center justify-center text-gray-600 flex-shrink-0">
                                                <Icon name="user" />
                                            </div>
                                        )}
                                        <div className="font-bold text-gray-800 text-sm truncate">
                                            {user.name}
                                        </div>
                                    </div>
                                    {isNewConversation ? (
                                        <button
                                            onClick={() => onRemoveDraftRecipient(user.id)}
                                            aria-label={sprintf(
                                                /* translators: %s: member name. */
                                                __('Remove %s', 'iarf-network'),
                                                user.name,
                                            )}
                                            className="text-gray-500 hover:text-red-500 bg-white shadow-sm border border-gray-200 w-8 h-8 rounded-full flex items-center justify-center transition-colors !m-0"
                                        >
                                            <Icon name="times" className="text-xs" />
                                        </button>
                                    ) : (
                                        <a
                                            href={profilePath}
                                            onClick={(event) => {
                                                onClose();
                                                handleNetworkLinkClick(event, profilePath);
                                            }}
                                            className="chat-participant-profile text-xs font-bold text-primary reveal-on-hover group-hover:opacity-100 transition-opacity bg-blue-50 px-3 py-1.5 rounded-full hover:bg-primary hover:text-white"
                                        >
                                            {__('Profile', 'iarf-network')}
                                        </a>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>
            </div>
        </ScopedPortal>
    );
}

export default function ChatConversationHeader({
    scope,
    store,
    threadId,
    newToId,
    threadData,
    draftRecipients,
    recipients,
    onDraftChange,
    onThreadDeleted,
    onBack,
    isQuickMode,
    cancelRead,
}: {
    scope: string;
    store: ChatDraftStore;
    threadId?: number | string | null;
    newToId?: string | null;
    threadData?: Thread;
    draftRecipients: User[];
    recipients: Thread['recipients'];
    onDraftChange?: (ids: string | null) => void;
    onThreadDeleted?: () => void;
    onBack?: () => void;
    isQuickMode: boolean;
    cancelRead: () => void;
}) {
    const navigate = navigateNetworkPath;
    const isNewConversation = !threadId;
    const [isSearchOpen, setIsSearchOpen] = useState(false),
        [showParticipants, setShowParticipants] = useState(false);
    const subject = useSyncExternalStore(store.subscribe, () => store.getSubject(scope));
    const busyScope = useSyncExternalStore(store.subscribe, store.getBusyScope);
    const commands = useChatConversationCommands({
        threadId,
        scope,
        store,
        onRemoved: onThreadDeleted,
        cancelRead,
    });
    const removalDisabled = commands.isPending || Boolean(busyScope);
    const isEditingSubject = subject.isEditing,
        editSubjectStr = subject.text;
    const handleSubjectSave = (event: React.SubmitEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (editSubjectStr.trim() !== (threadData?.subject || ''))
            commands.rename(editSubjectStr.trim());
        else store.patchSubject(scope, { isEditing: false });
    };
    const handleAddPerson = (userIds: number | string) => {
        setIsSearchOpen(false);
        const selected = chatDraftRecipients(String(userIds)).filter(
            (id) => id !== CURRENT_USER_ID,
        );
        const current =
            threadId && threadData
                ? chatDraftRecipients(
                      threadData.recipients.map((user) => user.user_id ?? user.id).join(','),
                  ).filter((id) => id !== CURRENT_USER_ID)
                : chatDraftRecipients(newToId);
        const next = chatDraftRecipients([...current, ...selected].join(','));
        if (!selected.length || next.length === current.length) return;
        const ids = next.join(',');
        if (onDraftChange) onDraftChange(ids);
        else navigate(`${ROOT}/messages?new_to=${ids}`);
    };

    const removeDraftRecipient = (userId: number | string) => {
        const currentIds = String(newToId).split(',');
        const newIds = currentIds.filter((id) => String(id) !== String(userId));

        if (onDraftChange) {
            onDraftChange(newIds.length > 0 ? newIds.join(',') : null);
        } else {
            if (newIds.length === 0) {
                navigate(`${ROOT}/messages`);
            } else {
                navigate(`${ROOT}/messages?new_to=${newIds.join(',')}`);
            }
        }
    };

    const renderHeader = () => {
        const backButton =
            onBack && !isQuickMode ? (
                <IconButton
                    onClick={onBack}
                    className="iarf-ui-button--round md:hidden mr-1 -ml-2 flex-shrink-0"
                    variant="ghost"
                    size="sm"
                    icon="arrow-left"
                    iconClassName="h-4 w-4"
                    aria-label={__('Back', 'iarf-network')}
                />
            ) : null;

        if (isNewConversation) {
            const maxDisplay = 2; // Reduced to prevent wrapping
            const list = draftRecipients || [];
            const displayed = list.slice(0, maxDisplay);
            const hiddenCount = list.length - maxDisplay;

            return (
                <div className="flex flex-wrap items-center gap-1.5 sm:gap-2 flex-1 py-1 min-w-0">
                    {backButton}
                    <span className="text-gray-500 text-xs sm:text-sm font-medium mr-1 flex-shrink-0">
                        {__('To:', 'iarf-network')}
                    </span>

                    {displayed.map((u) => (
                        <div
                            key={u.id}
                            className="flex items-center gap-1.5 bg-gray-50 pl-1 pr-2 py-1 rounded-full border border-gray-200 shadow-sm transition-all group max-w-[120px] sm:max-w-none"
                        >
                            <img
                                loading="lazy"
                                decoding="async"
                                src={u.avatar_urls?.thumb || u.avatar_urls?.full}
                                className="w-5 h-5 rounded-full bg-white object-cover flex-shrink-0"
                                alt=""
                            />
                            <span className="text-xs  font-bold text-gray-700 truncate">
                                {u.name}
                            </span>
                            <IconButton
                                onClick={() => removeDraftRecipient(u.id)}
                                className="iarf-ui-button--round ml-0.5 opacity-50 group-hover:opacity-100"
                                variant="ghost"
                                size="xs"
                                icon="times"
                                aria-label={sprintf(
                                    /* translators: %s: member name. */
                                    __('Remove %s', 'iarf-network'),
                                    u.name,
                                )}
                            />
                        </div>
                    ))}

                    {hiddenCount > 0 && (
                        <Button
                            onClick={() => setShowParticipants(true)}
                            className="rounded-full shadow-sm"
                            variant="soft"
                            size="xs"
                            label={sprintf(
                                /* translators: %d: number of hidden recipients. */
                                _n('+%d more', '+%d more', hiddenCount, 'iarf-network'),
                                hiddenCount,
                            )}
                        />
                    )}

                    <IconButton
                        onClick={() => setIsSearchOpen(true)}
                        className="iarf-ui-button--round ml-1"
                        variant="soft"
                        size="xs"
                        icon="plus"
                        iconClassName="text-xs "
                        aria-label={__('Add Recipient', 'iarf-network')}
                        title={__('Add Recipient', 'iarf-network')}
                    />
                    <div className="flex-1 min-w-0"></div>
                </div>
            );
        }

        // Existing Thread
        const others = recipients.filter((r) => Number(r.user_id) !== CURRENT_USER_ID);
        const isSingleChat = others.length === 1;
        const defaultTitle =
            others.map((u) => u.name).join(', ') || __('Conversation', 'iarf-network');
        const displayTitle = threadData?.subject || defaultTitle;
        const isGroup = others.length > 1 || threadData?.type === 'group';

        // Limit to showing exactly 1 avatar to save horizontal space, handle +X neatly
        const displayAvatars = others.slice(0, 1);
        const hiddenCount = others.length - displayAvatars.length;

        return (
            <HeaderRow
                size="lg"
                className="w-full h-full"
                titleClassName="gap-2 sm:gap-3 min-w-0"
                actionsClassName="gap-1.5 sm:gap-2"
                actions={
                    <>
                        {!isSingleChat ? (
                            <IconButton
                                onClick={commands.leave}
                                className="iarf-ui-button--round flex-shrink-0 shadow-sm"
                                variant="ghost"
                                size="sm"
                                icon="arrow-right-from-bracket"
                                iconClassName="text-xs"
                                aria-label={__('Leave Group', 'iarf-network')}
                                title={__('Leave Group', 'iarf-network')}
                                disabled={removalDisabled}
                            />
                        ) : (
                            <IconButton
                                onClick={commands.hide}
                                className="iarf-ui-button--round flex-shrink-0 shadow-sm"
                                variant="ghost"
                                size="sm"
                                icon="trash"
                                iconClassName="text-xs"
                                aria-label={__('Hide Conversation', 'iarf-network')}
                                title={__('Hide Conversation', 'iarf-network')}
                                disabled={removalDisabled}
                            />
                        )}

                        <IconButton
                            onClick={() => setIsSearchOpen(true)}
                            className="iarf-ui-button--round flex-shrink-0 shadow-sm"
                            variant="ghost"
                            size="sm"
                            icon="user-plus"
                            iconClassName="text-xs"
                            aria-label={__('Add Person', 'iarf-network')}
                            title={__('Add Person', 'iarf-network')}
                        />
                    </>
                }
            >
                {backButton}

                <div
                    className={`flex-1 flex items-center gap-2.5 sm:gap-3 group min-w-0 ${!isEditingSubject ? 'cursor-pointer' : ''}`}
                    onClick={() => {
                        if (!isEditingSubject) setShowParticipants(true);
                    }}
                    title={!isEditingSubject ? __('View Participants', 'iarf-network') : ''}
                >
                    <div className="flex -space-x-1.5 overflow-hidden py-1 pl-1 shrink-0">
                        {displayAvatars.map((user) => (
                            <Avatar
                                key={user.user_id}
                                userId={user.user_id}
                                url={getAvatarUrl(user)}
                                alt={user.name}
                                size="sm"
                                className="rounded-full ring-2 ring-[var(--iarf-appearance-elevated)]"
                            />
                        ))}
                        {hiddenCount > 0 && (
                            <div className="w-8 h-8 rounded-full bg-gray-100 text-gray-600 text-xs font-bold flex items-center justify-center ring-2 ring-[var(--iarf-appearance-elevated)] z-10 relative shadow-sm group-hover:bg-blue-50 group-hover:text-primary transition-colors">
                                +{hiddenCount}
                            </div>
                        )}
                    </div>

                    <div className="flex-1 min-w-0 flex flex-col justify-center mt-0.5">
                        {isEditingSubject ? (
                            <form
                                onSubmit={handleSubjectSave}
                                className="flex items-center gap-2 w-full min-w-0 max-w-sm"
                                onClick={(e) => e.stopPropagation()}
                            >
                                <input
                                    type="text"
                                    autoFocus
                                    value={editSubjectStr}
                                    onChange={(e) =>
                                        store.patchSubject(scope, { text: e.target.value })
                                    }
                                    placeholder={__('Group name (optional)', 'iarf-network')}
                                    className="flex-1 min-w-0 px-2 py-1 text-sm border border-gray-300 rounded outline-none focus:border-primary focus:ring-1 focus:ring-primary"
                                    disabled={commands.isPending}
                                />
                                <IconButton
                                    type="submit"
                                    className="text-primary shrink-0"
                                    variant="soft"
                                    size="xs"
                                    icon="check"
                                    aria-label={__('Save conversation name', 'iarf-network')}
                                    disabled={commands.isPending}
                                />
                                <IconButton
                                    type="button"
                                    onClick={() => store.patchSubject(scope, { isEditing: false })}
                                    variant="ghost"
                                    size="xs"
                                    icon="times"
                                    aria-label={__('Cancel conversation name edit', 'iarf-network')}
                                    className="shrink-0"
                                    disabled={commands.isPending}
                                />
                            </form>
                        ) : (
                            <div className="flex items-center gap-2 w-full group/title">
                                <Heading
                                    as="h2"
                                    size="widget"
                                    className="text-gray-800 truncate group-hover:text-primary transition-colors"
                                >
                                    {displayTitle}
                                </Heading>
                                {isGroup && (
                                    <IconButton
                                        onClick={(e) => {
                                            e.stopPropagation();
                                            store.patchSubject(scope, {
                                                text: threadData?.subject || '',
                                                isEditing: true,
                                            });
                                        }}
                                        className="reveal-on-hover group-hover/title:opacity-100 flex-shrink-0"
                                        variant="ghost"
                                        size="xs"
                                        icon="pen"
                                        iconClassName="text-xs"
                                        aria-label={__('Name this conversation', 'iarf-network')}
                                        title={__('Name this conversation', 'iarf-network')}
                                    />
                                )}
                            </div>
                        )}
                        {others.length > 1 && !isEditingSubject && (
                            <span className="text-xs text-gray-500 font-bold tracking-wide group-hover:text-primary group-hover:underline transition-colors mt-0.5 flex items-center gap-1 w-fit">
                                {sprintf(
                                    /* translators: %d: number of participants. */
                                    _n(
                                        '%d Participant',
                                        '%d Participants',
                                        others.length,
                                        'iarf-network',
                                    ),
                                    others.length,
                                )}{' '}
                                <Icon name="chevron-right" className="text-[8px] mt-px" />
                            </span>
                        )}
                    </div>
                </div>
            </HeaderRow>
        );
    };

    return (
        <>
            {renderHeader()}
            {isSearchOpen && (
                <UserSearchModal
                    onClose={() => setIsSearchOpen(false)}
                    onUserSelected={handleAddPerson}
                />
            )}
            {showParticipants && (
                <ParticipantsModal
                    isNewConversation={isNewConversation}
                    draftRecipients={draftRecipients}
                    recipients={recipients}
                    onClose={() => setShowParticipants(false)}
                    onRemoveDraftRecipient={removeDraftRecipient}
                />
            )}
        </>
    );
}
