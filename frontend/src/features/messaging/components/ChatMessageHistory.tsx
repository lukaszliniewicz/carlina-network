import React, { memo, useState, useSyncExternalStore } from 'react';
import type { Message, MessageAttachment, Thread } from '@/types';
import Avatar from '@/shared/components/Avatar';
import Icon from '@/shared/components/Icon';
import SafeHtml from '@/shared/components/SafeHtml';
import Lightbox from '@/shared/components/Lightbox';
import { handleNetworkLinkClick } from '@/shared/navigation/navigateNetworkPath';
import { formatTime } from '@/shared/utils/messaging';
import { attachmentUrl, editSourceOf, readMessageForEdit } from '../chatMessageContent';
import { isPersistedChatMessageId } from '../chatMessageIdentity';
import { useChatMessageActions } from '../useChatMessageActions';
import { useChatAttachmentViewer } from '../useChatAttachmentViewer';
import type { ChatDraftStore, ChatUnsentMessage } from '../chatDraftStore';
import type { ChatAttachment } from '../useChatAttachmentUpload';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import ReportMessageButton from './ReportMessageButton';
const settings = window.IARF_Settings || { user_id: 0 };
const ROOT = settings.app_root || '/network';
const CURRENT_USER_ID = parseInt(String(settings.user_id), 10);
const getRenderedContent = (value: string | { rendered?: string } | undefined) =>
    typeof value === 'string' ? value : value?.rendered || '';

const removeStructuredAttachmentMarkup = (html: string, attachments: MessageAttachment[]) => {
    const uuids = attachments
        .map((item) => item.uuid)
        .filter((uuid): uuid is string => Boolean(uuid));
    if (!html || uuids.length === 0 || typeof document === 'undefined') return html;

    const template = document.createElement('template');
    template.innerHTML = html;
    template.content.querySelectorAll<HTMLElement>('img[src], a[href]').forEach((element) => {
        const source = element.getAttribute(element.tagName === 'IMG' ? 'src' : 'href') || '';
        if (!uuids.some((uuid) => source.includes(`/assets/${uuid}/`))) return;

        let previous = element.previousSibling;
        element.remove();
        while (previous instanceof HTMLBRElement) {
            const before = previous.previousSibling;
            previous.remove();
            previous = before;
        }
    });
    return template.innerHTML;
};

const parseUTC = (dateStr?: string) => {
    if (!dateStr || dateStr.startsWith('1970') || dateStr.startsWith('0000')) return 0;

    // If it's a MySQL format "YYYY-MM-DD HH:MM:SS" (no T), convert to ISO compliant
    let iso = dateStr;
    if (iso.indexOf('T') === -1) {
        iso = iso.replace(' ', 'T');
    }

    // Add Z if no timezone offset is present
    // Matches if it ends with digit (e.g. 12:00) or T (malformed)
    // Does NOT match if it ends with Z or +00:00
    if (!/Z$|[+-]\d{2}:?\d{2}$/.test(iso)) {
        iso += 'Z';
    }

    const timestamp = new Date(iso).getTime();
    return isNaN(timestamp) ? 0 : timestamp;
};

