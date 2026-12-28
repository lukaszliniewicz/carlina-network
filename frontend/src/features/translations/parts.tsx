/**
 * The regions of anatomy section 3 as React components: rows, state words, notices, the
 * shared dialog, the language tabs, the filters and the pager. Class names are the shared
 * stylesheet's; nothing inside `.iarf-review` is styled with utilities. Headings are the
 * app's Heading primitive carrying the shared class, so the app's levels and type apply.
 */
import { createElement, use, useEffect, useId, useRef } from 'react';
import type { ButtonHTMLAttributes, MouseEvent, ReactNode, Ref } from 'react';
import { Heading } from '@/shared/components/ui';
import { ReviewContext, useReview } from './context';
import type { Counts } from './logic';
import { signInHref } from './util';
import type { TranslationView } from './route';
import type { ItemFilter } from './types';
import { SIGNED_OUT, failureWords, own, ownName, word, type SingleId } from './words';

const isPlainClick = (event: MouseEvent) =>
    event.button === 0 &&
    !event.metaKey &&
    !event.ctrlKey &&
    !event.shiftKey &&
    !event.altKey &&
    !event.defaultPrevented;

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
    kind?: 'primary' | 'quiet';
    ref?: Ref<HTMLButtonElement>;
};

export function Button({ kind, className = '', children, ref, ...props }: ButtonProps) {
    const modifier = kind ? ` iarf-review-button--${kind}` : '';
    return (
        <button
            ref={ref}
            type="button"
            className={`iarf-review-button${modifier} ${className}`.trim()}
            {...props}
        >
            {children}
        </button>
    );
}

interface ViewLinkProps {
    to: TranslationView;
    className?: string;
    lang?: string;
    children: ReactNode;
    'aria-current'?: 'page' | undefined;
}

/** A link to another view of the page, opened through the router (and the unsaved-text question). */
export function ViewLink({ to, className, children, ...props }: ViewLinkProps) {
    const { go, href } = useReview();
    return (
        <a
            href={href(to)}
            className={className}
            {...props}
            onClick={(event) => {
                if (!isPlainClick(event)) return;
                event.preventDefault();
                void go(to);
            }}
        >
            {children}
        </a>
    );
}

/**
 * A view's heading through the app's Heading primitive. After the view changed inside the
 * page it takes focus once, so a screen reader starts there.
 */
export function ViewTitle({
    as = 'h2',
    size = 'subsection',
    className,
    id,
    lang,
    takesFocus = true,
    children,
}: {
    as?: 'h1' | 'h2';
    size?: 'page' | 'subsection';
    className: string;
    id?: string;
    lang?: string;
    /** False for a heading that stays put while the view under it changes (the page's h1). */
    takesFocus?: boolean;
    children: ReactNode;
}) {
    // Also used before any view exists (signed out, no role), where nothing moves.
    const consumeMoved = use(ReviewContext)?.consumeMoved;
    const generatedId = useId();
    const headingId = id || generatedId;
    useEffect(() => {
        if (!takesFocus || !consumeMoved?.()) return;
        document.getElementById(headingId)?.focus({ preventScroll: false });
    }, [consumeMoved, headingId, takesFocus]);
    return (
        <Heading
            as={as}
            size={size}
            className={className}
            id={headingId}
            tabIndex={takesFocus ? -1 : undefined}
            lang={lang}
            data-review-view-title={takesFocus ? '' : undefined}
        >
            {children}
        </Heading>
    );
}

/** A meta line: its parts separated by a middle dot that screen readers skip. */
export function Meta({
    as: Tag = 'span',
    className = '',
    children,
}: {
    as?: 'span' | 'p';
    className?: string;
    children: ReactNode[];
}) {
    const parts = children.filter(
        (part) => part !== null && part !== undefined && part !== false && part !== '',
    );
    if (!parts.length) return null;
    // Passed as separate children, so the pieces need no keys.
    const pieces: ReactNode[] = [];
    parts.forEach((part, index) => {
        if (index > 0)
            pieces.push(
                <span className="iarf-review-row__sep" aria-hidden="true">
                    ·
                </span>,
            );
        pieces.push(typeof part === 'string' ? <span>{part}</span> : part);
    });
    return createElement(
        Tag,
        { className: `iarf-review-row__meta ${className}`.trim() },
        ...pieces,
    );
}

/** A notice box; each line inside is its own paragraph, as in the shared screens. */
export function Notice({
    kind = 'info',
    role,
    children,
}: {
    kind?: 'info' | 'warning' | 'success' | 'error';
    role?: string;
    children: ReactNode;
}) {
    return (
        <div
            className={`iarf-review-notice iarf-review-notice--${kind}`}
            role={role || (kind === 'error' ? 'alert' : 'note')}
        >
            {children}
        </div>
    );
}

/** The sign-in link for a session that ended, back to this address afterwards. */
export function SignInLink() {
    const { loginUrl } = useReview();
    if (!loginUrl) return null;
    return (
        <>
            {' '}
            <a className="iarf-review-link" href={signInHref(loginUrl)}>
                {word('Sign in')}
            </a>
        </>
    );
}

/**
 * The shared native dialog (anatomy 3.6), open while `open` is true; Escape and Cancel
 * call `onClose`. `.iarf-review` on the dialog brings the custom properties and type
 * wherever it sits.
 */
