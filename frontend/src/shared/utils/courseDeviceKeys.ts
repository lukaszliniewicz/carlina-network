/**
 * Keys on this device that hold a person's course material: unsaved course text and where a
 * learner stopped. Signing out and a change of user remove them (`browserPrivacy.ts`); the
 * modules that write them build their keys from these prefixes.
 */
export const COURSE_DEVICE_DRAFT_PREFIX = 'iarf-lms-text-draft:';
export const LEARNER_PLACE_PREFIX = 'iarf-learner-place:';
