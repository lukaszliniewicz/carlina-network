import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import type { Editor } from '@tiptap/core';
import Icon from '@/shared/components/Icon';
import { __, _x } from '@/shared/i18n/wordpress';
import type { PageInsertId } from './slashCommand';

const buttonClass = (active = false) =>
    `iarf-text-editor-tool inline-flex h-9 min-w-9 shrink-0 items-center justify-center gap-1.5 rounded-lg px-2 text-sm font-semibold ${active ? 'bg-primary text-white' : 'text-slate-700 hover:bg-slate-100'}`;

function ToolButton({
    label,
    icon,
    text,
    active,
    disabled,
    onClick,
    wide,
}: {
    label: string;
    icon: string;
    text?: string;
    active?: boolean;
    disabled?: boolean;
    onClick: () => void;
    /** Show the label beside the icon from a wide toolbar up. */
    wide?: boolean;
}) {
    return (
        <button
            type="button"
            className={`${buttonClass(active)} disabled:cursor-not-allowed disabled:opacity-40`}
            aria-label={label}
            aria-pressed={active === undefined ? undefined : active}
            title={label}
            disabled={disabled}
            // Keep the selection in the text while the button is pressed.
            onMouseDown={(event) => event.preventDefault()}
            onClick={onClick}
        >
            <Icon name={icon} />
            {text && <span>{text}</span>}
            {wide && <span className="iarf-text-editor-tool-label">{label}</span>}
        </button>
    );
}

function Separator() {
    return <span aria-hidden="true" className="mx-1 h-6 w-px shrink-0 bg-slate-200" />;
}

export interface ToolbarMenuItem {
    id: string;
    label: string;
    icon: string;
    onSelect: () => void;
    disabled?: boolean;
}

