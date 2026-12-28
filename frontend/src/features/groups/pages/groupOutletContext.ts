import type { Group } from '@/types';
import type { SharedGroupTopicThread } from '@/api';

type GroupAccessMode = 'full_group' | 'topic_guest' | 'meeting_guest' | 'poll_guest' | 'none';
export interface GroupOutletContext {
    group: Group;
    accessMode?: GroupAccessMode;
    sharedTopicContext?: SharedGroupTopicThread | null;
}
