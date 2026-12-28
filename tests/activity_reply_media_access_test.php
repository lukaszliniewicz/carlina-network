<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_test_activity_rows'] = [];
$GLOBALS['iarf_test_group_status'] = [
    4 => 'public',
    8 => 'private',
    9 => 'hidden',
    78 => 'archived',
];
$GLOBALS['iarf_test_group_members'] = [
    4 => [ 23 ],
    8 => [ 22 ],
    9 => [ 24 ],
];
$GLOBALS['iarf_test_admin_ids'] = [ 1 ];
$GLOBALS['iarf_test_topic_guests'] = [ 8 => [ 'Allowed topic' => [ 27 ] ] ];

#[AllowDynamicProperties]
final class Activity_Reply_Media_Test_BP_Activity_Activity {
    public int $id = 0;

    public function __construct( int $activity_id ) {
        foreach ( $GLOBALS['iarf_test_activity_rows'][ $activity_id ] ?? [] as $key => $value ) {
            $this->{$key} = $value;
        }
    }
}

if ( ! class_exists( 'BP_Activity_Activity' ) ) {
    class_alias( Activity_Reply_Media_Test_BP_Activity_Activity::class, 'BP_Activity_Activity' );
}

function add_action( ...$args ): void { unset( $args ); }
function add_filter( ...$args ): void { unset( $args ); }

function sanitize_key( $value ): string {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ) ?? '';
}
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function bp_activity_get_meta( $activity_id, $key, $single ) { return 10 === $activity_id ? 'Allowed topic' : ''; }
function iarf_can_view_group_topic( $user_id, $group_id, $title ): bool {
    return iarf_user_has_full_group_access( $user_id, $group_id )
        || in_array( $user_id, $GLOBALS['iarf_test_topic_guests'][ $group_id ][ $title ] ?? [], true );
}

function user_can( int $user_id, string $capability ): bool {
    return 'manage_options' === $capability && in_array( $user_id, $GLOBALS['iarf_test_admin_ids'], true );
}

function groups_get_group( array $args ) {
    $group_id = (int) ( $args['group_id'] ?? 0 );
    if ( ! array_key_exists( $group_id, $GLOBALS['iarf_test_group_status'] ) ) {
        return null;
    }

    return (object) [
        'id'     => $group_id,
        'status' => $GLOBALS['iarf_test_group_status'][ $group_id ],
    ];
}

function iarf_user_has_full_group_access( int $user_id, int $group_id ): bool {
    return in_array( $user_id, $GLOBALS['iarf_test_group_members'][ $group_id ] ?? [], true );
}

// The activity rule is the real iarf_user_can_view_activity(), tested in media_activity_visibility_policy_test.php.
// This test covers the media rules that follow it, so the rule allows every activity here.
function iarf_user_can_view_activity( $activity, $user_id = null ): bool {
    unset( $activity, $user_id );
    return true;
}

function activity_reply_media_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Activity reply media access test failed: {$message}\n" );
        exit( 1 );
    }
}

