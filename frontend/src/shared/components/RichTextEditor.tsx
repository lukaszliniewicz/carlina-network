import React, {
    useState,
    useEffect,
    useLayoutEffect,
    useImperativeHandle,
    useCallback,
    useMemo,
    useRef,
    useId,
} from 'react';
import { useEditor, EditorContent, type Editor } from '@tiptap/react';
import { releaseEmbeds } from '@/shared/security/heldEmbeds';
import { createRichTextExtensions } from '@/shared/editor/richTextExtensions';
import { insertPictures, pictureNode } from '@/shared/editor/pictureNodes';
import { createPictureIntake } from '@/shared/editor/pictureIntake';
import MediaLibraryModal from '@/shared/components/MediaLibraryModal';
import { createMentionSuggestion } from './mentionSuggestion';
import UserSearchModal from '@/shared/members/UserSearchModal';
import Icon from './Icon';
import ScopedPortal from './ScopedPortal';
import { promptDialog, toast } from '@/shared/feedback';
import { normalizeEditorLinkUrl } from './linkPreviewUrl';
import { richQuoteMarkup } from './RichQuote';
import MermaidEditorDialog from '@/shared/mermaid/MermaidEditorDialog';
import type { MermaidContent } from '@/shared/mermaid/mermaidContent';
import { parseMarkdownForEditor } from '@/shared/editor/markdownImport';
import {
    commonCodeLanguages,
    normalizeCodeLanguage,
    sanitizeCodeBlockHtml,
} from './codeBlockContent';
import LocalTimeEditorDialog from '@/shared/time/LocalTimeEditorDialog';
import type { LocalTimeContent } from '@/shared/time/localTime';
import { __, _n, _x, sprintf } from '@/shared/i18n/wordpress';
import { getEditorHtmlIfReady, isEditorReady } from './richTextEditorLifecycle';
import useMenuButton from '@/shared/components/ui/useMenuButton';

const tableActions = () =>
    [
        { command: 'addRowBefore', label: __('Insert row above', 'iarf-network') },
        { command: 'addColumnBefore', label: __('Insert column before', 'iarf-network') },
        { command: 'deleteRow', label: __('Delete row', 'iarf-network') },
        { command: 'deleteColumn', label: __('Delete column', 'iarf-network') },
        { command: 'toggleHeaderRow', label: __('Toggle header row', 'iarf-network') },
        { command: 'toggleHeaderColumn', label: __('Toggle header column', 'iarf-network') },
        { command: 'mergeCells', label: __('Merge selected cells', 'iarf-network') },
        { command: 'splitCell', label: __('Split cell', 'iarf-network') },
        { command: 'deleteTable', label: __('Delete table', 'iarf-network') },
    ] as const;

const holdsOneEmptyParagraph = (doc: Editor['state']['doc']) =>
    doc.childCount === 1 && doc.firstChild?.type.name === 'paragraph' && !doc.firstChild.childCount;

type NotificationAudienceMode = 'normal' | 'only' | 'except';

type NotificationAudienceUser = {
    id: number | string;
    name: string;
};

export type NotificationAudience = {
    mode: NotificationAudienceMode;
    user_ids?: number[];
    users?: NotificationAudienceUser[];
};

export type RichTextEditorHandle = {
    insertQuote: (htmlContent: string, authorName: string, activityId: number | string) => void;
    focus: () => void;
    getNotificationAudience: () => NotificationAudience | null;
};

type SecondaryToolbarAction = {
    id: string;
    label: string;
    icon: React.ComponentProps<typeof Icon>['name'];
    onSelect: () => void | Promise<void>;
    isActive?: boolean;
    wideLabel?: string;
    restoreFocusAfterSelect?: boolean;
};

function SecondaryToolbarActionButton({
    action,
    inMoreMenu = false,
    onClose,
}: {
    action: SecondaryToolbarAction;
    inMoreMenu?: boolean;
    onClose?: (restoreFocus: boolean) => void;
}) {
    return (
        <button
            type="button"
            role={inMoreMenu ? 'menuitem' : undefined}
            onClick={() => {
                if (inMoreMenu) onClose?.(action.restoreFocusAfterSelect !== false);
                void action.onSelect();
            }}
            className={
                inMoreMenu
                    ? `flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-gray-100 ${action.isActive ? 'font-bold text-primary' : 'text-gray-700'}`
                    : `flex items-center gap-1 rounded px-2 py-1 text-sm font-bold ${action.isActive ? 'bg-primary text-white' : 'text-muted hover:bg-primary-subtle'}`
            }
            aria-label={action.label}
            aria-pressed={action.isActive}
            title={action.label}
        >
            <Icon name={action.icon} />
            {inMoreMenu ? (
                <span>{action.label}</span>
            ) : (
                action.wideLabel && (
                    <span className="iarf-rich-text-toolbar__wide-label">{action.wideLabel}</span>
                )
            )}
        </button>
    );
}

