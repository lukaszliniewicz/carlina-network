/**
 * One page of the queue (anatomy 3.2 to 3.4 and 3.7): the provider's filters as words with
 * their counts, the search, rows of text, paging, and, for staff and editors, "Looks
 * right" for several rows. Course and session rows are read and open the course workspace.
 */
import { useEffect, useState } from 'react';
import { useReview } from './context';
import { useTranslationConfirm, useTranslationItems } from './hooks';
import { addCounts, confirmable, entryFor, pageToGoTo } from './logic';
import {
    Button,
    Failure,
    Filters,
    Loading,
    Meta,
    Notice,
    Pager,
    ViewLink,
    ViewTitle,
} from './parts';
import { codeOf, sameText, webHref } from './util';
import { itemFacts } from './facts';
import type { QueuePlace, TranslationView } from './route';
import { ReviewHeader } from './ReviewStart';
import type { ConfirmResponse } from './types';
import { failureWords, languageName, n, own, word } from './words';

const PER_PAGE = 25;
/** The queues that hold work still to do: empty, they say there is nothing left. */
const WORK = ['to_review', 'source_changed', 'missing', 'submitted'];

type ConfirmResult = ConfirmResponse['results'][number];

/** A row's result after "Looks right" on several rows. */
const resultWords = (result: ConfirmResult) =>
    'result' in result ? word('Confirmed') : failureWords(result.error?.code || '');

