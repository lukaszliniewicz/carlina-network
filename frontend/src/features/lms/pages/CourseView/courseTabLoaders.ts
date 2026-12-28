import React from 'react';
import { toDocumentHref } from '@/shared/navigation/networkNavPolicy';
import { loadChunkSpeculatively, loadChunkWithRecovery } from '@/shared/utils/chunkRecovery';

/*
 * The course tabs load their code when they are opened. The discussion tab is the heaviest
 * (the activity card with its reply and edit forms, polls and link cards), so it is split first,
 * then participants, notifications and work. A tab's code starts loading when the pointer or the
 * keyboard reaches its link. That early load never reloads the page; the real open loads the
 * code again, with recovery.
 */

type TabModule = { default: unknown };

const discussionTab = () => import('./tabs/CourseDiscussionTab');
const participantsTab = () => import('./tabs/CourseParticipantsTab');
const notificationsTab = () => import('./tabs/CourseNotificationsTab');
const workTab = () =>
    import('./tabs/CourseLearningTabs').then((module) => ({ default: module.CourseWorkTab }));
const progressTab = () =>
    import('./tabs/CourseLearningTabs').then((module) => ({ default: module.CourseProgressTab }));

export const LazyCourseDiscussionTab = React.lazy(() => loadChunkWithRecovery(discussionTab));
export const LazyCourseParticipantsTab = React.lazy(() => loadChunkWithRecovery(participantsTab));
export const LazyCourseNotificationsTab = React.lazy(() => loadChunkWithRecovery(notificationsTab));
export const LazyCourseWorkTab = React.lazy(() => loadChunkWithRecovery(workTab));
export const LazyCourseProgressTab = React.lazy(() => loadChunkWithRecovery(progressTab));

const tabLoaders: Record<string, () => Promise<TabModule>> = {
    discussion: discussionTab,
    students: participantsTab,
    notifications: notificationsTab,
    work: workTab,
    progress: progressTab,
};

/** Starts a tab's code loading. A failure stays silent: the real open loads the code again. */
export function preloadCourseTab(tabId: string): void {
    const load: (() => Promise<TabModule>) | undefined = tabLoaders[tabId];
    if (load) void loadChunkSpeculatively(load);
}

/** Starts the code of the course tab whose link the pointer or the keyboard has reached. */
export function preloadCourseTabFromEvent(
    target: EventTarget | null,
    tabs: readonly { id: string; href?: string }[],
): void {
    const link = (target as Element | null)?.closest?.('a[href]');
    if (!link) return;
    const href = link.getAttribute('href');
    const tab = tabs.find((item) => item.href !== undefined && toDocumentHref(item.href) === href);
    if (tab) preloadCourseTab(tab.id);
}
