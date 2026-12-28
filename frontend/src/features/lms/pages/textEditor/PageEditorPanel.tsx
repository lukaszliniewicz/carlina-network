import { useId, useMemo, useState } from 'react';
import Icon from '@/shared/components/Icon';
import { holdEmbeds } from '@/shared/security/heldEmbeds';
import { sanitizePageHtml } from '@/shared/security/sanitizePageHtml';
import { addQuoteHeadings } from '@/shared/components/quoteHeading';
import { __, _n, sprintf } from '@/shared/i18n/wordpress';
import { readingTimeLabel } from '../CourseView/texts/courseTexts';
import type { EditorOutlineEntry } from './textEditorValues';

export interface PanelCheck {
    code: string;
    message: string;
    anchor?: string;
}

/** The server's English check messages, said in the interface's language where it knows them. */
const checkMessage = (check: PanelCheck): string => {
    switch (check.code) {
        case 'heading_level_skipped':
            return __('A heading skips a level.', 'iarf-network');
        case 'empty_heading':
            return __('A heading has no text.', 'iarf-network');
        case 'material_not_attached':
            return __(
                'A material reference points to a material this session and course do not have.',
                'iarf-network',
            );
        case 'seek_without_recording':
            return __(
                'The text links to recording times, but the session has no recording.',
                'iarf-network',
            );
        case 'translation_headings_differ':
            return __(
                'The translation has a different number of headings from the source.',
                'iarf-network',
            );
        case 'translation_sent_for_review':
            return __(
                'This translation was ready, so your change has sent it back for review. Learners will not see it until an approver for this language marks it ready.',
                'iarf-network',
            );
        default:
            return check.message;
    }
};

/**
 * The editor's side panel (lessons plan 6.7): the outline (click to jump; skipped levels
 * flagged), the server's checks from the last save, word count and reading time, and whether
 * the draft differs from what learners see. A translation also has the source beside it, first.
 */
