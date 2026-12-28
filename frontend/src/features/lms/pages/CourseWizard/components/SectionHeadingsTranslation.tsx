import { useEffect, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { Course } from '@/types';
import { pageApiError } from '@/api/lms/pages';
import {
    getSectionHeadingTranslations,
    saveSectionHeadingTranslations,
    type SectionHeadingTranslation,
    type SectionHeadingTranslations,
    type SectionHeadingTranslationsWriteInput,
} from '@/api/lms/structure';
import { confirmDialog, toast } from '@/shared/feedback';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { languageDirection, languageName } from '@/shared/i18n/locale';
import { Heading } from '@/shared/components/ui';
import { outlineStatusQueryScope, sectionHeadingsQueryKey } from './textTranslationKeys';

type Draft = { title: string; description: string; ready: boolean };
/** What is typed for one heading, over the stored row it was typed against. */
type Editing = Draft & {
    held: string;
    /** Somebody else's version, shown until the person saves over it or takes it. */
    theirs?: SectionHeadingTranslation;
};

const fromRow = (row: SectionHeadingTranslation): Draft => ({
    title: row.title ?? '',
    description: row.description ?? '',
    ready: row.status === 'ready',
});
const sameDraft = (a: Draft, b: Draft) =>
    a.title.trim() === b.title.trim() &&
    a.description.trim() === b.description.trim() &&
    a.ready === b.ready;
/** What the server holds for a section, as the comparison after a conflict needs it. */
const heldValue = (row: SectionHeadingTranslation | undefined) =>
    JSON.stringify([row?.title ?? null, row?.description ?? null, row?.status ?? null]);

/**
 * The headings of a course's sections in one language (lessons plan 6.9, P7): each source
 * heading beside its translation, a title and, where the source has one, a short description,
 * and whether it is ready for learners. One Save sends every changed heading as one change of
 * the course; a ready heading goes out with the next publication.
 */
export default function SectionHeadingsTranslation({
    course,
    language,
    onRevision,
    onDirtyChange,
}: {
    course: Course;
    language: string;
    onRevision: (revision: number) => void;
    /** Told whenever unsaved changes appear or go, so the workspace can ask before leaving. */
    onDirtyChange?: (dirty: boolean) => void;
}) {
    const queryClient = useQueryClient();
    const courseId = Number(course.id);
    const key = sectionHeadingsQueryKey(courseId, language);
    const query = useQuery({
        queryKey: key,
        queryFn: () => getSectionHeadingTranslations(courseId, language),
        staleTime: 0,
        retry: false,
        refetchOnWindowFocus: false,
    });
    const [drafts, setDrafts] = useState<Record<number, Editing>>({});
    const [saving, setSaving] = useState(false);
    const sections = query.data?.sections ?? [];
    const target = languageName(language);
    const sourceLanguage = course.source_language || 'en';
    const direction = languageDirection(language);
    const draftOf = (row: SectionHeadingTranslation) => drafts[row.id] ?? fromRow(row);
    const changed = sections.filter((row) => {
        const draft = drafts[row.id];
        return Boolean(draft) && !sameDraft(draft, fromRow(row));
    });
    const readyCount = sections.filter((row) => row.status === 'ready').length;
    const dirty = changed.length > 0;
    useEffect(() => {
        onDirtyChange?.(dirty);
    }, [dirty, onDirtyChange]);
    useEffect(() => () => onDirtyChange?.(false), [onDirtyChange]);
    const edit = (row: SectionHeadingTranslation, patch: Partial<Draft>) =>
        setDrafts((current) => ({
            ...current,
            [row.id]: {
                ...(current[row.id] ?? { ...fromRow(row), held: heldValue(row) }),
                ...patch,
            },
        }));

    // The outline counts the headings from its own read, which also holds the texts' statuses.
    const cacheHeadings = (result: SectionHeadingTranslations) => {
        queryClient.setQueryData(key, result);
        queryClient.setQueriesData<SectionHeadingTranslations>(
            { queryKey: outlineStatusQueryScope(courseId, language) },
            (outline) =>
                outline && {
                    ...outline,
                    content_revision: result.content_revision,
                    sections: result.sections,
                },
        );
    };

    const save = async (supersede = false): Promise<void> => {
        const entries: SectionHeadingTranslationsWriteInput['sections'] = [];
        for (const row of changed) {
            const draft = draftOf(row);
            const title = draft.title.trim();
            if (!title && draft.ready) {
                toast.error(__('A heading marked ready needs a title.', 'iarf-network'));
                return;
            }
            // An empty heading nobody had translated is nothing to send.
            if (!title && row.title === null) continue;
            entries.push(
                title
                    ? {
                          id: row.id,
                          title,
                          description: draft.description.trim(),
                          status: draft.ready ? 'ready' : 'draft',
                      }
                    : { id: row.id, title: null },
            );
        }
        if (!entries.length) {
            setDrafts({});
            return;
        }
        setSaving(true);
        try {
            let result: SectionHeadingTranslations | undefined;
            for (let attempt = 1; !result; attempt += 1) {
                // Read first: the write then goes on the revision of exactly what was compared.
                const fresh = await getSectionHeadingTranslations(courseId, language);
                cacheHeadings(fresh);
                onRevision(fresh.content_revision);
                const overtaken = entries.flatMap((entry) => {
                    const row = fresh.sections.find((section) => section.id === entry.id);
                    return row && heldValue(row) !== drafts[entry.id]?.held ? [row] : [];
                });
                if (overtaken.length) {
                    setDrafts((current) => {
                        const next = { ...current };
                        for (const row of overtaken)
                            next[row.id] = { ...next[row.id], held: heldValue(row), theirs: row };
                        return next;
                    });
                    toast.error(
                        __(
                            'Someone else changed these headings meanwhile. Your changes are still here: check them and save again.',
                            'iarf-network',
                        ),
                    );
                    return;
                }
                try {
                    result = await saveSectionHeadingTranslations(courseId, language, {
                        sections: entries,
                        expected_revision: fresh.content_revision,
                        ...(supersede ? { supersede_candidate: true } : {}),
                    });
                } catch (failure) {
                    if (pageApiError(failure)?.code !== 'course_revision_conflict' || attempt > 3)
                        throw failure;
                }
            }
            onRevision(result.content_revision);
            cacheHeadings(result);
            const saved = result.sections;
            // What was typed while the save was on its way stays, for the next save.
            setDrafts((current) => {
                const next = { ...current };
                for (const { id } of entries) {
                    const row = saved.find((section) => section.id === id);
                    if (next[id] === drafts[id] || !row) delete next[id];
                    else next[id] = { ...next[id], held: heldValue(row), theirs: undefined };
                }
                return next;
            });
            toast.success(__('Headings saved.', 'iarf-network'));
        } catch (failure) {
            const parsed = pageApiError(failure);
            if (parsed?.code === 'publication_candidate_active' && !supersede) {
                setSaving(false);
                const confirmed = await confirmDialog({
                    title: __('Save now and stop the publication?', 'iarf-network'),
                    message: __(
                        'A publication of this course is running. Saving these headings now cancels it; it can be started again from the workspace.',
                        'iarf-network',
                    ),
                    confirmLabel: __('Save and cancel the publication', 'iarf-network'),
                    cancelLabel: __('Keep waiting', 'iarf-network'),
                    tone: 'danger',
                });
                if (confirmed) await save(true);
                return;
            }
            toast.error(
                parsed?.message ||
                    __('The headings could not be saved. Try again.', 'iarf-network'),
            );
        } finally {
            setSaving(false);
        }
    };

    if (query.isPending) {
        return (
            <div className="space-y-3 p-6" aria-busy="true">
                {[55, 80, 70].map((width) => (
                    <div
                        key={width}
                        className="h-4 animate-pulse rounded bg-slate-200"
                        style={{ width: `${width}%` }}
                    />
                ))}
            </div>
        );
    }
    if (query.isError) {
        return (
            <div className="p-6">
                <p className="text-sm text-red-800">
                    {pageApiError(query.error)?.message ||
                        __('The headings could not be loaded.', 'iarf-network')}
                </p>
                <button
                    type="button"
                    className="mt-2 text-sm font-bold text-primary"
                    onClick={() => void query.refetch()}
                >
                    {__('Try again', 'iarf-network')}
                </button>
            </div>
        );
    }

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="flex flex-wrap items-start gap-x-4 gap-y-3 border-b border-gray-200 bg-white px-5 py-4">
                <div className="min-w-[min(100%,20rem)] flex-1">
                    <p className="m-0 text-xs font-bold uppercase tracking-wide text-gray-500">
                        {__('Sections', 'iarf-network')}
                    </p>
                    <Heading as="h2" size="card" weight="bold" className="text-gray-950">
                        {__('Section headings', 'iarf-network')}
                    </Heading>
                    <p className="m-0 mt-1 text-sm text-gray-600">
                        {sprintf(
                            /* translators: 1: headings ready for learners, 2: headings in the course. */
                            __(
                                '%1$d of %2$d ready. Learners see a ready heading after the next publication; until then, and for a draft, the original.',
                                'iarf-network',
                            ),
                            readyCount,
                            sections.length,
                        )}
                    </p>
                </div>
                <button
                    type="button"
                    disabled={saving || changed.length === 0}
                    onClick={() => void save()}
                    className="shrink-0 rounded-lg bg-primary px-3 py-1.5 text-sm font-bold text-white hover:bg-primary-dark disabled:cursor-default disabled:opacity-50"
                >
                    {saving ? __('Saving…', 'iarf-network') : __('Save', 'iarf-network')}
                </button>
            </div>
            <div className="hover-scrollbar min-h-0 flex-1 overflow-y-auto bg-slate-50 px-3 py-4 sm:px-5">
                <div className="mx-auto max-w-6xl overflow-hidden rounded-xl border border-gray-200 bg-white">
                    <div className="hidden grid-cols-2 border-b border-gray-200 bg-gray-50 text-xs font-bold uppercase tracking-wide text-gray-500 lg:grid">
                        <div className="px-4 py-2">{languageName(sourceLanguage)}</div>
                        <div className="border-l border-gray-200 px-4 py-2">{target}</div>
                    </div>
                    {sections.map((row) => {
                        const draft = draftOf(row);
                        const titleId = `section-heading-${row.id}-title`;
                        const descriptionId = `section-heading-${row.id}-description`;
                        return (
                            <div
                                key={row.id}
                                className="grid grid-cols-1 border-b border-gray-100 last:border-b-0 lg:grid-cols-2"
                            >
                                <div
                                    className="bg-slate-50 px-4 py-3 lg:bg-transparent"
                                    lang={sourceLanguage}
                                >
                                    <p className="m-0 font-bold text-gray-900">
                                        {row.source.title}
                                    </p>
                                    {row.source.description && (
                                        <p className="m-0 mt-1 text-sm text-gray-600">
                                            {row.source.description}
                                        </p>
                                    )}
                                </div>
                                <div className="space-y-2 border-gray-200 px-4 py-3 lg:border-l">
                                    <label
                                        htmlFor={titleId}
                                        className="block text-xs font-bold text-gray-600"
                                    >
                                        {__('Heading', 'iarf-network')}
                                        {row.status === null && !drafts[row.id] && (
                                            <span className="ml-2 font-normal text-gray-500">
                                                {__('Not started', 'iarf-network')}
                                            </span>
                                        )}
                                    </label>
                                    <input
                                        id={titleId}
                                        type="text"
                                        lang={language}
                                        dir={direction}
                                        maxLength={200}
                                        value={draft.title}
                                        onChange={(event) =>
                                            edit(row, { title: event.target.value })
                                        }
                                        className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-950 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                                    />
                                    {row.source.description && (
                                        <>
                                            <label
                                                htmlFor={descriptionId}
                                                className="block text-xs font-bold text-gray-600"
                                            >
                                                {__('Description', 'iarf-network')}
                                            </label>
                                            <textarea
                                                id={descriptionId}
                                                lang={language}
                                                dir={direction}
                                                rows={2}
                                                maxLength={1000}
                                                value={draft.description}
                                                onChange={(event) =>
                                                    edit(row, { description: event.target.value })
                                                }
                                                className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-950 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                                            />
                                        </>
                                    )}
                                    {drafts[row.id]?.theirs && (
                                        <div
                                            role="alert"
                                            className="rounded-lg border border-amber-300 bg-amber-50 p-2 text-sm text-gray-900"
                                        >
                                            <p className="m-0 text-xs font-bold text-gray-600">
                                                {__('Their version', 'iarf-network')}
                                            </p>
                                            <p className="m-0">{drafts[row.id].theirs?.title}</p>
                                            <p className="m-0">
                                                {drafts[row.id].theirs?.description}
                                            </p>
                                            <button
                                                type="button"
                                                className="mt-1 text-sm font-bold text-primary"
                                                onClick={() =>
                                                    setDrafts(
                                                        ({ [row.id]: _dropped, ...rest }) => rest,
                                                    )
                                                }
                                            >
                                                {__('Use their version', 'iarf-network')}
                                            </button>
                                        </div>
                                    )}
                                    <label className="flex min-h-11 items-center gap-2 text-sm text-gray-700">
                                        <input
                                            type="checkbox"
                                            checked={draft.ready}
                                            onChange={(event) =>
                                                edit(row, { ready: event.target.checked })
                                            }
                                            className="h-4 w-4"
                                        />
                                        {__('Ready for learners', 'iarf-network')}
                                    </label>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}