function MessageAttachmentView({
    attachment,
    isMe,
    onOpen,
    onRefresh,
}: {
    attachment: MessageAttachment;
    isMe: boolean;
    onOpen: () => void;
    onRefresh: () => void;
}) {
    const source = attachmentUrl(attachment);
    const [failedSource, setFailedSource] = useState<string | null>(null);

    if (attachment.status !== 'ready' || !source || failedSource === source) {
        return (
            <div
                className={`mt-2 flex min-w-52 items-center gap-2 rounded-xl border px-3 py-2 text-xs ${isMe ? 'border-white/25 bg-white/10 text-white' : 'border-gray-200 bg-gray-50 text-gray-600'}`}
            >
                <Icon name="triangle-exclamation" />
                <span className="min-w-0 flex-1 truncate">
                    {attachment.name || __('Attachment unavailable', 'iarf-network')}
                </span>
                <button
                    type="button"
                    onClick={onRefresh}
                    className={`rounded px-2 py-1 text-xs font-semibold ${isMe ? 'bg-white/15 text-white hover:bg-white/25' : 'bg-white text-primary hover:bg-gray-100'}`}
                >
                    {__('Retry', 'iarf-network')}
                </button>
            </div>
        );
    }

    if (attachment.media_type === 'image') {
        return (
            <button
                type="button"
                onClick={onOpen}
                className="mt-2 block max-w-full overflow-hidden rounded-xl border border-black/10 bg-black/5 p-0 shadow-sm"
                aria-label={sprintf(
                    /* translators: %s: attachment file name. */
                    __('Open image %s', 'iarf-network'),
                    attachment.name,
                )}
            >
                <img
                    src={source}
                    alt={attachment.name}
                    loading="lazy"
                    decoding="async"
                    className="max-h-80 max-w-full object-contain"
                    onError={() => {
                        setFailedSource(source);
                        onRefresh();
                    }}
                />
            </button>
        );
    }

    if (attachment.media_type === 'video') {
        return (
            <button
                type="button"
                onClick={onOpen}
                className={`mt-2 flex min-w-56 max-w-full items-center gap-3 rounded-xl border px-3 py-3 text-left ${isMe ? 'border-white/25 bg-white/10 text-white hover:bg-white/15' : 'border-gray-200 bg-gray-50 text-gray-700 hover:bg-gray-100'}`}
                aria-label={sprintf(
                    /* translators: %s: attachment file name. */
                    __('Play video %s', 'iarf-network'),
                    attachment.name,
                )}
            >
                <span
                    className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full ${isMe ? 'bg-white/20' : 'bg-primary/10 text-primary'}`}
                >
                    <Icon name="play" />
                </span>
                <span className="min-w-0">
                    <span className="block text-[11px] font-semibold uppercase tracking-wide opacity-70">
                        {__('Video', 'iarf-network')}
                    </span>
                    <span className="block truncate text-sm font-medium">{attachment.name}</span>
                </span>
            </button>
        );
    }

    return (
        <a
            href={attachment.download_url || source}
            target="_blank"
            rel="noopener noreferrer"
            className={`mt-2 flex min-w-56 max-w-full items-center gap-3 rounded-xl border px-3 py-3 ${isMe ? '!border-white/25 bg-white/10 !text-white' : 'border-gray-200 bg-gray-50 text-gray-700'}`}
        >
            <span
                className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${isMe ? 'bg-white/20' : 'bg-gray-200 text-gray-500'}`}
            >
                <Icon name="file" />
            </span>
            <span className="min-w-0 truncate text-sm font-medium">{attachment.name}</span>
        </a>
    );
}

