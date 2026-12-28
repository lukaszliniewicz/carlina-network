<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What happens to a topic's guests when one of its posts leaves the topic, by an edit of the
 * title or by a move into another topic. Shared by both paths, so they cannot disagree.
 *
 * 'keep': another root post still carries the old title, so the guests stay with that discussion.
 * 'carry': the new title is free, so the guests are copied to it and the old rows go.
 * 'drop': the new title is empty or already a discussion, so no guest reaches it and the old rows
 * go. A later post under the old title would otherwise reach these guests.
 */
function iarf_topic_access_title_change_plan( bool $old_title_kept, bool $new_title_free ): string {
    if ( $old_title_kept ) return 'keep';
    return $new_title_free ? 'carry' : 'drop';
}
