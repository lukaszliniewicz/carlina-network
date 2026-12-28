<?php
/**
 * The media of a post is read by whoever may read the post.
 *
 * Before, a reply's or post's file in a course discussion, or in a post hidden sitewide, opened for any
 * signed-in account. The activity rule is the real iarf_user_can_view_activity() and the media policy is the
 * real IARF_Media_Access_Policy; groups, memberships, tags and course enrolments are in-memory fixtures.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['media_visibility_groups'] = [
    4 => (object) [ 'id' => 4, 'status' => 'public' ],
    8 => (object) [ 'id' => 8, 'status' => 'private' ],
];
$GLOBALS['media_visibility_members'] = [ 8 => [ 22 ], 4 => [ 23 ] ];
$GLOBALS['media_visibility_admins'] = [ 1 => true ];
$GLOBALS['media_visibility_course_readers'] = [ 41 => [ 33 ] ];
$GLOBALS['media_visibility_activities'] = [];
$GLOBALS['media_visibility_meta'] = [];
$GLOBALS['media_visibility_current_user'] = 0;

final class BP_Activity_Activity {
    public int $id = 0;
    public int $user_id = 0;
    public string $type = 'activity_update';
    public string $component = 'activity';
    public int $item_id = 0;
    public int $secondary_item_id = 0;
    public int $hide_sitewide = 0;
    public int $is_spam = 0;

    public function __construct( int $id ) {
        $source = $GLOBALS['media_visibility_activities'][ $id ] ?? null;
        if ( $source ) {
            foreach ( get_object_vars( $source ) as $key => $value ) {
                $this->{$key} = $value;
            }
        }
    }
}

final class Media_Visibility_WPDB {
    public string $prefix = 'wp_';

    public function prepare( $query, ...$args ) {
        return [ 'query' => $query, 'args' => $args ];
    }

    public function get_var( $prepared ) {
        return null;
    }
}
$GLOBALS['wpdb'] = new Media_Visibility_WPDB();

function media_visibility_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Media activity visibility policy test failed: {$message}\n" );
        exit( 1 );
    }
}

function add_action( ...$args ): void {
    unset( $args );
}
function add_filter( ...$args ): void {
    unset( $args );
}
function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?? '';
}
function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}
function get_current_user_id(): int {
    return (int) $GLOBALS['media_visibility_current_user'];
}
function user_can( $user_id, $capability ): bool {
    return 'manage_options' === $capability && ! empty( $GLOBALS['media_visibility_admins'][ (int) $user_id ] );
}
function is_super_admin( $user_id = null ): bool {
    return ! empty( $GLOBALS['media_visibility_admins'][ (int) $user_id ] );
}
function groups_get_group( $args ) {
    return $GLOBALS['media_visibility_groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
}
function groups_is_user_admin( $user_id, $group_id ): bool {
    unset( $user_id, $group_id );
    return false;
}
function groups_is_user_mod( $user_id, $group_id ): bool {
    unset( $user_id, $group_id );
    return false;
}
function groups_is_user_member( $user_id, $group_id ): bool {
    return in_array( (int) $user_id, $GLOBALS['media_visibility_members'][ (int) $group_id ] ?? [], true );
}
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    unset( $single );
    return $GLOBALS['media_visibility_meta'][ (int) $activity_id ][ (string) $key ] ?? '';
}

final class IARF_LMS_Access_Policy {
    public static function course( $course_id ) {
        return 41 === (int) $course_id ? (object) [ 'id' => 41 ] : null;
    }

    public static function can_read_discussion( $course, $user_id ): bool {
        return in_array( (int) $user_id, $GLOBALS['media_visibility_course_readers'][ (int) $course->id ] ?? [], true );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-uploads.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';

function media_visibility_activity( int $id, int $user_id, string $type, string $component, int $item_id = 0, int $secondary_item_id = 0, int $hide_sitewide = 0, string $course_tags = '' ): void {
    $GLOBALS['media_visibility_activities'][ $id ] = (object) [
        'id'                => $id,
        'user_id'           => $user_id,
        'type'              => $type,
        'component'         => $component,
        'item_id'           => $item_id,
        'secondary_item_id' => $secondary_item_id,
        'hide_sitewide'     => $hide_sitewide,
        'is_spam'           => 0,
    ];
    if ( '' !== $course_tags ) {
        $GLOBALS['media_visibility_meta'][ $id ]['iarf_activity_tags'] = $course_tags;
    }
}

media_visibility_activity( 10, 9, 'activity_update', 'activity' );
media_visibility_activity( 11, 9, 'activity_update', 'activity', 0, 0, 1 );
media_visibility_activity( 12, 9, 'activity_update', 'activity', 0, 0, 0, 'course-41' );
media_visibility_activity( 13, 23, 'activity_update', 'groups', 4 );
media_visibility_activity( 14, 22, 'activity_update', 'groups', 8 );
media_visibility_activity( 20, 40, 'activity_comment', 'activity', 10, 10 );
media_visibility_activity( 21, 40, 'activity_comment', 'activity', 11, 11 );
media_visibility_activity( 22, 40, 'activity_comment', 'activity', 12, 12 );
media_visibility_activity( 30, 34, 'activity_comment', 'activity', 31, 31 );
media_visibility_activity( 31, 8, 'activity_update', 'groups', 77 );

// The file's own registry values are stale on purpose: the live activity decides.
$reference = static fn( int $activity_id ): array => [
    'reference_type' => 'activity',
    'reference_id'   => $activity_id,
    'visibility'     => 'public',
    'group_id'       => 0,
    'owner_user_id'  => 0,
];
$object = [ 'id' => 71, 'owner_user_id' => 99, 'state' => 'ready' ];
$can_read = static fn( int $activity_id, int $viewer ): bool => IARF_Media_Access_Policy::can_view_object(
    $object,
    [ $reference( $activity_id ) ],
    $viewer
);

media_visibility_assert( $can_read( 10, 15 ), 'a sitewide post keeps its media for signed-in members' );
media_visibility_assert( ! $can_read( 10, 0 ), 'a sitewide post stays members-only for visitors' );
media_visibility_assert( ! $can_read( 11, 15 ), 'a post hidden sitewide must not open its media to a member who may not read the post' );
media_visibility_assert( $can_read( 11, 9 ), 'the author of a hidden post reads its media' );
media_visibility_assert( ! $can_read( 12, 15 ), 'a course discussion must not open its media to a member outside the course' );
media_visibility_assert( $can_read( 12, 33 ), 'a course reader reads the media of the course discussion' );
media_visibility_assert( ! $can_read( 12, 0 ), 'a course discussion is not read by a visitor' );
media_visibility_assert( ! $can_read( 12, 9 ), 'the author of a course discussion needs the course too' );
media_visibility_assert( IARF_Media_Access_Policy::is_public( $object, [ $reference( 13 ) ] ), 'a post in a public group stays public' );
media_visibility_assert( ! $can_read( 14, 21 ), 'a non-member does not read the media of a private group post' );
media_visibility_assert( $can_read( 14, 22 ), 'a group member reads the media of a private group post' );
media_visibility_assert( $can_read( 20, 15 ), 'a reply on a sitewide post keeps its media for signed-in members' );
media_visibility_assert( ! $can_read( 21, 15 ), 'a reply on a hidden post must not open its media to a member who may not read the post' );
media_visibility_assert( ! $can_read( 22, 15 ), 'a reply in a course discussion must not open its media outside the course' );

// A file whose group is gone fails closed: only its owner, the reply's author, keeps access.
$orphan_reply = [ [ 'reference_type' => 'activity', 'reference_id' => 30, 'visibility' => 'members', 'owner_user_id' => 999 ] ];
media_visibility_assert( IARF_Media_Access_Policy::can_view_object( $object, $orphan_reply, 34 ), 'the reply author keeps access when the group is missing' );
media_visibility_assert( ! IARF_Media_Access_Policy::can_view_object( $object, $orphan_reply, 15 ), 'a member does not read a reply whose group is missing' );

echo "Media activity visibility policy test passed.\n";