/** A toolbar button that opens a short menu; arrows move, Escape closes and returns focus. */
function ToolbarMenu({
    label,
    icon,
    text,
    items,
    active,
}: {
    label: string;
    icon: string;
    text?: string;
    items: ToolbarMenuItem[];
    active?: boolean;
}) {
    const [open, setOpen] = useState(false);
    // Fixed to the window: the toolbar scrolls sideways and would clip a menu inside it.
    const [place, setPlace] = useState<{ top: number; left: number } | null>(null);
    const menuId = useId();
    const rootRef = useRef<HTMLDivElement>(null);
    const buttonRef = useRef<HTMLButtonElement>(null);
    const panelRef = useRef<HTMLDivElement>(null);

    const toggle = () => {
        if (open) {
            setOpen(false);
            return;
        }
        const anchor = buttonRef.current?.getBoundingClientRect();
        if (!anchor) return;
        const width = 224;
        setPlace({
            top: anchor.bottom + 4,
            left: Math.max(8, Math.min(anchor.left, window.innerWidth - width - 8)),
        });
        setOpen(true);
    };

    useEffect(() => {
        if (!open) return undefined;
        panelRef.current
            ?.querySelector<HTMLButtonElement>('[role="menuitem"]:not(:disabled)')
            ?.focus();
        const outside = (event: PointerEvent) => {
            if (event.target instanceof Node && !rootRef.current?.contains(event.target))
                setOpen(false);
        };
        // A moved anchor would leave the menu behind: close it instead.
        const close = () => setOpen(false);
        const toolbar = rootRef.current?.closest('[role="toolbar"]');
        document.addEventListener('pointerdown', outside, true);
        window.addEventListener('resize', close);
        toolbar?.addEventListener('scroll', close);
        return () => {
            document.removeEventListener('pointerdown', outside, true);
            window.removeEventListener('resize', close);
            toolbar?.removeEventListener('scroll', close);
        };
    }, [open]);

    const keydown = (event: React.KeyboardEvent) => {
        const options = Array.from(
            panelRef.current?.querySelectorAll<HTMLButtonElement>(
                '[role="menuitem"]:not(:disabled)',
            ) ?? [],
        );
        const at = options.indexOf(document.activeElement as HTMLButtonElement);
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            setOpen(false);
            buttonRef.current?.focus();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const step = event.key === 'ArrowDown' ? 1 : -1;
            options[(at + step + options.length) % options.length]?.focus();
        } else if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            options[event.key === 'Home' ? 0 : options.length - 1]?.focus();
        } else if (event.key === 'Tab') {
            setOpen(false);
        }
    };

    return (
        <div ref={rootRef} className="relative shrink-0" onKeyDown={open ? keydown : undefined}>
            <button
                ref={buttonRef}
                type="button"
                className={buttonClass(active)}
                aria-haspopup="menu"
                aria-expanded={open}
                aria-controls={open ? menuId : undefined}
                aria-label={label}
                title={label}
                onMouseDown={(event) => event.preventDefault()}
                onClick={toggle}
            >
                <Icon name={icon} />
                {text && <span>{text}</span>}
                <Icon name="chevron-down" className="text-[10px]" />
            </button>
            {open && place && (
                <div
                    ref={panelRef}
                    id={menuId}
                    role="menu"
                    aria-label={label}
                    style={{ top: place.top, left: place.left }}
                    className="iarf-text-editor-menu fixed z-[10060] w-56 rounded-xl border border-slate-200 bg-white py-1 shadow-xl"
                >
                    {items.map((item) => (
                        <button
                            key={item.id}
                            type="button"
                            role="menuitem"
                            disabled={item.disabled}
                            onClick={() => {
                                setOpen(false);
                                item.onSelect();
                            }}
                            className="flex w-full items-center gap-3 px-3 py-2 text-left text-sm text-slate-800 hover:bg-slate-100 focus:bg-slate-100 focus:outline-none disabled:opacity-40"
                        >
                            <Icon name={item.icon} className="w-4 text-slate-500" />
                            {item.label}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

type TextStyle = 'paragraph' | 'heading2' | 'heading3' | 'heading4' | 'other';

const currentTextStyle = (editor: Editor): TextStyle => {
    if (editor.isActive('heading', { level: 2 })) return 'heading2';
    if (editor.isActive('heading', { level: 3 })) return 'heading3';
    if (editor.isActive('heading', { level: 4 })) return 'heading4';
    if (editor.isActive('paragraph')) return 'paragraph';
    return 'other';
};

/**
 * The text editor's toolbar (lessons plan 6.7). One row; on a narrow screen it scrolls
 * sideways rather than wrapping.
 */
export default function PageEditorToolbar({
    editor,
    onInsert,
    onLink,
    trailing,
    inert = false,
}: {
    editor: Editor;
    /** Items with a dialog or a structural insert: the screen owns those. */
    onInsert: (id: PageInsertId) => void;
    onLink: () => void;
    trailing?: ReactNode;
    /** Out of use (and out of the tab order) while the screen waits for an answer. */
    inert?: boolean;
}) {
    const style = currentTextStyle(editor);
    const chain = () => editor.chain().focus();
    const inTable = editor.isActive('table');
    const tableItems: ToolbarMenuItem[] = [
        {
            id: 'row-above',
            label: __('Insert row above', 'iarf-network'),
            icon: 'chevron-up',
            onSelect: () => chain().addRowBefore().run(),
        },
        {
            id: 'row-below',
            label: __('Insert row below', 'iarf-network'),
            icon: 'chevron-down',
            onSelect: () => chain().addRowAfter().run(),
        },
        {
            id: 'column-before',
            label: __('Insert column before', 'iarf-network'),
            icon: 'arrow-left',
            onSelect: () => chain().addColumnBefore().run(),
        },
        {
            id: 'column-after',
            label: __('Insert column after', 'iarf-network'),
            icon: 'arrow-right',
            onSelect: () => chain().addColumnAfter().run(),
        },
        {
            id: 'header-row',
            label: __('Toggle header row', 'iarf-network'),
            icon: 'table',
            onSelect: () => chain().toggleHeaderRow().run(),
        },
        {
            id: 'delete-row',
            label: __('Delete row', 'iarf-network'),
            icon: 'minus',
            onSelect: () => chain().deleteRow().run(),
        },
        {
            id: 'delete-column',
            label: __('Delete column', 'iarf-network'),
            icon: 'minus',
            onSelect: () => chain().deleteColumn().run(),
        },
        {
            id: 'delete-table',
            label: __('Delete table', 'iarf-network'),
            icon: 'trash',
            onSelect: () => chain().deleteTable().run(),
        },
    ];
    const moreItems: ToolbarMenuItem[] = [
        {
            id: 'code',
            label: __('Code', 'iarf-network'),
            icon: 'file-code',
            onSelect: () => onInsert('codeBlock'),
        },
        {
            id: 'divider',
            label: __('Divider', 'iarf-network'),
            icon: 'minus',
            onSelect: () => onInsert('divider'),
        },
        {
            id: 'local-time',
            label: __('Local time', 'iarf-network'),
            icon: 'clock',
            onSelect: () => onInsert('localTime'),
        },
        {
            id: 'embed',
            label: __('Embed', 'iarf-network'),
            icon: 'film',
            onSelect: () => onInsert('embed'),
        },
        {
            id: 'markdown',
            label: __('Import Markdown', 'iarf-network'),
            icon: 'file-lines',
            onSelect: () => onInsert('markdown'),
        },
    ];

    return (
        <div
            role="toolbar"
            aria-label={__('Formatting', 'iarf-network')}
            inert={inert}
            className="iarf-text-editor-toolbar flex min-w-0 items-center gap-0.5 overflow-x-auto border-b border-slate-200 bg-white px-2 py-1.5 sm:px-4"
        >
            <ToolButton
                label={__('Undo', 'iarf-network')}
                icon="undo"
                disabled={!editor.can().undo()}
                onClick={() => chain().undo().run()}
            />
            <ToolButton
                label={__('Redo', 'iarf-network')}
                icon="redo"
                disabled={!editor.can().redo()}
                onClick={() => chain().redo().run()}
            />
            <Separator />
            <label className="sr-only" htmlFor="iarf-text-editor-style">
                {__('Text style', 'iarf-network')}
            </label>
            <select
                id="iarf-text-editor-style"
                className="iarf-text-editor-style h-9 shrink-0 rounded-lg border border-slate-200 bg-white pl-2 pr-7 text-sm text-slate-800"
                value={style}
                onChange={(event) => {
                    const next = event.target.value as TextStyle;
                    if (next === 'paragraph') chain().setParagraph().run();
                    else if (next === 'heading2') chain().setHeading({ level: 2 }).run();
                    else if (next === 'heading3') chain().setHeading({ level: 3 }).run();
                    else if (next === 'heading4') chain().setHeading({ level: 4 }).run();
                }}
            >
                <option value="paragraph">{__('Paragraph', 'iarf-network')}</option>
                <option value="heading2">{__('Heading 2', 'iarf-network')}</option>
                <option value="heading3">{__('Heading 3', 'iarf-network')}</option>
                {style === 'heading4' && (
                    <option value="heading4">{__('Heading 4', 'iarf-network')}</option>
                )}
                {style === 'other' && (
                    <option value="other" disabled>
                        {_x(
                            'Other',
                            'text style of a block that is not a paragraph or heading',
                            'iarf-network',
                        )}
                    </option>
                )}
            </select>
            <Separator />
            <ToolButton
                label={__('Bold', 'iarf-network')}
                icon="bold"
                active={editor.isActive('bold')}
                onClick={() => chain().toggleBold().run()}
            />
            <ToolButton
                label={__('Italic', 'iarf-network')}
                icon="italic"
                active={editor.isActive('italic')}
                onClick={() => chain().toggleItalic().run()}
            />
            <ToolButton
                label={_x('Link', 'toolbar action: insert or edit a link', 'iarf-network')}
                icon="link"
                active={editor.isActive('link')}
                onClick={onLink}
            />
            <Separator />
            <ToolButton
                label={__('Bulleted list', 'iarf-network')}
                icon="list-ul"
                active={editor.isActive('bulletList')}
                onClick={() => chain().toggleBulletList().run()}
            />
            <ToolButton
                label={__('Numbered list', 'iarf-network')}
                icon="list-ol"
                active={editor.isActive('orderedList')}
                onClick={() => chain().toggleOrderedList().run()}
            />
            <ToolButton
                label={__('Quote', 'iarf-network')}
                icon="quote-left"
                active={editor.isActive('blockquote')}
                onClick={() => chain().toggleBlockquote().run()}
            />
            <Separator />
            <ToolButton
                label={__('Image', 'iarf-network')}
                icon="image"
                active={editor.isActive('pageFigure')}
                onClick={() => onInsert('image')}
                wide
            />
            <ToolButton
                label={__('Diagram', 'iarf-network')}
                icon="sitemap"
                active={editor.isActive('mermaid')}
                onClick={() => onInsert('diagram')}
                wide
            />
            {inTable ? (
                <ToolbarMenu
                    label={__('Table', 'iarf-network')}
                    icon="table"
                    text={__('Table', 'iarf-network')}
                    items={tableItems}
                    active
                />
            ) : (
                <ToolButton
                    label={__('Table', 'iarf-network')}
                    icon="table"
                    onClick={() => onInsert('table')}
                    wide
                />
            )}
            <Separator />
            <ToolButton
                label={__('Recording time', 'iarf-network')}
                icon="play"
                active={editor.isActive('lmsSeek')}
                onClick={() => onInsert('recordingTime')}
                wide
            />
            <ToolButton
                label={__('Material', 'iarf-network')}
                icon="book-open"
                active={editor.isActive('lmsMaterial')}
                onClick={() => onInsert('material')}
                wide
            />
            <ToolbarMenu label={__('More', 'iarf-network')} icon="ellipsis" items={moreItems} />
            {trailing && <div className="ml-auto flex shrink-0 items-center pl-2">{trailing}</div>}
        </div>
    );
}
