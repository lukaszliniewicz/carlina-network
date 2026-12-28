/**
 * Earlier versions (contract section 7.5; anatomy 3.5): how each went live, one version's
 * text beside the English, and restoring one as a draft to check and publish.
 */
import { useState } from 'react';
import { Heading } from '@/shared/components/ui';
import { confirmDialog } from '@/shared/feedback';
import { useReview } from './context';
import {
    useTranslationHistory,
    useTranslationItem,
    useTranslationRestore,
    useTranslationVersion,
} from './hooks';
import { PassageEditor } from './PassageEditor';
import { Button, Failure, Loading, Meta, Notice, ViewLink, ViewTitle } from './parts';
import { codeOf } from './util';
import { versionByline } from './facts';
import type { QueuePlace } from './route';
import type { HistoryVersion, ReviewItem } from './types';
import { failureWords, fullDay, interfaceLang, own, ownName, word } from './words';

const facts = (version: HistoryVersion) => [
    versionByline(version),
    version.machine_checked ? word('Checked by a second model') : null,
    version.current ? word('Live now') : null,
];

interface Where {
    language: string;
    itemRef: string;
    place: QueuePlace;
}

/** Restoring a version: it becomes the draft, and the item opens to check and publish it. */
function useRestore({ language, itemRef, place }: Where) {
    const { go } = useReview();
    const restore = useTranslationRestore();
    const [line, setLine] = useState('');
    const run = async (head: ReviewItem, version: number) => {
        if (
            (head.flags.has_draft || head.flags.submitted) &&
            !(await confirmDialog({
                message: own.replaceDraft(),
                confirmLabel: word('Restore this version'),
                cancelLabel: word('Cancel'),
            }))
        )
            return;
        setLine(word('Saving…'));
        try {
            await restore.mutateAsync({
                ref: itemRef,
                version,
                body: { language, revision: head.revision },
            });
            await go(
                { name: 'item', language, ref: itemRef, ...place },
                { status: word('Restored. Check it and publish it.'), force: true },
            );
        } catch (error) {
            setLine(failureWords(codeOf(error)));
        }
    };
    return { run, line, busy: restore.isPending };
}

