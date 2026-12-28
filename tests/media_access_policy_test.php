<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_test_current_user_id'] = 0;
$GLOBALS['iarf_test_admin_ids'] = [ 1 ];
$GLOBALS['iarf_test_group_status'] = [ 4 => 'public', 8 => 'private' ];
$GLOBALS['iarf_test_group_members'] = [ 8 => [ 22 ], 4 => [ 22 ] ];
$GLOBALS['iarf_test_course_workers'] = [ 41 => [ 33 ] ];
$GLOBALS['iarf_test_preview_grants'] = [ 41 => [ 55 ] ];
$GLOBALS['iarf_test_approved_users'] = [ 1 => true, 9 => true, 15 => true, 16 => true ];
$GLOBALS['iarf_test_existing_users'] = [ 1 => true, 9 => true, 15 => true, 16 => true ];

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function get_current_user_id() {
    return (int) $GLOBALS['iarf_test_current_user_id'];
}

function user_can( $user_id, $capability ) {
    return 'manage_options' === $capability && in_array( (int) $user_id, $GLOBALS['iarf_test_admin_ids'], true );
}

function groups_get_group( $args ) {
    $group_id = (int) ( $args['group_id'] ?? 0 );
    return (object) [
        'id'     => isset( $GLOBALS['iarf_test_group_status'][ $group_id ] ) ? $group_id : 0,
        'status' => $GLOBALS['iarf_test_group_status'][ $group_id ] ?? '',
    ];
}

function iarf_user_has_full_group_access( $user_id, $group_id ) {
    return in_array( (int) $user_id, $GLOBALS['iarf_test_group_members'][ (int) $group_id ] ?? [], true );
}

function iarf_user_is_approved( $user_id ) {
    return ! empty( $GLOBALS['iarf_test_approved_users'][ (int) $user_id ] );
}

function get_userdata( $user_id ) {
    return ! empty( $GLOBALS['iarf_test_existing_users'][ (int) $user_id ] ) ? (object) [ 'ID' => (int) $user_id ] : false;
}

class IARF_LMS_Access_Policy {
    public static function can_work_with_course_id( $course_id, $user_id = null ) {
        return in_array( (int) $user_id, $GLOBALS['iarf_test_course_workers'][ (int) $course_id ] ?? [], true );
    }
    public static function course( $course_id ) {
        return (object) [ 'id' => (int) $course_id ];
    }
    public static function can_preview_draft( $course, $user_id ) {
        return in_array( (int) $user_id, $GLOBALS['iarf_test_preview_grants'][ (int) ( $course->id ?? 0 ) ] ?? [], true );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';

function assert_media_policy( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Media access policy test failed: {$message}\n" );
        exit( 1 );
    }
}

$object = [ 'id' => 71, 'owner_user_id' => 9, 'state' => 'ready' ];

assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $object, [], 0 ), 'an unreferenced object must not be public' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, [], 9 ), 'the object owner must retain access' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, [], 1 ), 'an administrator must retain access' );

$public = [ [ 'visibility' => 'public' ] ];
assert_media_policy( IARF_Media_Access_Policy::is_public( $object, $public ), 'an explicit public reference must allow anonymous delivery' );

$members = [ [ 'visibility' => 'members' ] ];
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $object, $members, 0 ), 'member media must reject anonymous viewers' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $members, 15 ), 'member media must allow logged-in viewers' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $members, 17 ), 'ordinary member media keeps its signed-in rule' );

$cover_object = [ 'id' => 72, 'owner_user_id' => 9, 'kind' => 'profile_cover', 'state' => 'ready' ];
$cover_refs = [ [ 'reference_type' => 'profile_cover', 'reference_id' => 9, 'role' => 'cover', 'visibility' => 'members', 'owner_user_id' => 9 ] ];
assert_media_policy( ! IARF_Media_Access_Policy::is_public( $cover_object, $cover_refs ), 'a cover picture is never public' );
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $cover_object, $cover_refs, 0 ), 'a cover picture rejects visitors' );
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $cover_object, $cover_refs, 17 ), 'a cover picture rejects signed-in accounts awaiting approval' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $cover_object, $cover_refs, 15 ), 'a cover picture allows an approved signed-in member' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $cover_object, $cover_refs, 1 ), 'a cover picture allows an approved site administrator' );
$GLOBALS['iarf_test_approved_users'][9] = false;
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $cover_object, $cover_refs, 1 ) && ! IARF_Media_Access_Policy::can_view_object( $cover_object, $cover_refs, 9 ), 'a suspended owner hides the cover picture from everybody' );
$GLOBALS['iarf_test_approved_users'][9] = true;
$GLOBALS['iarf_test_existing_users'][9] = false;
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $cover_object, $cover_refs, 1 ), 'a deleted owner hides the cover picture from everybody' );
$GLOBALS['iarf_test_existing_users'][9] = true;

