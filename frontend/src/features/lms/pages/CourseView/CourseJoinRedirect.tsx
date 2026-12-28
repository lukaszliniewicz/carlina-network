import { useEffect, useRef } from 'react';
import { useLocation, useNavigate } from 'react-router';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { useCourseContext } from './courseContextState';
import { getLoginUrl } from './courseLoginUrl';
import { preserveCourseContentLanguage } from './contentLanguagePreference';
import { decideJoin } from '../../utils/liveMeetings';
import { coursePath, courseSessionPath } from '../../utils/permalinks';

/**
 * `/courses/{course}/join`, a stable address to pin in a group chat. It is a route in the
 * app, not a server redirect: it reads the course exactly as the course page does, so a
 * meeting link reaches the browser only when the server's access rule allows it, and no
 * redirect to a meeting exists for a cache or a log to keep. It then forwards once: to the
 * meeting, a session's page, the course page, or sign-in and back here.
 */
export default function CourseJoinRedirect() {
    const { course, courseId, isLoading, hasFullAccess, isLoggedIn } = useCourseContext();
    const navigate = useNavigate();
    const { search } = useLocation();
    const forwardedRef = useRef(false);

    useEffect(() => {
        if (forwardedRef.current || isLoading) return;
        forwardedRef.current = true;
        // A course that cannot be read: its page says why.
        if (!course) {
            if (courseId) navigate(coursePath(courseId), { replace: true });
            return;
        }
        const decision = decideJoin({
            course,
            canViewContent: Boolean(hasFullAccess),
            signedIn: isLoggedIn,
            nowMs: Date.now(),
        });
        if (decision.kind === 'meeting') {
            window.location.replace(decision.url);
        } else if (decision.kind === 'sign-in') {
            window.location.replace(getLoginUrl(`${coursePath(course, 'join')}${search}`));
        } else {
            const path =
                decision.kind === 'page'
                    ? courseSessionPath(course, decision.session)
                    : coursePath(course);
            navigate(preserveCourseContentLanguage(path, search), { replace: true });
        }
    }, [course, courseId, hasFullAccess, isLoading, isLoggedIn, navigate, search]);

    return (
        <div
            role="status"
            className="flex min-h-[50vh] items-center justify-center gap-3 p-8 text-sm"
        >
            <Icon name="spinner" className="animate-spin" />
            {__('Opening the session…', 'iarf-network')}
        </div>
    );
}