export function ReviewDialog({
    open,
    title,
    onClose,
    buttons,
    lang,
    children,
}: {
    open: boolean;
    title: string;
    onClose: () => void;
    buttons: ReactNode;
    lang?: string;
    children: ReactNode;
}) {
    const ref = useRef<HTMLDialogElement | null>(null);
    const titleId = useId();
    useEffect(() => {
        const dialog = ref.current;
        if (!dialog) return;
        if (open && !dialog.open) dialog.showModal();
        if (!open && dialog.open) dialog.close();
    }, [open]);
    return (
        <dialog
            ref={ref}
            className="iarf-review iarf-review-dialog"
            aria-labelledby={titleId}
            lang={lang}
            onCancel={(event) => {
                event.preventDefault();
                onClose();
            }}
        >
            <Heading as="h2" size="subsection" className="iarf-review-dialog__title" id={titleId}>
                {title}
            </Heading>
            {children}
            <div className="iarf-review-dialog__buttons">{buttons}</div>
        </dialog>
    );
}

/** The language tabs, when the person reads several; each keeps the view, in another language. */
export function LanguageTabs({
    languages,
    current,
    viewFor,
}: {
    languages: string[];
    current: string;
    viewFor: (language: string) => TranslationView;
}) {
    if (languages.length < 2) return null;
    return (
        <nav className="iarf-review-langs" aria-label={word('Language')}>
            {languages.map((tag) => (
                <ViewLink
                    key={tag}
                    className="iarf-review-langs__link"
                    to={viewFor(tag)}
                    lang={tag}
                    aria-current={tag === current ? 'page' : undefined}
                >
                    {ownName(tag)}
                </ViewLink>
            ))}
        </nav>
    );
}

/** The filters in the order the queue shows them, with their words. */
const FILTER_WORDS: [Exclude<ItemFilter, 'waiting'>, SingleId][] = [
    ['all', 'All'],
    ['to_review', 'To review'],
    ['source_changed', 'English changed'],
    ['has_draft', 'Drafts'],
    ['submitted', 'Handed in'],
    ['suggestions', 'Suggestions'],
    ['reviewed', 'Reviewed'],
    ['missing', 'Not translated'],
];

/** Filter links with their counts; an empty filter is left out, except All and the current one. */
export function Filters({
    counts,
    current,
    suggestions,
    viewFor,
}: {
    counts: Counts;
    current: ItemFilter | null;
    suggestions: boolean;
    viewFor: (filter: ItemFilter) => TranslationView;
}) {
    return (
        <nav className="iarf-review-filters" aria-label={word('Filter')}>
            {FILTER_WORDS.filter(
                ([filter]) =>
                    (filter !== 'suggestions' || suggestions) &&
                    (filter === 'all' || filter === current || counts[filter] > 0),
            ).map(([filter, label]) => (
                <ViewLink
                    key={filter}
                    className="iarf-review-filter"
                    to={viewFor(filter)}
                    aria-current={filter === current ? 'page' : undefined}
                >
                    {word(label)}{' '}
                    <span className="iarf-review-filter__count">{counts[filter]}</span>
                </ViewLink>
            ))}
        </nav>
    );
}

/**
 * A long list's pages (anatomy 3.6): Previous, the page, Next. Where there is nowhere to go the
 * button stays in place, muted and announced as unavailable, and does nothing.
 */
export function Pager({
    page,
    pages,
    viewFor,
}: {
    page: number;
    pages: number;
    viewFor: (page: number) => TranslationView;
}) {
    if (pages < 2) return null;
    const words = word('Page %1$d of %2$d', page, pages);
    return (
        <nav className="iarf-review-pager" aria-label={words}>
            {page > 1 ? (
                <ViewLink className="iarf-review-button" to={viewFor(page - 1)}>
                    {word('Previous')}
                </ViewLink>
            ) : (
                <Button aria-disabled="true">{word('Previous')}</Button>
            )}
            <span className="iarf-review-status">{words}</span>
            {page < pages ? (
                <ViewLink className="iarf-review-button" to={viewFor(page + 1)}>
                    {word('Next')}
                </ViewLink>
            ) : (
                <Button aria-disabled="true">{word('Next')}</Button>
            )}
        </nav>
    );
}

export function Loading() {
    return (
        <p className="iarf-review-status" role="status">
            {word('Loading…')}
        </p>
    );
}

/** A view that could not be read: the refusal in words, and a way on. */
export function Failure({
    code,
    onRetry,
    back = true,
}: {
    code: string;
    onRetry?: () => void;
    back?: boolean;
}) {
    const final = ['review_forbidden', 'review_not_found', 'review_language_unknown'].includes(
        code,
    );
    const unread = ['malformed', 'unknown'].includes(code);
    return (
        <>
            <Notice kind="error">
                <p>
                    {unread ? own.loadFailed() : failureWords(code)}
                    {SIGNED_OUT.includes(code) && <SignInLink />}
                </p>
            </Notice>
            {((onRetry && !final) || back) && (
                <p className="iarf-review-item__links">
                    {onRetry && !final && <Button onClick={onRetry}>{word('Try again')}</Button>}
                    {back && (
                        <ViewLink
                            className="iarf-review-item__back"
                            to={{ name: 'start', language: null }}
                        >
                            {word('Back to %s', word('Translations'))}
                        </ViewLink>
                    )}
                </p>
            )}
        </>
    );
}