export default function PageEditorPanel({
    outline,
    onJump,
    checks,
    checksCurrent,
    onCheckJump,
    wordCount,
    readingMinutes,
    differsFromPublished,
    source = null,
}: {
    outline: EditorOutlineEntry[];
    onJump: (pos: number) => void;
    /** Null until the server has looked at the text. */
    checks: PanelCheck[] | null;
    /** False when the text has changed since the checks were made. */
    checksCurrent: boolean;
    onCheckJump: (check: PanelCheck) => void;
    wordCount: number;
    readingMinutes: number;
    differsFromPublished: boolean | null;
    /** The text being translated, read-only. */
    source?: { title: string; body: string } | null;
}) {
    const [tab, setTab] = useState<'source' | 'outline' | 'checks'>(source ? 'source' : 'outline');
    const sourceHtml = useMemo(
        () => (source ? holdEmbeds(addQuoteHeadings(sanitizePageHtml(source.body))) : ''),
        [source],
    );
    const sourceTabId = useId();
    const outlineTabId = useId();
    const checksTabId = useId();
    const panelId = useId();
    const checkCount = checks?.length ?? 0;
    const tabClass = (active: boolean) =>
        `flex-1 rounded-md px-3 py-1.5 text-sm font-semibold ${active ? 'bg-white text-slate-950 shadow-sm' : 'text-slate-600 hover:text-slate-900'}`;

    return (
        <div className="iarf-text-editor-panel flex h-full min-h-0 flex-col">
            <div
                role="tablist"
                aria-label={__('Text details', 'iarf-network')}
                className="m-3 flex gap-1 rounded-lg bg-slate-100 p-1"
            >
                {source && (
                    <button
                        type="button"
                        role="tab"
                        id={sourceTabId}
                        aria-selected={tab === 'source'}
                        aria-controls={panelId}
                        className={tabClass(tab === 'source')}
                        onClick={() => setTab('source')}
                    >
                        {__('Source', 'iarf-network')}
                    </button>
                )}
                <button
                    type="button"
                    role="tab"
                    id={outlineTabId}
                    aria-selected={tab === 'outline'}
                    aria-controls={panelId}
                    className={tabClass(tab === 'outline')}
                    onClick={() => setTab('outline')}
                >
                    {__('Outline', 'iarf-network')}
                </button>
                <button
                    type="button"
                    role="tab"
                    id={checksTabId}
                    aria-selected={tab === 'checks'}
                    aria-controls={panelId}
                    className={tabClass(tab === 'checks')}
                    onClick={() => setTab('checks')}
                >
                    {checkCount > 0
                        ? sprintf(
                              /* translators: %d: number of checks that found something. */
                              __('Checks (%d)', 'iarf-network'),
                              checkCount,
                          )
                        : __('Checks', 'iarf-network')}
                </button>
            </div>
            <div
                id={panelId}
                role="tabpanel"
                aria-labelledby={
                    tab === 'source' ? sourceTabId : tab === 'outline' ? outlineTabId : checksTabId
                }
                className="min-h-0 flex-1 overflow-y-auto px-3 pb-3"
            >
                {tab === 'source' && source ? (
                    <div className="px-2">
                        <p className="m-0 font-semibold text-slate-950">{source.title}</p>
                        <div
                            className="course-text-body prose iarf-text-editor-copy mt-2"
                            // eslint-disable-next-line @eslint-react/dom-no-dangerously-set-innerhtml -- passes the page policy (sanitizePageHtml) in the memo above.
                            dangerouslySetInnerHTML={{ __html: sourceHtml }}
                        />
                    </div>
                ) : tab === 'outline' ? (
                    outline.length === 0 ? (
                        <p className="px-2 text-sm text-slate-600">
                            {__(
                                'Headings appear here as you write them. Use Heading 2 for the main parts.',
                                'iarf-network',
                            )}
                        </p>
                    ) : (
                        <ol className="m-0 list-none space-y-0.5 p-0">
                            {outline.map((entry) => (
                                <li key={entry.pos}>
                                    <button
                                        type="button"
                                        onClick={() => onJump(entry.pos)}
                                        className="flex w-full items-start gap-2 rounded-md py-1.5 pr-2 text-left text-sm text-slate-800 hover:bg-slate-100"
                                        style={{
                                            paddingLeft: `${0.5 + (entry.level - 2) * 0.875}rem`,
                                        }}
                                    >
                                        <span
                                            className={`min-w-0 flex-1 ${entry.level === 2 ? 'font-semibold' : ''} ${entry.text ? '' : 'italic text-slate-500'}`}
                                        >
                                            {entry.text ||
                                                __('(heading without text)', 'iarf-network')}
                                        </span>
                                        {entry.skippedFrom !== null && (
                                            <span
                                                className="shrink-0 text-amber-700"
                                                title={sprintf(
                                                    /* translators: 1: heading level, 2: the level before it. */
                                                    __(
                                                        'Heading %1$d straight after heading %2$d skips a level',
                                                        'iarf-network',
                                                    ),
                                                    entry.level,
                                                    entry.skippedFrom,
                                                )}
                                            >
                                                <Icon
                                                    name="triangle-exclamation"
                                                    aria-hidden="true"
                                                />
                                                <span className="sr-only">
                                                    {__('Skips a level', 'iarf-network')}
                                                </span>
                                            </span>
                                        )}
                                    </button>
                                </li>
                            ))}
                        </ol>
                    )
                ) : checks === null ? (
                    <p className="px-2 text-sm text-slate-600">
                        {__('Checks run each time the text is saved.', 'iarf-network')}
                    </p>
                ) : (
                    <>
                        {!checksCurrent && (
                            <p className="mb-2 px-2 text-xs text-slate-500">
                                {__('From the last save.', 'iarf-network')}
                            </p>
                        )}
                        {checks.length === 0 ? (
                            <p className="flex items-center gap-2 px-2 text-sm text-slate-700">
                                <Icon
                                    name="circle-check"
                                    className="text-emerald-600"
                                    aria-hidden="true"
                                />
                                {__('Nothing to look at.', 'iarf-network')}
                            </p>
                        ) : (
                            <ul className="m-0 list-none space-y-2 p-0">
                                {checks.map((check, index) => (
                                    <li key={`${check.code}-${check.anchor ?? index}`}>
                                        <button
                                            type="button"
                                            onClick={() => onCheckJump(check)}
                                            className="flex w-full items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-left text-sm text-amber-950 hover:border-amber-300"
                                        >
                                            <Icon
                                                name="triangle-exclamation"
                                                className="mt-0.5 shrink-0 text-amber-700"
                                                aria-hidden="true"
                                            />
                                            <span>{checkMessage(check)}</span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </>
                )}
            </div>
            <dl className="m-0 border-t border-slate-200 px-5 py-3 text-sm text-slate-700">
                <div>
                    <dt className="sr-only">{__('Length', 'iarf-network')}</dt>
                    <dd className="m-0">
                        {sprintf(
                            /* translators: %s: number of words, formatted. */
                            _n('%s word', '%s words', wordCount, 'iarf-network'),
                            wordCount.toLocaleString(),
                        )}
                        {readingMinutes > 0 && ` · ${readingTimeLabel(readingMinutes)}`}
                    </dd>
                </div>
                {differsFromPublished !== null && (
                    <div className="mt-1">
                        <dt className="sr-only">{__('Publication', 'iarf-network')}</dt>
                        <dd
                            className={`m-0 ${differsFromPublished ? 'text-amber-800' : 'text-slate-600'}`}
                        >
                            {differsFromPublished
                                ? __('Differs from what learners see', 'iarf-network')
                                : __('Same as what learners see', 'iarf-network')}
                        </dd>
                    </div>
                )}
            </dl>
        </div>
    );
}