export function ReviewVersions({ language, itemRef, place }: Where) {
    const head = useTranslationItem(itemRef, { language, passages: 'all' });
    const history = useTranslationHistory(itemRef, language);
    const restore = useRestore({ language, itemRef, place });
    if (head.isPending || history.isPending) return <Loading />;
    if (head.error || history.error || !head.data || !history.data)
        return (
            <Failure
                code={codeOf(head.error || history.error)}
                onRetry={() => {
                    void head.refetch();
                    void history.refetch();
                }}
            />
        );
    const item = head.data;
    const title = item.title || item.source_title;
    const versions = history.data.versions;
    return (
        <>
            <p className="iarf-translations-back">
                <ViewLink
                    className="iarf-review-item__back"
                    to={{ name: 'item', language, ref: itemRef, ...place }}
                >
                    {word('Back to %s', title)}
                </ViewLink>
            </p>
            <header className="iarf-review__header">
                <ViewTitle as="h1" size="page" className="iarf-review__title">
                    {word('Earlier versions')}
                </ViewTitle>
                <p className="iarf-review__role" lang={item.title ? item.language : 'en'}>
                    {title}
                </p>
            </header>
            {restore.line && (
                <p className="iarf-review-status" role="status">
                    {restore.line}
                </p>
            )}
            {versions.length > 0 ? (
                <ul className="iarf-review-list">
                    {versions.map((version) => (
                        <li key={version.id} className="iarf-review-row">
                            <div className="iarf-review-row__text">
                                <span className="iarf-review-row__title">
                                    {word('Published %s', fullDay(version.published_at))}
                                </span>
                                <Meta>{facts(version)}</Meta>
                            </div>
                            <div className="iarf-review-row__action">
                                <ViewLink
                                    className="iarf-review-button"
                                    to={{
                                        name: 'versions',
                                        language,
                                        ref: itemRef,
                                        version: version.id,
                                        ...place,
                                    }}
                                >
                                    {word('Show this version')}
                                </ViewLink>
                                {!version.current && item.can.restore && (
                                    <Button
                                        disabled={restore.busy}
                                        onClick={() => void restore.run(item, version.id)}
                                    >
                                        {word('Restore this version')}
                                    </Button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="iarf-review-empty">{word('Nothing here.')}</p>
            )}
        </>
    );
}

export function ReviewVersion({ language, itemRef, place, id }: Where & { id: number }) {
    const ui = interfaceLang();
    const head = useTranslationItem(itemRef, { language, passages: 'all' });
    const shown = useTranslationVersion(itemRef, id, language);
    const restore = useRestore({ language, itemRef, place });
    if (head.isPending || shown.isPending) return <Loading />;
    if (head.error || shown.error || !head.data || !shown.data)
        return (
            <Failure
                code={codeOf(head.error || shown.error)}
                onRetry={() => {
                    void head.refetch();
                    void shown.refetch();
                }}
            />
        );
    const item = head.data;
    const version = shown.data.version;
    const english = new Map(item.passages.map((passage) => [passage.key, passage]));
    const restorable = !version.current && item.can.restore;
    return (
        <article className="iarf-review-item" lang={item.language} dir={item.dir}>
            <ViewLink
                className="iarf-review-item__back"
                to={{ name: 'versions', language, ref: itemRef, version: null, ...place }}
                lang={ui}
            >
                {word('Back to %s', word('Earlier versions'))}
            </ViewLink>
            <header className="iarf-review-item__head" lang={ui}>
                <ViewTitle as="h1" size="page" className="iarf-review-item__title">
                    {word('Published %s', fullDay(version.published_at))}
                </ViewTitle>
                <p className="iarf-review-item__source" lang={item.title ? item.language : 'en'}>
                    {item.title || item.source_title}
                </p>
                <Meta as="p">{facts(version)}</Meta>
            </header>
            {version.source_hash !== item.source_hash && (
                <Notice kind="info">
                    <p lang={ui}>{word('The English changed since this was translated.')}</p>
                </Notice>
            )}
            <div className="iarf-review-passages">
                <div className="iarf-review-passages__heads" aria-hidden="true">
                    <span lang="en">{word('English')}</span>
                    <span lang={item.language}>{ownName(item.language)}</span>
                </div>
                {version.passages.map((passage, index) => {
                    const source = english.get(passage.key);
                    const labelId = `iarf-translations-version-passage-${index}`;
                    // Its own tags are the frame, so an older layout of the English shows as it was.
                    const frame = {
                        format: passage.format,
                        label: passage.label,
                        source: passage.text,
                        line_breaks: null,
                    };
                    return (
                        <section
                            key={passage.key}
                            className="iarf-review-passage"
                            aria-labelledby={labelId}
                        >
                            <Heading
                                as="h2"
                                size="widget"
                                weight="bold"
                                className="iarf-review-passage__label"
                                id={labelId}
                                lang={ui}
                            >
                                {passage.label}
                            </Heading>
                            <div className="iarf-review-passage__source" lang="en">
                                <span className="iarf-review-passage__lead" lang={ui}>
                                    {word('English')}
                                </span>
                                {source && (
                                    <PassageEditor
                                        passage={source}
                                        value={source.source}
                                        lang="en"
                                        dir="ltr"
                                        readOnly
                                    />
                                )}
                            </div>
                            <div className="iarf-review-passage__target">
                                <span className="iarf-review-passage__lead" lang={item.language}>
                                    {ownName(item.language)}
                                </span>
                                <PassageEditor
                                    passage={frame}
                                    value={passage.text}
                                    lang={item.language}
                                    dir={item.dir}
                                    readOnly
                                />
                            </div>
                            {!source && (
                                <p className="iarf-review-passage__note" lang={ui}>
                                    {word('This passage is no longer in the English.')}
                                </p>
                            )}
                        </section>
                    );
                })}
            </div>
            {restorable && (
                <div className="iarf-review-actions" lang={ui}>
                    <p className="iarf-review-status">
                        <span role="status">{restore.line}</span>
                    </p>
                    <div className="iarf-review-actions__buttons">
                        <Button
                            kind="primary"
                            disabled={restore.busy}
                            onClick={() => void restore.run(item, version.id)}
                        >
                            {word('Restore this version')}
                        </Button>
                    </div>
                </div>
            )}
        </article>
    );
}
