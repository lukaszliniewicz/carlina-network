<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Plain-English draft versus live provenance for course write responses.
 *
 * The working draft and the live course are separate revisions; a save never
 * publishes. This class reports that distinction without mutating anything.
 */
final class IARF_LMS_Draft_Status {
    /**
     * @param int $course_id Course ID.
     * @return array{state:string,draft_content_revision:int,live_content_revision:?int,live_revision_id:int,publishing_revision_id:int,message:string}|null
     */
    public static function for_course( $course_id ) {
        global $wpdb;
        $course_id = (int) $course_id;
        if ( $course_id < 1 ) return null;

        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT content_revision, status, published_revision_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            $course_id
        ), ARRAY_A );
        if ( ! $course ) return null;

        $draft_content_revision = (int) $course['content_revision'];
        $live_revision_id       = (int) $course['published_revision_id'];
        $live_content_revision  = null;
        if ( $live_revision_id > 0 ) {
            $live = $wpdb->get_var( $wpdb->prepare(
                "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d AND course_id = %d",
                $live_revision_id,
                $course_id
            ) );
            if ( null !== $live ) $live_content_revision = (int) $live;
        }

        $publishing_revision_id      = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE course_id = %d AND revision_state = 'candidate' ORDER BY id DESC LIMIT 1",
            $course_id
        ) );
        $publishing_content_revision = 0;
        if ( $publishing_revision_id > 0 ) {
            $publishing_content_revision = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id = %d AND course_id = %d",
                $publishing_revision_id,
                $course_id
            ) );
        }

        $published = 'published' === (string) ( $course['status'] ?? '' )
            && $live_revision_id > 0
            && null !== $live_content_revision;

        if ( $publishing_revision_id > 0 ) {
            $state   = 'publishing';
            $message = sprintf( 'Publication of content revision %d is in progress. Poll publication_status until it is terminal.', $publishing_content_revision );
        } elseif ( ! $published ) {
            $state   = 'unpublished';
            $message = sprintf( 'Saved to the working draft (content revision %d). This course has no live revision.', $draft_content_revision );
        } elseif ( $draft_content_revision === $live_content_revision ) {
            $state   = 'live';
            $message = sprintf( 'The working draft is live (content revision %d).', $draft_content_revision );
        } else {
            $state   = 'draft_ahead';
            $message = sprintf( 'Saved to the working draft (content revision %d). Visitors still see content revision %d until a publication request succeeds.', $draft_content_revision, $live_content_revision );
        }

        return [
            'state'                  => $state,
            'draft_content_revision' => $draft_content_revision,
            'live_content_revision'  => $live_content_revision,
            'live_revision_id'       => $live_revision_id,
            'publishing_revision_id' => $publishing_revision_id,
            'message'                => $message,
        ];
    }
}
