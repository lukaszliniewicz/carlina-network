import { useCallback, useMemo, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getSectionHeadingTranslations } from '@/api/lms/structure';
import type { Course } from '@/types';
import type { TranslationTextRow } from '../TranslationCourseOutline';
import { outlineStatusQueryKey } from '../textTranslationKeys';

/**
 * Texts (lessons plan 6.9) and section headings (P7) have translations of their own, not
 * localizations: the outline lists them, and each opens a review of its own.
 */
export function useWorkspaceTexts(
    course: Course,
    targetLanguage: string,
    initialTextId: number | null,
) {
    const texts = useMemo(
        () => (course.feature_flags?.course_structure ? (course.structure?.pages ?? []) : []),
        [course.feature_flags?.course_structure, course.structure?.pages],
    );
    const [selectedTextId, setSelectedTextId] = useState<number | null>(() =>
        initialTextId && texts.some((text) => Number(text.id) === initialTextId)
            ? initialTextId
            : null,
    );
    const [headingsOpen, setHeadingsOpen] = useState(false);
    const headingsDirtyRef = useRef(false);
    const [headingsDirty, setHeadingsDirty] = useState(false);
    const markHeadingsDirty = useCallback((dirty: boolean) => {
        headingsDirtyRef.current = dirty;
        setHeadingsDirty(dirty);
    }, []);
    const textIds = useMemo(() => texts.map((text) => Number(text.id)), [texts]);
    // One request for the outline: the headings and every text's status in this language.
    const outlineQuery = useQuery({
        queryKey: outlineStatusQueryKey(Number(course.id), targetLanguage, textIds),
        queryFn: () => getSectionHeadingTranslations(course.id, targetLanguage, textIds),
        enabled: Boolean(course.feature_flags?.course_structure && targetLanguage),
        staleTime: 0,
        retry: false,
        refetchOnWindowFocus: false,
    });
    const statusByText = useMemo(
        () => new Map((outlineQuery.data?.texts ?? []).map((row) => [row.page_id, row])),
        [outlineQuery.data],
    );
    const textRows = useMemo<TranslationTextRow[]>(
        () =>
            texts.map((text) => {
                const row = statusByText.get(Number(text.id));
                return {
                    id: Number(text.id),
                    syllabusId: Number(text.syllabus_id),
                    title: text.title,
                    status: row ? row.status : outlineQuery.data ? 'missing' : 'unknown',
                    stale: Boolean(row?.stale),
                };
            }),
        [texts, statusByText, outlineQuery.data],
    );
    const selectedText =
        selectedTextId && targetLanguage
            ? (textRows.find((text) => text.id === selectedTextId) ?? null)
            : null;
    // The sections' headings in the chosen language: a row in the outline when there are any.
    const headingRows = outlineQuery.data?.sections;
    const headingsSummary = useMemo(
        () =>
            headingRows?.length
                ? {
                      total: headingRows.length,
                      ready: headingRows.filter((row) => row.status === 'ready').length,
                  }
                : null,
        [headingRows],
    );
    const headingsShown = Boolean(headingsOpen && headingsSummary && targetLanguage);

    return {
        textRows,
        selectedText,
        setSelectedTextId,
        headingsSummary,
        headingsShown,
        setHeadingsOpen,
        headingsDirty,
        headingsDirtyRef,
        markHeadingsDirty,
    };
}
