import type { Course } from '@/types';
import Icon from '@/shared/components/Icon';
import { __, sprintf } from '@/shared/i18n/wordpress';
import { interpolate } from '@/shared/i18n/interpolate';
import { networkName } from '@/shared/utils/networkIdentity';
import { coursePath } from '../../../utils/permalinks';
import { cardRefusals, contentAccessNotice, isPendingApproval } from '../courseAccess';
import { useCourseContext } from '../courseContextState';
import { courseItemLabels } from '../courseItemLabels';
import { getLoginUrl } from '../courseLoginUrl';
import CourseRefusalText from '../CourseRefusalText';
import { REGISTER_URL } from '../courseSettings';
import { useContentLanguagePath } from '../useContentLanguagePath';

/** At the top of About: what this reader may open, and how to open the rest. */
export default function AboutAccessNotices({ course }: { course: Course }) {
    const contentLanguagePath = useContentLanguagePath();
    const context = useCourseContext();
    const { hasFullAccess, isLoggedIn, canEnroll, enrolRefusal, enrollMutation } = context;
    const { isWebinar, itemTypeSentence } = courseItemLabels(course);
    const pendingApproval = isPendingApproval(isLoggedIn);
    const notice = contentAccessNotice(course, context);
    const reasons = cardRefusals(notice.refusal, enrolRefusal);
    return (
        <>
            {!hasFullAccess && (
                <div className="mb-8 overflow-hidden rounded-2xl bg-gradient-to-r from-blue-50 to-indigo-50 border border-blue-100 shadow-sm flex flex-col sm:flex-row items-start gap-5 p-5 md:p-6">
                    <div className="flex-shrink-0 w-12 h-12 bg-white rounded-full flex items-center justify-center shadow-sm border border-blue-50 text-primary mt-1">
                        <Icon
                            name={isLoggedIn ? 'unlock-keyhole' : 'user-lock'}
                            className="text-xl"
                        />
                    </div>
                    <div className="flex-1">
                        {reasons.view ? (
                            <p className="text-sm text-blue-800/80 leading-relaxed mb-4">
                                <CourseRefusalText refusal={reasons.view} />
                            </p>
                        ) : (
                            <>
                                <h4 className="font-bold text-blue-900 text-lg mb-1.5">
                                    {/* One notice, one wording: the Content tab's. */}
                                    {notice.title}
                                </h4>
                                <p className="text-sm text-blue-800/80 leading-relaxed mb-4">
                                    {pendingApproval
                                        ? __(
                                              'Your Network account is still pending approval. You can continue to view public content, but member and enrolment features are not available yet.',
                                              'iarf-network',
                                          )
                                        : isLoggedIn && !canEnroll
                                          ? notice.description
                                          : isLoggedIn
                                            ? itemTypeSentence(
                                                  __(
                                                      'Please enrol in this webinar to access live session Zoom links, past recordings, course materials, and the community discussion board.',
                                                      'iarf-network',
                                                  ),
                                                  __(
                                                      'Please enrol in this discussion series to access live session Zoom links, past recordings, course materials, and the community discussion board.',
                                                      'iarf-network',
                                                  ),
                                                  __(
                                                      'Please enrol in this event to access live session Zoom links, past recordings, course materials, and the community discussion board.',
                                                      'iarf-network',
                                                  ),
                                                  __(
                                                      'Please enrol in this course to access live session Zoom links, past recordings, course materials, and the community discussion board.',
                                                      'iarf-network',
                                                  ),
                                              )
                                            : course.access_mode === 'members'
                                              ? itemTypeSentence(
                                                    sprintf(
                                                        /* translators: %s: name of the network. */
                                                        __(
                                                            "Sign in with an account on the %s to access this webinar's content. Discussions also require an account.",
                                                            'iarf-network',
                                                        ),
                                                        networkName(),
                                                    ),
                                                    sprintf(
                                                        /* translators: %s: name of the network. */
                                                        __(
                                                            "Sign in with an account on the %s to access this discussion series' content. Discussions also require an account.",
                                                            'iarf-network',
                                                        ),
                                                        networkName(),
                                                    ),
                                                    sprintf(
                                                        /* translators: %s: name of the network. */
                                                        __(
                                                            "Sign in with an account on the %s to access this event's content. Discussions also require an account.",
                                                            'iarf-network',
                                                        ),
                                                        networkName(),
                                                    ),
                                                    sprintf(
                                                        /* translators: %s: name of the network. */
                                                        __(
                                                            "Sign in with an account on the %s to access this course's content. Discussions also require an account.",
                                                            'iarf-network',
                                                        ),
                                                        networkName(),
                                                    ),
                                                )
                                              : __(
                                                    'Sign in or create an account, then enrol to view materials, access session links, and join the conversation.',
                                                    'iarf-network',
                                                )}
                                </p>
                            </>
                        )}
                        {pendingApproval ? (
                            <span className="text-sm font-bold text-blue-900">
                                {__('Your account is awaiting approval.', 'iarf-network')}
                            </span>
                        ) : enrolRefusal ? (
                            reasons.enrol && (
                                <p className="text-sm font-bold text-blue-900">
                                    <CourseRefusalText refusal={reasons.enrol} />
                                </p>
                            )
                        ) : isLoggedIn ? (
                            canEnroll && (
                                <button
                                    onClick={() => enrollMutation.mutate()}
                                    disabled={enrollMutation.isPending}
                                    className="w-fit whitespace-nowrap bg-primary text-white hover:text-white px-6 py-2.5 rounded-lg font-bold shadow-sm hover:bg-blue-700 transition-colors disabled:opacity-70 text-sm flex items-center gap-2"
                                >
                                    {enrollMutation.isPending
                                        ? __('Processing...', 'iarf-network')
                                        : isWebinar
                                          ? __('Register Now', 'iarf-network')
                                          : __('Enrol now', 'iarf-network')}
                                    {!enrollMutation.isPending && (
                                        <Icon name="arrow-right" className="text-xs" />
                                    )}
                                </button>
                            )
                        ) : (
                            <div className="flex flex-wrap gap-3">
                                <a
                                    href={getLoginUrl(contentLanguagePath(coursePath(course)))}
                                    className="h-11 box-border w-fit whitespace-nowrap bg-primary text-white hover:text-white border border-transparent px-6 py-2.5 rounded-lg font-bold shadow-sm hover:bg-blue-700 transition-colors text-sm leading-5 flex items-center justify-center no-underline"
                                >
                                    {__('Log In', 'iarf-network')}
                                </a>
                                <a
                                    href={REGISTER_URL}
                                    className="h-11 box-border w-fit whitespace-nowrap bg-white text-primary border border-blue-200 px-6 py-2.5 rounded-lg font-bold shadow-sm hover:bg-blue-50 transition-colors text-sm leading-5 flex items-center justify-center no-underline"
                                >
                                    {__('Create an Account', 'iarf-network')}
                                </a>
                            </div>
                        )}
                    </div>
                </div>
            )}

            {hasFullAccess && !isLoggedIn && !course.share_access && (
                <div className="mb-8 rounded-xl border border-blue-100 bg-blue-50 p-4 text-sm text-blue-900 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <span>
                        {interpolate(
                            __(
                                '<strong>This content is public.</strong> Sign in to join the discussion, enrol, track progress, and manage notifications.',
                                'iarf-network',
                            ),
                            { strong: <strong /> },
                        )}
                    </span>
                    <a
                        href={getLoginUrl(contentLanguagePath(coursePath(course)))}
                        className="font-bold text-primary whitespace-nowrap"
                    >
                        {__('Sign in', 'iarf-network')}
                    </a>
                </div>
            )}

            {hasFullAccess && isLoggedIn && (canEnroll || enrolRefusal) && (
                <div className="mb-8 rounded-xl border border-green-100 bg-green-50 p-4 text-sm text-green-900 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <span>
                        {__(
                            'Content is available now. Enrol to track progress and receive course notifications.',
                            'iarf-network',
                        )}
                    </span>
                    {enrolRefusal ? (
                        <span className="font-bold text-green-800">
                            <CourseRefusalText refusal={enrolRefusal} />
                        </span>
                    ) : (
                        <button
                            onClick={() => enrollMutation.mutate()}
                            disabled={enrollMutation.isPending}
                            className="font-bold text-green-800 whitespace-nowrap disabled:opacity-60"
                        >
                            {enrollMutation.isPending
                                ? __('Enrolling…', 'iarf-network')
                                : __('Enrol', 'iarf-network')}
                        </button>
                    )}
                </div>
            )}

            {hasFullAccess && pendingApproval && !course.share_access && (
                <div className="mb-8 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    {interpolate(
                        __(
                            '<strong>This content is public.</strong> Discussion, enrolment, progress, and notification features will become available after your account is approved.',
                            'iarf-network',
                        ),
                        { strong: <strong /> },
                    )}
                </div>
            )}
        </>
    );
}