function activity_reply_media_row(
    int $id,
    int $user_id,
    string $type,
    string $component,
    int $item_id = 0,
    int $secondary_item_id = 0,
    int $is_spam = 0
): array {
    return [
        'id'                => $id,
        'user_id'           => $user_id,
        'type'              => $type,
        'component'         => $component,
        'item_id'           => $item_id,
        'secondary_item_id' => $secondary_item_id,
        'is_spam'            => $is_spam,
    ];
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-uploads.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';

$GLOBALS['iarf_test_activity_rows'] = [
    10 => activity_reply_media_row( 10, 7, 'activity_update', 'groups', 8 ),
    11 => activity_reply_media_row( 11, 31, 'activity_comment', 'activity', 10, 10 ),
    12 => activity_reply_media_row( 12, 32, 'activity_comment', 'activity', 10, 11 ),
    20 => activity_reply_media_row( 20, 8, 'activity_update', 'groups', 4 ),
    21 => activity_reply_media_row( 21, 33, 'activity_comment', 'activity', 20, 20 ),
    30 => activity_reply_media_row( 30, 8, 'activity_update', 'groups', 77 ),
    31 => activity_reply_media_row( 31, 34, 'activity_comment', 'activity', 30, 30 ),
    40 => activity_reply_media_row( 40, 8, 'activity_update', 'groups', 78 ),
    41 => activity_reply_media_row( 41, 35, 'activity_comment', 'activity', 40, 40 ),
    50 => activity_reply_media_row( 50, 9, 'activity_update', 'activity' ),
    51 => activity_reply_media_row( 51, 36, 'activity_comment', 'activity', 50, 50 ),
    60 => activity_reply_media_row( 60, 9, 'activity_update', 'groups', 8, 0, 1 ),
    61 => activity_reply_media_row( 61, 37, 'activity_comment', 'activity', 60, 60 ),
    70 => activity_reply_media_row( 70, 38, 'activity_comment', 'activity', 999, 0 ),
    80 => activity_reply_media_row( 80, 39, 'activity_comment', 'activity', 10, 0 ),
    81 => activity_reply_media_row( 81, 40, 'activity_comment', 'activity', 80, 80 ),
    82 => activity_reply_media_row( 82, 41, 'activity_comment', 'activity', 82, 0 ),
    83 => activity_reply_media_row( 83, 42, 'activity_comment', 'activity', 84, 0 ),
    84 => activity_reply_media_row( 84, 43, 'activity_comment', 'activity', 83, 0 ),
    85 => activity_reply_media_row( 85, 44, 'activity_comment', 'activity', 10, 0, 1 ),
];

$private_context = iarf_network_activity_media_context( 11 );
activity_reply_media_assert( 'group_private' === $private_context['visibility'], 'a reply on a private group root must inherit private group visibility' );
activity_reply_media_assert( 8 === $private_context['group_id'], 'a private reply must inherit the canonical root group ID' );
activity_reply_media_assert( 31 === $private_context['owner_user_id'], 'the reply author must remain the context owner' );
activity_reply_media_assert( 11 === $private_context['object_id'], 'the reply ID must remain the context object ID' );
activity_reply_media_assert( 'activity_attachment' === $private_context['usage'], 'the activity attachment usage must be preserved' );
activity_reply_media_assert( 10 === $private_context['root_activity_id'], 'topic grants must use the validated canonical root' );

$nested_context = iarf_network_activity_media_context( 12 );
activity_reply_media_assert( 'group_private' === $nested_context['visibility'] && 8 === $nested_context['group_id'], 'a nested reply must resolve through item_id to the non-comment root despite its secondary parent ID' );
activity_reply_media_assert( 32 === $nested_context['owner_user_id'] && 12 === $nested_context['object_id'], 'nested reply owner and object ID must be preserved' );

$stale_private_reference = [
    'reference_type' => 'activity',
    'reference_id'   => 11,
    'visibility'     => 'members',
    'group_id'       => 0,
    'owner_user_id'  => 999,
];
$object = [ 'id' => 71, 'owner_user_id' => 99, 'state' => 'ready' ];
activity_reply_media_assert( ! IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 0 ), 'a stale members reference must not expose a private reply anonymously' );
activity_reply_media_assert( ! IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 21 ), 'a stale members reference must deny a nonmember of the canonical private group' );
activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 22 ), 'a current canonical group member must access the private reply' );
activity_reply_media_assert( 'members' === $stale_private_reference['visibility'] && 0 === $stale_private_reference['group_id'], 'live activity resolution must not mutate the registry reference' );
activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 27 ), 'an active invitation to the canonical topic must retain attachment access' );
$GLOBALS['iarf_test_topic_guests'][8]['Allowed topic'] = [];
$GLOBALS['iarf_test_topic_guests'][8]['Other topic'] = [ 27 ];
activity_reply_media_assert( ! IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 27 ), 'revoked invitations and invitations to other topics must not grant attachment access' );

$GLOBALS['iarf_test_group_members'][8] = [];
activity_reply_media_assert( ! IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 22 ), 'membership revocation must immediately revoke private reply access' );
$GLOBALS['iarf_test_group_members'][8] = [ 22 ];

$public_context = iarf_network_activity_media_context( 21 );
activity_reply_media_assert( 'group_public' === $public_context['visibility'] && 4 === $public_context['group_id'], 'a public reply must inherit its current canonical group' );
$stale_public_reply_reference = [
    'reference_type' => 'activity',
    'reference_id'   => 21,
    'visibility'     => 'group_private',
    'group_id'       => 8,
    'owner_user_id'  => 999,
];
activity_reply_media_assert( IARF_Media_Access_Policy::is_public( $object, [ $stale_public_reply_reference ] ), 'a current public group root must allow anonymous delivery despite stale private registry fields' );
$GLOBALS['iarf_test_group_status'][4] = 'private';
activity_reply_media_assert( ! IARF_Media_Access_Policy::is_public( $object, [ $stale_public_reply_reference ] ), 'a public-to-private transition must revoke anonymous reply access dynamically' );
activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, [ $stale_public_reply_reference ], 23 ), 'a current group member must retain access after the root group becomes private' );
$GLOBALS['iarf_test_group_members'][4] = [];
activity_reply_media_assert( ! IARF_Media_Access_Policy::can_view_object( $object, [ $stale_public_reply_reference ], 23 ), 'membership revocation after a visibility transition must take effect immediately' );

