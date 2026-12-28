/**
 * The reader's way into "Suggest a correction" beside "Show original" on a translated post.
 * The notice shows it only where the feed marks the translation suggestible for a signed-in
 * reader, so it asks the site nothing until the reader opens the form. If the form's first read
 * is refused (the post went private, or its translation is no longer live), the form says so and
 * the action goes. The form and the shared stylesheet load on first use.
 *
 * It stays small: the feed loads it, so it uses the shared msgid directly rather than the
 * whole wording map.
 */
import { lazy, Suspense, useRef, useState } from 'react';
import { _x } from '@/shared/i18n/wordpress';

const SuggestCorrection = lazy(() => import('./SuggestCorrection'));

export default function SuggestAction({
    activityId,
    language,
    className,
}: {
    activityId: number;
    language: string;
    className?: string;
}) {
    const itemRef = `activity.${activityId}`;
    const anchorRef = useRef<HTMLSpanElement | null>(null);
    const buttonRef = useRef<HTMLButtonElement | null>(null);
    const [open, setOpen] = useState(false);
    const [find, setFind] = useState('');
    const [refused, setRefused] = useState(false);

    return (
        <>
            <span ref={anchorRef} hidden />
            {!refused && (
                <>
                    <span aria-hidden="true">·</span>
                    <button
                        ref={buttonRef}
                        type="button"
                        className={className}
                        aria-haspopup="dialog"
                        onClick={() => {
                            // Words the reader selected in this post start the form's search.
                            const post = anchorRef.current?.parentElement?.parentElement;
                            const selection = window.getSelection?.();
                            const inside =
                                !!post &&
                                !!selection?.anchorNode &&
                                post.contains(selection.anchorNode);
                            setFind(inside ? selection.toString() : '');
                            setOpen(true);
                        }}
                    >
                        {_x('Suggest a correction', 'translation review', 'iarf-network')}
                    </button>
                </>
            )}
            {open && (
                <Suspense fallback={null}>
                    <SuggestCorrection
                        itemRef={itemRef}
                        language={language}
                        find={find}
                        onUnavailable={() => setRefused(true)}
                        onClose={() => {
                            setOpen(false);
                            // A refused post has lost its action: focus returns to the notice's toggle.
                            const toggle =
                                anchorRef.current?.parentElement?.querySelector<HTMLButtonElement>(
                                    'button[aria-pressed]',
                                );
                            (buttonRef.current ?? toggle)?.focus();
                        }}
                    />
                </Suspense>
            )}
        </>
    );
}
