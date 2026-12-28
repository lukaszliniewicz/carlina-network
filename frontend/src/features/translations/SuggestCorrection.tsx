/**
 * "Suggest a correction" (anatomy 3.12; contract section 7.6): a signed-in reader suggests a
 * better translation of one part of a post. It opens from the notice on a translated post and
 * from a read-only item on the Translations screen, in a lazily loaded chunk that brings the
 * shared stylesheet and the passage editor with it, so neither loads with the feed.
 *
 * The form reads the passages each time it opens. Typed text is never lost: each part's text
 * and note wait in memory while the page is open, and on the device (sessionStorage, under
 * this person's id) when the site says the sign-in ended, until it is sent.
 */
import '../../../../wp-content/plugins/iarf-network/inc/review-v1/ui/review.css';
import './translations.css';
import { useEffect, useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { X } from 'lucide-react';
import { Heading } from '@/shared/components/ui';
import {
    gapsOf,
    plainText,
} from '../../../../wp-content/plugins/iarf-network/inc/review-v1/ui/passage-editor.js';
import { fetchSuggestionPassages } from './api';
import { useCreateSuggestion } from './hooks';
import { suggestionBody } from './logic';
import { PassageEditor, type PassageEditorElement } from './PassageEditor';
import { Button, Meta } from './parts';
import { codeOf, refusalData, signInHref } from './util';
import { translationReviewKeys } from './queryKeys';
import { findWords, selectedWords } from './suggestFind';
import type { SuggestionPassage, SuggestionPassagesResponse } from './types';
import { SIGNED_OUT, interfaceLang, n, own, ownName, reasonWords, word } from './words';

/** The codes after which the item is not one to suggest on: the action goes. */
const UNAVAILABLE = ['review_forbidden', 'review_not_found', ...SIGNED_OUT];
const GONE = ['review_forbidden', 'review_not_found'];
const STORE = 'iarfSuggest';

interface Draft {
    text: string | null;
    note: string;
    fingerprint: string;
    live_fingerprint: string | null;
}

/** Each part's typed text and note while the page is open: `{user}:{ref}:{language}:{key}`. */
const drafts = new Map<string, Draft>();

function session(): Storage | null {
    try {
        return window.sessionStorage;
    } catch {
        return null;
    }
}

/** Words with the matched ranges in `mark`. */
function marked(text: string, ranges: [number, number][]): ReactNode[] {
    const out: ReactNode[] = [];
    let last = 0;
    ranges.forEach(([start, end]) => {
        if (start > last) out.push(text.slice(last, start));
        out.push(<mark key={start}>{text.slice(start, end)}</mark>);
        last = end;
    });
    if (last < text.length) out.push(text.slice(last));
    return out;
}

/** A part's label and context as a meta line. */
const partMeta = (part: SuggestionPassage) => <Meta>{[part.label, part.context]}</Meta>;

type Step =
    | { name: 'loading' }
    | { name: 'failed'; code: string }
    | { name: 'choose'; notice: { kept: string } | null }
    | { name: 'correct'; part: SuggestionPassage; kept: string | null; note: string | null }
    | { name: 'sent'; created: boolean };

export default function SuggestCorrection({
    itemRef,
    language,
    find = '',
    onClose,
    onUnavailable,
}: {
    itemRef: string;
    language: string;
    /** Words the reader selected on the page, to start the search with. */
    find?: string;
    onClose: () => void;
    /** Called when the site says this item takes no suggestions from this person. */
    onUnavailable?: (code: string) => void;
}) {
    const queryClient = useQueryClient();
    const create = useCreateSuggestion();
    const ui = interfaceLang();
    const id = useId();
    const ids = {
        title: `${id}-title`,
        find: `${id}-find`,
        found: `${id}-found`,
        english: `${id}-english`,
        problem: `${id}-problem`,
        moved: `${id}-moved`,
        note: `${id}-note`,
        noteProblem: `${id}-note-problem`,
    };
    const settings = window.IARF_Settings;
    const userId = Number(settings?.user_id) || 0;
    const prefix = `${userId}:${itemRef}:${language}:`;
    const storeKey = (key: string) => `${STORE}:u${prefix}${key}`;

    const dialogRef = useRef<HTMLDialogElement | null>(null);
    const closeRef = useRef<HTMLButtonElement | null>(null);
    const fieldRef = useRef<HTMLInputElement | null>(null);
    const editorRef = useRef<PassageEditorElement | null>(null);
    const noteFieldRef = useRef<HTMLTextAreaElement | null>(null);
    const doneRef = useRef<HTMLDivElement | null>(null);
    const choiceFocusRef = useRef<string | null>(null);
    const [answer, setAnswer] = useState<SuggestionPassagesResponse | null>(null);
    const [step, setStep] = useState<Step>({ name: 'loading' });
    const [query, setQuery] = useState(() => selectedWords(find));
    const [note, setNote] = useState('');
    const [problem, setProblem] = useState<{ words: string; under: 'editor' | 'note' } | null>(
        null,
    );
    const [warning, setWarning] = useState<{
        kind: 'warning' | 'error';
        signIn?: boolean;
        words: string;
    } | null>(null);
    const [sending, setSending] = useState(false);
    const [mount, setMount] = useState(0);
    const focusNextRef = useRef<'field' | 'editor' | 'note' | 'done' | 'close' | null>(null);

    const parts = answer?.passages ?? [];
    const lang = answer?.language || language;
    const dir = answer?.dir === 'rtl' ? 'rtl' : 'ltr';

    /** Drafts on the device come back into memory once, when the form opens. */
    function restoreFromDevice() {
        const storage = session();
        if (!storage) return new Set<string>();
        const found = new Set<string>();
        try {
            for (let i = 0; i < storage.length; i += 1) {
                const name = storage.key(i);
                if (!name || !name.startsWith(`${STORE}:u${prefix}`)) continue;
                const draft = JSON.parse(storage.getItem(name) || 'null') as Draft | null;
                const key = name.slice(`${STORE}:u${prefix}`.length);
                if (draft && typeof draft === 'object') {
                    if (!drafts.has(prefix + key)) drafts.set(prefix + key, draft);
                    found.add(key);
                }
            }
        } catch {
            // Nothing kept on the device, or it cannot be read: memory still holds the text.
        }
        return found;
    }

    function forget(key: string) {
        drafts.delete(prefix + key);
        try {
            session()?.removeItem(storeKey(key));
        } catch {
            // Nothing to remove.
        }
    }

    /** The passages as they are now, read again each time (never from the probe's cache). */
    const fetchPassages = () =>
        queryClient.fetchQuery({
            queryKey: translationReviewKeys.suggestionPassages(itemRef, language),
            queryFn: async () => {
                const fresh = await fetchSuggestionPassages(itemRef, language);
                // A body that is not the route's (a proxy's, say) is a failure, not a crash.
                if (!Array.isArray(fresh?.passages)) throw new Error('review_invalid_response');
                return fresh;
            },
            staleTime: 0,
        });

    async function read(): Promise<SuggestionPassagesResponse> {
        const fresh = await fetchPassages();
        setAnswer(fresh);
        return fresh;
    }

    function failed(code: string) {
        if (UNAVAILABLE.includes(code) && !SIGNED_OUT.includes(code)) onUnavailable?.(code);
        focusNextRef.current = 'close';
        setStep({ name: 'failed', code });
    }

    function openPart(
        part: SuggestionPassage,
        kept: string | null = null,
        keptNote: string | null = null,
    ) {
        setProblem(null);
        setWarning(null);
        const draft = drafts.get(prefix + part.key);
        setNote(keptNote ?? draft?.note ?? '');
        setMount((count) => count + 1);
        focusNextRef.current = 'editor';
        setStep({ name: 'correct', part, kept, note: keptNote });
    }

    // Open on mount: read the passages, then the part a draft waits in, the only part, or the list.
    useEffect(() => {
        dialogRef.current?.showModal();
        let live = true;
        fetchPassages().then(
            (fresh) => {
                if (!live) return;
                setAnswer(fresh);
                if (!fresh.passages.length) {
                    failed('review_not_found');
                    return;
                }
                const onDevice = restoreFromDevice();
                const waiting =
                    fresh.passages.find((part) => onDevice.has(part.key)) ??
                    fresh.passages.find((part) => drafts.has(prefix + part.key));
                const words = selectedWords(find);
                const shown = words
                    ? fresh.passages.filter(
                          (part) => findWords(wordsOf(part, fresh).words, words, lang) !== null,
                      )
                    : [];
                if (waiting) openPart(waiting);
                else if (fresh.passages.length === 1) openPart(fresh.passages[0]!);
                else if (shown.length === 1) openPart(shown[0]!);
                else {
                    focusNextRef.current = 'field';
                    setStep({ name: 'choose', notice: null });
                }
            },
            (error: unknown) => live && failed(codeOf(error)),
        );
        return () => {
            live = false;
        };
        // Once, when the form opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Focus follows the step, once the step is on screen.
    useEffect(() => {
        const target = focusNextRef.current;
        if (!target) return;
        focusNextRef.current = null;
        if (target === 'field') fieldRef.current?.focus();
        else if (target === 'editor') {
            // Into the words, not an empty gap at a paragraph's edge.
            const editor = editorRef.current;
            const words = editor?.querySelector<HTMLElement>('.iarf-review-gap:not([data-empty])');
            (words ?? editor)?.focus();
        } else if (target === 'note') noteFieldRef.current?.focus();
        else if (target === 'done') doneRef.current?.focus();
        else if (target === 'close') closeRef.current?.focus();
        if (target === 'field' && choiceFocusRef.current) {
            const choice = dialogRef.current?.querySelector<HTMLButtonElement>(
                `.iarf-review-choice[data-key="${CSS.escape(choiceFocusRef.current)}"]`,
            );
            choiceFocusRef.current = null;
            choice?.focus();
        }
    });

    /** The words a part shows: its live text, or the English where it has none. */
    function wordsOf(part: SuggestionPassage, from: SuggestionPassagesResponse | null = answer) {
        const partLang = from?.language || language;
        return part.text === null
            ? { words: plainText(part.format, part.english), lang: 'en', dir: 'ltr' as const }
            : {
                  words: plainText(part.format, part.text),
                  lang: partLang,
                  dir: from?.dir === 'rtl' ? ('rtl' as const) : ('ltr' as const),
              };
    }

    const matching = parts
        .map((part) => {
            const shown = wordsOf(part);
            return {
                part,
                ...shown,
                ranges: query.trim() ? findWords(shown.words, query, shown.lang) : [],
            };
        })
        .filter(
            (each): each is typeof each & { ranges: [number, number][] } => each.ranges !== null,
        );

    /** Remembers the open part's text and note while the page is open. */
    function remember(part: SuggestionPassage, text: string | null, noteText: string) {
        const key = prefix + part.key;
        if (text === null && !noteText) {
            drafts.delete(key);
            return;
        }
        drafts.set(key, {
            text,
            note: noteText,
            fingerprint: part.fingerprint,
            live_fingerprint: part.live_fingerprint ?? null,
        });
    }

    function close() {
        dialogRef.current?.close();
    }

    async function send(part: SuggestionPassage, baseline: string) {
        if (sending || !editorRef.current) return;
        setProblem(null);
        setWarning(null);
        const typed = editorRef.current.value;
        if (typed === baseline) {
            setProblem({
                words: word('This is the same as the text on the page.'),
                under: 'editor',
            });
            focusNextRef.current = 'editor';
            return;
        }
        setSending(true);
        try {
            const result = await create.mutateAsync(
                suggestionBody({ language, ref: itemRef }, part, typed, note),
            );
            forget(part.key);
            focusNextRef.current = 'done';
            setStep({ name: 'sent', created: result.created });
        } catch (error) {
            await refused(error, part, typed);
        } finally {
            setSending(false);
        }
    }

    async function gone(part: SuggestionPassage, typed: string) {
        forget(part.key);
        try {
            await read();
        } catch {
            // The list stays as it was; the notice says what happened.
        }
        setQuery('');
        focusNextRef.current = 'field';
        setStep({ name: 'choose', notice: { kept: plainText(part.format, typed) } });
    }

    async function refused(error: unknown, part: SuggestionPassage, typed: string) {
        const code = codeOf(error);
        const data = refusalData(error);
        if (code === 'review_passage_changed') {
            const given = data.passage as SuggestionPassage | undefined;
            let fresh = given && given.key === part.key ? given : null;
            if (!fresh) {
                try {
                    fresh = (await read()).passages.find((each) => each.key === part.key) ?? null;
                } catch {
                    fresh = null;
                }
            } else
                setAnswer((before) =>
                    before
                        ? {
                              ...before,
                              passages: before.passages.map((each) =>
                                  each.key === fresh!.key ? fresh! : each,
                              ),
                          }
                        : before,
                );
            if (fresh) openPart(fresh, typed, note);
            else await gone(part, typed);
            return;
        }
        if (code === 'review_passages_invalid') {
            const refusals = Array.isArray(data.passages)
                ? (data.passages as { key?: string; reason?: string }[])
                : [];
            const reason = (refusals.find((each) => each.key === part.key) ?? refusals[0])?.reason;
            if (reason === 'unknown_passage') await gone(part, typed);
            else {
                setProblem({ words: reasonWords(reason ?? null, part), under: 'editor' });
                focusNextRef.current = 'editor';
            }
            return;
        }
        if (
            code === 'review_invalid_request' &&
            Array.isArray(data.fields) &&
            (data.fields as unknown[]).includes('note')
        ) {
            setProblem({ words: word('This is too long.'), under: 'note' });
            focusNextRef.current = 'note';
            return;
        }
        if (code === 'review_rate_limited') {
            setWarning({
                kind: 'warning',
                words: word(
                    'You have sent as many suggestions as one person may in an hour. Try again later; your text is still here.',
                ),
            });
            return;
        }
        if (SIGNED_OUT.includes(code)) {
            const draft: Draft = {
                text: typed,
                note,
                fingerprint: part.fingerprint,
                live_fingerprint: part.live_fingerprint ?? null,
            };
            drafts.set(prefix + part.key, draft);
            try {
                session()?.setItem(storeKey(part.key), JSON.stringify(draft));
            } catch {
                // Storage refused: the text stays in memory and on screen.
            }
            setWarning({
                kind: 'warning',
                signIn: true,
                words: word('Sign in to suggest a correction.'),
            });
            return;
        }
        if (GONE.includes(code)) {
            onUnavailable?.(code);
            setWarning({
                kind: 'error',
                words: word('This could not be found. It may have been removed or made private.'),
            });
            return;
        }
        setWarning({
            kind: 'error',
            words:
                code === 'offline'
                    ? word('Could not reach the site. Your text is still here.')
                    : word('Something went wrong. Your text is still here.'),
        });
    }

    const loginUrl = typeof settings?.login_url === 'string' ? settings.login_url : '';
    const signIn = loginUrl ? (
        <>
            {' '}
            <a className="iarf-review-link" href={signInHref(loginUrl)}>
                {word('Sign in')}
            </a>
        </>
    ) : null;

    let body: ReactNode = null;
    if (step.name === 'loading')
        body = (
            <p className="iarf-review-status" role="status">
                {word('Loading…')}
            </p>
        );
    else if (step.name === 'failed') {
        const out = SIGNED_OUT.includes(step.code);
        // A post refused on opening (403, 404) gets one line and nothing else to do.
        const words = out
            ? word('Sign in to suggest a correction.')
            : GONE.includes(step.code)
              ? own.notTaken()
              : step.code === 'offline'
                ? word('Could not reach the site. Your text is still here.')
                : own.loadFailed();
        body = (
            <>
                <div
                    className={`iarf-review-notice iarf-review-notice--${out ? 'warning' : 'error'}`}
                    role="alert"
                >
                    <p>
                        {words}
                        {out && signIn}
                    </p>
                </div>
            </>
        );
    } else if (step.name === 'choose') {
        body = (
            <div className="iarf-review-suggest">
                {step.notice && (
                    <div className="iarf-review-notice iarf-review-notice--error" role="alert">
                        <p>{word('This part is no longer on the page.')}</p>
                        <div className="iarf-review-kept">
                            <p className="iarf-review-kept__label">{word('Your earlier text:')}</p>
                            <p className="iarf-review-kept__text" lang={lang} dir={dir}>
                                {step.notice.kept}
                            </p>
                        </div>
                    </div>
                )}
                <label className="iarf-review-label" htmlFor={ids.find}>
                    {word('Find the words you saw')}
                </label>
                <div className="iarf-review-search">
                    <input
                        ref={fieldRef}
                        className="iarf-review-input"
                        id={ids.find}
                        type="search"
                        autoComplete="off"
                        aria-describedby={ids.found}
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') event.preventDefault();
                        }}
                    />
                </div>
                <p className="iarf-review-status" id={ids.found} aria-live="polite">
                    {!query.trim()
                        ? ''
                        : matching.length
                          ? n('%d part matches.', matching.length)
                          : word('Nothing matches your search.')}
                </p>
                <ul className="iarf-review-list" aria-label={word('Parts of this page')}>
                    {matching.map(({ part, words, lang: partLang, dir: partDir, ranges }) => (
                        <li key={part.key}>
                            <button
                                type="button"
                                className="iarf-review-choice"
                                data-key={part.key}
                                onClick={() => openPart(part)}
                            >
                                <span lang={partLang} dir={partDir}>
                                    {marked(words, ranges)}
                                </span>
                                {partMeta(part)}
                            </button>
                        </li>
                    ))}
                </ul>
            </div>
        );
    } else if (step.name === 'correct') {
        const part = step.part;
        const draft = drafts.get(prefix + part.key);
        const current =
            !!draft &&
            draft.fingerprint === part.fingerprint &&
            (draft.live_fingerprint ?? null) === (part.live_fingerprint ?? null);
        const baseline = part.text ?? '';
        const typedEarlier = step.kept ?? (!current && draft?.text ? draft.text : null);
        const start = current && draft?.text != null ? draft.text : baseline;
        const describedBy = [
            ids.english,
            problem?.under === 'editor' ? ids.problem : '',
            typedEarlier !== null ? ids.moved : '',
        ]
            .filter(Boolean)
            .join(' ');
        // Empty edges of the English (a paragraph's outside) are structure, not places to write.
        const edges = part.format === 'html' ? gapsOf(part.english, part.english).gaps : [];
        const quietStart = edges.length > 1 && edges[0]!.trim() === '';
        const quietEnd = edges.length > 1 && edges[edges.length - 1]!.trim() === '';
        body = (
            <div className="iarf-review-suggest">
                <Meta as="p">
                    {[
                        part.label,
                        part.context,
                        parts.length > 1 && (
                            <button
                                key="switch"
                                type="button"
                                className="iarf-translations-switch"
                                onClick={() => {
                                    choiceFocusRef.current = part.key;
                                    focusNextRef.current = 'field';
                                    setStep({ name: 'choose', notice: null });
                                }}
                            >
                                {word('Choose another part')}
                            </button>
                        ),
                    ]}
                </Meta>
                <p className="iarf-review-label">{word('English')}</p>
                <div className="iarf-review-passage__source" lang="en" dir="ltr" id={ids.english}>
                    <PassageEditor
                        key={`${mount}-english`}
                        passage={{ ...part, source: part.english }}
                        value={part.english}
                        lang="en"
                        dir="ltr"
                        readOnly
                    />
                </div>
                <p className="iarf-review-label" lang={lang}>
                    {ownName(lang)}
                </p>
                <div
                    className="iarf-review-passage__target"
                    lang={lang}
                    dir={dir}
                    data-quiet-start={quietStart || undefined}
                    data-quiet-end={quietEnd || undefined}
                >
                    <PassageEditor
                        key={`${mount}-target`}
                        passage={{ ...part, source: part.english }}
                        value={start}
                        lang={lang}
                        dir={dir}
                        placeholder={word('Not translated yet.')}
                        describedBy={describedBy}
                        register={(element) => {
                            editorRef.current = element;
                        }}
                        onInput={(element) =>
                            remember(
                                part,
                                element.value !== baseline ? element.value : null,
                                noteFieldRef.current?.value ?? '',
                            )
                        }
                    />
                </div>
                {problem?.under === 'editor' && (
                    <p
                        className="iarf-review-passage__note iarf-review-passage__note--error"
                        id={ids.problem}
                        role="alert"
                    >
                        {problem.words}
                    </p>
                )}
                {typedEarlier !== null && (
                    <div>
                        <p className="iarf-review-passage__note" id={ids.moved} role="alert">
                            {word(
                                'This part of the page changed while you were writing. Above is the text as it is now; yours is kept below.',
                            )}
                        </p>
                        <div className="iarf-review-kept">
                            <p className="iarf-review-kept__label">{word('Your earlier text:')}</p>
                            <p className="iarf-review-kept__text" lang={lang} dir={dir}>
                                {plainText(part.format, typedEarlier)}
                            </p>
                        </div>
                    </div>
                )}
                <label className="iarf-review-label" htmlFor={ids.note}>
                    {word('Note (optional)')}
                </label>
                <textarea
                    ref={noteFieldRef}
                    className="iarf-review-textarea"
                    id={ids.note}
                    maxLength={2000}
                    rows={3}
                    dir="auto"
                    value={note}
                    aria-describedby={problem?.under === 'note' ? ids.noteProblem : undefined}
                    onChange={(event) => {
                        setNote(event.target.value);
                        const text = editorRef.current?.value ?? baseline;
                        remember(part, text !== baseline ? text : null, event.target.value);
                    }}
                />
                {problem?.under === 'note' && (
                    <p
                        className="iarf-review-passage__note iarf-review-passage__note--error"
                        id={ids.noteProblem}
                        role="alert"
                    >
                        {problem.words}
                    </p>
                )}
                <p>
                    {word(
                        'Editors will see your suggestion and your name. The page changes only if they use it.',
                    )}
                </p>
                <p className="iarf-review-status" role="status">
                    {sending ? word('Sending…') : ''}
                </p>
                {warning && (
                    <div
                        className={`iarf-review-notice iarf-review-notice--${warning.kind}`}
                        role="alert"
                    >
                        <p>
                            {warning.words}
                            {warning.signIn && signIn}
                        </p>
                    </div>
                )}
                <div className="iarf-review-dialog__buttons">
                    <Button
                        kind="primary"
                        aria-disabled={sending || undefined}
                        onClick={() => void send(part, baseline)}
                    >
                        {word('Send')}
                    </Button>
                </div>
            </div>
        );
    } else if (step.name === 'sent') {
        body = (
            <div className="iarf-review-suggest">
                <div
                    ref={doneRef}
                    className={`iarf-review-notice iarf-review-notice--${step.created ? 'success' : 'info'}`}
                    role="status"
                    tabIndex={-1}
                >
                    <p>
                        {step.created
                            ? word(
                                  'Thank you. Your suggestion has gone to the editors. If they use it, the page will change.',
                              )
                            : own.alreadySent()}
                    </p>
                </div>
                {parts.length > 1 && (
                    <div className="iarf-review-dialog__buttons">
                        <Button
                            onClick={() => {
                                setQuery('');
                                focusNextRef.current = 'field';
                                setStep({ name: 'choose', notice: null });
                            }}
                        >
                            {word('Suggest another correction')}
                        </Button>
                    </div>
                )}
            </div>
        );
    }

    return (
        // Clicks and keys stay inside the form: the post around it has its own.
        <dialog
            ref={dialogRef}
            className="iarf-review iarf-review-dialog iarf-translations-suggest"
            aria-labelledby={ids.title}
            lang={ui}
            onClose={onClose}
            onClick={(event) => event.stopPropagation()}
            onKeyDown={(event) => event.stopPropagation()}
            // As the app's dialogs: a press on the backdrop closes, as Escape does. Typed text
            // waits for the next opening.
            onMouseDown={(event) => {
                const box = event.currentTarget.getBoundingClientRect();
                const outside =
                    event.clientX < box.left ||
                    event.clientX > box.right ||
                    event.clientY < box.top ||
                    event.clientY > box.bottom;
                if (event.target === event.currentTarget && outside) close();
            }}
        >
            <form method="dialog" onSubmit={(event) => event.preventDefault()}>
                <div className="iarf-translations-suggest__head">
                    <Heading
                        as="h2"
                        size="subsection"
                        className="iarf-review-dialog__title"
                        id={ids.title}
                    >
                        {word('Suggest a correction')}
                    </Heading>
                    <button
                        ref={closeRef}
                        type="button"
                        className="iarf-translations-suggest__close"
                        aria-label={word('Close')}
                        onClick={close}
                    >
                        <X aria-hidden="true" size={20} strokeWidth={2} />
                    </button>
                </div>
                {body}
            </form>
        </dialog>
    );
}
