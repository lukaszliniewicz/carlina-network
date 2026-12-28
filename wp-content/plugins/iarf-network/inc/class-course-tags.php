<?php
/**
 * Course tags. A post belongs to a course only through a whole tag such as "course-12".
 *
 * Every PHP reader of course tags uses this matcher, so the permission check, the hiding
 * rule, the notifications and the mention handler agree. The REGEXP filters in
 * IARF_LMS_Hooks match the same whole tags in SQL; keep the two in step.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Course_Tags {

    /** The tags of a post as trimmed, non-empty strings, in order. Accepts a list or a comma-separated string. */
    public static function tokens( $tags ): array {
        if ( is_array( $tags ) ) $tags = implode( ',', $tags );
        if ( ! is_string( $tags ) || $tags === '' ) return [];
        return array_values( array_filter( array_map( 'trim', explode( ',', $tags ) ), 'strlen' ) );
    }

    /** The distinct course ids that whole course tags name, in the order the tags appear. */
    public static function course_ids( $tags ): array {
        $ids = [];
        foreach ( self::tokens( $tags ) as $token ) {
            if ( preg_match( '/\Acourse-(\d+)\z/i', $token, $match ) ) $ids[] = (int) $match[1];
        }
        return array_values( array_unique( $ids ) );
    }

    /** Whether the tags carry this whole tag, ignoring letter case. */
    public static function has_tag( $tags, string $tag ): bool {
        foreach ( self::tokens( $tags ) as $token ) {
            if ( strcasecmp( $token, $tag ) === 0 ) return true;
        }
        return false;
    }

    /**
     * Whether a member takes a course's post at once, rather than in a digest or not at all. Every all-posts
     * member does; an announcements member takes announcements and nothing else.
     */
    public static function takes_post_at_once( $course_preference, bool $is_announcement ): bool {
        return 'all_posts' === $course_preference || ( 'announcements' === $course_preference && $is_announcement );
    }

    /**
     * Keeps the announcement label only where the author manages every course the post names.
     * Otherwise the label is removed and the post is kept as an ordinary one.
     */
    public static function without_unmanaged_announcement( $tags, int $author_id ) {
        if ( ! self::has_tag( $tags, 'type:announcement' ) ) return $tags;

        $course_ids = self::course_ids( $tags );
        $may_announce = $course_ids !== [] && class_exists( 'IARF_LMS_Access_Policy' );
        foreach ( $course_ids as $course_id ) {
            $may_announce = $may_announce && IARF_LMS_Access_Policy::can_manage_course_id( $course_id, $author_id );
        }
        if ( $may_announce ) return $tags;

        return implode( ',', array_values( array_filter(
            self::tokens( $tags ),
            static fn( string $token ): bool => strcasecmp( $token, 'type:announcement' ) !== 0
        ) ) );
    }

    /** The tags to store for an activity, with the announcement label checked against its author. */
    public static function tags_for_activity( int $activity_id, $tags ) {
        if ( ! self::has_tag( $tags, 'type:announcement' ) ) return $tags;

        $author = new BP_Activity_Activity( $activity_id );
        return self::without_unmanaged_announcement( $tags, (int) ( $author->user_id ?? 0 ) );
    }
}
