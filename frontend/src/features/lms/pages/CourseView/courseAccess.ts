import type { Course, CourseRefusal, CourseSyllabusItem } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import { unitSharedUntil } from '../../share/shareLinks';
import type { CourseContextValue } from './courseContextState';
import { courseItemLabels } from './courseItemLabels';
import { settings } from './courseSettings';

export const isPendingApproval = (isLoggedIn: boolean): boolean =>
    isLoggedIn && settings.approval_status === 'pending';

/** A share link may open one session of an item that is otherwise closed to this reader. */
export const opensUnit = (
    course: Course,
    unit: CourseSyllabusItem,
    hasFullAccess: boolean | undefined,
): boolean => Boolean(hasFullAccess) || unitSharedUntil(course, unit) !== null;

/**
 * The reasons one card shows: the content's in its notice and the enrolment's where the button
 * stands. A message given for both is said once, in the notice, with whichever link it names.
 */
export function cardRefusals(view: CourseRefusal | null | undefined, enrol: CourseRefusal | null) {
    return view && view.message === enrol?.message
        ? { view: { ...view, link: view.link || enrol.link }, enrol: null }
        : { view, enrol };
}

/** The enrol or sign-in notice of the content tab, also offered by a text's own page. */
export function contentAccessNotice(
    course: Course,
    {
        isLoggedIn,
        canEnroll,
        enrolRefusal,
    }: Pick<CourseContextValue, 'isLoggedIn' | 'canEnroll' | 'enrolRefusal'>,
) {
    const { itemTypeSentence } = courseItemLabels(course);
    // A site's reason for closing the content takes the place of the title and description.
    const refusal = course.capabilities?.view_refusal ?? null;
    // Nothing to press: say why, instead of asking for an enrolment that cannot be made. A site's
    // own reason for refusing says why already, so enrolment is not called closed beside it.
    if (
        isLoggedIn &&
        !canEnroll &&
        !isPendingApproval(isLoggedIn) &&
        (course.is_full || !enrolRefusal)
    )
        return course.is_full
            ? {
                  refusal,
                  title: __('All places are taken', 'iarf-network'),
                  description: __(
                      'You can enrol if a place becomes free. Until then, the introduction and the programme are open to read.',
                      'iarf-network',
                  ),
              }
            : {
                  refusal,
                  title: __('Enrolment is closed', 'iarf-network'),
                  description: __(
                      'New enrolments are not being taken. The introduction and the programme are open to read.',
                      'iarf-network',
                  ),
              };
    return {
        refusal,
        title: isPendingApproval(isLoggedIn)
            ? __('Account approval required', 'iarf-network')
            : isLoggedIn
              ? __('Enrolment required', 'iarf-network')
              : course.access_mode === 'members'
                ? __('Network account required', 'iarf-network')
                : __('Sign in and enrol', 'iarf-network'),
        description: isPendingApproval(isLoggedIn)
            ? __(
                  'Member and enrolment-only content will become available after your account is approved.',
                  'iarf-network',
              )
            : isLoggedIn
              ? itemTypeSentence(
                    __(
                        "Enrol to access this webinar's lessons, recordings, live links, and materials.",
                        'iarf-network',
                    ),
                    __(
                        "Enrol to access this discussion series' lessons, recordings, live links, and materials.",
                        'iarf-network',
                    ),
                    __(
                        "Enrol to access this event's lessons, recordings, live links, and materials.",
                        'iarf-network',
                    ),
                    __(
                        "Enrol to access this course's lessons, recordings, live links, and materials.",
                        'iarf-network',
                    ),
                )
              : itemTypeSentence(
                    __(
                        "This webinar's content is not public. Sign in to continue.",
                        'iarf-network',
                    ),
                    __(
                        "This discussion series' content is not public. Sign in to continue.",
                        'iarf-network',
                    ),
                    __("This event's content is not public. Sign in to continue.", 'iarf-network'),
                    __("This course's content is not public. Sign in to continue.", 'iarf-network'),
                ),
    };
}
