import React, { useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import Icon from '@/shared/components/Icon';
import LocalTimeEditorDialog from '@/shared/time/LocalTimeEditorDialog';
import { localTimeToCommand, type LocalTimeContent } from '@/shared/time/localTime';
import { useChatAttachmentUpload } from '../useChatAttachmentUpload';
import type { ChatDraftStore } from '../chatDraftStore';
import { quotedPlainText } from '../chatMessageContent';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { pastedFiles } from '@/shared/media/pictureFiles';

interface ChatComposerProps {
    scope: string;
    store: ChatDraftStore;
    onSubmit: () => void;
}
export default function ChatComposer({ scope: uploadScope, store, onSubmit }: ChatComposerProps) {
    const draft = useSyncExternalStore(store.subscribe, () => store.get(uploadScope));
    const busyScope = useSyncExternalStore(store.subscribe, store.getBusyScope);
    const isSending = busyScope !== null;
    const { message, attachment, replyingTo, editingMessageId } = draft;
    const fileInputRef = useRef<HTMLInputElement>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const [isDragOver, setIsDragOver] = useState(false);
    const [localTimeDialogOpen, setLocalTimeDialogOpen] = useState(false);
    const [localTimeInsertionPoint, setLocalTimeInsertionPoint] = useState<number | null>(null);
    const setAttachment = (attachment: typeof draft.attachment) =>
        store.patch(uploadScope, { attachment });
    const setValue = (_name: string, message: string, _options?: unknown) =>
        store.patch(uploadScope, { message });
    const getValues = (_name: string) => store.get(uploadScope).message;
    const submit = () => {
        if (
            !isUploading &&
            (store.get(uploadScope).message.trim() || store.get(uploadScope).attachment)
        )
            onSubmit();
    };
    const handleCancelEdit = () =>
        store.patch(
            uploadScope,
            { message: '', attachment: null, replyingTo: null, editingMessageId: null },
            true,
        );
    const { isUploading, processUpload } = useChatAttachmentUpload({
        scope: uploadScope,
        onUploaded: setAttachment,
        onFinished: () => {
            if (fileInputRef.current) fileInputRef.current.value = '';
            setIsDragOver(false);
        },
    });
    useLayoutEffect(() => {
        const textarea = textareaRef.current;
        if (textarea) {
            textarea.style.height = 'auto';
            textarea.style.height = textarea.scrollHeight + 'px';
        }
    }, [message]);
    useLayoutEffect(() => {
        if (draft.focusVersion) textareaRef.current?.focus();
    }, [draft.focusVersion]);
    const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
        if (e.target.files && e.target.files.length > 0) {
            processUpload(e.target.files[0]);
        }
    };

    const handlePaste = (e: React.ClipboardEvent<HTMLFormElement>) => {
        const [file] = pastedFiles(e.clipboardData);
        if (!file) return;
        e.preventDefault();
        processUpload(file);
    };

    const handleDragOver = (e: React.DragEvent<HTMLFormElement>) => {
        e.preventDefault();
        e.stopPropagation();
        if (!isDragOver) setIsDragOver(true);
    };

    const handleDragLeave = (e: React.DragEvent<HTMLFormElement>) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragOver(false);
    };

    const handleDrop = (e: React.DragEvent<HTMLFormElement>) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragOver(false);

        if (e.dataTransfer?.files && e.dataTransfer.files.length > 0) {
            processUpload(e.dataTransfer.files[0]);
        }
    };

    const handleKeyDown = (e: React.KeyboardEvent<HTMLTextAreaElement>) => {
        if (e.key === ' ' && !e.ctrlKey && !e.metaKey && !e.altKey) {
            const cursor = e.currentTarget.selectionStart;
            const textBefore = e.currentTarget.value.slice(0, cursor);
            if (/(?:^|\s)\/time$/i.test(textBefore)) {
                e.preventDefault();
                const insertionPoint = cursor - 5;
                const currentValue = e.currentTarget.value;
                const nextValue =
                    currentValue.slice(0, insertionPoint) + currentValue.slice(cursor);
                setValue('message', nextValue, { shouldDirty: true, shouldValidate: true });
                setLocalTimeInsertionPoint(insertionPoint);
                setLocalTimeDialogOpen(true);
                return;
            }
        }

        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
            e.preventDefault();
            const val = getValues('message');
            if (val?.trim() || attachment) submit();
        }
    };

    return (
        <>
            {' '}
            <div className="p-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] md:p-4 md:pb-4 bg-white border-t border-gray-100 shrink-0 z-20 flex flex-col gap-2 shadow-[0_-4px_6px_-1px_rgba(0,0,0,0.02)]">
                {isDragOver && (
                    <div className="absolute inset-0 bg-blue-100/80 backdrop-blur-sm z-50 flex items-center justify-center border-2 border-dashed border-primary m-2 rounded-lg pointer-events-none">
                        <div className="text-primary font-bold animate-bounce flex flex-col items-center">
                            <Icon name="cloud-arrow-up" className="text-4xl mb-2" />
                            <span>{__('Drop files here', 'iarf-network')}</span>
                        </div>
                    </div>
                )}

                {attachment && (
                    <div className="flex items-center gap-3 p-2 bg-gray-50 rounded-lg border border-gray-200 self-start animate-fade-in mx-auto w-full max-w-5xl">
                        {attachment.type.startsWith('image') && attachment.url ? (
                            <img
                                loading="lazy"
                                decoding="async"
                                src={attachment.url}
                                className="w-10 h-10 object-cover rounded border border-gray-100"
                                alt=""
                            />
                        ) : (
                            <div className="w-10 h-10 flex items-center justify-center bg-gray-200 rounded text-gray-500">
                                <Icon
                                    name={attachment.type.startsWith('video') ? 'play' : 'file'}
                                />
                            </div>
                        )}
                        <div className="flex-1 min-w-0">
                            <div className="text-xs font-bold text-gray-700">
                                {__('Attached', 'iarf-network')}
                            </div>
                            <div className="text-xs text-gray-500 truncate">{attachment.name}</div>
                        </div>
                        <button
                            aria-label={__('Remove attachment', 'iarf-network')}
                            onClick={() => setAttachment(null)}
                            className="text-gray-500 hover:text-red-500 w-8 h-8 flex items-center justify-center bg-transparent border-none !m-0"
                        >
                            <Icon name="times" />
                        </button>
                    </div>
                )}

                {/* REPLY / EDIT CONTEXT BANNER */}
                {(replyingTo || editingMessageId) && (
                    <div className="flex items-center justify-between bg-blue-50/80 px-3 py-2 rounded-xl border border-blue-100 text-xs w-full max-w-5xl mx-auto animate-fade-in">
                        <div className="flex items-center gap-2 text-blue-800 overflow-hidden">
                            <Icon
                                name={editingMessageId ? 'pen' : 'reply'}
                                className="shrink-0 opacity-70"
                            />
                            <span className="font-bold shrink-0">
                                {editingMessageId
                                    ? __('Editing Message', 'iarf-network')
                                    : sprintf(
                                          /* translators: %s: name of the member being replied to. */
                                          __('Replying to %s', 'iarf-network'),
                                          replyingTo?.name,
                                      )}
                            </span>
                            {replyingTo?.content && !editingMessageId && (
                                <span className="text-blue-600 truncate italic opacity-80 border-l border-blue-200 pl-2 ml-1">
                                    "{quotedPlainText(replyingTo.content)}"
                                </span>
                            )}
                        </div>
                        <button
                            type="button"
                            aria-label={__('Cancel reply or edit', 'iarf-network')}
                            onClick={handleCancelEdit}
                            className="text-blue-400 hover:text-primary p-1 shrink-0 border-none bg-transparent !m-0 outline-none"
                        >
                            <Icon name="times" />
                        </button>
                    </div>
                )}

                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                    }}
                    onPaste={handlePaste}
                    className="flex items-end gap-2 max-w-5xl mx-auto w-full relative"
                    onDragOver={handleDragOver}
                    onDragLeave={handleDragLeave}
                    onDrop={handleDrop}
                >
                    <input
                        key={uploadScope}
                        type="file"
                        ref={fileInputRef}
                        className="hidden"
                        onChange={handleFileSelect}
                    />

                    <textarea
                        ref={textareaRef}
                        value={message}
                        onChange={(e) => store.patch(uploadScope, { message: e.target.value })}
                        onKeyDown={handleKeyDown}
                        className="flex-1 px-4 py-3 bg-white border border-gray-200 rounded-2xl focus:border-primary focus:ring-1 focus:ring-primary/20 text-gray-800 placeholder-gray-400 outline-none transition-all shadow-sm resize-none modern-scrollbar leading-normal"
                        placeholder={__('Type a message...', 'iarf-network')}
                        autoComplete="off"
                        disabled={isUploading}
                        rows={1}
                        style={{ minHeight: '84px', maxHeight: '180px' }}
                    />

                    <div className="message-composer-actions flex flex-col gap-1 flex-shrink-0">
                        <button
                            type="button"
                            disabled={isSending || isUploading}
                            onClick={() => fileInputRef.current?.click()}
                            className="h-10 w-10 rounded-full flex items-center justify-center text-gray-500 hover:bg-gray-100 transition-colors !m-0 border-none bg-transparent"
                            title={__('Attach file', 'iarf-network')}
                        >
                            {isUploading ? (
                                <Icon name="spinner" className="animate-spin text-sm" />
                            ) : (
                                <Icon name="paperclip" className="text-sm" />
                            )}
                        </button>

                        <button
                            type="submit"
                            disabled={isSending || isUploading}
                            className={`h-10 w-10 rounded-full flex items-center justify-center p-0 leading-none transition-all !m-0 border-none ${isSending || isUploading ? 'bg-gray-100 text-gray-600 cursor-not-allowed' : 'bg-primary hover:opacity-90 text-white shadow-md active:scale-95'}`}
                            aria-label={__('Send message', 'iarf-network')}
                        >
                            {busyScope === uploadScope ? (
                                <div className="w-4 h-4 border-2 border-white/50 border-t-white rounded-full animate-spin" />
                            ) : (
                                <Icon name="paper-plane" className="h-4 w-4" />
                            )}
                        </button>
                    </div>
                </form>
                {busyScope && busyScope !== uploadScope && (
                    <p role="status" className="text-xs text-gray-500">
                        {__('Sending in another conversation…', 'iarf-network')}
                    </p>
                )}
            </div>
            {localTimeDialogOpen && (
                <LocalTimeEditorDialog
                    onSave={(content: LocalTimeContent) => {
                        const insertionPoint =
                            localTimeInsertionPoint ?? String(getValues('message') || '').length;
                        const currentValue = String(getValues('message') || '');
                        const command = `${localTimeToCommand(content)} `;
                        const nextValue =
                            currentValue.slice(0, insertionPoint) +
                            command +
                            currentValue.slice(insertionPoint);
                        setValue('message', nextValue, { shouldDirty: true, shouldValidate: true });
                        setLocalTimeDialogOpen(false);
                        setLocalTimeInsertionPoint(null);
                        requestAnimationFrame(() => {
                            const nextCursor = insertionPoint + command.length;
                            textareaRef.current?.focus();
                            textareaRef.current?.setSelectionRange(nextCursor, nextCursor);
                        });
                    }}
                    onClose={() => {
                        setLocalTimeDialogOpen(false);
                        setLocalTimeInsertionPoint(null);
                        requestAnimationFrame(() => textareaRef.current?.focus());
                    }}
                />
            )}
        </>
    );
}
