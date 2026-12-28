// Tags that route a post (into a course's discussion, as a discussion or an announcement) are
// not keywords, so they stay out of the tag chips under a post.
const ROUTING_TAG = /^(?:course-\d+|type:.+)$/;

export const keywordTags = (tags: readonly string[] | null | undefined): string[] =>
    (tags ?? []).filter((tag) => !ROUTING_TAG.test(tag.trim()));
