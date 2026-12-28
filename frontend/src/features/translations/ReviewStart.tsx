/**
 * The start (anatomy 7.1, a product without assignments): "Everything in %s" with the
 * filters and one row per kind, with what is left and what is done in words.
 */
import type { ReactNode } from 'react';
import { useReview } from './context';
import { addCounts, entryFor } from './logic';
import { Filters, LanguageTabs, Meta, ViewLink, ViewTitle } from './parts';
import { countWords } from './facts';
import type { TranslationView } from './route';
import type { SummaryLanguage } from './types';
import { languageName, own, word } from './words';

/** The role sentence under the language tabs, from the summary's role. */
function roleLine(role: SummaryLanguage['role'], language: string): string {
    if (role === 'staff') return word('As staff, you can do everything an editor can.');
    if (role === 'editor') return word('You are an editor for %s.', languageName(language));
    return word('You are a reviewer for %s.', languageName(language));
}

/** The page's header (anatomy 3.1): its h1, the language tabs and the role line. */
export function ReviewHeader({
    language,
    viewFor,
    children,
}: {
    language: string;
    viewFor: (language: string) => TranslationView;
    children?: ReactNode;
}) {
    const { summary } = useReview();
    const entry = entryFor(summary, language);
    return (
        <header className="iarf-review__header">
            <ViewTitle as="h1" size="page" className="iarf-review__title" takesFocus={false}>
                {word('Translations')}
            </ViewTitle>
            <LanguageTabs
                languages={summary.languages.map((each) => each.language)}
                current={language}
                viewFor={viewFor}
            />
            {entry && <p className="iarf-review__role">{roleLine(entry.role, language)}</p>}
            {children}
        </header>
    );
}

export function ReviewStart({ language }: { language: string }) {
    const { summary, status } = useReview();
    const entry = entryFor(summary, language);
    if (!entry) return null;
    const suggestions = summary.features.includes('suggestions');
    const totals = addCounts(entry.kinds);
    const titleId = 'iarf-translations-everything';
    return (
        <>
            <ReviewHeader
                language={language}
                viewFor={(tag) => ({ name: 'start', language: tag })}
            />
            {status && (
                <p className="iarf-review-status" role="status">
                    {status}
                </p>
            )}
            <section className="iarf-review-section" aria-labelledby={titleId}>
                <ViewTitle className="iarf-review-section__title" id={titleId}>
                    {word('Everything in %s', languageName(language))}
                </ViewTitle>
                <Filters
                    counts={totals}
                    current={null}
                    suggestions={suggestions}
                    viewFor={(filter) => ({
                        name: 'queue',
                        language,
                        kind: null,
                        filter,
                        q: '',
                        page: 1,
                    })}
                />
                {entry.kinds.length > 0 ? (
                    <ul className="iarf-review-list">
                        {entry.kinds.map((kind) => (
                            <li key={kind.kind} className="iarf-review-row">
                                <div className="iarf-review-row__text">
                                    <ViewLink
                                        className="iarf-review-row__title"
                                        to={{
                                            name: 'queue',
                                            language,
                                            kind: kind.kind,
                                            filter: kind.counts.to_review ? 'to_review' : null,
                                            q: '',
                                            page: 1,
                                        }}
                                    >
                                        {kind.label}
                                    </ViewLink>
                                    <Meta>{countWords(kind.counts, kind.total, suggestions)}</Meta>
                                    {kind.opens === 'link' && (
                                        <span className="iarf-review-row__meta">
                                            {own.courseLine()}
                                        </span>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="iarf-review-empty">{word('Nothing here.')}</p>
                )}
            </section>
        </>
    );
}
