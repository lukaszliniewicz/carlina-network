/**
 * One item in one language (anatomy 3.5, 3.11 and 7.1): the English beside the
 * translation, corrections in place, readers' suggestions beside their passages, and the
 * acts the item's `can` allows. The provider decides every request again; typed text is
 * never lost to a refusal.
 */
import { lazy, Suspense, useCallback, useEffect, useRef, useState } from 'react';
import type { KeyboardEvent as ReactKeyboardEvent } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Heading } from '@/shared/components/ui';
import { confirmDialog, toast } from '@/shared/feedback';
import { __ } from '@/shared/i18n/wordpress';
import { useUnsavedWork } from '@/shared/unsaved/useUnsavedWork';
import { fetchTranslationItem } from './api';
import { useReview } from './context';
import { useDecideSuggestion, useTranslationIntent } from './hooks';
import {
    acceptBody,
    appliedAfterPublish,
    decisionBody,
    decisionSettled,
    discardBody,
    intentBase,
    isEditable,
    isReviewing,
    itemActions,
    markReviewedBody,
    publishBody,
    returnBody,
    saveBody,
    submitBody,
    suggestionsOf,
    waitingBeyond,
    withdrawBody,
    type ItemAction,
} from './logic';
import { plainText } from '../../../../wp-content/plugins/iarf-network/inc/review-v1/ui/passage-editor.js';
import { PassageEditor, type PassageEditorElement } from './PassageEditor';
import { SINGLE } from './reviewWording';
import {
    Button,
    Failure,
    Loading,
    Meta,
    Notice,
    ReviewDialog,
    SignInLink,
    ViewLink,
    ViewTitle,
} from './parts';
import { codeOf, refusalData, sameText, webHref } from './util';
import { itemFacts } from './facts';
import { translationReviewKeys } from './queryKeys';
import { fromQueue, type QueuePlace, type TranslationView } from './route';
import { SuggestionAside } from './SuggestionAside';
import { asideId, byLine } from './facts';
import type {
    IntentPassageInput,
    IntentRequest,
    RefusedPassage,
    ReviewItem,
    ReviewPassage,
    Suggestion,
} from './types';
import {
    KNOWN_REASONS,
    SIGNED_OUT,
    actor,
    day,
    interfaceLang,
    languageName,
    n,
    own,
    ownName,
    reasonWords,
    refusalWords,
    tx,
    word,
} from './words';

const SuggestCorrection = lazy(() => import('./SuggestCorrection'));

/** The text a passage starts from: the saved draft, else the live text. */
const baseline = (passage: ReviewPassage) => passage.working ?? passage.live ?? '';

/** Kept text for a passage: an `html` passage's words without markup, so pasting brings no tags. */
const keptText = (format: string, text: string) =>
    format === 'html' ? plainText('html', text) : text;

/** The notes without those of the passages an act sent: what was sent is written, or kept again. */
const withoutSent = (notes: Record<string, Note>, sent: IntentPassageInput[]) => {
    const rest = { ...notes };
    for (const one of sent) delete rest[one.key];
    return rest;
};

/** Ctrl+Enter (Command+Enter on a Mac) does what the filled button offers. */
const isGo = (event: KeyboardEvent) =>
    event.key === 'Enter' &&
    (event.ctrlKey || event.metaKey) &&
    !event.altKey &&
    !event.shiftKey &&
    !event.repeat &&
    !event.isComposing &&
    event.keyCode !== 229;

interface Note {
    reason: string | null;
    kept: string | null;
    error: boolean;
}

/** The refused passages a refusal names (contract section 8). */
function refusedPassages(data: Record<string, unknown>): RefusedPassage[] {
    const list = Array.isArray(data.passages) ? data.passages : [];
    return list.filter(
        (each): each is RefusedPassage =>
            !!each && typeof each === 'object' && typeof (each as RefusedPassage).key === 'string',
    );
}

function Kept({ text, lang, dir }: { text: string; lang: string; dir: string }) {
    return (
        <div className="iarf-review-kept">
            <p className="iarf-review-kept__label" lang={interfaceLang()}>
                {word('Your earlier text:')}
            </p>
            <p className="iarf-review-kept__text" lang={lang} dir={dir}>
                {text}
            </p>
        </div>
    );
}

/** The words each act leaves in the status line. */
const DONE: Partial<Record<IntentRequest['intent'], () => string>> = {
    save: () => word('Saved.'),
    mark_reviewed: () => word('Marked as right.'),
    submit: () => word('Handed in. An editor will read your corrections.'),
    publish: () => word('Published.'),
    accept: () => word('Accepted and published.'),
    return: () => word('Sent back with your note.'),
    withdraw: () => word('Withdrawn.'),
    discard: () => own.draftDeleted(),
};

