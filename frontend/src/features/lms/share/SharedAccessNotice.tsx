import './courseShare.css';
import { Link } from 'react-router';
import type { Course, CourseSyllabusItem } from '@/types';
import { interpolate } from '@/shared/i18n/interpolate';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { displayLocale } from '@/shared/i18n/locale';
import { sharedWithVisitor, unitSharedUntil } from './shareLinks';
import type { ShareLinkStatus } from './useOpenedShareLink';

/**
 * The line under the tabs for someone who came by a share link: what it opens and until when,
 * or why it did not.
 */
export default function SharedAccessNotice({
    course,
    status,
    onRetry,
    currentUnitId,
    unitHref,
    signInHref,
    registerHref,
    isLoggedIn,
}: {
    course: Course;
    status: ShareLinkStatus;
    onRetry: () => void;
    /** The session on show. */
    currentUnitId: number | null;
    unitHref: (unit: CourseSyllabusItem) => string;
    signInHref: string;
    registerHref: string;
    isLoggedIn: boolean;
}) {
    if (course.capabilities?.can_view_content) return null;
    const shared = sharedWithVisitor(course);

    if (!shared) {
        // Opened, and yet nothing came of it: the browser did not keep the link's cookie.
        const refused = status === 'failed' || status === 'opened';
        if (status !== 'closed' && !refused) return null;
        return (
            <div role="status" className="course-share-notice is-closed">
                <p>
                    {refused
                        ? __(
                              'This link could not be opened just now. Please check that your browser allows cookies for this site, then try again.',
                              'iarf-network',
                          )
                        : __(
                              'This link no longer works. Please ask the person who sent it for a new one.',
                              'iarf-network',
                          )}
                </p>
                {refused && (
                    <button type="button" onClick={onRetry}>
                        {__('Try again', 'iarf-network')}
                    </button>
                )}
            </div>
        );
    }

    // On a session a link opens, the line is about that session; elsewhere, about one it opens.
    const here = shared.units.find((unit) => Number(unit.id) === currentUnitId);
    const other = here ? undefined : shared.units[0];
    const about = here ?? other;
    const until = new Date(
        (about && unitSharedUntil(course, about)) || shared.until,
    ).toLocaleDateString(displayLocale(), { dateStyle: 'long' });
    return (
        <div className="course-share-notice">
            <p>
                {!other
                    ? sprintf(
                          /* translators: %s: a date. */
                          __('Shared with you by link. Open until %s.', 'iarf-network'),
                          until,
                      )
                    : interpolate(
                          sprintf(
                              /* translators: <session/> is the title of a session, as a link; %s: a date. */
                              __('Your link opens <session/> until %s.', 'iarf-network'),
                              until,
                          ),
                          {
                              session: <Link to={unitHref(other)}>{other.title}</Link>,
                          },
                      )}
            </p>
            {!isLoggedIn && (
                <p>
                    {interpolate(
                        __(
                            '<signin>Sign in</signin> or <join>create an account</join> for the rest and the discussion.',
                            'iarf-network',
                        ),
                        {
                            signin: <a href={signInHref} />,
                            join: <a href={registerHref} />,
                        },
                    )}
                </p>
            )}
        </div>
    );
}
