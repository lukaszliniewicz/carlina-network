import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getCourseLocalizations } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { CourseLocalization, CourseLocalizationsResponse } from '@/types';
import {
    fetchAllTranslationWorkspaceUnits,
    workspaceOwnProgress,
    workspaceUnitToLocalization,
} from './workspaceUnits';

/** The translations of one language, from the manager's read or the translator's own. */
export function useWorkspaceLocalizations(
    courseId: number,
    targetLanguage: string,
    canManage: boolean,
) {
    const managerLocalizationQuery = useQuery({
        queryKey: ['lms-course-localizations', courseId, targetLanguage],
        queryFn: () => getCourseLocalizations(courseId, { language: targetLanguage }),
        enabled: canManage && Boolean(targetLanguage),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const workspaceUnitsQuery = useQuery({
        queryKey: ['lms-course-translation-workspace', courseId, targetLanguage],
        queryFn: () => fetchAllTranslationWorkspaceUnits(courseId, targetLanguage),
        enabled: !canManage && Boolean(targetLanguage),
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const localizationResponse = useMemo<CourseLocalizationsResponse | undefined>(() => {
        if (canManage) return managerLocalizationQuery.data;
        const units = workspaceUnitsQuery.data?.units;
        if (!units) return undefined;
        return {
            content_revision: workspaceUnitsQuery.data?.content_revision || 0,
            localizations: units
                .filter((unit) => unit.target.exists)
                .map((unit) => workspaceUnitToLocalization(unit, targetLanguage)),
            source_entities: units.map((unit) => ({
                entity_type: unit.entity_type,
                entity_id: unit.entity_id,
                source_hash: unit.source_hash,
            })),
        };
    }, [canManage, managerLocalizationQuery.data, workspaceUnitsQuery.data, targetLanguage]);
    const isFetching = canManage
        ? managerLocalizationQuery.isFetching
        : workspaceUnitsQuery.isFetching;
    // Only a first load hides the fields: a reload behind them must not touch the editors.
    const isLoading = isFetching && !localizationResponse;
    const ownProgress = useMemo(
        () =>
            canManage || !workspaceUnitsQuery.data
                ? null
                : workspaceOwnProgress(workspaceUnitsQuery.data.units),
        [canManage, workspaceUnitsQuery.data],
    );
    const localizations = useMemo<CourseLocalization[]>(
        () => localizationResponse?.localizations || [],
        [localizationResponse?.localizations],
    );
    // What a translator's own read holds is all they may see; null for a manager, and until
    // the read is there.
    const readableKeys = useMemo(
        () =>
            canManage || !workspaceUnitsQuery.data
                ? null
                : new Set(
                      workspaceUnitsQuery.data.units.map(
                          (unit) => `${unit.entity_type}:${unit.entity_id}`,
                      ),
                  ),
        [canManage, workspaceUnitsQuery.data],
    );
    return {
        localizationResponse,
        localizations,
        isFetching,
        isLoading,
        ownProgress,
        readableKeys,
    };
}
