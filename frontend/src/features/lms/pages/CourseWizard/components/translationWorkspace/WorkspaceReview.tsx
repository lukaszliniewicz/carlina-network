import { lazy, Suspense, type ReactNode } from 'react';
import { loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';
import type { Course } from '@/types';

// The review brings the reader's text styles: loaded when a text is opened, not with the workspace.
const TextTranslationReview = lazy(() =>
    loadChunkWithRecovery(() => import('../TextTranslationReview')),
);
// The sections' headings (P7), loaded when opened.
const SectionHeadingsTranslation = lazy(() =>
    loadChunkWithRecovery(() => import('../SectionHeadingsTranslation')),
);

const loadingPane = <div className="h-full animate-pulse bg-slate-50" />;

/** What the middle of the workspace shows: a text, the section headings, or the item's passages. */
export default function WorkspaceReview({
    course,
    textId,
    headingsShown,
    language,
    getRevision,
    onRevision,
    onHeadingsDirtyChange,
    children,
}: {
    course: Course;
    textId: number | null;
    headingsShown: boolean;
    language: string;
    getRevision: () => number;
    onRevision: (revision: number) => void;
    onHeadingsDirtyChange: (dirty: boolean) => void;
    children: ReactNode;
}) {
    if (textId)
        return (
            <Suspense fallback={loadingPane}>
                <TextTranslationReview
                    key={`${textId}:${language}`}
                    course={course}
                    pageId={textId}
                    language={language}
                    getRevision={getRevision}
                    onRevision={onRevision}
                />
            </Suspense>
        );
    if (headingsShown)
        return (
            <Suspense fallback={loadingPane}>
                <SectionHeadingsTranslation
                    key={language}
                    course={course}
                    language={language}
                    onRevision={onRevision}
                    onDirtyChange={onHeadingsDirtyChange}
                />
            </Suspense>
        );
    return <>{children}</>;
}
