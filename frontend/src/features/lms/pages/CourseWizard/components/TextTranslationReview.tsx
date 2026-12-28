import { useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { Course } from '@/types';
import {
    deletePageTranslation,
    getPageTranslation,
    pageApiError,
    setPageTranslationStatus,
    type PageTranslation,
    type PageTranslationSource,
} from '@/api/lms/pages';
import Icon from '@/shared/components/Icon';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { getCourseTranslationWorkspace } from '@/api';
import { languageDirection, languageName } from '@/shared/i18n/locale';
import { holdEmbeds } from '@/shared/security/heldEmbeds';
import { sanitizePageHtml } from '@/shared/security/sanitizePageHtml';
import { addQuoteHeadings } from '@/shared/components/quoteHeading';
import { courseManagementPath } from '../../../utils/permalinks';
import { sendOverPublication } from '../plan/sendOverPublication';
import { pageTranslationQueryKey } from './textTranslationKeys';
import '../../CourseView/texts/courseTexts.css';

/** One text in one language: its translation, or only the source when there is none yet. */
type ReviewState =
    | { kind: 'translation'; row: PageTranslation }
    | { kind: 'missing'; source: PageTranslationSource };

const readReview = async (
    courseId: number,
    pageId: number,
    language: string,
): Promise<ReviewState> => {
    try {
        return { kind: 'translation', row: await getPageTranslation(courseId, pageId, language) };
    } catch (failure) {
        const parsed = pageApiError(failure);
        const source = parsed?.data?.source as PageTranslationSource | undefined;
        if (parsed?.code === 'page_translation_not_found' && source?.body !== undefined)
            return { kind: 'missing', source };
        throw failure;
    }
};

/**
 * A text's top-level blocks (paragraphs, headings, lists, figures), so the source and the
 * translation can be read side by side, block against block. They pair by position: a
 * translation that splits or joins paragraphs drifts, which is visible and harmless.
 */
const blocksOf = (html: string): string[] => {
    const body = new DOMParser().parseFromString(
        holdEmbeds(addQuoteHeadings(sanitizePageHtml(html))),
        'text/html',
    ).body;
    return Array.from(body.children).map((element) => element.outerHTML);
};

type Status = PageTranslation['status'];

/** What a status change says once it is made. */
const changedMessage = (status: Status): string =>
    status === 'ready'
        ? __('Ready: it goes out with the next publication.', 'iarf-network')
        : status === 'in_review'
          ? __('Sent for review: an approver for this language will check it.', 'iarf-network')
          : __('Back to draft: learners will not see it.', 'iarf-network');

/**
 * A text in the translation workspace (lessons plan 6.9): the source and its translation side
 * by side for review, where the translation stands, and what the reader may do with it: open
 * it in the text editor, and move it on. An approver for the language (staff, the course's
 * managers, a declared reviewer) marks it ready for the next publication or takes it back to
 * draft; a translator sends it for review and may withdraw that request (TR-66b). The server
 * decides both rights for this reader and this language; the buttons only follow them.
 */
export default function TextTranslationReview({
    course,
    pageId,
    language,
    getRevision,
    onRevision,
}: {
    course: Course;
    pageId: number;
    language: string;
    getRevision: () => number;
    onRevision: (revision: number) => void;
}) {
    const queryClient = useQueryClient();
    const courseId = Number(course.id);
    const query = useQuery({
        queryKey: pageTranslationQueryKey(courseId, pageId, language),
        queryFn: () => readReview(courseId, pageId, language),
        staleTime: 0,
        retry: false,
        refetchOnWindowFocus: false,
    });
    const [changing, setChanging] = useState(false);
    const state = query.data;
    const source = state ? (state.kind === 'translation' ? state.row.source : state.source) : null;
    const row = state?.kind === 'translation' ? state.row : null;
    const rows = useMemo(() => {
        if (!source) return [];
        const left = blocksOf(source.body);
        const right = row ? blocksOf(row.body || '') : [];
        return Array.from({ length: Math.max(left.length, right.length) }, (_, index) => ({
            source: left[index] ?? '',
            translation: right[index] ?? '',
        }));
    }, [source, row]);
    const editorPath = `${courseManagementPath(course, 'texts')}${pageId}/${encodeURIComponent(language)}/`;
    const target = languageName(language);
    const sourceLanguage = languageName(course.source_language || 'en');

    /**
     * Approving and deleting are about the wording on the screen, so the revision is read before
     * the text: the write then succeeds only while the text just compared is the one stored. Null,
     * with the new text on the screen, when somebody has changed it.
     */
    const sendAsRead = async <T,>(send: (revision: number) => Promise<T>): Promise<T | null> => {
        for (let attempt = 1; ; attempt += 1) {
            const { content_revision: revision } = await getCourseTranslationWorkspace(
                courseId,
                language,
                { entity_type: 'course', entity_id: courseId },
            );
            const fresh = await readReview(courseId, pageId, language);
            onRevision(revision);
            if (
                fresh.kind !== 'translation' ||
                fresh.row.title !== row?.title ||
                fresh.row.body !== row?.body
            ) {
                queryClient.setQueryData(
                    pageTranslationQueryKey(courseId, pageId, language),
                    fresh,
                );
                toast.error(
                    __(
                        'The translation changed while you were reading it. Check it, then try again.',
                        'iarf-network',
                    ),
                );
                return null;
            }
            try {
                return await send(revision);
            } catch (failure) {
                if (pageApiError(failure)?.code !== 'course_revision_conflict' || attempt > 3)
                    throw failure;
            }
        }
    };

    const changeStatus = async (status: Status, supersede = false): Promise<void> => {
        setChanging(true);
        const send = (revision: number) =>
            setPageTranslationStatus(courseId, pageId, language, {
                status,
                expected_revision: revision,
                ...(supersede ? { supersede_candidate: true } : {}),
            });
        try {
            let result;
            if (status === 'ready') {
                result = await sendAsRead(send);
                if (!result) return;
            } else {
                try {
                    result = await send(getRevision());
                } catch (failure) {
                    // The course moved on elsewhere; taking a text back or handing it in says
                    // nothing about its wording, so it is done again on the current revision.
                    const parsed = pageApiError(failure);
                    const current = Number(parsed?.data?.content_revision);
                    if (parsed?.code !== 'course_revision_conflict' || !(current > 0))
                        throw failure;
                    onRevision(current);
                    result = await send(current);
                }
            }
            onRevision(result.content_revision);
            queryClient.setQueryData(pageTranslationQueryKey(courseId, pageId, language), {
                kind: 'translation',
                row: result,
            } satisfies ReviewState);
            // The outline reads every text's status in one request: this text's row is part of it.
            void queryClient.invalidateQueries({ queryKey: ['lms-section-headings', courseId] });
            toast.success(changedMessage(result.status));
        } catch (failure) {
            const parsed = pageApiError(failure);
            if (parsed?.code === 'publication_candidate_active' && !supersede) {
                setChanging(false);
                const confirmed = await confirmDialog({
                    title: __('Change it now and stop the publication?', 'iarf-network'),
                    message: __(
                        'A publication of this course is running. Changing this translation now cancels it; it can be started again from the workspace.',
                        'iarf-network',
                    ),
                    confirmLabel: __('Change and cancel the publication', 'iarf-network'),
                    cancelLabel: __('Keep waiting', 'iarf-network'),
                    tone: 'danger',
                });
                if (confirmed) await changeStatus(status, true);
                return;
            }
            if (parsed?.code === 'page_translation_approval_required') {
                // The rights changed since the text was opened: show what this reader may do now.
                void query.refetch();
            }
            toast.error(
                parsed?.code === 'page_translation_empty'
                    ? __('This translation has no text yet.', 'iarf-network')
                    : parsed?.code === 'page_translation_approval_required'
                      ? __(
                            'Only an approver for this language can mark a translation ready. Send it for review instead.',
                            'iarf-network',
                        )
                      : parsed?.message ||
                        __('The change could not be saved. Try again.', 'iarf-network'),
            );
        } finally {
            setChanging(false);
        }
    };

    const deleteTranslation = async () => {
        const confirmed = await confirmDialog({
            /* translators: %s: a language name. */
            title: sprintf(__('Delete the translation into %s?', 'iarf-network'), target),
            message:
                course.status === 'published'
                    ? __(
                          'Learners keep the published version until the course is published again.',
                          'iarf-network',
                      )
                    : __('This cannot be undone.', 'iarf-network'),
            confirmLabel: __('Delete translation', 'iarf-network'),
            tone: 'danger',
        });
        if (!confirmed) return;
        setChanging(true);
        try {
            const result = await sendOverPublication((supersede) =>
                sendAsRead((revision) =>
                    deletePageTranslation(courseId, pageId, language, {
                        expected_revision: revision,
                        ...supersede,
                    }),
                ),
            );
            if (!result) return;
            onRevision(result.content_revision);
            void queryClient.invalidateQueries({ queryKey: ['lms-section-headings', courseId] });
            await query.refetch();
        } catch (failure) {
            // The rights or the text may have changed since it was opened.
            void query.refetch();
            toast.error(
                pageApiError(failure)?.message ||
                    __('The translation could not be deleted.', 'iarf-network'),
            );
        } finally {
            setChanging(false);
        }
    };

    if (query.isPending) {
        return (
            <div className="space-y-3 p-6" aria-busy="true">
                {[60, 90, 82, 95].map((width) => (
                    <div
                        key={width}
                        className="h-4 animate-pulse rounded bg-slate-200"
                        style={{ width: `${width}%` }}
                    />
                ))}
            </div>
        );
    }
    if (!state || !source) {
        const failure = pageApiError(query.error);
        return (
            <div className="p-6">
                <p className="text-sm text-red-800">
                    {failure?.code === 'page_translations_unavailable'
                        ? __(
                              'Texts cannot be translated on this site yet. The site needs an update first.',
                              'iarf-network',
                          )
                        : __('This text could not be opened.', 'iarf-network')}
                </p>
                {failure?.code !== 'page_translations_unavailable' && (
                    <button
                        type="button"
                        className="mt-2 text-sm font-bold text-primary"
                        onClick={() => void query.refetch()}
                    >
                        {__('Try again', 'iarf-network')}
                    </button>
                )}
            </div>
        );
    }

    const ready = row?.status === 'ready';
    const inReview = row?.status === 'in_review';
    const empty = !row?.body;
    // A row created from the source copy without translating it would publish the source.
    const untranslated = Boolean(row && row.body === source.body);
    const approver = Boolean(row?.can_approve);
    const submitter = Boolean(row?.can_submit) && !approver;
    const unfinished = empty || untranslated;
    const deletable = Boolean(row) && (approver || (submitter && !ready));
    // At most two moves: forward (ready, or review for a translator) and back to draft.
    const forward: { status: Status; label: string } | null = !row
        ? null
        : approver && !ready
          ? { status: 'ready', label: __('Mark ready', 'iarf-network') }
          : submitter && row.status === 'draft'
            ? { status: 'in_review', label: __('Send for review', 'iarf-network') }
            : null;
    const back: string | null = !row
        ? null
        : approver && row.status !== 'draft'
          ? __('Back to draft', 'iarf-network')
          : submitter && inReview
            ? __('Withdraw from review', 'iarf-network')
            : null;
    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="flex flex-wrap items-start gap-x-4 gap-y-3 border-b border-gray-200 bg-white px-5 py-4">
                {/* The buttons go under the title before they squeeze it. */}
                <div className="min-w-[min(100%,20rem)] flex-1">
                    <p className="m-0 text-xs font-bold uppercase tracking-wide text-gray-500">
                        {__('Text', 'iarf-network')}
                    </p>
                    <h2 className="m-0 mt-0.5 truncate text-lg font-bold text-gray-950">
                        {row?.title || source.title}
                    </h2>
                    <p className="m-0 mt-1 text-sm text-gray-600">
                        {!row
                            ? sprintf(
                                  /* translators: %s: a language name. */
                                  __('Not translated into %s yet.', 'iarf-network'),
                                  target,
                              )
                            : ready
                              ? __(
                                    'Ready: learners get it with the next publication.',
                                    'iarf-network',
                                )
                              : inReview
                                ? __(
                                      'In review: an approver for this language can mark it ready. Learners do not see it yet.',
                                      'iarf-network',
                                  )
                                : __('Draft: learners do not see it.', 'iarf-network')}
                    </p>
                    {untranslated && !ready && (
                        <p className="m-0 mt-2 text-sm text-gray-600">
                            {submitter
                                ? __(
                                      'The text is still the source, untranslated. It can be sent for review once it is translated.',
                                      'iarf-network',
                                  )
                                : __(
                                      'The text is still the source, untranslated. It can be marked ready once it is translated.',
                                      'iarf-network',
                                  )}
                        </p>
                    )}
                    {ready && row && !approver && row.can_submit && (
                        <p className="m-0 mt-2 text-sm text-gray-600">
                            {__('Changing this text sends it back for review.', 'iarf-network')}
                        </p>
                    )}
                    {row?.stale && (
                        <p className="m-0 mt-2 flex items-start gap-2 text-sm text-amber-900">
                            <Icon
                                name="triangle-exclamation"
                                className="mt-0.5 shrink-0 text-amber-700"
                                aria-hidden="true"
                            />
                            {__(
                                'The source has changed since this translation was saved.',
                                'iarf-network',
                            )}
                        </p>
                    )}
                </div>
                <div className="flex shrink-0 flex-wrap items-center gap-2">
                    {deletable && (
                        <button
                            type="button"
                            disabled={changing}
                            onClick={() => void deleteTranslation()}
                            className="px-2 py-1.5 text-sm font-bold text-red-700 hover:underline disabled:cursor-default disabled:opacity-50"
                        >
                            {__('Delete translation', 'iarf-network')}
                        </button>
                    )}
                    {back && (
                        <button
                            type="button"
                            disabled={changing}
                            onClick={() => void changeStatus('draft')}
                            className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:cursor-default disabled:opacity-50"
                        >
                            {back}
                        </button>
                    )}
                    {forward && (
                        <button
                            type="button"
                            disabled={changing || unfinished}
                            onClick={() => void changeStatus(forward.status)}
                            className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-bold text-gray-700 hover:bg-gray-50 disabled:cursor-default disabled:opacity-50"
                        >
                            {forward.label}
                        </button>
                    )}
                    <Link
                        to={editorPath}
                        className="inline-flex items-center gap-2 rounded-lg bg-primary px-3 py-1.5 text-sm font-bold text-white no-underline hover:bg-primary-dark"
                    >
                        <Icon name="pen" aria-hidden="true" />
                        {row
                            ? __('Translate in the editor', 'iarf-network')
                            : __('Start translating', 'iarf-network')}
                    </Link>
                </div>
            </div>
            <div className="hover-scrollbar min-h-0 flex-1 overflow-y-auto bg-slate-50 px-3 py-4 sm:px-5">
                <div className="mx-auto max-w-6xl overflow-hidden rounded-xl border border-gray-200 bg-white">
                    <div className="hidden grid-cols-2 border-b border-gray-200 bg-gray-50 text-xs font-bold uppercase tracking-wide text-gray-500 lg:grid">
                        <div className="px-4 py-2">{sourceLanguage}</div>
                        <div className="border-l border-gray-200 px-4 py-2">{target}</div>
                    </div>
                    {rows.map((pair, index) => (
                        <div
                            // Blocks have no identity of their own; their place is the pairing.
                            // eslint-disable-next-line @eslint-react/no-array-index-key
                            key={index}
                            className="grid grid-cols-1 border-b border-gray-100 last:border-b-0 lg:grid-cols-2"
                        >
                            <div
                                lang={course.source_language || 'en'}
                                dir={languageDirection(course.source_language || 'en')}
                                className="course-text-body prose prose-sm max-w-none bg-slate-50 px-4 py-3 text-gray-600 lg:bg-transparent"
                                // eslint-disable-next-line @eslint-react/dom-no-dangerously-set-innerhtml -- each block comes from sanitizePageHtml in blocksOf.
                                dangerouslySetInnerHTML={{ __html: pair.source }}
                            />
                            <div
                                lang={language}
                                dir={languageDirection(language)}
                                className={`course-text-body prose prose-sm max-w-none border-gray-200 px-4 py-3 lg:border-l ${pair.translation ? 'text-gray-950' : 'bg-amber-50/40'}`}
                                // eslint-disable-next-line @eslint-react/dom-no-dangerously-set-innerhtml -- each block comes from sanitizePageHtml in blocksOf.
                                dangerouslySetInnerHTML={{ __html: pair.translation }}
                            />
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}
