/**
 * The shared passage editor (<iarf-passage-editor>, contract anatomy section
 * 4) as a React component, as the theme's editor.js and the Library's wrapper
 * hold it. Everything is set once, when it mounts: setting `source` or
 * `value` rebuilds the editor, so a screen that needs new text mounts a new
 * one (a new `key`). Importing the vendored module defines the element once;
 * it renders into its own light DOM inside the app, where review.css (carried
 * by the translations route chunk) applies. No visual decisions live here.
 */
import { useLayoutEffect, useRef } from 'react';
import '../../../../wp-content/plugins/iarf-network/inc/review-v1/ui/passage-editor.js';
import { PLURAL, SINGLE } from './reviewWording';

/** The passage fields the editor is set from, as the contract's passage has them. */
export type PassageEditorPassage = {
    format: 'plain' | 'text' | 'html';
    label: string;
    line_breaks: number | null;
    source: string;
};

/** The passage editor's own words, translated; `lineBreaks` in the plural form for the passage. */
export type PassageEditorStrings = {
    part: string;
    changed: string;
    mismatch: string;
    added: string;
    removed: string;
    lineBreaks: string;
    incomplete: string;
};

/** The element's own interface, as the screens use it (anatomy 4.1). */
export interface PassageEditorElement extends HTMLElement {
    source: string;
    value: string;
    compare: string | null;
    strings: PassageEditorStrings;
    readonly dirty: boolean;
    readonly mismatch: boolean;
    readonly incomplete: boolean;
    markClean: () => void;
    reset: () => void;
}

function setAttribute(element: HTMLElement, name: string, value: string | number | boolean | null) {
    if (value === null || value === false) element.removeAttribute(name);
    else element.setAttribute(name, value === true ? '' : String(value));
}

function editorStrings(lineBreaks: number | null): PassageEditorStrings {
    return {
        part: SINGLE['%1$s, part %2$d of %3$d'](),
        changed: SINGLE.Changed(),
        mismatch:
            SINGLE[
                'The formatting of the earlier text did not match the English, so it was put in one place. Check this passage.'
            ](),
        added: SINGLE.added(),
        removed: SINGLE.removed(),
        lineBreaks: PLURAL['Keep %d line break.'](lineBreaks || 0),
        incomplete: SINGLE['A link or formatted part is empty. Fill it in, or it will be lost.'](),
    };
}

type Props = {
    passage: PassageEditorPassage;
    /** The text to show, and the clean baseline. */
    value: string;
    lang: string;
    dir: string;
    readOnly?: boolean;
    /** With readOnly: the text to mark changes against. */
    compare?: string | null;
    /** Ids that describe the field. */
    describedBy?: string;
    placeholder?: string;
    onInput?: (element: PassageEditorElement) => void;
    /** Called with the element when it mounts, null when it goes. */
    register?: (element: PassageEditorElement | null) => void;
};

export function PassageEditor({
    passage,
    value,
    lang,
    dir,
    readOnly = false,
    compare = null,
    describedBy = '',
    placeholder = '',
    onInput,
    register,
}: Props) {
    const ref = useRef<PassageEditorElement | null>(null);
    useLayoutEffect(() => {
        const element = ref.current;
        if (!element) return undefined;
        setAttribute(element, 'format', passage.format);
        setAttribute(element, 'lang', lang);
        setAttribute(element, 'dir', dir);
        setAttribute(element, 'label', passage.label);
        setAttribute(element, 'line-breaks', passage.line_breaks);
        setAttribute(element, 'placeholder', placeholder || null);
        setAttribute(element, 'readonly', readOnly);
        element.strings = editorStrings(passage.line_breaks);
        element.source = passage.source;
        if (compare !== null) element.compare = compare;
        element.value = value;
        register?.(element);
        const changed = () => onInput?.(element);
        element.addEventListener('input', changed);
        return () => {
            element.removeEventListener('input', changed);
            register?.(null);
        };
        // Set once: a new key remounts it.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useLayoutEffect(() => {
        if (ref.current) setAttribute(ref.current, 'aria-describedby', describedBy || null);
    }, [describedBy]);

    return <iarf-passage-editor ref={ref} />;
}
