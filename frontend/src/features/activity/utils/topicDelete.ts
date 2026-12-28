/**
 * The group a topic delete is sent to. A group topic listed among the sitewide topics is deleted in its
 * own group, so the server acts on that topic and checks that group's permission. A sitewide topic keeps
 * the scope of the list it is shown in.
 */
export const topicDeleteGroupId = (
    topic: { group_id?: number },
    listGroupId: number | null,
): number | null => (topic.group_id && topic.group_id > 0 ? topic.group_id : listGroupId);
