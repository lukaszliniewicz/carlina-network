import type { Step } from 'react-joyride';
import type { Course } from '@/types';
import { __ } from '@/shared/i18n/wordpress';
import { courseHasResources } from './courseHasResources';
import { courseItemLabels, isSingleSessionWebinar } from './courseItemLabels';

/** A step of the guided tour and the tab it is on. */
type CourseTourStep = Step & {
    tab: string;
};

export function courseTourSteps({
    course,
    activeTab,
    hasFullAccess,
    wideOutline,
}: {
    course: Course;
    activeTab: string;
    hasFullAccess: boolean | undefined;
    wideOutline: boolean;
}): CourseTourStep[] {
    const { itemTypeSentence } = courseItemLabels(course);
    return [
        {
            target: '.tour-header',
            content: itemTypeSentence(
                __(
                    'This header identifies the webinar and its access status. The toolbar above lets you choose the timezone and course language, or save sessions to your calendar.',
                    'iarf-network',
                ),
                __(
                    'This header identifies the discussion series and its access status. The toolbar above lets you choose the timezone and course language, or save sessions to your calendar.',
                    'iarf-network',
                ),
                __(
                    'This header identifies the event and its access status. The toolbar above lets you choose the timezone and course language, or save sessions to your calendar.',
                    'iarf-network',
                ),
                __(
                    'This header identifies the course and its access status. The toolbar above lets you choose the timezone and course language, or save sessions to your calendar.',
                    'iarf-network',
                ),
            ),
            skipBeacon: true,
            placement: 'bottom' as const,
            tab: activeTab,
        },
        {
            target: '.tour-tabs',
            content:
                hasFullAccess && courseHasResources(course)
                    ? itemTypeSentence(
                          __(
                              'Use these tabs to move between the overview, webinar content, resources, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                          __(
                              'Use these tabs to move between the overview, series content, resources, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                          __(
                              'Use these tabs to move between the overview, event recordings, resources, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                          __(
                              'Use these tabs to move between the overview, course content, resources, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                      )
                    : itemTypeSentence(
                          __(
                              'Use these tabs to move between the overview, webinar content, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                          __(
                              'Use these tabs to move between the overview, series content, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                          __(
                              'Use these tabs to move between the overview, event recordings, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                          __(
                              'Use these tabs to move between the overview, course content, participants, discussion, and notification settings.',
                              'iarf-network',
                          ),
                      ),
            placement: 'bottom' as const,
            tab: activeTab,
        },
        ...(!isSingleSessionWebinar(course)
            ? [
                  {
                      // The outline beside the page from 1024 px, "Contents" below it (6.2).
                      ...(wideOutline
                          ? { target: '.tour-content-sidebar', placement: 'right' as const }
                          : { target: '.course-contents-button', placement: 'bottom' as const }),
                      content: __(
                          'The sessions in course order, with their dates and the next one marked. Shared materials are in the Resources tab when provided.',
                          'iarf-network',
                      ),
                      tab: 'content',
                  },
              ]
            : []),
        {
            target: '.tour-content-main-header',
            content: __(
                'The selected session opens here with its details, live joining information, materials, and any recording that is available. Upcoming sessions do not show a video player.',
                'iarf-network',
            ),
            placement: 'bottom' as const,
            tab: 'content',
        },
        {
            target: '.tour-participants-list',
            content: __(
                'See the other registered participants here. Select a name to view that member’s profile or start a direct conversation.',
                'iarf-network',
            ),
            placement: 'top' as const,
            tab: 'students',
        },
        {
            target: '.tour-discussion-header',
            content: __(
                'Use this area for updates and discussion. You can filter announcements or start a new topic for the group.',
                'iarf-network',
            ),
            placement: 'bottom' as const,
            tab: 'discussion',
        },
        {
            target: '.tour-notifications-area',
            content: itemTypeSentence(
                __('Choose how often you receive updates from this webinar.', 'iarf-network'),
                __(
                    'Choose how often you receive updates from this discussion series.',
                    'iarf-network',
                ),
                __('Choose how often you receive updates from this event.', 'iarf-network'),
                __('Choose how often you receive updates from this course.', 'iarf-network'),
            ),
            placement: 'top' as const,
            tab: 'notifications',
        },
    ];
}