export function ReviewItemScreen({
    language,
    itemRef,
    place,
}: {
    language: string;
    itemRef: string;
    place: QueuePlace;
}) {
    const { summary, status, go } = useReview();
    const queryClient = useQueryClient();
    const intent = useTranslationIntent();
    const decide = useDecideSuggestion();
    const ui = interfaceLang();
    const suggestionsOn = summary.features.includes('suggestions');
    const hasHistory = summary.features.includes('history');
    const [state, setState] = useState<{
        ready: boolean;
        error: string | null;
        item: ReviewItem | null;
    }>({ ready: false, error: null, item: null });
    const [generation, setGeneration] = useState(0);
    const [line, setLine] = useState(status);
    const [busy, setBusy] = useState(false);
    const [dirty, setDirty] = useState<Set<string>>(() => new Set());
    const [notes, setNotes] = useState<Record<string, Note>>({});
    const [notice, setNotice] = useState<{ words: string; signIn?: boolean } | null>(null);
    const [unplaced, setUnplaced] = useState<{ key: string; reason: string; kept: string }[]>([]);
    const [opened, setOpened] = useState<Set<string>>(() => new Set());
    const [returning, setReturning] = useState(false);
    const [returnNote, setReturnNote] = useState('');
    const [dismissing, setDismissing] = useState<Suggestion | null>(null);
    const [dismissNote, setDismissNote] = useState('');
    const [dismissNotice, setDismissNotice] = useState<string | null>(null);
    const [suggesting, setSuggesting] = useState(false);
    const editorsRef = useRef(new Map<string, PassageEditorElement>());
    const focusKeyRef = useRef<string | null>(null);
    const statusRef = useRef<HTMLParagraphElement | null>(null);
    const suggestButtonRef = useRef<HTMLButtonElement | null>(null);
    const refocusStatusRef = useRef(false);
    // "Use this" (anatomy 3.11): the suggestion last loaded into each passage in this visit,
    // and each passage's text before the first one, since loading makes it the baseline.
    const usedRef = useRef(new Map<string, number>());
    const usedBaseRef = useRef(new Map<string, string>());
    const pendingUseRef = useRef<{ passage: ReviewPassage; suggestion: Suggestion } | null>(null);
    const focusAfterRef = useRef<{ next: Suggestion | null; key: string } | null>(null);

    /** Whether a passage's text differs from where it started: typed, or a suggestion used. */
    const changedHere = (key: string, element: PassageEditorElement | undefined) =>
        !!element &&
        (element.dirty ||
            (usedBaseRef.current.has(key) && element.value !== usedBaseRef.current.get(key)));

    const params = {
        language,
        ...(place.filter && place.filter !== 'all' ? { filter: place.filter } : {}),
        ...(place.kind ? { kind: place.kind } : {}),
    };
    const load = useCallback(
        () =>
            queryClient
                .fetchQuery({
                    queryKey: translationReviewKeys.item(itemRef, params),
                    queryFn: () => fetchTranslationItem(itemRef, params),
                    staleTime: 0,
                })
                .then((item) => {
                    editorsRef.current = new Map();
                    usedRef.current = new Map();
                    usedBaseRef.current = new Map();
                    setDirty(new Set());
                    setOpened(new Set());
                    setGeneration((count) => count + 1);
                    setState({ ready: true, error: null, item });
                    return item;
                }),
        // The params are this view's own, from the address.
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [queryClient, itemRef, language, place.filter, place.kind],
    );

    useEffect(() => {
        load().catch((error: unknown) =>
            setState({ ready: true, error: codeOf(error), item: null }),
        );
    }, [load]);

    const onInput = (key: string) => (element: PassageEditorElement) => {
        setDirty((before) => {
            const next = new Set(before);
            if (changedHere(key, element)) next.add(key);
            else next.delete(key);
            if (next.size && !before.size) setLine(word('Unsaved changes'));
            return next;
        });
    };

    /**
     * "Use this": the suggestion goes into the passage's editor, which marks the passage
     * changed and takes focus; nothing is decided or saved. Text typed there is kept under
     * the passage. A passage shown as a comparison opens its editor first.
     */
    function loadSuggestion(passage: ReviewPassage, suggestion: Suggestion) {
        const element = editorsRef.current.get(passage.key);
        if (!element) {
            pendingUseRef.current = { passage, suggestion };
            setOpened((before) => new Set(before).add(passage.key));
            return;
        }
        const typed = element.dirty ? element.value : null;
        if (!usedBaseRef.current.has(passage.key)) {
            if (typed !== null) element.reset();
            usedBaseRef.current.set(passage.key, element.value);
        }
        element.value = suggestion.text;
        usedRef.current.set(passage.key, suggestion.id);
        if (typed !== null && typed !== element.value)
            setNotes((before) => ({
                ...before,
                [passage.key]: {
                    reason: null,
                    kept: keptText(passage.format, typed),
                    error: false,
                },
            }));
        onInput(passage.key)(element);
        element.focus();
    }

    // After a refusal, the first refused passage's editor takes focus. After an act whose
    // button went away, focus that fell to the page lands on the status line instead.
    useEffect(() => {
        if (focusKeyRef.current) {
            const element = editorsRef.current.get(focusKeyRef.current);
            focusKeyRef.current = null;
            element?.focus();
        }
        if (refocusStatusRef.current) {
            refocusStatusRef.current = false;
            const active = document.activeElement;
            if (!active || active === document.body) statusRef.current?.focus();
        }
        if (pendingUseRef.current && editorsRef.current.get(pendingUseRef.current.passage.key)) {
            const { passage, suggestion } = pendingUseRef.current;
            pendingUseRef.current = null;
            loadSuggestion(passage, suggestion);
        }
        if (focusAfterRef.current) {
            const { next, key } = focusAfterRef.current;
            focusAfterRef.current = null;
            const aside = next ? document.getElementById(asideId(next)) : null;
            const target =
                aside?.querySelector<HTMLButtonElement>('button') ||
                editorsRef.current.get(key) ||
                statusRef.current;
            target?.focus();
        }
    });

    const changed = dirty.size > 0;
    // Every way out of the page asks about unsaved corrections; the views of this item and its
    // queue share the page's address, so moves between them count too.
    // Text kept after a conflict is unsaved until it is chosen, so leaving asks about it too.
    const keeping = unplaced.length > 0 || Object.values(notes).some((note) => note.kept !== null);
    useUnsavedWork(changed || keeping, { addressMoves: true });

    // Ctrl+Enter anywhere in the item, a passage included, presses the filled button.
    const onKeyDown = (event: ReactKeyboardEvent<HTMLElement>) => {
        if (!isGo(event.nativeEvent)) return;
        const article = event.currentTarget;
        if (article.querySelector('dialog[open]')) return;
        const button = article.querySelector<HTMLButtonElement | HTMLAnchorElement>(
            '.iarf-review-actions .iarf-review-button--primary',
        );
        if (!button || (button instanceof HTMLButtonElement && button.disabled)) return;
        event.preventDefault();
        button.click();
    };

    if (!state.ready) return <Loading />;
    if (state.error || !state.item)
        return (
            <Failure
                code={state.error || 'unknown'}
                onRetry={() => {
                    setState({ ready: false, error: null, item: null });
                    load().catch((error: unknown) =>
                        setState({ ready: true, error: codeOf(error), item: null }),
                    );
                }}
            />
        );

    const item = state.item;
    const can = item.can;
    const doubts = new Set(item.machine_checked?.doubts ?? []);
    const handedIn = item.flags.submitted ? item.handed_in : null;
    const reviewing = isReviewing(item);
    const editable = isEditable(item);
    const linked = item.opens === 'link';
    const elsewhere = linked ? webHref(item.open_url) : null;
    const queue: TranslationView = fromQueue(place)
        ? { name: 'queue', language, ...place }
        : { name: 'start', language };

    const changedPassages = (): IntentPassageInput[] =>
        item.passages
            .filter((passage) => changedHere(passage.key, editorsRef.current.get(passage.key)))
            .map((passage) => ({
                key: passage.key,
                fingerprint: passage.fingerprint,
                text: editorsRef.current.get(passage.key)?.value ?? '',
            }));

    /** Puts what was sent back on the page after the item is read again: nothing typed is lost. */
    function keep(sent: IntentPassageInput[], data: Record<string, unknown>, fresh: ReviewItem) {
        const keys = new Set(fresh.passages.map((passage) => passage.key));
        const byKey = new Map(refusedPassages(data).map((each) => [each.key, each]));
        const next: Record<string, Note> = {};
        const lost: { key: string; reason: string; kept: string }[] = [];
        for (const one of sent) {
            const answer = byKey.get(one.key);
            const target = answer?.placed ?? one.key;
            const format =
                fresh.passages.find((passage) => passage.key === target)?.format ?? 'plain';
            const text = keptText(format, answer?.text ?? one.text);
            // Under the passage: its reason where it has words, and always the text kept. The
            // provider echoes a conflict's text as `moved` even where it stays in place.
            const stayed = answer?.reason === 'moved' && target === one.key;
            const reason =
                answer && !stayed && KNOWN_REASONS.has(answer.reason) ? answer.reason : null;
            if (keys.has(target))
                next[target] = { reason, kept: text, error: reason !== null && reason !== 'moved' };
            else
                lost.push({
                    key: one.key,
                    reason: answer?.reason || 'unknown_passage',
                    kept: text,
                });
        }
        const sentKeys = new Set(sent.map((one) => one.key));
        setNotes((before) => ({ ...withoutSent(before, sent), ...next }));
        setUnplaced((before) => [...before.filter((each) => !sentKeys.has(each.key)), ...lost]);
        focusKeyRef.current = fresh.passages.find((passage) => next[passage.key])?.key ?? null;
    }

    /** After a publish or an accept, the open suggestions whose text went live are applied. */
    async function markApplied(sent: IntentPassageInput[], refused: ReadonlySet<string>) {
        if (!suggestionsOn) return;
        const keyOf = new Map(
            item.suggestions.map((suggestion) => [suggestion.id, suggestion.key]),
        );
        // A refused passage went live with nothing, whichever of its suggestions matched.
        const ids = appliedAfterPublish(item, sent, usedRef.current).filter(
            (id) => !refused.has(keyOf.get(id) ?? ''),
        );
        const outcomes = await Promise.allSettled(
            ids.map((id) => decide.mutateAsync({ id, body: decisionBody('applied') })),
        );
        if (outcomes.some((outcome) => outcome.status === 'rejected'))
            toast.error(__('Some suggestions could not be marked as applied.', 'iarf-network'));
    }

    /** Whether an editor holds text the act did not send for its passage: typed while the act was on its way. */
    const typedSince = (sent: IntentPassageInput[]) =>
        item.passages.some((passage) => {
            const element = editorsRef.current.get(passage.key);
            const sentText = sent.find((each) => each.key === passage.key)?.text;
            return changedHere(passage.key, element) && element?.value !== sentText;
        });

    /**
     * Sends one act. `then` is what follows success: `stay` (a save), `reload` (read the
     * item again here) or `next` (the next item in the same queue, else the queue).
     */
    async function act(body: IntentRequest, then: 'stay' | 'reload' | 'next') {
        const sent = body.passages ?? [];
        setBusy(true);
        setNotice(null);
        setLine(word('Saving…'));
        try {
            const answer = await intent.mutateAsync({ ref: item.ref, body });
            // A publication can leave passages out (subtitles changed meanwhile); their text stays in the form.
            const refused = answer.passages ?? [];
            const refusedKeys = new Set(refused.map((each) => each.key));
            const done = refused.length
                ? n(
                      'Published. %d passage was changed meanwhile and needs your decision.',
                      refused.length,
                  )
                : answer.result === 'queued'
                  ? SINGLE[
                        'Published. Your corrections will be applied as soon as the subtitle service is back online. You don’t need to do anything else. If someone changes a passage you corrected in the meantime, we’ll tell you and show you both.'
                    ]()
                  : (DONE[body.intent] ?? DONE.save!)();
            if (body.intent === 'publish' || body.intent === 'accept')
                await markApplied(sent, refusedKeys);
            setNotes((before) => withoutSent(before, sent));
            setUnplaced((before) =>
                before.filter((each) => !sent.some((one) => one.key === each.key)),
            );
            // Text typed while the save was on its way is not saved: it stays in its editor, unsaved.
            if (then === 'stay' || refused.length > 0 || typedSince(sent)) {
                for (const one of sent) {
                    if (refusedKeys.has(one.key)) continue;
                    const element = editorsRef.current.get(one.key);
                    if (element?.value === one.text) {
                        element.markClean();
                        usedBaseRef.current.delete(one.key);
                    } else if (element) {
                        // Compared with the text that was saved, so the text typed since counts as a change.
                        usedBaseRef.current.set(one.key, one.text);
                    }
                }
                const passages = item.passages.map((passage) => {
                    const one = sent.find((each) => each.key === passage.key);
                    return one && !refusedKeys.has(one.key)
                        ? { ...passage, working: one.text }
                        : passage;
                });
                setState({
                    ready: true,
                    error: null,
                    // An intent's answer has no text, and its next ignores the queue this
                    // item was opened from: both stay as read.
                    item: {
                        ...item,
                        ...answer.item,
                        passages,
                        suggestions: item.suggestions,
                        next: item.next,
                    },
                });
                setDirty(
                    new Set(
                        item.passages
                            .filter((passage) =>
                                changedHere(passage.key, editorsRef.current.get(passage.key)),
                            )
                            .map((passage) => passage.key),
                    ),
                );
                if (refused.length) {
                    const next: Record<string, Note> = {};
                    for (const each of refused) {
                        const target = each.placed ?? each.key;
                        if (item.passages.some((passage) => passage.key === target))
                            next[target] = { reason: each.reason, kept: null, error: true };
                    }
                    setNotes((before) => ({ ...before, ...next }));
                    focusKeyRef.current =
                        item.passages.find((passage) => next[passage.key])?.key ?? null;
                }
                setLine(done);
                refocusStatusRef.current = true;
                return;
            }
            if (then === 'next') {
                const next = item.next ?? answer.item.next;
                await go(next ? { name: 'item', language, ref: next.ref, ...place } : queue, {
                    status: done,
                    force: true,
                });
                return;
            }
            await load();
            setLine(done);
            refocusStatusRef.current = true;
        } catch (error) {
            const code = codeOf(error);
            const data = refusalData(error);
            setLine('');
            if (code === 'review_passages_invalid') {
                // Nothing was written: the text stays in the editors, each refusal under its passage.
                const next: Record<string, Note> = {};
                for (const refused of refusedPassages(data)) {
                    const target = refused.placed ?? refused.key;
                    if (item.passages.some((passage) => passage.key === target))
                        next[target] = { reason: refused.reason, kept: null, error: true };
                }
                setNotes((before) => ({ ...withoutSent(before, sent), ...next }));
                const first = item.passages.find((passage) => next[passage.key]);
                focusKeyRef.current = first ? first.key : null;
                if (!first) setNotice({ words: refusalWords('unknown') });
                return;
            }
            if (SIGNED_OUT.includes(code)) {
                setNotice({ words: word('Sign in to review translations.'), signIn: true });
                return;
            }
            if (
                [
                    'review_conflict',
                    'review_source_changed',
                    'review_person_version_present',
                    'review_state_invalid',
                ].includes(code)
            ) {
                try {
                    const fresh = await load();
                    keep(sent, data, fresh);
                } catch {
                    // The page keeps what it had; the notice says what happened.
                }
            }
            setNotice({ words: refusalWords(code) });
        } finally {
            setBusy(false);
        }
    }

    /** The suggestion is decided: its aside goes, the status line says so, focus moves on. */
    function dismissed(suggestion: Suggestion, words: string) {
        const siblings = suggestionsOf(item, suggestion.key);
        const next = siblings[siblings.findIndex((each) => each.id === suggestion.id) + 1];
        focusAfterRef.current = { next: next ?? null, key: suggestion.key };
        setState((before) =>
            before.item
                ? {
                      ...before,
                      item: {
                          ...before.item,
                          suggestions: before.item.suggestions.filter(
                              (each) => each.id !== suggestion.id,
                          ),
                          suggestion_count: Math.max(0, before.item.suggestion_count - 1),
                      },
                  }
                : before,
        );
        setDismissing(null);
        setLine(words);
    }

    /** "Dismiss" in its dialog: `declined`, with the note when one was written. */
    async function dismiss() {
        const suggestion = dismissing;
        if (!suggestion) return;
        setBusy(true);
        setDismissNotice(null);
        try {
            await decide.mutateAsync({
                id: suggestion.id,
                body: decisionBody('declined', dismissNote),
            });
            dismissed(suggestion, word('Dismissed.'));
        } catch (error) {
            const code = codeOf(error);
            const data = refusalData(error) as { suggestion?: Partial<Suggestion> };
            if (decisionSettled(code, data, 'declined')) dismissed(suggestion, word('Dismissed.'));
            else if (code === 'review_suggestion_decided')
                dismissed(suggestion, word('Someone changed it meanwhile'));
            else setDismissNotice(refusalWords(code));
        } finally {
            setBusy(false);
        }
    }

    /** Sending back, withdrawing and deleting the draft do not take typed corrections. */
    const mayLoseChanges = async () =>
        !changed ||
        (await confirmDialog({
            message: own.lose(),
            confirmLabel: own.discardChanges(),
            tone: 'danger',
        }));

    async function withdraw() {
        if (!(await mayLoseChanges())) return;
        const yes = await confirmDialog({
            message: word(
                'Take this translation off the site? Readers will see the English until it is published again.',
            ),
            confirmLabel: word('Withdraw from the site'),
            cancelLabel: word('Cancel'),
            tone: 'danger',
        });
        if (yes) await act(withdrawBody(intentBase(item)), 'reload');
    }

    async function discard() {
        if (!(await mayLoseChanges())) return;
        const yes = await confirmDialog({
            message: own.deleteDraftQuestion(),
            confirmLabel: own.deleteDraft(),
            cancelLabel: word('Cancel'),
            tone: 'danger',
        });
        if (yes) await act(discardBody(intentBase(item)), 'reload');
    }

    const base = intentBase(item);
    const run: Record<ItemAction, () => void> = {
        open: () => undefined,
        accept: () => void act(acceptBody(base, changedPassages()), 'next'),
        return: () => {
            void mayLoseChanges().then((yes) => yes && setReturning(true));
        },
        publish: () => void act(publishBody(base, changedPassages()), 'next'),
        submit: () => void act(submitBody(base, changedPassages()), 'next'),
        confirm: () => void act(markReviewedBody(base), 'next'),
        save: () => void act(saveBody(base, changedPassages()), 'stay'),
        suggest: () => setSuggesting(true),
        skip: () => {
            if (item.next) void go({ name: 'item', language, ref: item.next.ref, ...place });
        },
    };
    const words: Record<ItemAction, () => string> = {
        open: () => word('Open'),
        accept: () => word('Accept and publish'),
        return: () => word('Send back'),
        publish: () => word('Publish corrections'),
        submit: () => word('Hand in corrections'),
        confirm: () => word('Looks right'),
        save: () => word('Save for later'),
        suggest: () => word('Suggest a correction'),
        skip: () => word('Skip'),
    };
    const buttons = itemActions(item, changed).map(({ action, kind }) =>
        action === 'open' && elsewhere ? (
            <a
                key="open"
                className="iarf-review-button iarf-review-button--primary"
                href={elsewhere}
                aria-keyshortcuts="Control+Enter Meta+Enter"
            >
                {words.open()}
                <span className="iarf-review-sr"> {word('Opens another screen')}</span>
            </a>
        ) : (
            <Button
                key={action}
                ref={action === 'suggest' ? suggestButtonRef : undefined}
                kind={kind === 'default' ? undefined : kind}
                disabled={busy}
                aria-keyshortcuts={kind === 'primary' ? 'Control+Enter Meta+Enter' : undefined}
                onClick={run[action]}
            >
                {words[action]()}
            </Button>
        ),
    );

    const title = item.title || item.source_title;
    const handedBy = handedIn
        ? actor(handedIn.by, handedIn.via) || handedIn.worker || word('Translated by a model')
        : '';
    const mayDelete = can.discard && item.written_as !== null && !linked;
    const mayWithdraw = can.withdraw && item.live !== null && !linked;
    const more = waitingBeyond(item);

    return (
        // The keys are the passage editor's own; this only listens for Ctrl+Enter.
        <article
            className="iarf-review-item"
            lang={item.language}
            dir={item.dir}
            onKeyDown={onKeyDown}
        >
            <ViewLink className="iarf-review-item__back" to={queue} lang={ui}>
                {word('Back to the list')}
            </ViewLink>
            <header className="iarf-review-item__head" lang={ui}>
                <ViewTitle
                    as="h1"
                    size="page"
                    className="iarf-review-item__title"
                    lang={item.title ? item.language : 'en'}
                >
                    {title}
                </ViewTitle>
                {item.title && !sameText(item.title, item.source_title) && (
                    <p className="iarf-review-item__source" lang="en" dir="ltr">
                        {item.source_title}
                    </p>
                )}
                <Meta as="p">{itemFacts(item, suggestionsOn)}</Meta>
                {suggestionsOn && more > 0 && (
                    <p className="iarf-review-item__checked">{own.moreWaiting(more)}</p>
                )}
                {item.machine_checked?.note && (
                    <p className="iarf-review-item__checked">
                        {word(
                            'Checked by a second model on %1$s: %2$s',
                            day(item.machine_checked.at),
                            item.machine_checked.note,
                        )}
                    </p>
                )}
                <p className="iarf-review-item__links">
                    {webHref(item.urls.source) && (
                        <a href={webHref(item.urls.source) ?? undefined} lang="en">
                            {word('Open the English page')}
                        </a>
                    )}
                    {webHref(item.urls.translation) && (
                        <a href={webHref(item.urls.translation) ?? undefined}>
                            {word('Open the %s page', languageName(item.language))}
                        </a>
                    )}
                    {hasHistory && item.live && !linked && (
                        <ViewLink
                            to={{
                                name: 'versions',
                                language,
                                ref: item.ref,
                                version: null,
                                ...place,
                            }}
                        >
                            {word('Earlier versions')}
                        </ViewLink>
                    )}
                </p>
            </header>

            <div lang={ui}>
                {notice && (
                    <Notice kind="error">
                        <p>
                            {notice.words}
                            {notice.signIn && <SignInLink />}
                        </p>
                    </Notice>
                )}
                {unplaced.length > 0 && (
                    <Notice kind="error">
                        {unplaced.map((each) => (
                            <div key={`${each.reason}:${each.kept}`}>
                                <p>{reasonWords(each.reason)}</p>
                                <Kept text={each.kept} lang={item.language} dir={item.dir} />
                            </div>
                        ))}
                    </Notice>
                )}
                {linked && (
                    <Notice kind="info">
                        <p>{own.courseLine()}</p>
                    </Notice>
                )}
                {item.flags.source_changed && !linked && (
                    <Notice kind="warning">
                        <p>{word('The English changed since this was translated.')}</p>
                    </Notice>
                )}
                {handedIn && (
                    <Notice kind="info">
                        <p>{word('Handed in by %1$s on %2$s', handedBy, day(handedIn.at))}</p>
                        {handedIn.note && (
                            <p>
                                {tx(
                                    'Their note: %s',
                                    <span lang={item.language}>{handedIn.note}</span>,
                                )}
                            </p>
                        )}
                        {reviewing && <p>{word('Changes are marked against the live text.')}</p>}
                    </Notice>
                )}
                {!handedIn && item.returned && (
                    <Notice kind="info">
                        <p>
                            {word(
                                'Sent back by %1$s on %2$s',
                                actor(item.returned.by, item.returned.via),
                                day(item.returned.at),
                            )}
                        </p>
                        {item.returned.note && (
                            <p>
                                {tx(
                                    'Their note: %s',
                                    <span lang={item.language}>{item.returned.note}</span>,
                                )}
                            </p>
                        )}
                    </Notice>
                )}
            </div>

            {!linked && (
                <div className="iarf-review-passages">
                    <div className="iarf-review-passages__heads" aria-hidden="true">
                        <span lang="en">{word('English')}</span>
                        <span lang={item.language}>{ownName(item.language)}</span>
                    </div>
                    {item.passages.map((passage, index) => {
                        const id = `iarf-translations-passage-${index}`;
                        const sourceId = `${id}-source`;
                        const noteId = `${id}-note`;
                        const kept = notes[passage.key];
                        const doubted = doubts.has(passage.key);
                        const isChanged = dirty.has(passage.key);
                        const compare =
                            reviewing &&
                            !opened.has(passage.key) &&
                            passage.working !== null &&
                            passage.live !== null &&
                            passage.working !== passage.live;
                        const classes = ['iarf-review-passage'];
                        if (isChanged) classes.push('iarf-review-passage--changed');
                        if (doubted) classes.push('iarf-review-passage--doubted');
                        const describedBy = [sourceId, kept ? noteId : '']
                            .filter(Boolean)
                            .join(' ');
                        const openCompare = () => {
                            focusKeyRef.current = passage.key;
                            setOpened((before) => new Set(before).add(passage.key));
                        };
                        return (
                            <section
                                key={passage.key}
                                className={classes.join(' ')}
                                aria-labelledby={id}
                            >
                                <Heading
                                    as="h2"
                                    size="widget"
                                    weight="bold"
                                    className="iarf-review-passage__label"
                                    id={id}
                                    lang={ui}
                                >
                                    {passage.label}
                                    {passage.context && (
                                        <span className="iarf-review-passage__context">
                                            {passage.context}
                                        </span>
                                    )}
                                    {isChanged && (
                                        <span className="iarf-review-passage__changed">
                                            {word('Changed')}
                                        </span>
                                    )}
                                </Heading>
                                <div
                                    className="iarf-review-passage__source"
                                    id={sourceId}
                                    lang="en"
                                >
                                    <span className="iarf-review-passage__lead" lang={ui}>
                                        {word('English')}
                                    </span>
                                    <PassageEditor
                                        key={`${generation}-source`}
                                        passage={passage}
                                        value={passage.source}
                                        lang="en"
                                        dir="ltr"
                                        readOnly
                                    />
                                </div>
                                <div className="iarf-review-passage__target">
                                    <span
                                        className="iarf-review-passage__lead"
                                        lang={item.language}
                                    >
                                        {ownName(item.language)}
                                    </span>
                                    {compare ? (
                                        <div className="iarf-translations-compare">
                                            <PassageEditor
                                                key={`${generation}-compare`}
                                                passage={passage}
                                                value={passage.working ?? ''}
                                                compare={passage.live}
                                                lang={item.language}
                                                dir={item.dir}
                                                readOnly
                                            />
                                            <button
                                                type="button"
                                                id={`${id}-edit`}
                                                className="iarf-review-button iarf-translations-compare__edit"
                                                onClick={openCompare}
                                            >
                                                {__('Edit', 'iarf-network')}
                                            </button>
                                        </div>
                                    ) : (
                                        <PassageEditor
                                            key={`${generation}-target`}
                                            passage={passage}
                                            value={baseline(passage)}
                                            lang={item.language}
                                            dir={item.dir}
                                            readOnly={!editable}
                                            placeholder={word('Not translated yet.')}
                                            describedBy={describedBy}
                                            onInput={onInput(passage.key)}
                                            register={(element) => {
                                                if (element)
                                                    editorsRef.current.set(passage.key, element);
                                                else editorsRef.current.delete(passage.key);
                                            }}
                                        />
                                    )}
                                    {reviewing &&
                                        opened.has(passage.key) &&
                                        !isChanged &&
                                        passage.working !== null &&
                                        passage.live !== null &&
                                        passage.working !== passage.live && (
                                            <button
                                                type="button"
                                                className="iarf-review-button iarf-translations-compare__back"
                                                onClick={() => {
                                                    setOpened((before) => {
                                                        const next = new Set(before);
                                                        next.delete(passage.key);
                                                        return next;
                                                    });
                                                    // The comparison is back once the render lands; its Edit button takes focus.
                                                    window.setTimeout(
                                                        () =>
                                                            document
                                                                .getElementById(`${id}-edit`)
                                                                ?.focus(),
                                                        0,
                                                    );
                                                }}
                                            >
                                                {__('Show the comparison', 'iarf-network')}
                                            </button>
                                        )}
                                </div>
                                {passage.source_changed && (
                                    <p className="iarf-review-passage__note" lang={ui}>
                                        {word('The English of this passage changed.')}
                                    </p>
                                )}
                                {doubted && (
                                    <p className="iarf-review-passage__note" lang={ui}>
                                        {word('A second model doubted this passage.')}
                                    </p>
                                )}
                                {kept && (
                                    <div lang={ui}>
                                        {(kept.reason || kept.error) && (
                                            <p
                                                className="iarf-review-passage__note iarf-review-passage__note--error"
                                                id={noteId}
                                                role="alert"
                                            >
                                                {reasonWords(kept.reason, passage)}
                                            </p>
                                        )}
                                        {kept.kept !== null && (
                                            <Kept
                                                text={kept.kept}
                                                lang={item.language}
                                                dir={item.dir}
                                            />
                                        )}
                                    </div>
                                )}
                                {suggestionsOn &&
                                    suggestionsOf(item, passage.key).map((suggestion) => (
                                        <SuggestionAside
                                            key={suggestion.id}
                                            item={item}
                                            passage={passage}
                                            suggestion={suggestion}
                                            generation={generation}
                                            ui={ui}
                                            mayUse={editable && can.save}
                                            mayDecide={can.publish || can.accept}
                                            busy={busy}
                                            onUse={loadSuggestion}
                                            onDismiss={(chosen) => {
                                                setDismissNote('');
                                                setDismissNotice(null);
                                                setDismissing(chosen);
                                            }}
                                        />
                                    ))}
                            </section>
                        );
                    })}
                </div>
            )}

            {(mayWithdraw || mayDelete) && (
                <p className="iarf-review-item__links iarf-translations-withdraw" lang={ui}>
                    {mayDelete && (
                        <Button kind="quiet" disabled={busy} onClick={() => void discard()}>
                            {own.deleteDraft()}
                        </Button>
                    )}
                    {mayWithdraw && (
                        <Button kind="quiet" disabled={busy} onClick={() => void withdraw()}>
                            {word('Withdraw from the site')}
                        </Button>
                    )}
                </p>
            )}

            {buttons.length > 0 && (
                <div className="iarf-review-actions" lang={ui}>
                    <p ref={statusRef} tabIndex={-1} className="iarf-review-status">
                        <span role="status">{line}</span>
                    </p>
                    <div className="iarf-review-actions__buttons">{buttons}</div>
                </div>
            )}
            {buttons.length === 0 && line && (
                <p ref={statusRef} tabIndex={-1} className="iarf-review-status" lang={ui}>
                    <span role="status">{line}</span>
                </p>
            )}

            <ReviewDialog
                open={returning}
                title={word('Send back')}
                lang={ui}
                onClose={() => setReturning(false)}
                buttons={
                    <>
                        <Button onClick={() => setReturning(false)}>{word('Cancel')}</Button>
                        <Button
                            kind="primary"
                            disabled={busy || !returnNote.trim()}
                            onClick={() => {
                                setReturning(false);
                                void act(returnBody(base, returnNote), 'next');
                            }}
                        >
                            {word('Send back')}
                        </Button>
                    </>
                }
            >
                <label className="iarf-review-label" htmlFor="iarf-translations-return-note">
                    {word('What should be changed?')}
                </label>
                <textarea
                    id="iarf-translations-return-note"
                    className="iarf-review-textarea"
                    maxLength={2000}
                    rows={4}
                    dir="auto"
                    value={returnNote}
                    onChange={(event) => setReturnNote(event.target.value)}
                />
            </ReviewDialog>

            <ReviewDialog
                open={dismissing !== null}
                title={word('Dismiss this suggestion?')}
                lang={ui}
                onClose={() => setDismissing(null)}
                buttons={
                    <>
                        <Button onClick={() => setDismissing(null)}>{word('Cancel')}</Button>
                        <Button kind="primary" disabled={busy} onClick={() => void dismiss()}>
                            {word('Dismiss')}
                        </Button>
                    </>
                }
            >
                {dismissing && <p className="iarf-review-suggestion__by">{byLine(dismissing)}</p>}
                {dismissNotice && (
                    <Notice kind="error">
                        <p>{dismissNotice}</p>
                    </Notice>
                )}
                <label className="iarf-review-label" htmlFor="iarf-translations-dismiss-note">
                    {word('Note (optional)')}
                </label>
                <textarea
                    id="iarf-translations-dismiss-note"
                    className="iarf-review-textarea"
                    maxLength={2000}
                    rows={4}
                    dir="auto"
                    value={dismissNote}
                    onChange={(event) => setDismissNote(event.target.value)}
                />
            </ReviewDialog>

            {suggesting && (
                <Suspense fallback={null}>
                    <SuggestCorrection
                        itemRef={item.ref}
                        language={item.language}
                        onClose={() => {
                            setSuggesting(false);
                            suggestButtonRef.current?.focus();
                        }}
                    />
                </Suspense>
            )}
        </article>
    );
}