export function ReviewQueue({ language, place }: { language: string; place: QueuePlace }) {
    const { summary, status, go } = useReview();
    const entry = entryFor(summary, language);
    const list = useTranslationItems({
        language,
        ...(place.filter && place.filter !== 'all' ? { filter: place.filter } : {}),
        ...(place.kind ? { kind: place.kind } : {}),
        ...(place.q ? { search: place.q } : {}),
        page: place.page,
        per_page: PER_PAGE,
    });
    const confirm = useTranslationConfirm();
    const [search, setSearch] = useState(place.q);
    const [selected, setSelected] = useState<Set<string>>(() => new Set());
    const [results, setResults] = useState<Record<string, ConfirmResult>>({});
    const [line, setLine] = useState(status);
    // A page emptied by confirming its last rows, while earlier pages still hold items, moves to the last page.
    const target = list.isSuccess
        ? pageToGoTo(list.data?.total ?? 0, list.data?.items.length ?? 0, place.page, PER_PAGE)
        : null;
    const { kind: placeKind, filter: placeFilter, q: placeQuery } = place;
    useEffect(() => {
        if (target !== null)
            void go({
                name: 'queue',
                language,
                kind: placeKind,
                filter: placeFilter,
                q: placeQuery,
                page: target,
            });
    }, [target, placeKind, placeFilter, placeQuery, language, go]);

    if (!entry) return <Failure code="review_forbidden" />;
    const kind = place.kind ? entry.kinds.find((each) => each.kind === place.kind) : null;
    if (place.kind && !kind) return <Failure code="review_forbidden" />;
    const counts = addCounts(kind ? [kind] : entry.kinds);
    const suggestions = summary.features.includes('suggestions');
    const filter = place.filter ?? 'all';
    const canTick = entry.role === 'staff' || entry.role === 'editor';
    const items = list.data?.items ?? [];
    const tickable = canTick
        ? items.filter((row) => confirmable(row) && !results[row.ref]).map((row) => row.ref)
        : [];
    const pages = Math.max(1, Math.ceil((list.data?.total ?? 0) / PER_PAGE));
    const here = (changes: Partial<QueuePlace>): TranslationView => ({
        name: 'queue',
        language,
        ...place,
        ...changes,
    });
    const titleId = 'iarf-translations-queue';

    const toggle = (ref: string) =>
        setSelected((before) => {
            const next = new Set(before);
            if (next.has(ref)) next.delete(ref);
            else next.add(ref);
            return next;
        });

    async function confirmSelected() {
        const chosen = items.filter((row) => selected.has(row.ref));
        if (!chosen.length) return;
        setLine(word('Saving…'));
        try {
            const answer = await confirm.mutateAsync({
                language,
                items: chosen.map((row) => ({ ref: row.ref, revision: row.revision })),
            });
            const byRef: Record<string, ConfirmResult> = {};
            for (const result of answer.results) byRef[result.ref] = result;
            setResults(byRef);
            setSelected(new Set());
            const done = answer.results.filter((each) => 'result' in each).length;
            setLine(done ? word('Marked as right.') : '');
        } catch (error) {
            setLine(failureWords(codeOf(error)));
        }
    }

    const rows = items.map((row) => {
        const result = results[row.ref];
        const label = row.title || row.source_title;
        const linked = row.opens === 'link';
        const open = linked ? webHref(row.open_url) : null;
        const selectId = `iarf-translations-select-${row.ref}`;
        return (
            <li key={row.ref} className="iarf-review-row">
                {tickable.length > 0 && !tickable.includes(row.ref) && (
                    <span className="iarf-review-row__check" aria-hidden="true" />
                )}
                {tickable.includes(row.ref) && (
                    <label className="iarf-review-row__check" htmlFor={selectId}>
                        <input
                            id={selectId}
                            type="checkbox"
                            className="iarf-review-row__select"
                            checked={selected.has(row.ref)}
                            onChange={() => toggle(row.ref)}
                        />
                        <span className="iarf-review-sr">{word('Select %s', label)}</span>
                    </label>
                )}
                <div className="iarf-review-row__text">
                    {linked ? (
                        <span className="iarf-review-row__title" lang={row.title ? language : 'en'}>
                            {label}
                        </span>
                    ) : (
                        <ViewLink
                            className="iarf-review-row__title"
                            to={{ name: 'item', language, ref: row.ref, ...place }}
                            lang={row.title ? language : 'en'}
                        >
                            {label}
                        </ViewLink>
                    )}
                    {row.title && !sameText(row.title, row.source_title) && (
                        <span className="iarf-review-row__source" lang="en">
                            <span className="iarf-review-sr">{word('English title')}: </span>
                            {row.source_title}
                        </span>
                    )}
                    <Meta>
                        {[
                            kind ? null : (
                                <span key="kind">
                                    {entry.kinds.find((each) => each.kind === row.kind)?.label ??
                                        row.kind}
                                </span>
                            ),
                            ...itemFacts(row, suggestions),
                            result ? (
                                <span
                                    key="result"
                                    className={`iarf-review-result iarf-review-result--${'result' in result ? 'confirmed' : 'refused'}`}
                                >
                                    {resultWords(result)}
                                </span>
                            ) : null,
                        ]}
                    </Meta>
                    {linked && <span className="iarf-review-row__meta">{own.courseLine()}</span>}
                </div>
                {open && (
                    <div className="iarf-review-row__action">
                        <a className="iarf-review-button" href={open}>
                            {word('Open')}
                            <span className="iarf-review-sr"> {word('Opens another screen')}</span>
                        </a>
                    </div>
                )}
            </li>
        );
    });

    const errorCode = list.error ? codeOf(list.error) : null;
    return (
        <>
            <p className="iarf-translations-back">
                <ViewLink className="iarf-review-item__back" to={{ name: 'start', language }}>
                    {word('Back to %s', word('Translations'))}
                </ViewLink>
            </p>
            <ReviewHeader
                language={language}
                viewFor={(tag) => ({ name: 'queue', language: tag, ...place, page: 1 })}
            />
            <section className="iarf-review-section" aria-labelledby={titleId}>
                <ViewTitle className="iarf-review-section__title" id={titleId}>
                    {kind ? kind.label : word('Everything in %s', languageName(language))}
                </ViewTitle>
                <Filters
                    counts={counts}
                    current={filter}
                    suggestions={suggestions}
                    viewFor={(next) => here({ filter: next, page: 1 })}
                />
                <form
                    className="iarf-review-search"
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void go(here({ q: search.trim().slice(0, 100), page: 1 }));
                    }}
                >
                    <label className="iarf-review-sr" htmlFor="iarf-translations-search">
                        {word('Search titles')}
                    </label>
                    <input
                        className="iarf-review-input"
                        id="iarf-translations-search"
                        type="search"
                        maxLength={100}
                        placeholder={word('Search titles')}
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                    />
                    <button type="submit" className="iarf-review-button">
                        {word('Search')}
                    </button>
                </form>
                {line && !selected.size && (
                    <p className="iarf-review-status" role="status">
                        {line}
                    </p>
                )}
                <div
                    className="iarf-review-bulk"
                    role="region"
                    aria-label={word('Selected')}
                    hidden={!selected.size}
                >
                    <p className="iarf-review-status" aria-live="polite">
                        {n('%d selected', selected.size)}
                    </p>
                    <div className="iarf-review-bulk__buttons">
                        <Button
                            kind="primary"
                            disabled={confirm.isPending}
                            onClick={() => void confirmSelected()}
                        >
                            {word('Looks right')}
                        </Button>
                        <Button kind="quiet" onClick={() => setSelected(new Set())}>
                            {word('Clear selection')}
                        </Button>
                    </div>
                </div>
                {list.isPending && <Loading />}
                {errorCode && (
                    <>
                        <Notice kind="error">
                            <p>
                                {errorCode === 'unknown'
                                    ? own.loadFailed()
                                    : failureWords(errorCode)}
                            </p>
                        </Notice>
                        <p>
                            <Button onClick={() => void list.refetch()}>{word('Try again')}</Button>
                        </p>
                    </>
                )}
                {list.isSuccess && !rows.length && (
                    <p className="iarf-review-empty">
                        {place.q
                            ? word('Nothing matches your search.')
                            : WORK.includes(filter)
                              ? word('Nothing left to review.')
                              : word('Nothing here.')}
                    </p>
                )}
                {rows.length > 0 && <ul className="iarf-review-list">{rows}</ul>}
                {list.isSuccess && (
                    <Pager page={place.page} pages={pages} viewFor={(page) => here({ page })} />
                )}
            </section>
        </>
    );
}
