import { useEffect } from 'react';
import { useQueryClient, type QueryClient } from '@tanstack/react-query';
import {
    courseDetailQueryScope,
    courseLanguagesQueryScope,
    courseLocalizationQueryScope,
    courseTranslationWorkspaceQueryScope,
} from '@/features/lms/query/courseQueryScopes';
import type {
    CourseLocalization,
    CourseLocalizationEntityType,
    CourseTranslationWorkspaceUnit,
} from '@/types';
import type { Text } from './translationDraft';

/** A saved translation, as the save response gives it back. */
export type SavedTarget = {
    held: Text;
    revision: number;
    status: string | null;
    localRevision: number | null;
};

type Entity = { type: CourseLocalizationEntityType; id: number };
type UnitsData = { units: CourseTranslationWorkspaceUnit[]; content_revision: number };
type LocalizationsData = { content_revision: number; localizations: CourseLocalization[] };

const isEntityRow = (row: { entity_type: string; entity_id: number }, entity: Entity) =>
    row.entity_type === entity.type && Number(row.entity_id) === Number(entity.id);

/**
 * Puts a saved translation into the lists that show it, so that a save does not read the
 * course again: the translator's units of the language, and the manager's localizations of it.
 * The manager's list holds only the rows that exist, so a first save there is read again.
 */
export function cacheSavedTarget(
    queryClient: QueryClient,
    courseId: number,
    language: string,
    entity: Entity,
    saved: SavedTarget,
) {
    const { held, revision, status, localRevision } = saved;
    queryClient.setQueriesData<unknown>(
        courseTranslationWorkspaceQueryScope(courseId, language),
        (data: unknown) => {
            if (!data || typeof data !== 'object' || !Array.isArray((data as UnitsData).units))
                return data;
            const value = data as UnitsData;
            return {
                ...value,
                content_revision: revision || value.content_revision,
                units: value.units.map((unit) =>
                    isEntityRow(unit, entity)
                        ? {
                              ...unit,
                              target: {
                                  ...unit.target,
                                  exists: true,
                                  title: held.title,
                                  description: held.description,
                                  review_notes: held.reviewNotes,
                                  is_stale: false,
                                  status: (status ??
                                      (unit.target.status === 'missing'
                                          ? 'draft'
                                          : unit.target
                                                .status)) as CourseTranslationWorkspaceUnit['target']['status'],
                                  revision: localRevision ?? unit.target.revision,
                              },
                          }
                        : unit,
                ),
            };
        },
    );
    let missingRow = false;
    queryClient.setQueriesData<unknown>(
        courseLocalizationQueryScope(courseId, language),
        (data: unknown) => {
            if (
                !data ||
                typeof data !== 'object' ||
                !Array.isArray((data as LocalizationsData).localizations)
            )
                return data;
            const value = data as LocalizationsData;
            if (!value.localizations.some((row) => isEntityRow(row, entity))) {
                missingRow = true;
                return data;
            }
            return {
                ...value,
                content_revision: revision || value.content_revision,
                localizations: value.localizations.map((row) =>
                    isEntityRow(row, entity)
                        ? {
                              ...row,
                              title: held.title,
                              description: held.description,
                              review_notes: held.reviewNotes,
                              is_stale: false,
                              status: (status ?? row.status) as CourseLocalization['status'],
                              revision: localRevision ?? row.revision,
                          }
                        : row,
                ),
            };
        },
    );
    if (missingRow)
        void queryClient.invalidateQueries(courseLocalizationQueryScope(courseId, language));
}

/**
 * The course and its languages are read once when the person leaves the workspace, instead of
 * after each saved field, which is what made every pause in typing cost several reads.
 */
export function useCourseRefreshOnLeave(courseId: number, courseSlug?: string) {
    const queryClient = useQueryClient();
    useEffect(
        () => () => {
            void queryClient.invalidateQueries(courseDetailQueryScope(courseId, courseSlug));
            void queryClient.invalidateQueries(courseLanguagesQueryScope(courseId));
        },
        [courseId, courseSlug, queryClient],
    );
}