type RichTextEditorProps = {
    value?: string;
    onChange: (value: string) => void;
    placeholder?: string;
    /** Language tag of the edited text, when it is not the interface language. */
    lang?: string;
    /** Writing direction of the edited text. */
    dir?: 'ltr' | 'rtl';
    /** Accessible name of the editable region; defaults to the placeholder. */
    ariaLabel?: string;
    minHeightClass?: string;
    fillAvailableHeight?: boolean;
    growWithContent?: boolean;
    autoFocus?: boolean;
    /** Whether an empty paragraph is kept after a last heading, list or quotation. */
    trailingNode?: boolean;
    enableNotificationAudience?: boolean;
    notificationAudience?: NotificationAudience | null;
    notificationSubject?: string;
    onNotificationSubjectChange?: (subject: string) => void;
    onNotificationAudienceChange?: (audience: NotificationAudience | null) => void;
    /** Whether the text may hold pictures. Switched off where its readers could not open them. */
    pictures?: boolean;
    /** Takes pasted pictures, for a form that keeps them beside its text and takes dropped ones itself. */
    onPictures?: (pictures: File[]) => void;
    ref?: React.Ref<RichTextEditorHandle>;
};

const RichTextEditor = ({
    value,
    onChange,
    placeholder,
    lang,
    dir,
    ariaLabel,
    minHeightClass = 'min-h-[150px]',
    fillAvailableHeight = false,
    growWithContent = false,
    autoFocus = false,
    trailingNode = true,
    enableNotificationAudience = false,
    notificationAudience = null,
    notificationSubject = '',
    onNotificationSubjectChange,
    onNotificationAudienceChange,
    pictures = true,
    onPictures,
    ref,
}: RichTextEditorProps) => {
    const [showNotificationSubject, setShowNotificationSubject] = useState(false);
    const [subjectFocusRequest, setSubjectFocusRequest] = useState(0);
    const subjectInputRef = useRef<HTMLInputElement>(null);
    const subjectInputId = useId();
    const [showMediaLibrary, setShowMediaLibrary] = useState(false);
    const [audiencePickerMode, setAudiencePickerMode] = useState<Exclude<
        NotificationAudienceMode,
        'normal'
    > | null>(null);
    const listMenu = useMenuButton();
    const [showMoreFormatting, setShowMoreFormatting] = useState(false);
    const [mermaidDialogValue, setMermaidDialogValue] = useState<
        Partial<MermaidContent> | null | undefined
    >(undefined);
    const [localTimeDialogValue, setLocalTimeDialogValue] = useState<
        Partial<LocalTimeContent> | null | undefined
    >(undefined);

    const fileInputRef = useRef<HTMLInputElement>(null);
    const moreFormattingRef = useRef<HTMLDivElement>(null);
    const moreFormattingPanelRef = useRef<HTMLDivElement>(null);
    const moreFormattingButtonRef = useRef<HTMLButtonElement>(null);
    const moreFormattingMenuId = `${useId().replace(/:/g, '')}-more-formatting`;
    const markdownFileInputId = `${useId().replace(/:/g, '')}-markdown-file`;
    const codeLanguageListId = `${useId().replace(/:/g, '')}-code-languages`;
    const safeValue = useMemo(() => sanitizeCodeBlockHtml(value || ''), [value]);

    const handleMarkdownImport = async (event: React.ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0];
        if (!file) return;

        try {
            const text = await new Promise<string>((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = (e) => resolve(String(e.target?.result || ''));
                reader.onerror = (e) => reject(e);
                reader.readAsText(file);
            });

            const html = await parseMarkdownForEditor(text);

            if (isEditorReady(editor)) {
                editor.chain().focus().insertContent(html).run();
            }
        } catch (err) {
            console.error('Failed to parse markdown', err);
        } finally {
            if (fileInputRef.current) {
                fileInputRef.current.value = '';
            }
        }
    };
    const handleAudienceCommand = useCallback(
        (mode: Exclude<NotificationAudienceMode, 'normal'>) => {
            if (!enableNotificationAudience) return;
            setAudiencePickerMode(mode);
        },
        [enableNotificationAudience],
    );
    const handleSubjectCommand = useCallback(() => {
        setShowNotificationSubject(true);
        setSubjectFocusRequest((request) => request + 1);
    }, []);
    useLayoutEffect(() => {
        if (subjectFocusRequest) subjectInputRef.current?.focus();
    }, [subjectFocusRequest]);
    const audienceSuggestion = useMemo(
        () =>
            createMentionSuggestion({
                enableNotificationAudience,
                onAudienceCommand: handleAudienceCommand,
                onSubjectCommand: onNotificationSubjectChange ? handleSubjectCommand : null,
            }),
        [
            enableNotificationAudience,
            handleAudienceCommand,
            handleSubjectCommand,
            onNotificationSubjectChange,
        ],
    );

    // The editor is built once and the form around it renders often, so it is told who takes the pictures now.
    const [pictureIntake] = useState(createPictureIntake);
    useLayoutEffect(() => {
        pictureIntake.direct(pictures, onPictures);
    }, [pictureIntake, pictures, onPictures]);

    const editor = useEditor({
        extensions: [
            ...createRichTextExtensions({ mentionSuggestion: audienceSuggestion, trailingNode }),
            pictureIntake.extension,
        ],
        content: safeValue,
        // Toolbar state (including the language control) must follow selection
        // changes as users move between ordinary text and code blocks.
        shouldRerenderOnTransaction: true,
        autofocus: autoFocus ? 'end' : false,
        onUpdate: ({ editor }) => {
            const html = getEditorHtmlIfReady(editor);
            if (html !== null) {
                onChange(sanitizeCodeBlockHtml(html));
            }
        },
        editorProps: {
            attributes: {
                class: `prose prose-sm sm:prose mx-auto focus:outline-none p-4 w-full !max-w-none custom-scrollbar ${growWithContent ? `h-full ${minHeightClass} max-h-none overflow-visible` : fillAvailableHeight ? 'h-full min-h-0 max-h-none overflow-y-auto' : `${minHeightClass} max-h-[400px] overflow-y-auto`}`,
                ...(lang ? { lang } : {}),
                ...(dir ? { dir } : {}),
                'aria-label': ariaLabel || placeholder || __('Write your reply', 'iarf-network'),
                'aria-multiline': 'true',
                role: 'textbox',
            },
            transformPastedHTML: releaseEmbeds,
            handleTextInput: (view, from, _to, text) => {
                if (text !== ' ') return false;
                const resolved = view.state.doc.resolve(from);
                if (!resolved.parent.isTextblock) return false;
                const textBefore = view.state.doc.textBetween(resolved.start(), from, '\0', '\0');
                if (!/(?:^|\s)\/time$/i.test(textBefore)) return false;

                view.dispatch(view.state.tr.delete(from - 5, from));
                setLocalTimeDialogValue(null);
                return true;
            },
        },
    });

    useImperativeHandle(ref, () => ({
        insertQuote: (htmlContent, authorName, activityId) => {
            if (!isEditorReady(editor)) return;
            const quoteHTML = `${richQuoteMarkup(htmlContent, authorName, activityId)}<p></p>`;
            editor.chain().focus().insertContent(quoteHTML).run();
        },
        focus: () => {
            if (isEditorReady(editor)) {
                editor.commands.focus();
            }
        },
        getNotificationAudience: () => notificationAudience,
    }));

    // The editor view is built once, so language, direction and label follow
    // prop changes (for example a target-language switch) on the live DOM.
    useEffect(() => {
        if (!isEditorReady(editor)) return;
        const dom = editor.view.dom;
        if (lang) dom.setAttribute('lang', lang);
        else dom.removeAttribute('lang');
        if (dir) dom.setAttribute('dir', dir);
        else dom.removeAttribute('dir');
        dom.setAttribute(
            'aria-label',
            ariaLabel || placeholder || __('Write your reply', 'iarf-network'),
        );
    }, [editor, lang, dir, ariaLabel, placeholder]);

    // An editable region has no placeholder of its own: the stylesheet writes this one in.
    const startsEmpty = isEditorReady(editor) && holdsOneEmptyParagraph(editor.state.doc);
    useEffect(() => {
        if (!isEditorReady(editor)) return;
        const dom = editor.view.dom;
        if (placeholder && startsEmpty) dom.setAttribute('data-placeholder', placeholder);
        else dom.removeAttribute('data-placeholder');
    }, [editor, placeholder, startsEmpty]);

    useEffect(() => {
        if (value === undefined || !isEditorReady(editor)) {
            return;
        }

        const currentHTML = getEditorHtmlIfReady(editor);
        if (
            currentHTML !== null &&
            currentHTML !== safeValue &&
            (safeValue === '' || !editor.isFocused)
        ) {
            // Hydration (including Tiptap's HTML normalization) is not a user edit.
            // Emitting an update here can trigger autosaves and reset review states.
            editor.commands.setContent(safeValue, { emitUpdate: false });
        }
    }, [editor, safeValue, value]);

    const closeMoreFormatting = useCallback((restoreFocus = false) => {
        setShowMoreFormatting(false);
        if (restoreFocus) {
            requestAnimationFrame(() => moreFormattingButtonRef.current?.focus());
        }
    }, []);

    useEffect(() => {
        if (!showMoreFormatting) return undefined;

        const closeOnOutsidePointer = (event: PointerEvent) => {
            if (
                event.target instanceof globalThis.Node &&
                !moreFormattingRef.current?.contains(event.target) &&
                !moreFormattingPanelRef.current?.contains(event.target)
            ) {
                closeMoreFormatting();
            }
        };
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key !== 'Escape') return;
            event.preventDefault();
            event.stopPropagation();
            closeMoreFormatting(true);
        };

        document.addEventListener('pointerdown', closeOnOutsidePointer, true);
        // Capture: the open menu takes Escape before the dialog around it, which listens in the bubble phase.
        document.addEventListener('keydown', closeOnEscape, true);
        return () => {
            document.removeEventListener('pointerdown', closeOnOutsidePointer, true);
            document.removeEventListener('keydown', closeOnEscape, true);
        };
    }, [closeMoreFormatting, showMoreFormatting]);

    useLayoutEffect(() => {
        if (!showMoreFormatting) return;
        const position = () => {
            const panel = moreFormattingPanelRef.current;
            const trigger = moreFormattingButtonRef.current;
            if (!panel || !trigger) return;
            const anchor = trigger.getBoundingClientRect();
            const viewport = window.visualViewport;
            const left = (viewport?.offsetLeft ?? 0) + 12;
            const top = (viewport?.offsetTop ?? 0) + 12;
            const right = left + (viewport?.width ?? window.innerWidth) - 24;
            const bottom = top + (viewport?.height ?? window.innerHeight) - 24;
            const below = Math.max(0, bottom - anchor.bottom - 4);
            const above = Math.max(0, anchor.top - top - 4);
            const flip = below < Math.min(panel.scrollHeight, 240) && above > below;
            panel.style.maxHeight = `${flip ? above : below}px`;
            panel.style.left = `${Math.max(left, Math.min(anchor.right - panel.offsetWidth, right - panel.offsetWidth))}px`;
            panel.style.top = `${flip ? Math.max(top, anchor.top - panel.offsetHeight - 4) : anchor.bottom + 4}px`;
        };
        position();
        moreFormattingPanelRef.current
            ?.querySelector<HTMLButtonElement>('[role="menuitem"]')
            ?.focus({ preventScroll: true });
        window.addEventListener('resize', position);
        document.addEventListener('scroll', position, true);
        window.visualViewport?.addEventListener('resize', position);
        window.visualViewport?.addEventListener('scroll', position);
        return () => {
            window.removeEventListener('resize', position);
            document.removeEventListener('scroll', position, true);
            window.visualViewport?.removeEventListener('resize', position);
            window.visualViewport?.removeEventListener('scroll', position);
        };
    }, [showMoreFormatting]);

    const handleLinkCommand = useCallback(async () => {
        if (!isEditorReady(editor)) return;
        const previousUrl = editor.getAttributes('link').href;
        const url = await promptDialog({
            title: __('Edit link', 'iarf-network'),
            message: __(
                'Enter the destination URL, or clear it to remove the link.',
                'iarf-network',
            ),
            inputLabel: __('URL', 'iarf-network'),
            initialValue: previousUrl,
        });
        if (url === null || !isEditorReady(editor)) return;
        if (url.trim() === '') {
            editor.chain().focus().extendMarkRange('link').unsetLink().run();
            return;
        }
        const href = normalizeEditorLinkUrl(url);
        if (!href) {
            toast.error(__('That is not a web address or an e-mail address.', 'iarf-network'));
            return;
        }
        if (editor.state.selection.empty) {
            // With nothing selected, the address itself is the linked text.
            editor
                .chain()
                .focus()
                .insertContent({
                    type: 'text',
                    text: url.trim(),
                    marks: [{ type: 'link', attrs: { href } }],
                })
                .run();
            return;
        }
        editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
    }, [editor]);

    const handleMediaLibraryCommand = useCallback(() => {
        setShowMediaLibrary(true);
    }, []);

    const handleMermaidCommand = useCallback(() => {
        if (!isEditorReady(editor)) return;
        setMermaidDialogValue(editor.isActive('mermaid') ? editor.getAttributes('mermaid') : null);
    }, [editor]);

    const handleCodeLanguageChange = useCallback(
        (event: React.ChangeEvent<HTMLInputElement>) => {
            if (!isEditorReady(editor) || !editor.isActive('codeBlock')) return;
            // Keep focus in the language field while each character is edited.
            editor
                .chain()
                .updateAttributes('codeBlock', {
                    language: normalizeCodeLanguage(event.target.value),
                })
                .run();
        },
        [editor],
    );

    const handleLocalTimeCommand = useCallback(() => {
        if (!isEditorReady(editor)) return;
        setLocalTimeDialogValue(
            editor.isActive('localTime') ? editor.getAttributes('localTime') : null,
        );
    }, [editor]);

    const handleMarkdownFileCommand = useCallback(() => {
        document.getElementById(markdownFileInputId)?.click();
    }, [markdownFileInputId]);

    const handleMarkdownPasteCommand = useCallback(async () => {
        const md = await promptDialog({
            title: __('Paste Markdown', 'iarf-network'),
            message: __('Paste your markdown content below:', 'iarf-network'),
            inputLabel: __('Markdown Content', 'iarf-network'),
            multiline: true,
        });
        if (!md || !isEditorReady(editor)) return;
        const html = await parseMarkdownForEditor(md);
        if (isEditorReady(editor)) {
            editor.chain().focus().insertContent(html).run();
        }
    }, [editor]);

    // Not memoised: isActive is read from the editor on every render, so a toggle follows the selection.
    const secondaryToolbarActions: SecondaryToolbarAction[] = [
        {
            id: 'blockquote',
            label: __('Blockquote', 'iarf-network'),
            icon: 'quote-left',
            isActive: isEditorReady(editor) && editor.isActive('blockquote'),
            onSelect: () => {
                if (isEditorReady(editor)) editor.chain().focus().toggleBlockquote().run();
            },
        },
        {
            id: 'link',
            label: _x('Link', 'toolbar action: insert or edit a link', 'iarf-network'),
            icon: 'link',
            isActive: isEditorReady(editor) && editor.isActive('link'),
            onSelect: handleLinkCommand,
            restoreFocusAfterSelect: false,
        },
        ...(pictures
            ? [
                  {
                      id: 'image',
                      label: _x('Image', 'toolbar action: insert an image', 'iarf-network'),
                      icon: 'image',
                      onSelect: handleMediaLibraryCommand,
                      restoreFocusAfterSelect: false,
                  },
              ]
            : []),
        {
            id: 'diagram',
            label:
                isEditorReady(editor) && editor.isActive('mermaid')
                    ? __('Edit diagram', 'iarf-network')
                    : __('Insert Mermaid diagram', 'iarf-network'),
            icon: 'sitemap',
            isActive: isEditorReady(editor) && editor.isActive('mermaid'),
            wideLabel: __('Diagram', 'iarf-network'),
            onSelect: handleMermaidCommand,
            restoreFocusAfterSelect: false,
        },
        {
            id: 'time',
            label:
                isEditorReady(editor) && editor.isActive('localTime')
                    ? __('Edit localized time', 'iarf-network')
                    : __('Insert localized time (/time)', 'iarf-network'),
            icon: 'clock',
            isActive: isEditorReady(editor) && editor.isActive('localTime'),
            wideLabel: __('Time', 'iarf-network'),
            onSelect: handleLocalTimeCommand,
            restoreFocusAfterSelect: false,
        },
        {
            id: 'inline-code',
            label: __('Inline code', 'iarf-network'),
            icon: 'file-code',
            wideLabel: __('Code', 'iarf-network'),
            isActive: isEditorReady(editor) && editor.isActive('code'),
            onSelect: () => {
                if (isEditorReady(editor)) editor.chain().focus().toggleCode().run();
            },
        },
    ];

    const moreFormattingActions: SecondaryToolbarAction[] = [
        ...secondaryToolbarActions,
        {
            id: 'table',
            label: __('Insert table', 'iarf-network'),
            icon: 'th-large',
            onSelect: () => {
                if (isEditorReady(editor))
                    editor
                        .chain()
                        .focus()
                        .insertTable({ rows: 3, cols: 3, withHeaderRow: true })
                        .run();
            },
            restoreFocusAfterSelect: false,
        },
        {
            id: 'markdown-file',
            label: __('Upload Markdown file', 'iarf-network'),
            icon: 'file-lines',
            onSelect: handleMarkdownFileCommand,
            restoreFocusAfterSelect: false,
        },
        {
            id: 'markdown-paste',
            label: __('Paste Markdown', 'iarf-network'),
            icon: 'download',
            onSelect: handleMarkdownPasteCommand,
            restoreFocusAfterSelect: false,
        },
        {
            id: 'code-block',
            label: __('Code Block', 'iarf-network'),
            icon: 'file-code',
            isActive: isEditorReady(editor) && editor.isActive('codeBlock'),
            onSelect: () => {
                if (isEditorReady(editor)) editor.chain().focus().toggleCodeBlock().run();
            },
        },
    ];

    const isCodeBlockActive = isEditorReady(editor) && editor.isActive('codeBlock');
    const activeCodeLanguage = isCodeBlockActive
        ? normalizeCodeLanguage(editor.getAttributes('codeBlock').language) || ''
        : '';
    const tableActionList = tableActions();

    if (!isEditorReady(editor)) {
        return null;
    }

    return (
        <div
            className={`iarf-rich-text-editor border border-border rounded-base bg-white w-full ${growWithContent ? 'flex h-full min-h-0 flex-col overflow-visible' : fillAvailableHeight ? 'flex h-full min-h-0 flex-col overflow-hidden' : 'overflow-visible'}`}
        >
            <div className="iarf-rich-text-toolbar bg-background-alt border-b border-border p-2 flex flex-nowrap gap-1 items-center shrink-0">
                <button
                    type="button"
                    onClick={() => editor.chain().focus().toggleBold().run()}
                    className={`px-2 py-1 rounded text-sm font-bold ${editor.isActive('bold') ? 'bg-primary text-white' : 'text-muted hover:bg-primary-subtle'}`}
                    title={__('Bold', 'iarf-network')}
                >
                    B
                </button>
                <button
                    type="button"
                    onClick={() => editor.chain().focus().toggleItalic().run()}
                    className={`px-2 py-1 rounded text-sm italic ${editor.isActive('italic') ? 'bg-primary text-white' : 'text-muted hover:bg-primary-subtle'}`}
                    title={__('Italic', 'iarf-network')}
                >
                    I
                </button>
                <button
                    type="button"
                    onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()}
                    className={`px-2 py-1 rounded text-sm font-bold ${editor.isActive('heading', { level: 2 }) ? 'bg-primary text-white' : 'text-muted hover:bg-primary-subtle'}`}
                    title={__('Heading 2', 'iarf-network')}
                >
                    H2
                </button>
                <button
                    type="button"
                    onClick={() => editor.chain().focus().toggleHeading({ level: 3 }).run()}
                    className={`px-2 py-1 rounded text-sm font-bold ${editor.isActive('heading', { level: 3 }) ? 'bg-primary text-white' : 'text-muted hover:bg-primary-subtle'}`}
                    title={__('Heading 3', 'iarf-network')}
                >
                    H3
                </button>
                <div className="relative inline-block">
                    <button
                        {...listMenu.button}
                        onClick={(event) => {
                            closeMoreFormatting();
                            listMenu.button.onClick(event);
                        }}
                        className={`px-2 py-1 rounded text-sm flex items-center gap-1 ${
                            editor.isActive('bulletList') || editor.isActive('orderedList')
                                ? 'bg-primary text-white'
                                : 'text-muted hover:bg-primary-subtle'
                        }`}
                        title={__('Insert a list', 'iarf-network')}
                    >
                        <Icon name="list-ul" />
                        <span>{__('List', 'iarf-network')}</span>
                        <Icon name="chevron-down" className="text-[9px]" />
                    </button>
                    {listMenu.isOpen && (
                        <div
                            {...listMenu.list}
                            aria-label={__('Insert a list', 'iarf-network')}
                            className="absolute top-full left-0 mt-1 w-44 bg-white border border-border rounded-lg shadow-lg z-[100] py-1 flex flex-col overflow-hidden"
                        >
                            <button
                                type="button"
                                role="menuitem"
                                onClick={listMenu.choose(() =>
                                    editor.chain().focus().toggleBulletList().run(),
                                )}
                                className={`px-3 py-2 text-sm text-left flex items-center gap-2 hover:bg-gray-100 ${
                                    editor.isActive('bulletList')
                                        ? 'text-primary font-bold'
                                        : 'text-gray-700'
                                }`}
                            >
                                <Icon name="list-ul" />
                                {__('Bulleted list', 'iarf-network')}
                            </button>
                            <button
                                type="button"
                                role="menuitem"
                                onClick={listMenu.choose(() =>
                                    editor.chain().focus().toggleOrderedList().run(),
                                )}
                                className={`px-3 py-2 text-sm text-left flex items-center gap-2 hover:bg-gray-100 ${
                                    editor.isActive('orderedList')
                                        ? 'text-primary font-bold'
                                        : 'text-gray-700'
                                }`}
                            >
                                <Icon name="list-ol" />
                                {__('Numbered list', 'iarf-network')}
                            </button>
                        </div>
                    )}
                </div>
                <div className="iarf-rich-text-toolbar__secondary-actions">
                    {secondaryToolbarActions
                        .filter((action) => ['blockquote', 'link', 'image'].includes(action.id))
                        .map((action) => (
                            <SecondaryToolbarActionButton
                                key={`toolbar-${action.id}`}
                                action={action}
                            />
                        ))}
                </div>
                <div
                    ref={moreFormattingRef}
                    className="iarf-rich-text-toolbar__more-formatting relative inline-block"
                    onBlur={(event) => {
                        if (
                            event.relatedTarget instanceof globalThis.Node &&
                            !event.currentTarget.contains(event.relatedTarget) &&
                            !moreFormattingPanelRef.current?.contains(event.relatedTarget)
                        ) {
                            closeMoreFormatting();
                        }
                    }}
                >
                    <button
                        ref={moreFormattingButtonRef}
                        type="button"
                        aria-label={__('More formatting', 'iarf-network')}
                        aria-haspopup="menu"
                        aria-controls={moreFormattingMenuId}
                        aria-expanded={showMoreFormatting}
                        onClick={() => {
                            setShowMoreFormatting((previous) => !previous);
                        }}
                        className="flex shrink-0 items-center justify-center rounded px-2 py-1 text-sm text-muted hover:bg-primary-subtle"
                        title={__('More formatting', 'iarf-network')}
                    >
                        <Icon name="ellipsis-vertical" />
                        <span className="sr-only">{__('More formatting', 'iarf-network')}</span>
                    </button>
                    {showMoreFormatting && (
                        <ScopedPortal>
                            <div
                                ref={moreFormattingPanelRef}
                                onBlur={(event) => {
                                    if (
                                        event.relatedTarget instanceof globalThis.Node &&
                                        !event.currentTarget.contains(event.relatedTarget) &&
                                        !moreFormattingRef.current?.contains(event.relatedTarget)
                                    )
                                        closeMoreFormatting();
                                }}
                                onKeyDown={(event) => {
                                    if (
                                        !['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(
                                            event.key,
                                        ) ||
                                        event.target instanceof HTMLInputElement
                                    )
                                        return;
                                    const items = [
                                        ...event.currentTarget.querySelectorAll<HTMLButtonElement>(
                                            '[role="menuitem"]',
                                        ),
                                    ];
                                    const index = items.indexOf(
                                        document.activeElement as HTMLButtonElement,
                                    );
                                    const next =
                                        event.key === 'Home'
                                            ? 0
                                            : event.key === 'End'
                                              ? items.length - 1
                                              : (index +
                                                    (event.key === 'ArrowUp' ? -1 : 1) +
                                                    items.length) %
                                                items.length;
                                    event.preventDefault();
                                    items[next]?.focus();
                                }}
                                id={moreFormattingMenuId}
                                role="menu"
                                aria-label={__('More formatting', 'iarf-network')}
                                className="fixed z-[10100] flex w-[min(16rem,calc(100vw-2rem))] flex-col overflow-y-auto overscroll-contain rounded-lg border border-border bg-white py-1 shadow-lg"
                            >
                                {moreFormattingActions.map((action) => (
                                    <SecondaryToolbarActionButton
                                        key={`more-${action.id}`}
                                        action={action}
                                        inMoreMenu
                                        onClose={closeMoreFormatting}
                                    />
                                ))}
                                {isCodeBlockActive && (
                                    <label className="flex items-center gap-2 border-t border-border px-3 py-2 text-sm text-muted">
                                        {__('Code language', 'iarf-network')}
                                        <input
                                            type="text"
                                            list={codeLanguageListId}
                                            value={activeCodeLanguage}
                                            onChange={handleCodeLanguageChange}
                                            placeholder={__('Language', 'iarf-network')}
                                            aria-label={__('Code language', 'iarf-network')}
                                            className="min-w-0 w-28 rounded border border-border bg-white px-2 py-1 font-mono text-xs"
                                        />
                                        <datalist id={codeLanguageListId}>
                                            {commonCodeLanguages().map((language) => (
                                                <option
                                                    key={language.value || 'plain-text'}
                                                    value={language.value}
                                                >
                                                    {language.label}
                                                </option>
                                            ))}
                                        </datalist>
                                    </label>
                                )}
                            </div>
                        </ScopedPortal>
                    )}
                </div>
                <input
                    id={markdownFileInputId}
                    type="file"
                    ref={fileInputRef}
                    onChange={handleMarkdownImport}
                    accept=".md,.markdown,text/markdown"
                    className="hidden"
                />
            </div>
            {onNotificationSubjectChange && (showNotificationSubject || notificationSubject) && (
                <div className="border-b border-blue-100 bg-blue-50 px-3 py-2 text-sm">
                    <label
                        htmlFor={subjectInputId}
                        className="block text-xs font-bold text-blue-900"
                    >
                        {__('Notification subject', 'iarf-network')}
                    </label>
                    <div className="mt-1 flex items-center gap-2">
                        <input
                            ref={subjectInputRef}
                            id={subjectInputId}
                            type="text"
                            maxLength={160}
                            value={notificationSubject}
                            onChange={(event) => onNotificationSubjectChange(event.target.value)}
                            placeholder={__(
                                'e.g. Draft agenda — please review by Friday',
                                'iarf-network',
                            )}
                            aria-describedby={`${subjectInputId}-help`}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter' || event.key === 'Escape') {
                                    event.preventDefault();
                                    event.stopPropagation();
                                    editor.view.focus();
                                }
                            }}
                            className="w-full min-w-0 rounded border border-blue-200 bg-white px-2 py-1.5 text-sm"
                        />
                        <button
                            type="button"
                            className="shrink-0 text-xs font-bold text-primary hover:underline"
                            onClick={() => {
                                onNotificationSubjectChange('');
                                setShowNotificationSubject(false);
                                editor.chain().focus().run();
                            }}
                        >
                            {__('Remove', 'iarf-network')}
                        </button>
                    </div>
                    <p id={`${subjectInputId}-help`} className="mt-1 text-xs text-blue-900">
                        {__(
                            'Used as the email subject for this message. Leave blank to use the usual subject.',
                            'iarf-network',
                        )}
                    </p>
                </div>
            )}
            {enableNotificationAudience &&
                notificationAudience?.mode &&
                notificationAudience.mode !== 'normal' && (
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-blue-100 bg-blue-50 px-3 py-2 text-xs text-blue-900">
                        <div className="flex min-w-0 items-center gap-2">
                            <Icon
                                name={
                                    notificationAudience.mode === 'only'
                                        ? 'user-check'
                                        : 'user-minus'
                                }
                            />
                            <span className="font-bold">
                                {notificationAudience.mode === 'only'
                                    ? __('Notify only', 'iarf-network')
                                    : __('Notify everyone except', 'iarf-network')}
                                :
                            </span>
                            <span className="truncate">
                                {(notificationAudience.users || [])
                                    .map((user) => user.name)
                                    .join(', ') ||
                                    sprintf(
                                        /* translators: %d: number of selected members. */
                                        _n(
                                            '%d selected member',
                                            '%d selected members',
                                            notificationAudience.user_ids?.length || 0,
                                            'iarf-network',
                                        ),
                                        notificationAudience.user_ids?.length || 0,
                                    )}
                            </span>
                        </div>
                        <div className="flex shrink-0 items-center gap-3">
                            <button
                                type="button"
                                onClick={() =>
                                    setAudiencePickerMode(
                                        notificationAudience.mode === 'only' ? 'only' : 'except',
                                    )
                                }
                                className="font-bold text-primary hover:underline"
                            >
                                {_x(
                                    'Change',
                                    'notification audience: choose different members',
                                    'iarf-network',
                                )}
                            </button>
                            <button
                                type="button"
                                onClick={() => onNotificationAudienceChange?.(null)}
                                className="font-bold text-red-600 hover:underline"
                            >
                                {_x(
                                    'Clear',
                                    'notification audience: remove the restriction',
                                    'iarf-network',
                                )}
                            </button>
                        </div>
                    </div>
                )}
            {editor.isActive('table') && (
                <div
                    className="iarf-table-controls"
                    role="group"
                    aria-label={__('Table controls', 'iarf-network')}
                >
                    <button
                        type="button"
                        aria-label={__('Add row', 'iarf-network')}
                        onClick={() => editor.chain().focus().addRowAfter().run()}
                    >
                        <Icon name="plus" />
                        <span>{__('Row', 'iarf-network')}</span>
                    </button>
                    <button
                        type="button"
                        aria-label={__('Add column', 'iarf-network')}
                        onClick={() => editor.chain().focus().addColumnAfter().run()}
                    >
                        <Icon name="plus" />
                        <span>{__('Column', 'iarf-network')}</span>
                    </button>
                    <div className="iarf-table-more">
                        <select
                            aria-label={__('Table actions', 'iarf-network')}
                            value=""
                            onChange={(event) => {
                                const command = tableActionList.find(
                                    (action) => action.command === event.target.value,
                                )?.command;
                                if (command) editor.chain().focus()[command]().run();
                            }}
                        >
                            <option value="" disabled>
                                {_x(
                                    'More',
                                    'table actions menu: show the remaining actions',
                                    'iarf-network',
                                )}
                            </option>
                            {tableActionList.map((action) => (
                                <option
                                    key={action.command}
                                    value={action.command}
                                    disabled={!editor.can()[action.command]()}
                                >
                                    {action.label}
                                </option>
                            ))}
                        </select>
                        <Icon
                            name="chevron-down"
                            className="iarf-table-more-desktop pointer-events-none absolute right-2 text-[10px]"
                        />
                        <Icon
                            name="ellipsis-vertical"
                            className="iarf-table-more-mobile pointer-events-none absolute"
                        />
                    </div>
                </div>
            )}
            <EditorContent
                editor={editor}
                className={
                    fillAvailableHeight
                        ? 'flex-1 min-h-0 overflow-hidden'
                        : growWithContent
                          ? 'flex-1 min-h-0 overflow-visible'
                          : undefined
                }
            />
            {showMediaLibrary && (
                <MediaLibraryModal
                    multiple={true}
                    mediaType="image"
                    returnObject
                    onSelect={(selection) => {
                        const items = Array.isArray(selection) ? selection : [selection];
                        const nodes = items.filter(Boolean).map(pictureNode);
                        if (nodes.length && isEditorReady(editor)) {
                            editor.commands.focus();
                            insertPictures(editor, nodes);
                        }
                        setShowMediaLibrary(false);
                    }}
                    onClose={() => setShowMediaLibrary(false)}
                />
            )}
            {mermaidDialogValue !== undefined && (
                <MermaidEditorDialog
                    initialValue={mermaidDialogValue || undefined}
                    onSave={(content) => {
                        if (!isEditorReady(editor)) return;
                        if (editor.isActive('mermaid')) {
                            editor.chain().focus().updateAttributes('mermaid', content).run();
                        } else {
                            editor
                                .chain()
                                .focus()
                                .insertContent([
                                    { type: 'mermaid', attrs: content },
                                    { type: 'paragraph' },
                                ])
                                .run();
                        }
                        setMermaidDialogValue(undefined);
                    }}
                    onClose={() => setMermaidDialogValue(undefined)}
                />
            )}
            {localTimeDialogValue !== undefined && (
                <LocalTimeEditorDialog
                    initialValue={localTimeDialogValue || undefined}
                    onSave={(content) => {
                        if (!isEditorReady(editor)) return;
                        if (editor.isActive('localTime')) {
                            editor.chain().focus().updateAttributes('localTime', content).run();
                        } else {
                            editor
                                .chain()
                                .focus()
                                .insertContent([
                                    { type: 'localTime', attrs: content },
                                    { type: 'text', text: ' ' },
                                ])
                                .run();
                        }
                        setLocalTimeDialogValue(undefined);
                    }}
                    onClose={() => setLocalTimeDialogValue(undefined)}
                />
            )}
            {audiencePickerMode && (
                <UserSearchModal
                    title={
                        audiencePickerMode === 'only'
                            ? __('Notify only selected members', 'iarf-network')
                            : __('Exclude selected members from notifications', 'iarf-network')
                    }
                    initialSelectedUsers={notificationAudience?.users || []}
                    maxSelections={100}
                    onUsersSelected={(users) => {
                        onNotificationAudienceChange?.({
                            mode: audiencePickerMode,
                            user_ids: users.map((user) => Number(user.id)),
                            users,
                        });
                        setAudiencePickerMode(null);
                    }}
                    onClose={() => setAudiencePickerMode(null)}
                />
            )}
        </div>
    );
};

export default RichTextEditor;