$public_group = [ [ 'visibility' => 'group_public', 'group_id' => 4 ] ];
assert_media_policy( IARF_Media_Access_Policy::is_public( $object, $public_group ), 'a currently public group reference must be anonymous' );
$GLOBALS['iarf_test_group_status'][4] = 'private';
assert_media_policy( ! IARF_Media_Access_Policy::is_public( $object, $public_group ), 'a public-to-private transition must revoke anonymous access dynamically' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $public_group, 22 ), 'a member must retain access after a group becomes private' );

$private_group = [ [ 'visibility' => 'group_private', 'group_id' => 8 ] ];
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $object, $private_group, 21 ), 'a non-member must not access private group media' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $private_group, 22 ), 'a group member must access private group media' );

$private_library_reference = [ [ 'visibility' => 'user_private', 'owner_user_id' => 12 ] ];
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $private_library_reference, 12 ), 'a reference owner must access a private library object' );
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $object, $private_library_reference, 13 ), 'another user must not access a private library reference' );

$working_course_image = [ [
    'reference_type' => 'lms_course',
    'reference_id' => 41,
    'role' => 'image_working',
    'visibility' => 'user_private',
    'owner_user_id' => 12,
] ];
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $working_course_image, 33 ), 'a course editor or translator must access the mutable image' );
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $object, $working_course_image, 34 ), 'an unrelated member must not access the mutable image' );
assert_media_policy( ! IARF_Media_Access_Policy::is_public( $object, $working_course_image ), 'a mutable course image must never become anonymous' );

$mixed = [
    [ 'visibility' => 'group_private', 'group_id' => 8 ],
    [ 'visibility' => 'public' ],
];
assert_media_policy( IARF_Media_Access_Policy::is_public( $object, $mixed ), 'any public reference makes identical bytes public' );

$deleted = $object;
$deleted['state'] = 'deleted';
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $deleted, $public, 1 ), 'deleted objects must not be delivered even to administrators' );

$catalogue_working_image = [ [
    'reference_type' => 'lms_course',
    'reference_id' => 41,
    'reference_sub_id' => 0,
    'role' => 'image_catalogue_working',
    'visibility' => 'user_private',
    'owner_user_id' => 12,
] ];
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $catalogue_working_image, 33 ), 'a course collaborator must access the mutable catalogue image' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $catalogue_working_image, 55 ), 'a named preview grantee must access the mutable catalogue image' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $working_course_image, 55 ), 'a named preview grantee must access the mutable cover image' );
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $object, $catalogue_working_image, 34 ), 'an unrelated member must not access the mutable catalogue image' );
assert_media_policy( ! IARF_Media_Access_Policy::is_public( $object, $catalogue_working_image ), 'a mutable catalogue image must never become anonymous' );
assert_media_policy( ! IARF_Media_Access_Policy::is_public( $object, $working_course_image ), 'preview access must never widen anonymous delivery' );

$session_working_image = [ [
    'reference_type' => 'lms_course',
    'reference_id' => 41,
    'reference_sub_id' => 17,
    'role' => 'image_session_working',
    'visibility' => 'user_private',
    'owner_user_id' => 12,
] ];
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $session_working_image, 33 ), 'course collaborator cannot access mutable session image' );
assert_media_policy( IARF_Media_Access_Policy::can_view_object( $object, $session_working_image, 55 ), 'named preview grantee cannot access mutable session image' );
assert_media_policy( ! IARF_Media_Access_Policy::can_view_object( $object, $session_working_image, 34 ), 'unrelated member can access mutable session image' );
assert_media_policy( ! IARF_Media_Access_Policy::is_public( $object, $session_working_image ), 'mutable session image became anonymous' );

$catalogue_published_image = [ [
    'reference_type' => 'lms_course',
    'reference_id' => 41,
    'reference_sub_id' => 5001,
    'role' => 'image_catalogue_published',
    'visibility' => 'public',
    'owner_user_id' => 12,
] ];
assert_media_policy( IARF_Media_Access_Policy::is_public( $object, $catalogue_published_image ), 'a published catalogue image must stay publicly deliverable' );

echo "Media access policy test passed.\n";
