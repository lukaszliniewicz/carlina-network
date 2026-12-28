import { useCallback, useEffect, useMemo } from 'react';
import { useLocation, useNavigate } from 'react-router';
import type { Course } from '@/types';
import { findCourseUnit, type CourseUnit } from '../../utils/courseUnits';
import { coursePath, courseSessionPath, courseTextPath, sameSlug } from '../../utils/permalinks';
import { openingSession } from './courseSessionTimes';
import { findTextEntry } from './texts/textIndex';
import { useContentLanguagePath } from './useContentLanguagePath';

/**
 * The session the address opens. An old or renamed address is replaced by the page's own, and
 * the content tab without a session opens the next one ahead, or the first.
 */
export function useCourseAddress({
    course,
    id,
    session,
    textId,
    activeTab,
    isLoading,
}: {
    course: Course | undefined;
    id: string;
    session: string | undefined;
    textId: string | undefined;
    activeTab: string;
    isLoading: boolean;
}): CourseUnit | 'globals' | null {
    const navigate = useNavigate();
    const location = useLocation();
    const contentLanguagePath = useContentLanguagePath();
    const legacySessionId = new URLSearchParams(location.search).get('session');
    const currentSessionId = session || legacySessionId;

    const findSessionData = useCallback(
        (targetId: string | number): CourseUnit | 'globals' | null => {
            if (!course?.syllabus) return null;
            if (targetId === 'globals' || targetId === 'materials') return 'globals';
            return findCourseUnit(course, targetId);
        },
        [course],
    );

    const activeSession = useMemo(() => {
        if (!course || !currentSessionId) return null;
        return findSessionData(currentSessionId);
    }, [course, currentSessionId, findSessionData]);

    useEffect(() => {
        if (!course || isLoading) return;

        const resolvedSession = currentSessionId ? findSessionData(currentSessionId) : null;
        const canonicalSession = resolvedSession === 'globals' ? 'globals' : resolvedSession;
        // A text lives at its own unit's address; one moved to another unit follows it there.
        const textEntry = textId ? findTextEntry(course, textId) : null;
        const textUnit = textEntry
            ? (course.syllabus ?? []).find(
                  (item) => Number(item.id) === Number(textEntry.syllabus_id),
              )
            : resolvedSession && resolvedSession !== 'globals' && !resolvedSession.parent
              ? resolvedSession
              : undefined;
        if (textId) {
            const needsTextRedirect =
                !sameSlug(course.slug, id) ||
                Boolean(textUnit && !sameSlug(textUnit.slug || textUnit.id, session));
            if (!needsTextRedirect) return;
            navigate(
                `${courseTextPath(course, textUnit ?? session ?? '', textId)}${location.search}${location.hash}`,
                { replace: true },
            );
            return;
        }
        const needsCourseRedirect = !sameSlug(course.slug, id);
        const needsSessionRedirect =
            activeTab === 'content' &&
            Boolean(
                legacySessionId ||
                (session &&
                    resolvedSession &&
                    (resolvedSession === 'globals'
                        ? session !== 'materials'
                        : !sameSlug(resolvedSession.slug, session))),
            );

        if (!needsCourseRedirect && !needsSessionRedirect) return;

        const query = new URLSearchParams(location.search);
        query.delete('session');
        const querySuffix = query.toString() ? `?${query.toString()}` : '';
        const canonicalPath =
            activeTab === 'content' && canonicalSession
                ? courseSessionPath(course, canonicalSession)
                : coursePath(course, activeTab);
        navigate(`${canonicalPath}${querySuffix}`, { replace: true });
    }, [
        activeTab,
        course,
        currentSessionId,
        findSessionData,
        id,
        isLoading,
        legacySessionId,
        location.hash,
        location.search,
        navigate,
        session,
        textId,
    ]);

    useEffect(() => {
        if (course && !isLoading && activeTab === 'content' && !currentSessionId) {
            if (location.state?.initialSessionId) {
                const initialSession = findSessionData(location.state.initialSessionId);
                if (initialSession && initialSession !== 'globals') {
                    navigate(contentLanguagePath(courseSessionPath(course, initialSession)), {
                        replace: true,
                    });
                    return;
                }
            }
            const targetSession = openingSession(course);
            if (targetSession)
                navigate(contentLanguagePath(courseSessionPath(course, targetSession)), {
                    replace: true,
                });
        }
    }, [
        activeTab,
        contentLanguagePath,
        course,
        currentSessionId,
        findSessionData,
        isLoading,
        location.state,
        navigate,
    ]);

    return activeSession;
}