$sitewide_context = iarf_network_activity_media_context( 51 );
activity_reply_media_assert( 'members' === $sitewide_context['visibility'] && 0 === $sitewide_context['group_id'], 'a sitewide reply root must remain members-only with no group' );
$stale_sitewide_reference = [
    'reference_type' => 'activity',
    'reference_id'   => 51,
    'visibility'     => 'user_private',
    'group_id'       => 8,
    'owner_user_id'  => 999,
];
activity_reply_media_assert( ! IARF_Media_Access_Policy::is_public( $object, [ $stale_sitewide_reference ] ), 'sitewide activity attachments must reject anonymous viewers' );
activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, [ $stale_sitewide_reference ], 21 ), 'sitewide activity attachments must retain logged-in member access' );

$invalid_context_cases = [
    999 => 'missing original activity',
    70  => 'missing root activity',
    81  => 'comment-to-comment root',
    82  => 'self-referential comment',
    83  => 'two-node comment cycle',
    31  => 'missing canonical group',
    41  => 'invalid group status',
    61  => 'spam canonical root',
    85  => 'spam original activity',
];
foreach ( $invalid_context_cases as $activity_id => $label ) {
    $context = iarf_network_activity_media_context( $activity_id );
    activity_reply_media_assert( 'user_private' === $context['visibility'] && 0 === $context['group_id'], "{$label} must fail closed" );
    $reference = [
        'reference_type' => 'activity',
        'reference_id'   => $activity_id,
        'visibility'     => 'public',
        'group_id'       => 8,
        'owner_user_id'  => 999,
    ];
    activity_reply_media_assert( ! IARF_Media_Access_Policy::is_public( $object, [ $reference ] ), "{$label} must not become public through stale registry values" );
    activity_reply_media_assert( ! IARF_Media_Access_Policy::can_view_object( $object, [ $reference ], 21 ), "{$label} must not allow an unrelated group member" );
}

$missing_original_context = iarf_network_activity_media_context( 999 );
activity_reply_media_assert( 0 === $missing_original_context['owner_user_id'] && 999 === $missing_original_context['object_id'], 'a missing original must retain the fail-closed owner and requested object ID' );
$missing_group_context = iarf_network_activity_media_context( 31 );
activity_reply_media_assert( 34 === $missing_group_context['owner_user_id'] && 0 === $missing_group_context['group_id'], 'a missing group must retain only the valid reply owner in a private context' );
activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, [ [
    'reference_type' => 'activity',
    'reference_id'   => 31,
    'visibility'     => 'members',
    'owner_user_id'  => 999,
] ], 34 ), 'a fail-closed missing-group context must preserve access for the original reply owner' );

$invalid_activity_reference = [
    'reference_type' => 'activity',
    'reference_id'   => 0,
    'visibility'     => 'public',
];
activity_reply_media_assert( ! IARF_Media_Access_Policy::is_public( $object, [ $invalid_activity_reference ] ), 'an invalid activity reference ID must be rejected regardless of stored visibility' );

activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 99 ), 'the media object owner must retain the existing early access path' );
activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, [ $stale_private_reference ], 1 ), 'an administrator must retain the existing early access path' );

$generic_members_reference = [ [ 'reference_type' => 'user_library', 'visibility' => 'members' ] ];
$generic_public_reference = [ [ 'reference_type' => 'user_library', 'visibility' => 'public' ] ];
activity_reply_media_assert( ! IARF_Media_Access_Policy::can_view_object( $object, $generic_members_reference, 0 ), 'generic member references must continue to reject anonymous viewers' );
activity_reply_media_assert( IARF_Media_Access_Policy::can_view_object( $object, $generic_members_reference, 21 ), 'generic member references must continue to allow logged-in viewers' );
activity_reply_media_assert( IARF_Media_Access_Policy::is_public( $object, $generic_public_reference ), 'generic public references must remain publicly accessible' );
activity_reply_media_assert( IARF_Media_Access_Policy::is_public( $object, [ $stale_private_reference, ...$generic_public_reference ] ), 'an allowed generic reference must continue to win across the OR of references' );

echo "Activity reply media access test passed.\n";
