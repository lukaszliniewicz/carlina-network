import type { Course } from '@/types';
import ActivityItem from '@/features/activity/components/ActivityItem';
import Icon from '@/shared/components/Icon';
import { __ } from '@/shared/i18n/wordpress';
import { coursePath } from '../../../utils/permalinks';
import AccessNotice from '../AccessNotice';
import { isPendingApproval } from '../courseAccess';
import { useCourseContext } from '../courseContextState';
import { courseItemLabels } from '../courseItemLabels';
import { useContentLanguagePath } from '../useContentLanguagePath';
import type { useCourseDiscussion } from '../useCourseDiscussion';
import LoadFailed from '@/shared/components/ui/LoadFailed';

/** The course's news and discussion; the page keeps its filter and the open composer. */
export default function CourseDiscussionTab({
    course,
    discussion,
}: {
    course: Course;
    discussion: ReturnType<typeof useCourseDiscussion>;
}) {
    const contentLanguagePath = useContentLanguagePath();
    const { canReadDiscussion, canJoinDiscussion, isLoggedIn } = useCourseContext();
    const { itemTypeSentence } = courseItemLabels(course);
    const pendingApproval = isPendingApproval(isLoggedIn);
    const {
        activity,
        courseActivityQueryKey,
        discussionFilter,
        setDiscussionFilter,
        setIsPostModalOpen,
        fetchNextPage,
        hasNextPage,
        isFetchingNextPage,
        isPending,
        failed,
    } = discussion;
    if (canReadDiscussion)
        return (
            <div className="course-tab-body">
                <div className="course-discussion animate-fade-in">
                    <div className="course-discussion-controls tour-discussion-header mb-6 flex flex-col items-center justify-between gap-4 md:flex-row lg:mb-0 lg:flex-col lg:items-stretch">
                        <div className="flex bg-white p-1 rounded-lg border border-gray-200 shadow-sm">
                            <button
                                onClick={() => setDiscussionFilter('all')}
                                className={`px-4 py-1.5 text-sm font-bold rounded-md transition-colors lg:flex-1 ${discussionFilter === 'all' ? 'bg-gray-100 text-gray-900' : 'text-gray-500 hover:text-gray-700'}`}
                            >
                                {__('All', 'iarf-network')}
                            </button>
                            <button
                                onClick={() => setDiscussionFilter('type:announcement')}
                                className={`px-4 py-1.5 text-sm font-bold rounded-md transition-colors lg:flex-1 ${discussionFilter === 'type:announcement' ? 'bg-red-50 text-red-600' : 'text-gray-500 hover:text-gray-700'}`}
                            >
                                {__('Announcements', 'iarf-network')}
                            </button>
                        </div>
                        {canJoinDiscussion ? (
                            <button
                                onClick={() => setIsPostModalOpen(true)}
                                className="bg-primary text-white px-4 py-2 rounded-lg font-bold text-sm hover:opacity-90 shadow-sm flex items-center justify-center gap-2 lg:py-2.5"
                            >
                                <Icon name="pen" /> {__('New Post', 'iarf-network')}
                            </button>
                        ) : (
                            <p className="text-sm text-gray-500 lg:text-center">
                                {__(
                                    'You can read this discussion but not post in it.',
                                    'iarf-network',
                                )}
                            </p>
                        )}
                    </div>
                    <div className="course-discussion-feed space-y-6">
                        {activity.map((item) => (
                            <ActivityItem
                                key={item.id}
                                item={item}
                                invalidationKey={courseActivityQueryKey}
                                viewMode="feed"
                                showGroupInfo={false}
                                topicLinkMode="relative"
                                readOnly={!canJoinDiscussion}
                            />
                        ))}
                        {failed && <LoadFailed query={failed} />}
                        {isPending && (
                            <p role="status" className="py-12 text-center text-gray-500">
                                <Icon name="spinner" className="mr-2 animate-spin" />
                                {__('Loading activity...', 'iarf-network')}
                            </p>
                        )}
                        {!isPending && !failed && activity.length === 0 && (
                            <div className="text-center py-12 text-gray-500 border-2 border-dashed border-gray-200 rounded-xl bg-white">
                                {discussionFilter === 'type:announcement'
                                    ? __('No announcements yet.', 'iarf-network')
                                    : __('No discussions yet.', 'iarf-network')}
                            </div>
                        )}
                        {hasNextPage && (
                            <button
                                onClick={() => fetchNextPage()}
                                disabled={isFetchingNextPage}
                                className="w-full py-3 text-primary font-bold hover:bg-gray-100 rounded"
                            >
                                {__('Load More', 'iarf-network')}
                            </button>
                        )}
                    </div>
                </div>
            </div>
        );
    return (
        <div className="course-tab-body">
            <AccessNotice
                placement=""
                refusal={course.capabilities?.view_refusal}
                title={
                    pendingApproval
                        ? __('Account approval required', 'iarf-network')
                        : isLoggedIn
                          ? __('Enrolment required for this discussion', 'iarf-network')
                          : __('Sign in to join the discussion', 'iarf-network')
                }
                description={
                    pendingApproval
                        ? __(
                              'Community discussions become available after your Network account is approved.',
                              'iarf-network',
                          )
                        : isLoggedIn
                          ? itemTypeSentence(
                                __(
                                    "Enrol to read and participate in this webinar's community discussion.",
                                    'iarf-network',
                                ),
                                __(
                                    "Enrol to read and participate in this discussion series' community discussion.",
                                    'iarf-network',
                                ),
                                __(
                                    "Enrol to read and participate in this event's community discussion.",
                                    'iarf-network',
                                ),
                                __(
                                    "Enrol to read and participate in this course's community discussion.",
                                    'iarf-network',
                                ),
                            )
                          : course.access_mode === 'public'
                            ? __(
                                  'Course discussions require an account. The public course content remains accessible without one.',
                                  'iarf-network',
                              )
                            : itemTypeSentence(
                                  __(
                                      'Sign in to access the discussion. Enrolment may also be required for this webinar.',
                                      'iarf-network',
                                  ),
                                  __(
                                      'Sign in to access the discussion. Enrolment may also be required for this series.',
                                      'iarf-network',
                                  ),
                                  __(
                                      'Sign in to access the discussion. Enrolment may also be required for this event.',
                                      'iarf-network',
                                  ),
                                  __(
                                      'Sign in to access the discussion. Enrolment may also be required for this course.',
                                      'iarf-network',
                                  ),
                              )
                }
                targetPath={contentLanguagePath(coursePath(course, 'discussion'))}
            />
        </div>
    );
}
