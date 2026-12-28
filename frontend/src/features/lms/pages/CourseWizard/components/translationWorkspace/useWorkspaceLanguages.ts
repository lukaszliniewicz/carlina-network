import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { getContentLanguages, getCourseLanguages, getCourseTranslationInvitations } from '@/api';
import type { CourseTranslationInvitation } from '@/api';
import { NETWORK_QUERY_GC_TIME, NETWORK_QUERY_STALE_TIME } from '@/shared/query/networkQueryPolicy';
import type { Course, CourseLanguageAvailability } from '@/types';
import { workspaceOffersLanguage } from '../../../../utils/translationAccess';
import { normalizeLanguage } from '../translationLanguages';

/** The course's target languages, the one being worked on, and who can be given them. */
export function useWorkspaceLanguages({
    course,
    canManage,
    initialTargetLanguage,
    invitationsWanted,
}: {
    course: Course;
    canManage: boolean;
    initialTargetLanguage: string;
    invitationsWanted: boolean;
}) {
    const sourceLanguage = course.source_language || 'en';
    const [targetLanguage, setTargetLanguage] = useState('');
    const { data: registry = [] } = useQuery({
        queryKey: ['lms-content-languages'],
        queryFn: () => getContentLanguages(),
        staleTime: NETWORK_QUERY_STALE_TIME.static,
        gcTime: NETWORK_QUERY_GC_TIME.long,
    });
    // The published languages/localizations reads stay closed to a
    // translator who is not enrolled, so a non-manager never asks for them:
    // their languages come from the course read's capabilities instead.
    const { data: languageResponse } = useQuery({
        queryKey: ['lms-course-languages', course.id],
        queryFn: () => getCourseLanguages(course.id),
        enabled: canManage,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const capabilityLanguages = useMemo(() => {
        if (canManage) return null;
        const assigned = course.capabilities?.assigned_translation_languages;
        if (assigned?.length) return assigned;
        const access = course.capabilities?.translation_access;
        return access ? Object.keys(access) : null;
    }, [canManage, course.capabilities]);
    const configuredLanguages = useMemo<CourseLanguageAvailability[]>(() => {
        if (!canManage && capabilityLanguages?.length) {
            // The level comes from the course read when it carries one; when
            // it does not, the entry names no level at all.
            const availableByCode = new Map(
                (course.available_languages || []).map((entry) => [
                    normalizeLanguage(entry).toLowerCase(),
                    entry,
                ]),
            );
            return capabilityLanguages
                .filter((code) => code && code.toLowerCase() !== sourceLanguage.toLowerCase())
                .map((code) => {
                    const available = availableByCode.get(code.toLowerCase());
                    const level =
                        typeof available === 'object' ? available?.delivery_level : undefined;
                    return {
                        language: code,
                        ...(level === 'text' || level === 'subtitled' || level === 'dubbed'
                            ? { delivery_level: level }
                            : {}),
                        completion_percent: 0,
                    };
                });
        }
        return (languageResponse?.languages || course.available_languages || []).map((entry) =>
            typeof entry === 'string' ? { language: entry } : entry,
        );
    }, [
        canManage,
        capabilityLanguages,
        course.available_languages,
        languageResponse?.languages,
        sourceLanguage,
    ]);
    const configuredTargets = useMemo(
        () =>
            configuredLanguages.filter(
                (entry) => normalizeLanguage(entry) && normalizeLanguage(entry) !== sourceLanguage,
            ),
        [configuredLanguages, sourceLanguage],
    );
    const targets = useMemo(
        () =>
            configuredTargets.filter((entry) =>
                workspaceOffersLanguage(course.capabilities, normalizeLanguage(entry)),
            ),
        [course.capabilities, configuredTargets],
    );

    const { data: invitationResponse } = useQuery({
        queryKey: ['lms-course-translation-invitations', course.id],
        queryFn: () => getCourseTranslationInvitations(course.id),
        enabled: canManage && invitationsWanted,
        staleTime: NETWORK_QUERY_STALE_TIME.admin,
        gcTime: NETWORK_QUERY_GC_TIME.route,
    });
    const invitations: CourseTranslationInvitation[] = invitationResponse?.invitations || [];

    useEffect(() => {
        // Select the first server-configured target once data becomes available.
        if (!targetLanguage && targets.length)
            // eslint-disable-next-line react-hooks/set-state-in-effect
            setTargetLanguage(
                normalizeLanguage(
                    targets.find((entry) => normalizeLanguage(entry) === initialTargetLanguage) ||
                        targets[0],
                ),
            );
    }, [initialTargetLanguage, targetLanguage, targets]);

    return {
        sourceLanguage,
        targetLanguage,
        setTargetLanguage,
        registry,
        languageResponse,
        configuredTargets,
        targets,
        invitations,
    };
}