/** A send the server has not confirmed, shown in its conversation after the messages. */
function UnsentMessageRow({
    entry,
    store,
    scope,
    onResend,
    onPutBack,
    onDiscard,
}: {
    entry: ChatUnsentMessage;
    store: ChatDraftStore;
    scope: string;
    onResend?: (id: string) => void;
    onPutBack?: (id: string) => void;
    onDiscard?: (id: string) => void;
}) {
    const sending = entry.sending !== undefined;
    const canPutBack = useSyncExternalStore(store.subscribe, () =>
        store.canPutBack(scope, entry.id),
    );
    return (
        <div className="flex w-full justify-end mt-6 mb-1">
            <div className="flex flex-col items-end min-w-0 max-w-[90%] md:max-w-[75%]">
                <div className="iarf-message-bubble px-4 py-2.5 shadow-sm text-[14px] break-words bg-primary/80 text-white rounded-2xl rounded-tr-sm border border-red-300">
                    {entry.replyingTo && (
                        <span className="block text-xs opacity-80 mb-1">
                            {sprintf(__('Replying to %s', 'iarf-network'), entry.replyingTo.name)}
                        </span>
                    )}
                    {entry.attachment && (
                        <span className="block text-xs font-semibold underline mb-1">
                            {entry.attachment.name}
                        </span>
                    )}
                    {entry.message && <p className="whitespace-pre-wrap">{entry.message}</p>}
                </div>
                <div className="mt-1 flex items-center gap-3 text-xs">
                    <span className={sending ? 'text-gray-500' : 'font-semibold text-red-600'}>
                        {sending ? __('Sending', 'iarf-network') : __('Not sent', 'iarf-network')}
                    </span>
                    {!sending && (
                        <button
                            type="button"
                            className="font-semibold text-primary hover:underline"
                            onClick={() => onResend?.(entry.id)}
                        >
                            {__('Retry', 'iarf-network')}
                        </button>
                    )}
                    {!sending && canPutBack && (
                        <button
                            type="button"
                            className="font-semibold text-primary hover:underline"
                            onClick={() => onPutBack?.(entry.id)}
                        >
                            {__('Edit message', 'iarf-network')}
                        </button>
                    )}
                    {!sending && (
                        <button
                            type="button"
                            className="font-semibold text-primary hover:underline"
                            onClick={() => onDiscard?.(entry.id)}
                        >
                            {__('Discard draft', 'iarf-network')}
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}

/** Stable inputs let presence and typing update their own consumers without formatting history. */
function ChatMessageHistory({
    messages,
    recipients,
    store: composerStore,
    scope: composerScope,
    threadId,
    isQuickMode,
    calendarDay,
    previousDay,
    onResend,
    onPutBack,
    onDiscard,
}: {
    messages: Message[];
    recipients: Thread['recipients'];
    store: ChatDraftStore;
    scope: string;
    threadId?: number | string | null;
    isQuickMode: boolean;
    calendarDay: string;
    previousDay: string;
    onResend?: (id: string) => void;
    onPutBack?: (id: string) => void;
    onDiscard?: (id: string) => void;
}) {
    const messageActions = useChatMessageActions(threadId);
    const unsent = useSyncExternalStore(
        composerStore.subscribe,
        () => composerStore.get(composerScope).unsent,
    );
    const {
        media,
        close,
        onOpen: openMessageAttachment,
        onRefresh: refreshMessageAttachments,
        onContentClick: handleContentClick,
    } = useChatAttachmentViewer(threadId);
    const getReadStatus = (messageDate?: string) => {
        const others = recipients.filter((r) => r.user_id !== CURRENT_USER_ID);
        if (others.length === 0) return 'sent';

        const msgTime = parseUTC(messageDate);

        // Check if ALL other participants have a last_read_at time greater than message time
        const allRead = others.every((r) => {
            if (!r.last_read_at || r.last_read_at.startsWith('1970')) return false;

            const readTime = parseUTC(r.last_read_at);
            // Add a slight buffer (1 sec) to account for DB lag
            return readTime >= msgTime - 1000;
        });

        return allRead ? 'read' : 'sent';
    };

    const getSender = (senderId: number) => {
        return recipients.find((r) => (r.user_id ?? r.id) === senderId);
    };

    const handleReply = (msg: Message) => {
        if (!isPersistedChatMessageId(msg.id)) return;
        const sender = getSender(msg.sender_id);
        composerStore.patch(
            composerScope,
            {
                replyingTo: {
                    id: msg.id,
                    name: sender?.name || __('Unknown', 'iarf-network'),
                    content: removeStructuredAttachmentMarkup(
                        getRenderedContent(msg.message) || getRenderedContent(msg.content),
                        msg.attachments || [],
                    ),
                },
            },
            true,
        );
    };

    const handleEdit = (msg: Message) => {
        if (!isPersistedChatMessageId(msg.id)) return;
        const structuredAttachment = msg.attachments?.[0];
        const html = removeStructuredAttachmentMarkup(editSourceOf(msg), msg.attachments || []);
        const edit = readMessageForEdit(html, Boolean(structuredAttachment));
        const attachData: ChatAttachment | null = structuredAttachment
            ? {
                  attachmentId: structuredAttachment.attachment_id,
                  type: structuredAttachment.mime_type,
                  url: attachmentUrl(structuredAttachment),
                  name: structuredAttachment.name,
              }
            : edit.legacyAttachment;

        composerStore.patch(
            composerScope,
            {
                message: edit.text,
                replyingTo: edit.replyingTo,
                attachment: attachData,
                editingMessageId: msg.id,
            },
            true,
        );
    };

    return (
        <>
            {' '}
            {messages.map((msg, index) => {
                // --- DATE SEPARATOR LOGIC ---
                const msgDate = new Date(msg.date || msg.created_at || 0);
                const prevMsg = index > 0 ? messages[index - 1] : null;
                const prevMsgDate = prevMsg
                    ? new Date(prevMsg.date || prevMsg.created_at || 0)
                    : null;

                let showDateHeader = false;
                if (!prevMsgDate) {
                    showDateHeader = true;
                } else {
                    // Check if year, month, or day changed compared to the previous message
                    if (
                        msgDate.getFullYear() !== prevMsgDate.getFullYear() ||
                        msgDate.getMonth() !== prevMsgDate.getMonth() ||
                        msgDate.getDate() !== prevMsgDate.getDate()
                    ) {
                        showDateHeader = true;
                    }
                }

                let dateHeaderText = '';
                if (showDateHeader) {
                    if (msgDate.toDateString() === calendarDay) {
                        dateHeaderText = __('Today', 'iarf-network');
                    } else if (msgDate.toDateString() === previousDay) {
                        dateHeaderText = __('Yesterday', 'iarf-network');
                    } else {
                        dateHeaderText = msgDate.toLocaleDateString(displayLocale(), {
                            weekday: 'short',
                            day: 'numeric',
                            month: 'short',
                            year: 'numeric',
                        });
                    }
                }

                const DateSeparator = showDateHeader ? (
                    <div className="flex justify-center w-full my-6 select-none">
                        <div className="bg-gray-100 border border-gray-200 text-gray-500 text-[11px] px-3 py-1 rounded-full font-bold uppercase tracking-wider shadow-sm">
                            {dateHeaderText}
                        </div>
                    </div>
                ) : null;
                // --- END DATE SEPARATOR LOGIC ---

                if (msg.type === 'system') {
                    return (
                        <React.Fragment
                            key={
                                msg.id ||
                                `${msg.type}:${msg.date || msg.created_at}:${msg.message || msg.content}`
                            }
                        >
                            {DateSeparator}
                            <div className="flex justify-center w-full my-3 select-none">
                                <div className="bg-gray-100/80 border border-gray-200 text-gray-500 text-xs px-4 py-1.5 rounded-full font-medium shadow-sm">
                                    <SafeHtml
                                        as="span"
                                        html={
                                            getRenderedContent(msg.message) ||
                                            getRenderedContent(msg.content)
                                        }
                                        policy="inline"
                                    />
                                </div>
                            </div>
                        </React.Fragment>
                    );
                }

                const isMe = Number(msg.sender_id) === CURRENT_USER_ID;
                const persisted = isPersistedChatMessageId(msg.id);
                const readStatus = isMe ? (persisted ? getReadStatus(msg.date) : 'sending') : null;

                const prevSender = prevMsg ? prevMsg.sender_id : null;
                const prevType = prevMsg ? prevMsg.type || 'text' : 'text';

                // Break the visual bubble sequence if it's a new day or follows a system message
                const isSequence =
                    !showDateHeader && prevType !== 'system' && prevSender === msg.sender_id;
                const marginTopClass = isSequence ? 'mt-1' : 'mt-6';

                const structuredAttachments = msg.attachments || [];
                let htmlContent = removeStructuredAttachmentMarkup(
                    getRenderedContent(msg.message) || getRenderedContent(msg.content),
                    structuredAttachments,
                );
                if (isMe) {
                    htmlContent = htmlContent.replace(/color:\s*#6b7280;?/gi, '');
                    htmlContent = htmlContent.replace(/text-blue-600/gi, 'text-white underline');
                }

                const sender = recipients.find((r) => r.user_id === msg.sender_id);

                return (
                    <React.Fragment
                        key={
                            msg.id ||
                            `${msg.type}:${msg.date || msg.created_at}:${msg.message || msg.content}`
                        }
                    >
                        {DateSeparator}
                        <div
                            className={`flex w-full ${isMe ? 'justify-end' : 'justify-start'} ${marginTopClass} mb-1`}
                        >
                            <div
                                className={`relative flex ${isQuickMode ? 'max-w-[96%]' : 'max-w-[90%] md:max-w-[75%]'} ${isMe ? 'flex-row-reverse' : 'flex-row'} items-end gap-2 group/message`}
                            >
                                {!isMe && (
                                    <div className="w-8 flex-shrink-0 mb-7">
                                        {!isSequence &&
                                            (sender?.slug ? (
                                                <a
                                                    href={`${ROOT}/members/${sender.slug}`}
                                                    onClick={(event) =>
                                                        handleNetworkLinkClick(
                                                            event,
                                                            `${ROOT}/members/${sender.slug}`,
                                                        )
                                                    }
                                                >
                                                    <Avatar
                                                        userId={sender.user_id}
                                                        url={sender.user_avatars?.thumb}
                                                        alt={sender.name}
                                                        size="sm"
                                                    />
                                                </a>
                                            ) : (
                                                <div className="w-8 h-8 rounded-full shadow-sm bg-gray-200 flex items-center justify-center text-gray-600 text-xs">
                                                    <Icon name="user" />
                                                </div>
                                            ))}
                                    </div>
                                )}

                                <div
                                    className={`flex flex-col ${isMe ? 'items-end' : 'items-start'} min-w-0 relative`}
                                >
                                    {!isMe && !isSequence && sender && (
                                        <span className="text-xs text-gray-500 font-bold ml-1 mb-1">
                                            {sender.name}
                                        </span>
                                    )}

                                    {/* MESSAGE BUBBLE */}
                                    <div className="relative flex items-center">
                                        {/* THE BUBBLE */}
                                        <div
                                            className={`iarf-message-bubble px-4 py-2.5 shadow-sm text-[14px] break-words relative ${
                                                isMe
                                                    ? 'iarf-sent-message-bubble bg-primary text-white rounded-2xl rounded-tr-sm [&_a]:text-white [&_a]:underline [&_a]:font-bold'
                                                    : 'bg-white text-gray-800 border border-gray-200 rounded-2xl rounded-tl-sm'
                                            }`}
                                        >
                                            <SafeHtml
                                                className={`iarf-message-content prose prose-sm max-w-none break-words ${isMe ? 'text-white prose-invert' : 'text-gray-800'}`}
                                                style={{
                                                    wordBreak: 'break-word',
                                                    overflowWrap: 'anywhere',
                                                    maxWidth: '100%',
                                                }}
                                                html={htmlContent}
                                                onClick={handleContentClick}
                                            />
                                            {structuredAttachments.map((item) => (
                                                <MessageAttachmentView
                                                    key={`${item.object_id || item.attachment_id}:${item.uuid || item.name}`}
                                                    attachment={item}
                                                    isMe={isMe}
                                                    onOpen={() => {
                                                        void openMessageAttachment(msg.id, item);
                                                    }}
                                                    onRefresh={refreshMessageAttachments}
                                                />
                                            ))}

                                            {/* LIKES COUNTER BADGE */}
                                            {(msg.iarf_likes?.length || 0) > 0 && (
                                                <div
                                                    className={`absolute -bottom-2 ${isMe ? 'left-2' : 'right-2'} bg-white border border-gray-200 shadow-sm rounded-full px-1.5 py-px text-xs flex items-center gap-1 z-10`}
                                                >
                                                    <Icon
                                                        name="heart"
                                                        className="text-red-500 text-[8px]"
                                                    />
                                                    <span className="font-bold text-gray-700 leading-none">
                                                        {msg.iarf_likes?.length || 0}
                                                    </span>
                                                </div>
                                            )}
                                        </div>
                                    </div>

                                    {/* MESSAGE ACTIONS, TIMESTAMP AND READ RECEIPT */}
                                    <div
                                        className={`message-action-footer flex items-center gap-1 mt-1 px-1 select-none ${isMe ? 'justify-end' : 'justify-start'}`}
                                    >
                                        <div
                                            className={`message-actions flex items-center gap-0.5 transition-opacity ${isQuickMode ? 'opacity-100' : 'reveal-on-hover group-hover/message:opacity-100 group-focus-within/message:opacity-100'}`}
                                        >
                                            <button
                                                type="button"
                                                onClick={() => messageActions.like(msg.id)}
                                                disabled={
                                                    !persisted || messageActions.isPending(msg.id)
                                                }
                                                aria-label={
                                                    msg.iarf_likes?.includes(CURRENT_USER_ID)
                                                        ? __('Unlike message', 'iarf-network')
                                                        : __('Like message', 'iarf-network')
                                                }
                                                className="w-6 h-6 rounded-full text-gray-500 hover:text-red-500 hover:bg-gray-100 flex items-center justify-center !m-0 border-none bg-transparent outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                                            >
                                                <Icon
                                                    name="heart"
                                                    className={`text-[10px] ${msg.iarf_likes?.includes(CURRENT_USER_ID) ? 'fill-current text-red-500' : ''}`}
                                                />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleReply(msg)}
                                                aria-label={__('Reply to message', 'iarf-network')}
                                                disabled={!persisted}
                                                className="w-6 h-6 rounded-full text-gray-500 hover:text-primary hover:bg-gray-100 flex items-center justify-center !m-0 border-none bg-transparent outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                                            >
                                                <Icon name="reply" className="text-[10px]" />
                                            </button>
                                            {isMe && (
                                                <button
                                                    type="button"
                                                    onClick={() => handleEdit(msg)}
                                                    aria-label={__('Edit message', 'iarf-network')}
                                                    disabled={!persisted}
                                                    className="w-6 h-6 rounded-full text-gray-500 hover:text-primary hover:bg-gray-100 flex items-center justify-center !m-0 border-none bg-transparent outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                                                >
                                                    <Icon name="pen" className="text-[10px]" />
                                                </button>
                                            )}
                                            {!isMe && persisted && (
                                                <ReportMessageButton
                                                    id={Number(msg.id)}
                                                    senderId={Number(msg.sender_id)}
                                                />
                                            )}
                                            {(isMe || settings.is_site_admin) && (
                                                <button
                                                    type="button"
                                                    onClick={() => messageActions.remove(msg.id)}
                                                    disabled={
                                                        !persisted ||
                                                        messageActions.isPending(msg.id)
                                                    }
                                                    aria-label={__(
                                                        'Delete message',
                                                        'iarf-network',
                                                    )}
                                                    className="w-6 h-6 rounded-full text-gray-500 hover:text-red-500 hover:bg-gray-100 flex items-center justify-center !m-0 border-none bg-transparent outline-none focus-visible:ring-2 focus-visible:ring-primary/30"
                                                >
                                                    <Icon name="trash" className="text-[10px]" />
                                                </button>
                                            )}
                                        </div>
                                        <span className="text-xs text-gray-500 font-medium">
                                            {formatTime(msg.date || msg.date_sent)}
                                        </span>
                                        {msg.is_edited && (
                                            <span className="text-xs text-gray-500 italic mr-1">
                                                {__('(edited)', 'iarf-network')}
                                            </span>
                                        )}
                                        {isMe && (
                                            <span
                                                className={`text-xs ${readStatus === 'read' ? 'text-blue-500' : 'text-gray-500'}`}
                                                title={
                                                    readStatus === 'read'
                                                        ? __('Read', 'iarf-network')
                                                        : readStatus === 'sending'
                                                          ? __('Sending', 'iarf-network')
                                                          : __('Sent', 'iarf-network')
                                                }
                                            >
                                                <Icon
                                                    name={
                                                        readStatus === 'read'
                                                            ? 'check-double'
                                                            : readStatus === 'sending'
                                                              ? 'clock'
                                                              : 'check'
                                                    }
                                                />
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </React.Fragment>
                );
            })}
            {unsent
                .filter((entry) => entry.sending !== 'row')
                .map((entry) => (
                    <UnsentMessageRow
                        key={entry.id}
                        entry={entry}
                        store={composerStore}
                        scope={composerScope}
                        onResend={onResend}
                        onPutBack={onPutBack}
                        onDiscard={onDiscard}
                    />
                ))}
            {media && <Lightbox images={media.images} initialIndex={media.index} onClose={close} />}
        </>
    );
}
export default memo(ChatMessageHistory);
